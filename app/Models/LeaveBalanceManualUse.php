<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu kali tombol "Sudah saya ambil" ditekan pada saldo hangus. */
#[Fillable(['leave_balance_id', 'user_id', 'minutes'])]
class LeaveBalanceManualUse extends Model
{
    protected function casts(): array
    {
        return ['minutes' => 'integer'];
    }

    public function balance(): BelongsTo
    {
        return $this->belongsTo(LeaveBalance::class, 'leave_balance_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
