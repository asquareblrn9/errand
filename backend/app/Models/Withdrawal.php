<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Withdrawal extends Model
{
    use HasUuid;

    protected $table = 'withdrawals';

    protected $fillable = [
        'user_id', 'wallet_transaction_id', 'amount', 'fee', 'net_amount',
        'bank_code', 'account_number', 'account_name', 'narration',
        'status', 'provider', 'provider_ref', 'completed_at',
        'provider_transfer_id', 'idempotency_key', 'failure_reason', 'failed_at', 'reversed_at', 'last_checked_at',
    ];

    /**
     * Status flow:
     *   pending ──► completed   (provider paid out)
     *   pending ──► failed      (provider rejected — wallet refunded)
     *   completed ─► reversed   (bank returned the money — wallet refunded)
     */
    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'reversed_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }
}
