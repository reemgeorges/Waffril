<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cash receipt or an explicit non-cash write-off, in the settlement currency. */
class DriverCashSettlementReceipt extends BasePlatformModel
{
    use AppendOnly;

    public const UPDATED_AT = null;

    public const KIND_PAYMENT = 'payment';

    public const KIND_WRITE_OFF = 'write_off';

    /** 2026-12-23: the platform paid the driver back for restaurant payments. */
    public const KIND_REIMBURSEMENT = 'reimbursement';

    protected $fillable = [
        'driver_cash_settlement_id' => 'driver_cash_settlement_id',
        'admin_id' => 'admin_id',
        'operation_id' => 'operation_id',
        'kind' => 'kind',
        'amount' => 'amount',
        'note' => 'note',
    ];

    protected $casts = ['amount' => 'decimal:4'];

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(DriverCashSettlement::class, 'driver_cash_settlement_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
