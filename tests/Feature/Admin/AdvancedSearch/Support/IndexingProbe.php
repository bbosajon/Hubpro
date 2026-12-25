<?php

namespace Tests\Feature\Admin\AdvancedSearch\Support;

use App\Traits\AdvancedSearchRecordTrait;
use Illuminate\Database\Eloquent\Model;

class IndexingProbe extends Model
{
    use AdvancedSearchRecordTrait;

    public const TABLE = 'zqx_indexing_probes';

    public const RECORD_TYPE = 'zqx_indexing_probes';

    public const ACTIVE_STATUS = 1;

    public const INACTIVE_STATUS = 0;

    protected $table = self::TABLE;

    protected $fillable = ['name', 'reference', 'tracking_code', 'phone', 'status'];

    public static function getAdvancedSearchDefinition(): array
    {
        return [
            'type' => self::RECORD_TYPE,
            'title' => ['name'],
            'reference' => 'reference',
            'codes' => ['tracking_code'],
            'phones' => ['phone'],
            'value_resolver' => RecordingValueResolver::class,
            'seller' => fn (): int => 0,
        ];
    }
}
