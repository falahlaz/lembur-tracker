<?php

namespace Tests\Feature\Filament;

use App\Enums\BalanceStatus;
use App\Enums\ClaimType;
use App\Filament\Pages\CutiPengganti;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceManualUse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Design Brief §4.3 — tiga tab: saldo aktif, riwayat klaim, saldo hangus. */
class CutiPenggantiPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeDate('2026-03-20');
        $this->baselineRule();
    }

    #[Test]
    public function tab_saldo_aktif_menampilkan_kartu_per_batch(): void
    {
        $user = $this->employee();
        $this->actingAs($user);
        $this->logOvertime($user, '2026-03-05', '19:00', '23:30');   // 4 jam, hangus 5 Apr
        $this->logOvertime($user, '2026-03-12', '09:00', '19:00');   // 8 jam, hangus 12 Apr

        Livewire::test(CutiPengganti::class)
            ->assertSee('Dari lembur 5 Maret 2026')
            ->assertSee('Dari lembur 12 Maret 2026')
            ->assertSee('Berlaku sampai 5 April 2026')
            // Total 12 jam diterjemahkan ke bahasa manusia (P-2).
            ->assertSee('1 hari + datang siang 4 jam')
            ->assertSee('Pakai saldo ini');
    }

    #[Test]
    public function tab_saldo_aktif_kosong_punya_kalimatnya_sendiri(): void
    {
        $this->actingAs($this->employee());

        Livewire::test(CutiPengganti::class)
            ->assertSee('Kamu belum punya saldo cuti pengganti')
            ->assertSee('Saldo muncul otomatis dari lembur minimal 4 jam');
    }

    #[Test]
    public function tab_saldo_hangus_membuka_dengan_total_yang_terbuang(): void
    {
        $user = $this->employee();
        $this->actingAs($user);

        // Lembur Januari yang tidak pernah diklaim — hangus 5 Februari.
        $this->logOvertime($user, '2026-01-05', '09:00', '19:00');   // 8 jam
        $balance = LeaveBalance::query()->sole();
        $balance->syncStatus();
        $balance->save();
        $this->assertSame(BalanceStatus::Expired, $balance->status);

        Livewire::test(CutiPengganti::class)
            ->call('setTab', 'hangus')
            ->assertSee('Sepanjang 2026 kamu kehilangan 8 jam cuti pengganti karena lewat masa berlaku')
            ->assertSee('Hangus 5 Februari 2026');
    }

    #[Test]
    public function saldo_hangus_bisa_ditandai_sudah_diambil(): void
    {
        $user = $this->employee();
        $this->actingAs($user);

        $this->logOvertime($user, '2026-01-05', '09:00', '19:00');   // 8 jam, hangus 5 Feb
        $balance = LeaveBalance::query()->sole();
        $balance->syncStatus();
        $balance->save();

        Livewire::test(CutiPengganti::class)
            ->call('setTab', 'hangus')
            ->assertSee('Sudah saya ambil')
            // Halaman ber-tabel hanya merender wadah modal lewat tabelnya; di
            // tab ini tabel tidak tampil, jadi wadahnya harus disediakan view.
            ->assertSeeHtml('wire:partial="action-modals"')
            ->callAction('tandaiDiambil', ['jam' => 8], ['balance' => $balance->id])
            ->assertHasNoActionErrors()
            ->assertDontSee('kehilangan');

        $balance->refresh();
        $this->assertSame(BalanceStatus::Used, $balance->status);
        $this->assertSame(0, $balance->remainingMinutes());
    }

    #[Test]
    public function saldo_hangus_bisa_ditandai_diambil_sebagian(): void
    {
        $user = $this->employee();
        $this->actingAs($user);

        $this->logOvertime($user, '2026-01-05', '09:00', '19:00');   // 8 jam
        $balance = LeaveBalance::query()->sole();
        $balance->syncStatus();
        $balance->save();

        Livewire::test(CutiPengganti::class)
            ->call('setTab', 'hangus')
            ->callAction('tandaiDiambil', ['jam' => 4], ['balance' => $balance->id])
            ->assertHasNoActionErrors()
            ->assertSee('kehilangan 4 jam');

        $balance->refresh();
        $this->assertSame(BalanceStatus::Expired, $balance->status);
        $this->assertSame(240, $balance->remainingMinutes());
    }

    #[Test]
    public function tidak_bisa_menandai_saldo_hangus_milik_orang_lain(): void
    {
        $owner = $this->employee();
        $this->logOvertime($owner, '2026-01-05', '09:00', '19:00');
        $balance = LeaveBalance::query()->sole();
        $balance->syncStatus();
        $balance->save();

        $this->actingAs($this->employee());

        Livewire::test(CutiPengganti::class)
            ->call('setTab', 'hangus')
            ->callAction('tandaiDiambil', ['jam' => 8], ['balance' => $balance->id]);

        $this->assertSame(BalanceStatus::Expired, $balance->refresh()->status);
    }

    #[Test]
    public function tab_riwayat_menampilkan_klaim(): void
    {
        $user = $this->employee();
        $this->actingAs($user);
        $this->logOvertime($user, '2026-03-12', '09:00', '19:00');
        $claim = $this->submitClaim($user, '2026-04-01', ClaimType::FullDay);

        Livewire::test(CutiPengganti::class)
            ->call('setTab', 'riwayat')
            ->assertCanSeeTableRecords([$claim]);
    }

    #[Test]
    public function saldo_orang_lain_tidak_bocor(): void
    {
        $saya = $this->employee();
        $lain = $this->employee();
        $this->logOvertime($lain, '2026-03-12', '09:00', '19:00');

        $this->actingAs($saya);

        Livewire::test(CutiPengganti::class)
            ->assertSee('Kamu belum punya saldo cuti pengganti')
            ->assertDontSee('Dari lembur 12 Maret 2026');
    }

    #[Test]
    public function tanda_sudah_diambil_tampil_di_riwayat_dan_bisa_dibatalkan(): void
    {
        $user = $this->employee();
        $this->actingAs($user);

        $this->logOvertime($user, '2026-01-05', '09:00', '19:00');   // 8 jam, hangus 5 Feb
        $balance = LeaveBalance::query()->sole();
        $balance->syncStatus();
        $balance->save();

        $page = Livewire::test(CutiPengganti::class)
            ->call('setTab', 'hangus')
            ->callAction('tandaiDiambil', ['jam' => 8], ['balance' => $balance->id])
            ->assertHasNoActionErrors();

        $use = LeaveBalanceManualUse::query()->sole();
        $this->assertSame(480, $use->minutes);
        $this->assertSame($user->id, $use->user_id);

        $page->call('setTab', 'riwayat')
            ->assertSee('Ditandai sudah diambil')
            ->assertSee('dari lembur 5 Januari 2026')
            ->callAction('batalkanTanda', arguments: ['use' => $use->id])
            ->assertHasNoActionErrors()
            ->assertDontSee('Ditandai sudah diambil')
            ->call('setTab', 'hangus')
            ->assertSee('kehilangan 8 jam');

        $balance->refresh();
        $this->assertSame(BalanceStatus::Expired, $balance->status);
        $this->assertSame(480, $balance->remainingMinutes());
        $this->assertSame(0, LeaveBalanceManualUse::query()->count());
    }

    #[Test]
    public function tidak_bisa_membatalkan_tanda_milik_orang_lain(): void
    {
        $owner = $this->employee();
        $this->logOvertime($owner, '2026-01-05', '09:00', '19:00');
        $balance = LeaveBalance::query()->sole();
        $balance->syncStatus();
        $balance->save();
        $use = $balance->recordManualUse(480);

        $this->actingAs($this->employee());

        Livewire::test(CutiPengganti::class)
            ->call('setTab', 'riwayat')
            ->assertDontSee('Ditandai sudah diambil')
            ->callAction('batalkanTanda', arguments: ['use' => $use->id]);

        $this->assertSame(BalanceStatus::Used, $balance->refresh()->status);
        $this->assertSame(1, LeaveBalanceManualUse::query()->count());
    }
}
