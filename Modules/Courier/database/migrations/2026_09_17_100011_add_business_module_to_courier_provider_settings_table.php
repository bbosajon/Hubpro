<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Courier\app\ValueObjects\CourierOwner;

return new class extends Migration
{
    private const OWNER_INDEX = 'courier_provider_settings_owner_index';

    private const OWNER_PROVIDER_UNIQUE = 'courier_provider_settings_owner_provider_unique';

    public function up(): void
    {
        if (! Schema::hasColumn('courier_provider_settings', 'business_module')) {
            Schema::table('courier_provider_settings', function (Blueprint $table) {
                $table->string('business_module', 20)->default(CourierOwner::BUSINESS_MODULE_RETAIL)->after('owner_id');
            });
        }

        if ($this->hasBusinessModuleScopedUnique()) {
            return;
        }

        $hasOwnerProviderUnique = Schema::hasIndex('courier_provider_settings', self::OWNER_PROVIDER_UNIQUE);
        $hasOwnerIndex = Schema::hasIndex('courier_provider_settings', self::OWNER_INDEX);

        Schema::table('courier_provider_settings', function (Blueprint $table) use ($hasOwnerProviderUnique, $hasOwnerIndex) {
            if ($hasOwnerProviderUnique) {
                $table->dropUnique(self::OWNER_PROVIDER_UNIQUE);
            }
            if ($hasOwnerIndex) {
                $table->dropIndex(self::OWNER_INDEX);
            }
            $table->unique(['owner_type', 'owner_id', 'business_module', 'provider'], self::OWNER_PROVIDER_UNIQUE);
        });
    }

    private function hasBusinessModuleScopedUnique(): bool
    {
        $index = collect(Schema::getIndexes('courier_provider_settings'))->firstWhere('name', self::OWNER_PROVIDER_UNIQUE);

        return $index !== null && in_array('business_module', $index['columns'], true);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('courier_provider_settings', 'business_module')) {
            return;
        }

        DB::table('courier_provider_settings')->where('business_module', '!=', CourierOwner::BUSINESS_MODULE_RETAIL)->delete();

        $hasOwnerIndex = Schema::hasIndex('courier_provider_settings', self::OWNER_INDEX);

        Schema::table('courier_provider_settings', function (Blueprint $table) use ($hasOwnerIndex) {
            $table->dropUnique('courier_provider_settings_owner_provider_unique');
            if ($hasOwnerIndex) {
                $table->dropIndex(self::OWNER_INDEX);
            }
            $table->unique(['owner_type', 'owner_id', 'provider'], 'courier_provider_settings_owner_provider_unique');
        });

        Schema::table('courier_provider_settings', function (Blueprint $table) {
            $table->dropColumn('business_module');
        });
    }
};
