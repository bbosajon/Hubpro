<?php

use App\Traits\MigrationIndexTrait;
use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Courier\app\Services\New\CourierService;

return new class extends Migration
{
    use MigrationIndexTrait;
    use MigrationReplacementTrait;

    private const CONVERT_TABLES_TO_INNODB = '2026_08_10_100000_convert_courier_tables_to_innodb';

    private const DROP_REDUNDANT_INDEXES = '2026_10_19_152600_drop_redundant_courier_indexes';

    private const ADD_COD_REMITTANCE = '2026_10_21_100014_add_cod_remittance_to_courier_shipments_table';

    private const REDACT_WEBHOOK_SECRETS = '2026_10_31_100015_redact_stored_courier_webhook_secrets';

    private const ADD_SHIPMENT_CREATED_INDEX = '2026_11_04_100016_add_created_at_index_to_courier_shipments_table';

    private const ADD_MANUAL_CANCEL_REQUIRED_AT = '2026_11_05_100017_add_manual_cancel_required_at_to_courier_shipments_table';

    private const COURIER_TABLES = ['courier_provider_settings', 'courier_shipments', 'courier_tracking_events', 'courier_webhook_logs', 'courier_provider_addresses'];

    private const REDUNDANT_INDEXES = [
        'courier_shipments' => ['courier_shipments_provider_index'],
        'courier_provider_settings' => ['courier_provider_settings_owner_index'],
    ];

    private const WEBHOOK_LOG_CREATED_INDEX = 'courier_webhook_logs_created_at_index';

    private const SHIPMENT_CREATED_INDEX = 'courier_shipments_created_at_index';

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CONVERT_TABLES_TO_INNODB, step: fn () => $this->convertCourierTablesToInnodb());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::DROP_REDUNDANT_INDEXES, step: function (): void {
            foreach (self::REDUNDANT_INDEXES as $table => $indexes) {
                foreach ($indexes as $index) {
                    $this->dropIndexIfCovered(table: $table, index: $index, excluded: $indexes);
                }
            }

            $this->addIndexUnlessNamed(table: 'courier_webhook_logs', name: self::WEBHOOK_LOG_CREATED_INDEX, columns: ['created_at']);
        });
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_COD_REMITTANCE, step: fn () => $this->addCodRemittanceColumns());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::REDACT_WEBHOOK_SECRETS, step: fn () => $this->redactStoredWebhookSecrets());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_SHIPMENT_CREATED_INDEX, step: fn () => $this->addIndexUnlessNamed(table: 'courier_shipments', name: self::SHIPMENT_CREATED_INDEX, columns: ['created_at']));
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_MANUAL_CANCEL_REQUIRED_AT, step: fn () => $this->addManualCancelRequiredAt());
    }

    public function down(): void
    {
        if (Schema::hasColumn('courier_shipments', 'manual_cancel_required_at')) {
            Schema::table('courier_shipments', fn (Blueprint $table) => $table->dropColumn('manual_cancel_required_at'));
        }

        if (Schema::hasColumn('courier_shipments', 'cod_remitted_at')) {
            Schema::table('courier_shipments', fn (Blueprint $table) => $table->dropColumn(['cod_remitted_amount', 'cod_remitted_at']));
        }

        foreach (['courier_shipments' => self::SHIPMENT_CREATED_INDEX, 'courier_webhook_logs' => self::WEBHOOK_LOG_CREATED_INDEX] as $table => $index) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index));
            }
        }
    }

    private function convertCourierTablesToInnodb(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $tablesOnOtherEngines = DB::table('information_schema.tables')
            ->selectRaw('table_name AS table_name')
            ->where('table_schema', DB::getDatabaseName())
            ->whereIn('table_name', self::COURIER_TABLES)
            ->whereRaw('UPPER(engine) <> ?', ['INNODB'])
            ->pluck('table_name');

        foreach ($tablesOnOtherEngines as $table) {
            DB::statement("ALTER TABLE `{$table}` ENGINE=InnoDB");
        }
    }

    private function addCodRemittanceColumns(): void
    {
        if (! Schema::hasTable('courier_shipments') || Schema::hasColumn('courier_shipments', 'cod_remitted_at')) {
            return;
        }

        Schema::table('courier_shipments', function (Blueprint $table) {
            $table->decimal('cod_remitted_amount', 30, 12)->nullable()->after('cod_amount');
            $table->timestamp('cod_remitted_at')->nullable()->after('cod_remitted_amount');
        });
    }

    private function redactStoredWebhookSecrets(): void
    {
        if (! Schema::hasTable('courier_webhook_logs') || ! Schema::hasTable('courier_tracking_events') || ! app()->bound(CourierService::class)) {
            return;
        }

        app(CourierService::class)->redactStoredWebhookSecrets();
    }

    private function addManualCancelRequiredAt(): void
    {
        if (! Schema::hasTable('courier_shipments') || Schema::hasColumn('courier_shipments', 'manual_cancel_required_at')) {
            return;
        }

        Schema::table('courier_shipments', fn (Blueprint $table) => $table->timestamp('manual_cancel_required_at')->nullable()->after('superseded_at'));
    }
};
