<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jejak tombol "Sudah saya ambil" di tab Saldo hangus. Sebelumnya tanda itu
 * hanya menambah `consumed_minutes`, jadi setelah diklik saldonya hilang dari
 * semua tab dan tidak bisa dibatalkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_balance_manual_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_balance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('minutes');
            $table->timestamps();
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_balance_manual_uses');
    }

    /**
     * Tanda yang dibuat sebelum tabel ini ada: menit terpakai yang tidak
     * berasal dari klaim `taken` mana pun. Klaim yang sudah dihapus tetap
     * dihitung supaya tidak ada yang keliru dianggap tanda manual.
     */
    private function backfill(): void
    {
        $balances = DB::table('leave_balances')->where('consumed_minutes', '>', 0)->get();

        foreach ($balances as $balance) {
            $fromClaims = (int) DB::table('leave_claim_allocations')
                ->join('leave_claims', 'leave_claims.id', '=', 'leave_claim_allocations.leave_claim_id')
                ->where('leave_claim_allocations.leave_balance_id', $balance->id)
                ->where('leave_claims.status', 'taken')
                ->sum('leave_claim_allocations.allocated_minutes');

            $manual = (int) $balance->consumed_minutes - $fromClaims;

            if ($manual > 0) {
                DB::table('leave_balance_manual_uses')->insert([
                    'leave_balance_id' => $balance->id,
                    'user_id' => $balance->user_id,
                    'minutes' => $manual,
                    'created_at' => $balance->updated_at,
                    'updated_at' => $balance->updated_at,
                ]);
            }
        }
    }
};
