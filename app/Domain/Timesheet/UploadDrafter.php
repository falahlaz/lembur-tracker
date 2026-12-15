<?php

namespace App\Domain\Timesheet;

use App\Domain\Kimai\Exceptions\KimaiException;
use App\Domain\Timesheet\Exceptions\InvalidManualInput;
use App\Domain\Timesheet\Exceptions\InvalidWorkbook;
use App\Enums\UploadEntryStatus;
use App\Enums\UploadStatus;
use App\Models\TimesheetUpload;
use App\Models\TimesheetUploadEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Langkah 1: membaca berkas, memeriksa duplikat, menyimpannya sebagai draf.
 *
 * Tidak satu pun entri dikirim di sini — pratinjau harus bisa dilihat, ditutup,
 * dan dibuka lagi tanpa efek samping apa pun ke Kimai.
 *
 * Barisnya disimpan ke database, bukan ditahan sebagai properti Livewire seperti
 * ImportLembur. Bukan soal selera: pengirimannya berjalan di queue, dan job tidak
 * bisa membaca properti komponen. Begitu barisnya harus ada di database,
 * menahannya juga di memori hanya menciptakan sumber kebenaran kedua.
 */
class UploadDrafter
{
    public function __construct(
        private readonly WorkbookReader $reader,
        private readonly TimesheetWorkbookParser $parser,
        private readonly DuplicateDetector $duplicates,
        private readonly KimaiCatalog $catalog,
        private readonly ActivityResolver $activities,
        private readonly ManualEntryBuilder $builder,
    ) {}

    /** @throws InvalidWorkbook */
    public function draft(User $user, string $path, string $originalName): TimesheetUpload
    {
        $sheets = array_keys(TimesheetWorkbookParser::SHEETS);

        $book = $this->parser->parse(
            $this->reader->read($path, $sheets),
            $this->reader->sheetNames($path),
        );

        if ($book->isEmpty()) {
            throw new InvalidWorkbook(
                'Tidak ada satu pun sel berisi "Activity ID" di berkas ini, jadi tidak ada yang bisa dikirim.'
            );
        }

        $max = (int) config('kimai.upload_max_entries');

        if (count($book->entries) > $max) {
            // Pagar keras: berkas yang salah bentuk tidak boleh berubah menjadi
            // ribuan POST ke instance Kimai bersama.
            throw new InvalidWorkbook(
                'Berkas ini menghasilkan '.count($book->entries)." entri, melebihi batas {$max}. "
                .'Periksa lagi formatnya sebelum dikirim.'
            );
        }

        $projectId = $book->projectId ?? (int) config('kimai.default_project');

        // Diresolusi SEBELUM pemeriksaan duplikat: entri yang activity-nya tidak
        // ketemu sudah tidak layak kirim, jadi tidak perlu ikut dibandingkan.
        $issuesActivity = $this->resolveActivities($user, $book->entries, $projectId);

        return $this->draftFromBook(
            $user,
            $book,
            $originalName,
            @hash_file('sha256', $path) ?: null,
            TimesheetUpload::SOURCE_WORKBOOK,
            $projectId,
            $issuesActivity,
        );
    }

    /**
     * Jalur halaman Isi Timesheet: baris form, bukan berkas.
     *
     * Activity dipilih langsung sebagai id dari katalog, jadi tidak ada nama yang
     * perlu diresolusi — yang tersisa hanya memastikan id itu memang berlaku di
     * project terpilih, supaya kesalahan terlihat di pratinjau, bukan sebagai
     * penolakan Kimai satu per satu.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     *
     * @throws InvalidManualInput
     */
    public function draftManual(User $user, array $rows, int $projectId): TimesheetUpload
    {
        $katalog = $this->catalog->activitiesOrMirror($user, $projectId);

        $nama = [];

        foreach ($katalog->items as $activity) {
            $nama[(int) $activity['id']] = (string) $activity['name'];
        }

        $book = $this->builder->build($rows, $projectId, $nama);

        $issues = [];

        if ($katalog->tersedia()) {
            foreach ($book->entries as $entry) {
                if (! isset($nama[(int) $entry->activityId])) {
                    $entry->skip('Activity ini tidak berlaku di project terpilih.');
                }
            }
        } else {
            $issues[] = 'Daftar activity tidak bisa diambil dari Kimai, jadi activity-nya belum bisa dipastikan: '
                .$katalog->error;
        }

        $mulai = $book->rangeStart();
        $akhir = $book->entries === [] ? null : max(array_map(fn (ParsedEntry $e) => $e->workDate, $book->entries));

        $label = 'Isian manual · '.($mulai === null ? '' : (
            $mulai->isSameDay($akhir)
                ? $mulai->translatedFormat('j M Y')
                : $mulai->translatedFormat('j M').' – '.$akhir->translatedFormat('j M Y')
        ));

        return $this->draftFromBook($user, $book, $label, null, TimesheetUpload::SOURCE_FORM, $projectId, $issues);
    }

