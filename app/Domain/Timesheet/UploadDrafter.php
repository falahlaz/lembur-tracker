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
    /** Awalan issue saat Kimai tidak menjawab pemeriksaan duplikat; dipakai untuk menggantinya. */
    private const ISSUE_DUPLIKAT = 'Duplikat tidak bisa diperiksa: ';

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
                $issues[] = self::ISSUE_DUPLIKAT.$check->unavailableReason;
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
     * Yang dinilai ulang HANYA baris yang statusnya memang bergantung pada
     * activity atau pada pemeriksaan duplikat: yang masih pending, yang dilewati
     * karena activity-nya tidak ketemu, dan yang dilewati DuplicateDetector.
     * Ketiganya diresolusi ulang lalu diperiksa duplikatnya lagi dari awal —
     * bukan memercayai hasil lama, dan bukan sekadar dibalik ke pending begitu
     * activity-nya ketemu (yang dulu membuat slot yang sudah ada di Kimai
     * terkirim dua kali). Baris yang dilewati karena alasan lain, seperti bentrok
     * di dalam berkas, dibiarkan apa adanya.
     *
     * @return array{diresolusi: int, gagal: int}
     *
     * @throws KimaiException saat Kimai tidak terjangkau — lihat catatan di bawah
     */
    public function reresolveActivities(TimesheetUpload $upload, int $projectId): array
    {
        $user = $upload->user;

        $rows = $upload->entries()->get();
        $bernama = $rows->whereNotNull('activity_name');

        if ($bernama->isEmpty()) {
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

        // Diperankan sebagai ParsedEntry supaya aturan pencocokan dan pemeriksaan
        // duplikatnya persis sama dengan jalur analisa — bukan salinan kedua yang
        // bisa berbeda perlahan.
        $proxies = [];

        foreach ($rows as $row) {
            if ($row->activity_name === null && ! $this->dinilaiUlang($row)) {
                continue;
            }

            $proxies[$row->id] = new ParsedEntry(
                sheet: (string) $row->sheet,
                cellRef: (string) $row->cell_ref,
                slotLabel: (string) $row->slot_label,
                workDate: $row->work_date,
                beginAt: $row->begin_at,
                endAt: $row->end_at,
                // Sel format lama membawa id-nya sendiri; hanya nama yang diresolusi.
                activityId: $row->activity_name === null ? $row->activity_id : null,
                activityName: $row->activity_name,
                description: (string) $row->description,
                tag: $row->tag,
            );
        }

        $gagal = $this->activities->resolve(
            array_values(array_intersect_key($proxies, $bernama->keyBy('id')->all())),
            $daftar,
            $label,
        );

        // Hanya baris yang dinilai ulang yang ikut diperiksa duplikatnya: proxy
        // baris lain sengaja tidak membawa skip lamanya, jadi di mata detektor ia
        // akan terlihat layak kirim.
        $dinilai = $rows->filter(fn (TimesheetUploadEntry $row) => $this->dinilaiUlang($row))->keyBy('id');
        $calon = array_values(array_intersect_key($proxies, $dinilai->all()));

        $check = $calon === []
            ? DuplicateCheckResult::checked(0, 0)
            : $this->duplicates->mark($user, new ParsedWorkbook($upload->customer_id, $projectId, $calon));

        DB::transaction(function () use ($rows, $proxies, $dinilai, $check, $upload, $projectId) {
            foreach ($rows as $row) {
                $proxy = $proxies[$row->id] ?? null;

                if ($proxy === null) {
                    continue;
                }

                if (! $dinilai->has($row->id)) {
                    // Status dan alasannya bukan urusan activity: hanya id-nya yang
                    // mengikuti project baru.
                    $row->forceFill(['activity_id' => $proxy->activityId])->save();

                    continue;
                }

                $row->forceFill($this->hasilPenilaianUlang($row, $proxy, $check->checked))->save();
            }

            $issues = array_values(array_filter(
                (array) $upload->issues,
                fn ($issue) => ! str_starts_with((string) $issue, self::ISSUE_DUPLIKAT),
            ));

            if (! $check->checked) {
                $issues[] = self::ISSUE_DUPLIKAT.$check->unavailableReason;
            }

            $upload->forceFill([
                'project_id' => $projectId,
                'duplicates_checked' => $check->checked,
                'issues' => $issues,
                'count_skipped' => $upload->entries()
                    ->where('status', UploadEntryStatus::Skipped->value)->count(),
            ])->save();
        });

        return ['diresolusi' => $bernama->count() - $gagal, 'gagal' => $gagal];
    }

    /**
     * Baris yang statusnya ditentukan oleh activity atau pemeriksaan duplikat,
     * sehingga aman — dan perlu — dinilai ulang saat project diganti.
     */
    private function dinilaiUlang(TimesheetUploadEntry $row): bool
    {
        if ($row->status === UploadEntryStatus::Pending) {
            return true;
        }

        if ($row->status !== UploadEntryStatus::Skipped) {
            return false;
        }

        return $this->skipDuplikat($row)
            // Activity yang gagal diresolusi: satu-satunya jalan baris bernama
            // dilewati tanpa id.
            || ($row->activity_name !== null && $row->activity_id === null);
    }

    private function skipDuplikat(TimesheetUploadEntry $row): bool
    {
        return $row->conflicting_kimai_id !== null || $row->skip_reason === DuplicateDetector::ALASAN_SUDAH_DIUPLOAD;
    }

    /** @return array<string, mixed> */
    private function hasilPenilaianUlang(TimesheetUploadEntry $row, ParsedEntry $proxy, bool $duplikatDiperiksa): array
    {
        // kimai_timesheet_id di baris pending berarti "perbarui entri Kimai ini",
        // bukan "buat yang baru", jadi ia mengikuti hasil pemeriksaan ULANG: slot
        // yang tadinya identik bisa jadi berbeda karena project-nya diganti (harus
        // PATCH, bukan POST entri kedua), dan target lama yang sudah hilang dari
        // Kimai tidak boleh tetap di-PATCH.
        $hasil = [
            'activity_id' => $proxy->activityId,
            'status' => $proxy->isPostable()
                ? UploadEntryStatus::Pending->value
                : UploadEntryStatus::Skipped->value,
            'skip_reason' => $proxy->skipReason ?? $proxy->note,
            'overridable' => $proxy->overridable,
            'conflicting_kimai_id' => $proxy->conflictingKimaiId,
            'kimai_timesheet_id' => $proxy->isPostable() ? $proxy->updatesKimaiId : null,
        ];

        if ($proxy->activityId === null) {
            return $hasil;
        }

        if (! $duplikatDiperiksa && $proxy->isPostable() && ($this->skipDuplikat($row) || $row->kimai_timesheet_id !== null)) {
            // Kimai tidak menjawab, jadi tidak ada bukti slotnya sudah kosong —
            // atau bahwa entri yang hendak diperbarui sudah tidak ada. Keputusan
            // lama tetap berlaku daripada diam-diam dibuka lagi atau berubah jadi
            // POST entri kedua.
            return ['activity_id' => $proxy->activityId]
                + $row->only(['status', 'skip_reason', 'overridable', 'conflicting_kimai_id', 'kimai_timesheet_id']);
        }

        if ($row->status === UploadEntryStatus::Pending && $row->overridable && $proxy->overridable) {
            // Bentrok sebagian yang sudah diizinkan lewat includeOverridable():
            // pilihan user tidak dibatalkan hanya karena project-nya diganti.
            $hasil['status'] = UploadEntryStatus::Pending->value;
            $hasil['skip_reason'] = null;
        }

        return $hasil;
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
