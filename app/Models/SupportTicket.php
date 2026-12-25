<?php

namespace App\Models;

use App\Enums\BusinessModule;
use App\Traits\AdvancedSearchRecordTrait;
use App\Traits\StorageTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Class SupportTicket
 *
 * @property int $id
 * @property int|null $customer_id
 * @property string|null $subject
 * @property string|null $type
 * @property string $priority
 * @property string|null $description
 * @property array|null $attachment
 * @property string|null $reply
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SupportTicket extends Model
{
    use AdvancedSearchRecordTrait;
    use StorageTrait;

    protected $fillable = [
        'business_module',
        'customer_id',
        'subject',
        'type',
        'priority',
        'description',
        'reply',
        'status',
        'created_at',
        'updated_at',
        'attachment',
    ];

    protected $casts = [
        'id' => 'integer',
        'customer_id' => 'integer',
        'priority' => 'string',
        'status' => 'string',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'attachment' => 'array',
    ];

    public function scopeBusinessModule($query, string $module = BusinessModule::RETAIL)
    {
        return $query->where('business_module', $module);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(SupportTicketConv::class);
    }

    public function getAttachmentFullUrlAttribute(): ?array
    {
        $images = [];
        $value = $this->attachment;
        if ($value) {
            foreach ($value as $item) {
                $item = isset($item['file_name']) ? (array) $item : ['file_name' => $item, 'storage' => 'public'];
                $images[] = $this->storageLink('support-ticket', $item['file_name'], $item['storage'] ?? 'public');
            }
        }

        return $images;
    }

    protected $appends = ['attachment_full_url'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => 'support_tickets',
            'title' => ['subject'],
            'search' => ['type'],
            'reference' => 'id',
        ];
    }
}