    /**
     * Bagian bersama kedua jalur: pemeriksaan duplikat lalu penyimpanan draf.
     *
     * @param  array<int, string>  $extraIssues
     */
    private function draftFromBook(
        User $user,
        ParsedWorkbook $book,
        string $label,
        ?string $hash,
        string $source,
        int $projectId,
        array $extraIssues = [],
    ): TimesheetUpload {
        $check = $this->duplicates->mark($user, $book, $projectId);

        return DB::transaction(function () use ($user, $book, $check, $label, $hash, $source, $projectId, $extraIssues) {
            // Satu draf per orang. Draf lama yang ditinggalkan dibatalkan, bukan
            // dihapus — supaya riwayatnya tetap jujur.
            TimesheetUpload::query()
                ->where('user_id', $user->id)
                ->draft()
                ->update(['status' => UploadStatus::Cancelled->value]);

            $issues = array_merge($book->issues, $extraIssues);

            if (! $check->checked) {
                $issues[] = 'Duplikat tidak bisa diperiksa: '.$check->unavailableReason;
            }

            $upload = TimesheetUpload::create([
                'user_id' => $user->id,
                'source' => $source,
                'original_filename' => $label,
                'file_hash' => $hash,
                'customer_id' => $book->customerId,
                'project_id' => $projectId,
                'status' => UploadStatus::Draft->value,
                'range_start' => $book->rangeStart()?->toDateString(),
                'range_end' => $book->rangeEnd()?->toDateString(),
                'count_parsed' => count($book->entries),
                'duplicates_checked' => $check->checked,
                'issues' => $issues,
            ]);

            foreach ($book->entries as $entry) {
                TimesheetUploadEntry::create([
                    'timesheet_upload_id' => $upload->id,
                    'user_id' => $user->id,
                    'sheet' => $entry->sheet,
                    'cell_ref' => $entry->cellRef,
                    'slot_label' => $entry->slotLabel,
                    'work_date' => $entry->workDate->toDateString(),
                    // Dikonversi ke UTC EKSPLISIT. Eloquent memformat objek tanggal
                    // menurut zona objek itu sendiri, tanpa mengonversinya lebih
                    // dulu; menyimpan 09:00+0700 apa adanya akan terbaca kembali
                    // sebagai 09:00 UTC alias 16:00 WIB.
                    'begin_at' => $entry->beginAt->utc(),
                    'end_at' => $entry->endAt->utc(),
                    'duration_minutes' => $entry->durationMinutes(),
                    'activity_id' => $entry->activityId,
                    'activity_name' => $entry->activityName,
                    'description' => $entry->description,
                    'tag' => $entry->tag,
                    'status' => $entry->isPostable()
                        ? UploadEntryStatus::Pending->value
                        : UploadEntryStatus::Skipped->value,
                    'skip_reason' => $entry->skipReason ?: ($entry->errors[0] ?? null) ?: $entry->note,
                    'overridable' => $entry->overridable,
                    'conflicting_kimai_id' => $entry->conflictingKimaiId,
                    // Terisi sebelum dikirim = entri ini memperbarui timesheet Kimai
                    // yang sudah ada (PATCH), bukan membuat yang baru.
                    'kimai_timesheet_id' => $entry->isPostable() ? $entry->updatesKimaiId : null,
                ]);
            }

            $upload->forceFill(['count_skipped' => $upload->entries()
                ->where('status', UploadEntryStatus::Skipped->value)->count()])->save();

            // shouldBeStrict() menolak membaca kolom yang nilainya berasal dari
            // default database dan belum pernah dimuat.
            return $upload->refresh();
        });
    }

    /**
     * @param  array<int, ParsedEntry>  $entries
     * @return array<int, string>
     */
    private function resolveActivities(User $user, array $entries, int $projectId): array
    {
        $pakaiNama = array_filter($entries, fn (ParsedEntry $e) => $e->activityName !== null);

        if ($pakaiNama === []) {
            return [];
        }

        // Kimai dulu, cermin lokal kalau gagal. Di sini jatuh ke cermin jelas lebih
        // baik daripada menyerah: alternatifnya SELURUH entri bernama dilewati dan
        // unggahan itu tidak berguna sama sekali.
        $hasil = $this->catalog->activitiesOrMirror($user, $projectId);

        if (! $hasil->tersedia()) {
            // Jujur, bukan diam-diam lolos: tanpa daftar activity, tidak ada satu
            // pun nama yang bisa dipastikan benar.
            foreach ($pakaiNama as $entry) {
                $entry->skip('Daftar activity tidak bisa diambil dari Kimai.');
            }

            return ['Daftar activity tidak bisa diambil dari Kimai: '.$hasil->error];
        }

        $issues = [];

        if ($hasil->dariCermin()) {
            // Pratinjau tidak boleh membuat unggahan terlihat lebih pasti daripada
            // kenyataannya: cermin bisa tertinggal dari Kimai.
            $issues[] = 'Kimai tidak terjangkau, jadi nama activity dicocokkan dari data lokal '
                .'hasil sync katalog terakhir. Activity yang dibuat setelah itu tidak akan ketemu.';
        }

        $gagal = $this->activities->resolve($entries, $hasil->items, $this->projectLabel($user, $projectId));

        if ($gagal > 0) {
            $issues[] = "{$gagal} entri memakai nama activity yang tidak dikenali di project ini.";
        }

        return $issues;
    }

