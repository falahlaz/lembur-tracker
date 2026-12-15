<?php

namespace Tests;

use App\Domain\Lembur\ClaimValidator;
use App\Domain\Lembur\LeaveAllocator;
use App\Enums\ClaimStatus;
use App\Enums\ClaimType;
use App\Enums\OvertimeStatus;
use App\Enums\Role;
use App\Models\KimaiActivity;
use App\Models\KimaiProject;
use App\Models\LeaveClaim;
use App\Models\OvertimeRecord;
use App\Models\OvertimeRule;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * Seluruh sistem ini digerakkan tanggal — kedaluwarsa, cut-off, kuota bulanan.
     * Tanpa membekukan waktu, test yang hari ini hijau akan merah bulan depan
     * hanya karena jam dinding bergerak. Setiap test yang menyentuh saldo wajib
     * memanggil ini lebih dulu.
     */
    protected function freezeDate(string $date): void
    {
        Carbon::setTestNow(Carbon::parse($date.' 09:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function baselineRule(array $overrides = []): OvertimeRule
    {
        return OvertimeRule::query()->create(array_merge([
            'effective_from' => '2020-01-01',
            'effective_to' => null,
            'tier1_min_minutes' => 240,
            'tier1_meal_amount' => 50_000,
            'tier1_leave_minutes' => 240,
            'tier2_min_minutes' => 480,
            'tier2_meal_amount' => 100_000,
            'tier2_leave_minutes' => 480,
            'cutoff_day' => 19,
            'expiry_months' => 1,
            'monthly_claim_quota_days' => 3.0,
            'work_start_time' => '09:00:00',
            'work_end_time' => '18:00:00',
        ], $overrides));
    }

    protected function employee(bool $rounding = false): User
    {
        // refresh() penting: kolom ber-default di database belum ada di instance
        // hasil create(), dan strict mode akan melempar saat diakses.
        return tap(User::query()->create([
            'name' => 'Karyawan Uji',
            'email' => 'uji'.uniqid().'@lemburku.test',
            'password' => 'password',
            'role' => Role::Employee,
            'is_active' => true,
            'rounding_enabled' => $rounding,
        ]))->refresh();
    }

    /** Membuat record lembur lewat jalur normal, sehingga observer & kalkulator ikut jalan. */
    protected function logOvertime(
        User $user,
        string $date,
        string $start,
        string $end,
        OvertimeStatus $status = OvertimeStatus::Recorded,
    ): OvertimeRecord {
        $record = OvertimeRecord::query()->create([
            'user_id' => $user->id,
            'overtime_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'work_description' => 'Pekerjaan uji otomatis',
            'evidence_url' => 'https://onedrive.example.test/spl/123',
            'status' => $status,
        ]);

        return $record->refresh();
    }

    /** User yang sudah punya koneksi Kimai tersimpan (F-11). */
    protected function kimaiUser(bool $rounding = false, string $token = 'tok-rahasia-ab12'): User
    {
        $user = $this->employee($rounding);
        $user->kimai_api_token = $token;
        $user->kimai_token_last4 = substr($token, -4);
        $user->kimai_token_valid_at = now();
        $user->save();

        return $user->refresh();
    }

    /** Admin yang sudah punya koneksi Kimai — pemakai tombol sync katalog. */
    protected function kimaiAdmin(string $token = 'tok-admin-cd34'): User
    {
        $admin = $this->kimaiUser(token: $token);
        $admin->update(['role' => Role::Admin]);

        return $admin->refresh();
    }

    /**
     * Satu entri timesheet Kimai berbentuk payload asli instance.
     *
     * `begin`/`end` sengaja ditulis LENGKAP DENGAN OFFSET seperti respons nyata,
     * karena justru asimetri itu yang diuji SY-16.
     */
    protected function kimaiEntry(array $overrides = []): array
    {
        $begin = $overrides['begin'] ?? '2026-09-03T20:00:00+0700';
        $end = array_key_exists('end', $overrides) ? $overrides['end'] : '2026-09-03T22:00:00+0700';

        $duration = $overrides['duration'] ?? ($end === null
            ? 0
            : Carbon::parse($begin)->diffInSeconds(Carbon::parse($end)));

        return array_merge([
            'activity' => 9,
            'project' => 105,
            'user' => 145,
            'tags' => ['Overtime'],
            'id' => 182772,
            'begin' => $begin,
            'end' => $end,
            'duration' => (int) $duration,
            'break' => 0,
            'description' => "No Sprint - Release 9.4.0\n1. Support Regression Test",
            'rate' => 0,
            'internalRate' => 0,
            'exported' => false,
            'billable' => true,
            'metaFields' => [],
        ], $overrides);
    }

    /**
     * Satu entri Kimai pada tanggal dan jam tertentu. Jauh lebih terbaca daripada
     * menyusun string ISO dengan offset berulang kali, dan test SY-23 memang penuh
     * entri yang hanya berbeda jam.
     */
    protected function kimaiSlot(int $id, string $date, string $start, string $end, array $overrides = []): array
    {
        // Zona Kimai, bukan zona aplikasi: respons asli selalu membawa offset +0700,
        // dan justru asimetri itu yang diuji SY-16. Memakai zona test (UTC) akan
        // menggeser setiap jam tujuh jam ke depan.
        $zone = (string) config('kimai.timezone');
        $begin = Carbon::parse("{$date} {$start}", $zone);
        $finish = Carbon::parse("{$date} {$end}", $zone);

        // Jam selesai yang lebih kecil dari jam mulai berarti entri ini melewati
        // tengah malam — persis kasus yang membuat sync lama salah tanggal.
        if ($finish->lessThanOrEqualTo($begin)) {
            $finish = $finish->addDay();
        }

        return $this->kimaiEntry(array_merge([
            'id' => $id,
            'begin' => $begin->format('Y-m-d\TH:i:sO'),
            'end' => $finish->format('Y-m-d\TH:i:sO'),
        ], $overrides));
    }

    /** @var array<int, array<string, mixed>> entri yang sedang dilayani fake Kimai */
    protected array $kimaiEntries = [];

    /**
     * Memalsukan /api/timesheets dengan paginasi yang benar.
     *
     * Sengaja memakai closure, bukan Http::sequence(): Http::fake() menumpuk
     * stub alih-alih menggantinya, sehingga sequence dari pemanggilan sebelumnya
     * akan tetap menang dan habis di tengah test yang melakukan sync dua kali.
     * Closure membaca $this->kimaiEntries, jadi memanggil helper ini lagi cukup
     * mengganti isinya.
     *
     * @param  array<int, array<string, mixed>>  $entries
     */
    protected function fakeKimai(array $entries): void
    {
        $this->kimaiEntries = $entries;

        if ($this->kimaiFaked) {
            return;
        }

        $this->kimaiFaked = true;

        Http::fake([
            '*/api/projects*' => fn ($request) => $this->kimaiGetStatus !== null
                ? Http::response('', $this->kimaiGetStatus)
                : Http::response($this->kimaiHalaman($request, $this->kimaiProjects), 200),

            '*/api/activities*' => function ($request) {
                if ($this->kimaiGetStatus !== null) {
                    return Http::response('', $this->kimaiGetStatus);
                }

                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                // Activity global diambil lewat permintaan terpisah dan digabung
                // pemanggil, jadi fake-nya harus benar-benar membedakan keduanya —
                // kalau tidak, bug penggabungannya tidak akan pernah terlihat.
                $globals = filled($query['globals'] ?? null);

                $cocok = array_values(array_filter(
                    $this->kimaiActivities,
                    fn (array $a) => $globals
                        ? ($a['project'] ?? null) === null
                        : ($a['project'] ?? null) !== null,
                ));

                return Http::response($this->kimaiHalaman($request, $cocok), 200);
            },

            '*/api/timesheets*' => function ($request) {
                // Upload menulis lewat endpoint yang sama dengan sync membacanya, jadi
                // cabang ini harus didahulukan — kalau tidak, setiap POST akan dijawab
                // dengan daftar entri dan terlihat "berhasil".
                if ($request->method() === 'POST') {
                    return $this->respondToKimaiPost($request->data());
                }

                // Alasan yang sama untuk DELETE: glob di atas ikut mencocokkan
                // /api/timesheets/900001, dan tanpa cabang ini penghapusan akan
                // dijawab daftar entri lalu terlihat berhasil tanpa pernah terjadi.
                if ($request->method() === 'DELETE') {
                    return $this->respondToKimaiDelete($request->url());
                }

                // PATCH juga cocok dengan glob di atas; tanpa cabang ini ia dijawab
                // daftar entri dan terlihat "berhasil" tanpa mengubah apa pun.
                if ($request->method() === 'PATCH') {
                    return $this->respondToKimaiPatch($request->url(), $request->data());
                }

                if (($this->kimaiGetStatus ?? $this->kimaiTimesheetsGetStatus) !== null) {
                    return Http::response('', $this->kimaiGetStatus ?? $this->kimaiTimesheetsGetStatus);
                }

                $size = (int) config('kimai.page_size');
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $page = max(1, (int) ($query['page'] ?? 1));

                return Http::response(
                    array_slice($this->kimaiEntries, ($page - 1) * $size, $size),
                    200,
                );
            },
        ]);
    }

    /**
     * Memotong satu halaman sesuai `page`/`size` di query.
     *
     * Katalog kini diambil berhalaman (KimaiClient::getAllPages), jadi fake yang
     * selalu mengembalikan seluruh daftar akan menyembunyikan justru bug yang
     * paling mungkin: halaman kedua yang tidak pernah diambil.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected function kimaiHalaman(Request $request, array $rows): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        $size = (int) ($query['size'] ?? config('kimai.page_size'));
        $page = max(1, (int) ($query['page'] ?? 1));

        return array_slice($rows, ($page - 1) * $size, $size);
    }

    /**
     * Mengisi cermin katalog lokal dengan fixture yang sama yang dilayani fakeKimai(),
     * tanpa menyentuh jaringan — dipakai test yang menguji jalur cadangan saat Kimai mati.
     */
    protected function seedKimaiCatalog(): void
    {
        foreach ($this->kimaiProjects as $project) {
            KimaiProject::query()->create([
                'kimai_id' => $project['id'],
                'name' => $project['name'],
                'customer' => $project['parentTitle'] ?? null,
                'synced_at' => now(),
            ]);
        }

        foreach ($this->kimaiActivities as $activity) {
            KimaiActivity::query()->create([
                'kimai_id' => $activity['id'],
                'name' => $activity['name'],
                'project_id' => $activity['project'] ?? null,
                'synced_at' => now(),
            ]);
        }
    }

    protected bool $kimaiFaked = false;

    /**
     * Daftar project yang dilayani fake. Bentuknya mengikuti respons asli Kimai:
     * `parentTitle` adalah nama CUSTOMER, bukan nama project.
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $kimaiProjects = [
        ['id' => 105, 'name' => 'C5385 - MyTelkomsel', 'parentTitle' => 'Telkomsel'],
        ['id' => 118, 'name' => 'C6001 - MyTelkomsel 2027', 'parentTitle' => 'Telkomsel'],
    ];

    /**
     * Activity yang dilayani fake. `project` null berarti GLOBAL — berlaku di
     * semua project, dan diambil lewat permintaan terpisah.
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $kimaiActivities = [
        ['id' => 25, 'name' => '12_PROJECT_MEETING', 'project' => null],
        ['id' => 8, 'name' => '31_DEV_FEATURE', 'project' => 105],
        ['id' => 9, 'name' => '51_DEPLOY_SOFTWARE', 'project' => 105],
        ['id' => 16, 'name' => '33_DEV_BUGFIX', 'project' => 105],
    ];

    /**
     * Membuat setiap GET gagal dengan status ini. Lewat properti, bukan Http::fake()
     * kedua: fake menumpuk stub alih-alih menggantinya, sehingga stub pertama akan
     * tetap menang (lihat catatan di fakeKimai()).
     */
    protected ?int $kimaiGetStatus = null;

    /** Seperti $kimaiGetStatus, tetapi hanya untuk GET daftar timesheet. */
    protected ?int $kimaiTimesheetsGetStatus = null;

    /** @var array<int, array<string, mixed>> body setiap POST yang tertangkap, berurutan */
    protected array $kimaiPosts = [];

    /** Dari mana id entri palsu dimulai — jauh dari id GET supaya tidak tertukar. */
    protected int $kimaiNextPostId = 900000;

    /** @var (\Closure(array<string, mixed>, int): (Response|PromiseInterface|null))|null */
    protected ?\Closure $kimaiPostHandler = null;

    /** @var array<int, int> id yang DELETE-nya tertangkap, berurutan */
    protected array $kimaiDeletes = [];

    /** @var (\Closure(int, int): (Response|PromiseInterface|null))|null */
    protected ?\Closure $kimaiDeleteHandler = null;

    /** @return array<int, array<string, mixed>> */
    protected function kimaiPostBodies(): array
    {
        return $this->kimaiPosts;
    }

    /** @var array<int, array{id: int, body: array<string, mixed>}> */
    protected array $kimaiPatches = [];

    /** Status HTTP yang dipaksakan untuk PATCH berikutnya; null = berhasil. */
    protected ?int $kimaiPatchStatus = null;

    /** @return array<int, array{id: int, body: array<string, mixed>}> */
    protected function kimaiPatched(): array
    {
        return $this->kimaiPatches;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return Response|PromiseInterface
     */
    private function respondToKimaiPatch(string $url, array $body)
    {
        $id = (int) basename((string) parse_url($url, PHP_URL_PATH));

        $this->kimaiPatches[] = ['id' => $id, 'body' => $body];

        if ($this->kimaiPatchStatus !== null) {
            return Http::response('', $this->kimaiPatchStatus);
        }

        $entry = collect($this->kimaiEntries)->firstWhere('id', $id) ?? $this->kimaiEntry(['id' => $id]);
        $merged = array_merge($entry, $body);
        $merged['duration'] = Carbon::parse($merged['end'])->diffInSeconds(Carbon::parse($merged['begin']));

        return Http::response($merged, 200);
    }

    /** @return array<int, int> */
    protected function kimaiDeletedIds(): array
    {
        return $this->kimaiDeletes;
    }

    /** Membuat DELETE ke-$n gagal — 404 harus dianggap selesai, 5xx harus bisa diulang. */
    protected function failKimaiDeleteAt(int $n, int $status): void
    {
        $this->kimaiDeleteHandler = fn (int $id, int $urutan) => $urutan === $n
            ? Http::response('', $status)
            : null;
    }

    /** @return Response|PromiseInterface */
    private function respondToKimaiDelete(string $url)
    {
        $id = (int) basename((string) parse_url($url, PHP_URL_PATH));

        $this->kimaiDeletes[] = $id;

        if ($this->kimaiDeleteHandler !== null) {
            $paksa = ($this->kimaiDeleteHandler)($id, count($this->kimaiDeletes));

            if ($paksa !== null) {
                return $paksa;
            }
        }

        // Kimai membalas 204 tanpa badan.
        return Http::response('', 204);
    }

    /**
     * Membuat POST ke-$n gagal. Dipakai menguji kebijakan kegagalan: 400 hanya
     * menjatuhkan satu entri, 401 dan 5xx menghentikan seluruh upload.
     *
     * @param  array<string, mixed>  $body
     */
    protected function failKimaiPostAt(int $n, int $status, array $body = []): void
    {
        $this->kimaiPostHandler = fn (array $payload, int $urutan) => $urutan === $n
            ? Http::response($body, $status)
            : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Response|PromiseInterface
     */
    private function respondToKimaiPost(array $payload)
    {
        $this->kimaiPosts[] = $payload;

        if ($this->kimaiPostHandler !== null) {
            $paksa = ($this->kimaiPostHandler)($payload, count($this->kimaiPosts));

            if ($paksa !== null) {
                return $paksa;
            }
        }

        // Kimai mengembalikan entri yang baru dibuat, termasuk id-nya — itu yang
        // disimpan sebagai kimai_timesheet_id.
        return Http::response($payload + ['id' => ++$this->kimaiNextPostId], 200);
    }

    /** Klaim yang langsung menahan saldo (BR-20). */
    protected function submitClaim(User $user, string $date, ClaimType $type): LeaveClaim
    {
        $validator = app(ClaimValidator::class);
        $claimDate = Carbon::parse($date);

        $claim = LeaveClaim::query()->create([
            'user_id' => $user->id,
            'claim_date' => $date,
            'claim_type' => $type,
            'arrival_time' => $type === ClaimType::LateArrival ? '13:00:00' : null,
            'minutes_required' => $validator->minutesRequired($claimDate, $type),
            'quota_weight' => $type->quotaWeight(),
            'status' => ClaimStatus::Submitted,
            'submitted_at' => now(),
        ]);

        app(LeaveAllocator::class)->hold($claim);

        return $claim->refresh();
    }
}
