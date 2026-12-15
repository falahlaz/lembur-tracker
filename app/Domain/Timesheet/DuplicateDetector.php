<?php

namespace App\Domain\Timesheet;

use App\Domain\Kimai\Exceptions\KimaiException;
use App\Domain\Kimai\KimaiClient;
use App\Domain\Kimai\KimaiTimesheet;
use App\Enums\UploadEntryStatus;
use App\Models\TimesheetUploadEntry;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Menandai entri yang slotnya sudah terisi, SEBELUM satu pun POST dikirim.
 *
 * Kimai tidak punya idempotency key: mengirim ulang berkas yang sama menghasilkan
 * entri ganda, dan tidak ada cara membatalkannya selain menghapus satu per satu.
 * Importer lama memang tidak punya pengaman apa pun untuk ini.
 *
 * Bentrok di dalam berkas yang sama sudah ditangani parser; di sini yang diperiksa
 * dunia luar: entri yang sudah ada di Kimai, dan entri yang sudah pernah kita
 * kirim sendiri.
 */
class DuplicateDetector
{
    /** Dikenali UploadDrafter saat project diganti, jadi jangan diubah di satu tempat saja. */
    public const ALASAN_SUDAH_DIUPLOAD = 'Sudah pernah diupload dari sini.';

    public function __construct(private readonly KimaiClient $client) {}

    /**
     * @param  int|null  $projectId  project tujuan upload; null = project dari workbook.
     */
    public function mark(User $user, ParsedWorkbook $book, ?int $projectId = null): DuplicateCheckResult
    {
        $projectId ??= $book->projectId ?? (int) config('kimai.default_project');

        $entries = $book->postable();

        if ($entries === []) {
            return DuplicateCheckResult::checked(0, 0);
        }

        $range = $this->range($book);

        try {
            $existing = $this->client->timesheetsInRange(
                token: (string) $user->kimai_api_token,
                begin: $range[0],
                end: $range[1],
                // TANPA filter tag: slot 09:00–10:00 yang sudah terisi entri Daily
                // tanpa tag tetap slot yang terpakai. Tanpa filter project juga —
                // satu jam yang sama tidak bisa dikerjakan di dua project sekaligus.
                tags: [],
                // Timer yang masih berjalan pun menempati jamnya.
                onlyStopped: false,
            );
        } catch (KimaiException $e) {
            // Cadangan: catatan lokal hanya dipercaya saat Kimai tidak terjangkau.
            // Saat Kimai menjawab, dialah sumber kebenaran — entri yang sudah
            // dihapus di sana atau di app tidak boleh terus memblokir slotnya,
            // dan entri yang masih ada tertangkap persis oleh markAgainstKimai().
            return DuplicateCheckResult::unavailable($e->userMessage(), $this->markPreviouslyPosted($user, $entries));
        }

        return DuplicateCheckResult::checked($this->markAgainstKimai($entries, $existing, $projectId), 0);
    }

    /**
     * @param  array<int, ParsedEntry>  $entries
     * @param  array<int, KimaiTimesheet>  $existing
     */
    private function markAgainstKimai(array $entries, array $existing, int $projectId): int
    {
        $occupied = [];

        foreach ($existing as $entry) {
            $occupied[] = [
                'begin' => $entry->begin->getTimestamp(),
                // Timer yang belum berhenti dianggap masih berjalan sampai sekarang.
                'end' => ($entry->end ?? CarbonImmutable::now(config('kimai.timezone')))->getTimestamp(),
                'id' => $entry->id,
                'entry' => $entry,
            ];
        }

        $found = 0;

        foreach ($entries as $entry) {
            if (! $entry->isPostable()) {
                continue;
            }

            // Dibandingkan sebagai instan absolut, tidak pernah sebagai string jam.
            // Perbandingan string akan tumbang di setiap slot yang melewati tengah
            // malam, dan tumbangnya diam-diam.
            $begin = $entry->beginAt->getTimestamp();
            $end = $entry->endAt->getTimestamp();

            foreach ($occupied as $slot) {
                if ($slot['begin'] === $begin && $slot['end'] === $end) {
                    $berubah = $this->changedFields($entry, $slot['entry'], $projectId);

                    // Slot yang sama, isi yang sama: memang duplikat.
                    if ($berubah === []) {
                        $entry->skip("Sudah ada di Kimai (#{$slot['id']}).", kimaiId: $slot['id']);
                        $found++;

                        continue 2;
                    }

                    // Slot yang sama tetapi isinya sudah diubah di workbook (mis. hari
                    // kerja yang belakangan jadi cuti). Melewatinya berarti perubahan
                    // itu tidak pernah sampai ke Kimai; membuat entri baru berarti
                    // jam ganda. Yang benar: perbarui entri yang sudah ada.
                    if ($slot['entry']->exported) {
                        $entry->skip(
                            "Sudah ada di Kimai (#{$slot['id']}) dengan isi berbeda, tetapi sudah diekspor "
                            .'sehingga tidak bisa diubah lewat upload.',
                            kimaiId: $slot['id'],
                        );
                        $found++;

                        continue 2;
                    }

                    $entry->updateInstead(
                        $slot['id'],
                        "Isinya berbeda dari Kimai #{$slot['id']} (".implode(', ', $berubah).') — akan diperbarui.',
                    );

                    continue 2;
                }

                if ($slot['begin'] < $end && $slot['end'] > $begin) {
                    // Tumpang tindih sebagian bisa saja disengaja, jadi user boleh
                    // menimpanya — beda dari yang persis sama.
                    $entry->skip(
                        "Bentrok sebagian dengan timesheet Kimai #{$slot['id']}.",
                        overridable: true,
                        kimaiId: $slot['id'],
                    );
                    $found++;

                    continue 2;
                }
            }
        }

        return $found;
    }