    private function projectLabel(User $user, int $projectId): string
    {
        // Varian yang tidak pernah melempar: label ini hanya menghias pesan
        // kesalahan, dan cermin lokal membuatnya tetap menyebut NAMA project
        // alih-alih "#105" saat Kimai sedang mati.
        foreach ($this->catalog->projectsOrMirror($user)->items as $project) {
            if ($project['id'] === $projectId) {
                return $project['name'];
            }
        }

        return "#{$projectId}";
    }

    /**
     * Ganti project sesudah pratinjau dibuat: nama activity yang sama bisa
     * menunjuk id yang berbeda di project lain.
     *
     * Bekerja dari baris yang sudah ada di database, jadi berkasnya TIDAK perlu
     * diunggah ulang — nama aslinya masih tersimpan di kolom activity_name.
     *
     * @return array{diresolusi: int, gagal: int}
     *
     * @throws KimaiException saat Kimai tidak terjangkau — lihat catatan di bawah
     */
    public function reresolveActivities(TimesheetUpload $upload, int $projectId): array
    {
        $user = $upload->user;

        $rows = $upload->entries()->whereNotNull('activity_name')->get();

        if ($rows->isEmpty()) {
            $upload->forceFill(['project_id' => $projectId])->save();

            return ['diresolusi' => 0, 'gagal' => 0];
        }

        // Sengaja TIDAK ditangkap, dan sengaja TIDAK jatuh ke cermin seperti
        // resolveActivities(). Bedanya ada pada alternatifnya: saat analisa, tanpa
        // daftar berarti seluruh entri dilewati dan unggahannya sia-sia; saat
        // mengganti project, id yang sudah terlanjur benar masih ada, dan
        // mengarahkannya ulang memakai cermin yang mungkin basi justru berisiko
        // memindahkan jam kerja ke activity yang keliru. Pemanggil yang memutuskan
        // apa yang ditampilkan kalau Kimai sedang tidak terjangkau.
        $daftar = $this->catalog->activities($user, $projectId);

        $label = $this->projectLabel($user, $projectId);

        // Diperankan sebagai ParsedEntry supaya aturan pencocokannya persis sama
        // dengan jalur analisa — bukan salinan kedua yang bisa berbeda perlahan.
        $proxies = [];

        foreach ($rows as $row) {
            $proxies[$row->id] = new ParsedEntry(
                sheet: (string) $row->sheet,
                cellRef: (string) $row->cell_ref,
                slotLabel: (string) $row->slot_label,
                workDate: $row->work_date,
                beginAt: $row->begin_at,
                endAt: $row->end_at,
                activityId: null,
                activityName: (string) $row->activity_name,
                description: (string) $row->description,
                tag: $row->tag,
            );
        }

        $gagal = $this->activities->resolve(array_values($proxies), $daftar, $label);

        DB::transaction(function () use ($rows, $proxies, $upload, $projectId) {
            foreach ($rows as $row) {
                $proxy = $proxies[$row->id];

                $row->forceFill([
                    'activity_id' => $proxy->activityId,
                    'status' => $proxy->activityId !== null
                        ? UploadEntryStatus::Pending->value
                        : UploadEntryStatus::Skipped->value,
                    'skip_reason' => $proxy->skipReason,
                ])->save();
            }

            $upload->forceFill([
                'project_id' => $projectId,
                'count_skipped' => $upload->entries()
                    ->where('status', UploadEntryStatus::Skipped->value)->count(),
            ])->save();
        });

        return ['diresolusi' => $rows->count() - $gagal, 'gagal' => $gagal];
    }

    /**
     * Mengembalikan entri yang bentroknya boleh ditimpa user ke antrean kirim.
     * Hanya yang overridable — bentrok di dalam berkas sendiri tidak pernah bisa.
     */
    public function includeOverridable(TimesheetUpload $upload): int
    {
        $jumlah = $upload->entries()
            ->where('status', UploadEntryStatus::Skipped->value)
            ->where('overridable', true)
            ->update([
                'status' => UploadEntryStatus::Pending->value,
                'skip_reason' => null,
            ]);

        $upload->forceFill(['count_skipped' => $upload->entries()
            ->where('status', UploadEntryStatus::Skipped->value)->count()])->save();

        return $jumlah;
    }

    public function cancel(TimesheetUpload $upload): void
    {
        $upload->forceFill(['status' => UploadStatus::Cancelled->value])->save();
    }
}
