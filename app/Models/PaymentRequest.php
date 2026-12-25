<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRequest extends Model
{
    use HasFactory;
    use HasUuid;

    public const PAYER_INFORMATION_NAME = 'name';

    public const ADDITIONAL_DATA_PAYER_TYPE = 'payer_type';

    protected $table = 'payment_requests';

    protected $fillable = [
        'payer_id',
        'receiver_id',
        'payment_amount',
        'gateway_callback_url',
        'success_hook',
        'failure_hook',
        'transaction_id',
        'gateway_reference',
        'currency_code',
        'payment_method',
        'additional_data',
        'is_paid',
        'payer_information',
        'external_redirect_link',
        'receiver_information',
        'attribute_id',
        'attribute',
        'payment_platform',
        'unapplied_reason',
        'unapplied_refunded_at',
        'unapplied_refunded_by',
        'unapplied_refund_reference',
    ];

    protected $casts = [
        'unapplied_refunded_at' => 'datetime',
    ];

    public function unappliedRefundedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'unapplied_refunded_by');
    }

    public function payerName(): ?string
    {
        $name = $this->decodedJsonColumn(column: 'payer_information')[self::PAYER_INFORMATION_NAME] ?? null;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    public function payerType(): ?string
    {
        $payerType = $this->decodedJsonColumn(column: 'additional_data')[self::ADDITIONAL_DATA_PAYER_TYPE] ?? null;

        return is_string($payerType) ? $payerType : null;
    }

    private function decodedJsonColumn(string $column): array
    {
        $value = $this->getAttribute($column);

        if (is_array($value)) {
            return $value;
        }

        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