    /**
     * Slot yang sudah pernah BERHASIL kita kirim dari upload sebelumnya. Murni
     * database, jadi tetap bekerja saat Kimai tidak bisa dihubungi.
     *
     * @param  array<int, ParsedEntry>  $entries
     */
    private function markPreviouslyPosted(User $user, array $entries): int
    {
        $posted = TimesheetUploadEntry::query()
            ->where('user_id', $user->id)
            ->where('status', UploadEntryStatus::Posted->value)
            ->get(['begin_at', 'end_at', 'activity_id', 'kimai_timesheet_id'])
            ->keyBy(fn (TimesheetUploadEntry $e) => $this->key(
                $e->begin_at->getTimestamp(),
                $e->end_at->getTimestamp(),
                (int) $e->activity_id,
            ));

        if ($posted->isEmpty()) {
            return 0;
        }

        $found = 0;

        foreach ($entries as $entry) {
            if (! $entry->isPostable()) {
                continue;
            }

            $match = $posted->get($this->key(
                $entry->beginAt->getTimestamp(),
                $entry->endAt->getTimestamp(),
                (int) $entry->activityId,
            ));

            if ($match !== null) {
                $entry->skip(self::ALASAN_SUDAH_DIUPLOAD, kimaiId: $match->kimai_timesheet_id);
                $found++;
            }
        }

        return $found;
    }

    /**
     * Field mana yang berbeda antara isi workbook dan entri Kimai di slot yang sama.
     *
     * Tag hanya diperiksa ke satu arah: tag dari workbook yang belum ada di Kimai.
     * Tag tambahan di Kimai tidak dianggap perubahan — PATCH tanpa `tags` toh tidak
     * menghapusnya, dan `tags` kosong ditolak Kimai.
     *
     * @return array<int, string>
     */
    private function changedFields(ParsedEntry $entry, KimaiTimesheet $kimai, int $projectId): array
    {
        $berubah = [];

        if ($kimai->projectId !== $projectId) {
            $berubah[] = 'project';
        }

        if ($kimai->activityId !== (int) $entry->activityId) {
            $berubah[] = 'activity';
        }

        if ($this->normalize($kimai->description) !== $this->normalize($entry->description)) {
            $berubah[] = 'deskripsi';
        }

        if (filled($entry->tag) && ! $kimai->hasAnyTag([(string) $entry->tag])) {
            $berubah[] = 'tag';
        }

        return $berubah;
    }

    /** Beda akhir baris dan spasi di ujung baris bukan perubahan isi. */
    private function normalize(string $text): string
    {
        $lines = preg_split('/\R/u', $text) ?: [$text];

        return trim(implode("\n", array_map(rtrim(...), $lines)));
    }

    private function key(int $begin, int $end, int $activity): string
    {
        return "{$begin}|{$end}|{$activity}";
    }

    /**
     * Batas bawah dimundurkan sehari: parameter begin/end Kimai menyaring
     * berdasarkan waktu MULAI entri, jadi entri yang mulai pukul 22:00 kemarin dan
     * baru selesai pukul 02:00 hari ini tidak akan terlihat tanpa pelebaran ini —
     * padahal ia jelas menempati jam yang mau kita isi.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function range(ParsedWorkbook $book): array
    {
        $zone = config('kimai.timezone');

        return [
            $book->rangeStart()->setTimezone($zone)->subDay()->startOfDay(),
            $book->rangeEnd()->setTimezone($zone)->addDay()->endOfDay(),
        ];
    }
}
