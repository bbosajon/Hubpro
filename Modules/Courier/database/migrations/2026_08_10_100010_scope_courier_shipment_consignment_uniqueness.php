<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COURIER_TABLES = ['courier_provider_settings', 'courier_shipments', 'courier_tracking_events', 'courier_webhook_logs', 'courier_provider_addresses'];

    private const CONSIGNMENT_COLUMNS = ['provider', 'consignment_id'];

    private const CONSIGNMENT_INDEX = 'courier_shipments_provider_consignment_id_index';

    public function up(): void
    {
        if (! Schema::hasTable('courier_shipments')) {
            return;
        }

        $this->convertCourierTablesToInnodb();

        Schema::table('courier_shipments', function (Blueprint $table) {
            if ($this->hasConsignmentUniqueKey()) {
                $table->dropUnique(self::CONSIGNMENT_COLUMNS);
            }

            if (! Schema::hasIndex('courier_shipments', self::CONSIGNMENT_INDEX)) {
                $table->index(self::CONSIGNMENT_COLUMNS);
            }
        });
    }

    public function down(): void
    {
        Schema::table('courier_shipments', function (Blueprint $table) {
            $table->dropIndex(self::CONSIGNMENT_COLUMNS);
            $table->unique(self::CONSIGNMENT_COLUMNS);
        });
    }

    private function hasConsignmentUniqueKey(): bool
    {
        return collect(Schema::getIndexes('courier_shipments'))->contains(
            fn (array $index): bool => $index['unique'] && ! $index['primary'] && array_map('strtolower', $index['columns']) === self::CONSIGNMENT_COLUMNS,
        );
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
};
