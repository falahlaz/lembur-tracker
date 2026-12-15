<?php

namespace App\Filament\Pages;

use App\Enums\BalanceStatus;
use App\Filament\Resources\LeaveClaims\LeaveClaimResource;
use App\Filament\Resources\LeaveClaims\Tables\LeaveClaimsTable;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceManualUse;
use App\Support\Format;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * IA Design Brief §3 — satu halaman, tiga tab. User memikirkan "cuti pengganti"
 * sebagai satu hal: saldo saya, klaim saya, dan yang sudah terlanjur hangus.
 * Memecahnya jadi dua item navigasi memaksa mereka menyusun sendiri gambarannya.
 */
class CutiPengganti extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|\UnitEnum|null $navigationGroup = 'Pencatatan';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Cuti Pengganti';

    protected static ?string $title = 'Cuti Pengganti';

    protected string $view = 'filament.pages.cuti-pengganti';

    public string $tab = 'aktif';

    public function getTabs(): array
    {
        return [
            'aktif' => 'Saldo aktif',
            'riwayat' => 'Riwayat klaim',
            'hangus' => 'Saldo hangus',
        ];
    }

    public function setTab(string $tab): void
    {
        $this->tab = array_key_exists($tab, $this->getTabs()) ? $tab : 'aktif';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('ajukan')
                ->label('Ajukan Klaim')
                ->icon('heroicon-m-plus')
                ->url(fn () => LeaveClaimResource::getUrl('create')),
        ];
    }

    /**
     * Koreksi untuk saldo yang tercatat hangus padahal cutinya sudah diambil
     * di luar aplikasi. Dipanggil per kartu dari tab "Saldo hangus".
     */
    public function tandaiDiambilAction(): Action
    {
        return Action::make('tandaiDiambil')
            ->label('Sudah saya ambil')
            ->icon('heroicon-m-check')
            ->link()
            ->size('sm')
            ->modalHeading('Tandai saldo sudah diambil')
            ->modalDescription('Pakai ini kalau cutinya sebenarnya sudah kamu ambil tapi belum tercatat di sini. Jam yang ditandai tidak lagi dihitung hangus.')
            ->modalSubmitActionLabel('Simpan')
            ->fillForm(function (array $arguments): array {
                $balance = $this->findExpiredBalance($arguments['balance'] ?? null);

                return ['jam' => $balance ? $balance->remainingMinutes() / 60 : null];
            })
            ->schema(fn (array $arguments): array => [
                TextInput::make('jam')
                    ->label('Jam yang sudah diambil')
                    ->numeric()
                    ->step(0.5)
                    ->minValue(0.5)
                    ->maxValue(fn () => ($this->findExpiredBalance($arguments['balance'] ?? null)?->remainingMinutes() ?? 0) / 60)
                    ->suffix('jam')
                    ->helperText('Isi sebagian kalau yang diambil tidak semuanya; sisanya tetap terhitung hangus.')
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                $balance = $this->findExpiredBalance($arguments['balance'] ?? null);

                if ($balance === null) {
                    Notification::make()->warning()->title('Saldo ini tidak bisa diubah')->send();

                    return;
                }

                $minutes = (int) round(((float) $data['jam']) * 60);

                try {
                    $balance->recordManualUse($minutes);
                } catch (\DomainException $e) {
                    Notification::make()->danger()->title('Gagal menyimpan')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()
                    ->title('Saldo ditandai sudah diambil')
                    ->body(Format::durasi($minutes).' dari lembur '.Format::tanggalPanjang($balance->earned_date).' tidak lagi dihitung hangus.')
                    ->send();
            });
    }

    private function findExpiredBalance(mixed $id): ?LeaveBalance
    {
        return $this->balanceQuery()
            ->where('status', BalanceStatus::Expired->value)
            ->find((int) $id);
    }

    /** Membatalkan tanda "Sudah saya ambil" dari daftar di tab Riwayat klaim. */
    public function batalkanTandaAction(): Action
    {
        return Action::make('batalkanTanda')
            ->label('Batalkan')
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('danger')
            ->link()
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading('Batalkan tanda sudah diambil?')
            ->modalDescription('Jamnya kembali terhitung hangus dan saldonya muncul lagi di tab Saldo hangus.')
            ->modalSubmitActionLabel('Ya, batalkan')
            ->action(function (array $arguments): void {
                $use = $this->manualUseQuery()->find((int) ($arguments['use'] ?? 0));

                if ($use === null || $use->balance === null) {
                    Notification::make()->warning()->title('Tanda ini tidak bisa dibatalkan')->send();

                    return;
                }

                $use->balance->undoManualUse($use);

                Notification::make()->success()
                    ->title('Tanda dibatalkan')
                    ->body(Format::durasi($use->minutes).' dari lembur '.Format::tanggalPanjang($use->balance->earned_date).' kembali terhitung hangus.')
                    ->send();
            });
    }

    /** @return Collection<int, LeaveBalanceManualUse> */
    public function manualUses(): Collection
    {
        return $this->manualUseQuery()->with('balance')->latest()->latest('id')->get();
    }

    private function manualUseQuery(): Builder
    {
        $user = Auth::user();

        return LeaveBalanceManualUse::query()
            ->when(! $user?->isAdmin(), fn ($q) => $q->where('user_id', $user?->id));
    }

    /** Tab "Riwayat klaim" memakai tabel yang sama dengan resource-nya. */
    public function table(Table $table): Table
    {
        return LeaveClaimsTable::configure(
            $table->query(fn () => LeaveClaimResource::getEloquentQuery())
        );
    }

    /** @return Collection<int, LeaveBalance> */
    public function activeBalances(): Collection
    {
        return $this->balanceQuery()
            ->whereIn('status', [BalanceStatus::Active->value, BalanceStatus::PartiallyUsed->value])
            ->orderBy('expires_at')
            ->orderBy('earned_date')
            ->get()
            ->filter(fn (LeaveBalance $b) => $b->remainingMinutes() > 0)
            ->values();
    }

    /** @return Collection<int, LeaveBalance> */
    public function expiredBalances(): Collection
    {
        return $this->balanceQuery()
            ->whereIn('status', [BalanceStatus::Expired->value, BalanceStatus::Void->value])
            ->orderByDesc('expires_at')
            ->get();
    }

    /**
     * Kalimat pembuka tab "Saldo hangus". Keras, dan memang harus — angka itulah
     * alasan sistem ini dibangun.
     */
    public function wastedSummary(): ?string
    {
        $expired = $this->expiredBalances()
            ->where('status', BalanceStatus::Expired)
            ->filter(fn (LeaveBalance $b) => $b->expires_at->year === (int) today()->year);

        $minutes = (int) $expired->sum(fn (LeaveBalance $b) => $b->remainingMinutes());

        if ($minutes <= 0) {
            return null;
        }

        return sprintf(
            'Sepanjang %d kamu kehilangan %s cuti pengganti karena lewat masa berlaku.',
            today()->year,
            Format::durasi($minutes),
        );
    }

    public function totalActiveMinutes(): int
    {
        return (int) $this->activeBalances()->sum(fn (LeaveBalance $b) => $b->remainingMinutes());
    }

    private function balanceQuery(): Builder
    {
        $user = Auth::user();

        return LeaveBalance::query()
            ->with('overtimeRecord')
            ->when(! $user?->isAdmin(), fn ($q) => $q->where('user_id', $user?->id));
    }
}
