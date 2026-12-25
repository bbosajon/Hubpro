<?php

use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use MigrationReplacementTrait;

    private const CREATE_ERP_WEBHOOK_DELIVERIES = '2026_10_25_100000_create_erp_webhook_deliveries_table';

    private const CREATE_REPORT_EXPORTS = '2026_10_25_120000_create_report_exports_table';

    private const CREATE_CACHE_LOCKS = '2026_10_27_110000_create_cache_locks_table';

    private const CREATE_VENDOR_TAX_REPORTS = '2026_10_31_165534_create_vendor_tax_reports_table';

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_ERP_WEBHOOK_DELIVERIES, step: fn () => $this->createErpWebhookDeliveries());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_REPORT_EXPORTS, step: fn () => $this->createReportExports());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_CACHE_LOCKS, step: fn () => $this->createCacheLocks());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_VENDOR_TAX_REPORTS, step: fn () => $this->createVendorTaxReports());
    }

    public function down(): void
    {
        foreach (['vendor_tax_reports', 'cache_locks', 'report_exports', 'erp_webhook_deliveries'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function createErpWebhookDeliveries(): void
    {
        if (Schema::hasTable('erp_webhook_deliveries')) {
            return;
        }

        Schema::create('erp_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('erp_api_token_id')->constrained('erp_api_tokens')->cascadeOnDelete();
            $table->string('event', 100);
            $table->string('model_type', 50);
            $table->unsignedBigInteger('model_id');
            $table->string('idempotency_key', 191);
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['erp_api_token_id', 'idempotency_key'], 'erp_webhook_deliveries_token_key_unique');
            $table->index(['status', 'created_at'], 'erp_webhook_deliveries_status_created_index');
            $table->index(['model_type', 'model_id'], 'erp_webhook_deliveries_model_index');
        });
    }

    private function createReportExports(): void
    {
        if (Schema::hasTable('report_exports')) {
            return;
        }

        Schema::create('report_exports', function (Blueprint $table): void {
            $table->id();
            $table->string('owner_type', 20);
            $table->unsignedBigInteger('owner_id');
            $table->string('business_module', 20);
            $table->string('report', 80);
            $table->string('title');
            $table->string('file_name');
            $table->string('disk', 30)->default('local');
            $table->string('path')->nullable();
            $table->string('status', 20)->default('queued');
            $table->unsignedBigInteger('row_count')->default(0);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->text('failure_reason')->nullable();
            $table->json('parameters')->nullable();
            $table->char('parameters_hash', 64);
            $table->string('locale', 10)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['owner_type', 'owner_id', 'created_at'], 'report_exports_owner_created_idx');
            $table->index('status', 'report_exports_status_idx');
            $table->index(['owner_type', 'owner_id', 'report', 'parameters_hash', 'status'], 'report_exports_duplicate_idx');
        });
    }

    private function createCacheLocks(): void
    {
        if (Schema::hasTable('cache_locks')) {
            return;
        }

        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration')->index();
        });
    }

    private function createVendorTaxReports(): void
    {
        if (Schema::hasTable('vendor_tax_reports')) {
            return;
        }

        Schema::create('vendor_tax_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id');
            $table->date('from_date');
            $table->date('to_date');
            $table->string('business_module', 20);
            $table->string('group_by', 20);
            $table->timestamps();
            $table->unique(['seller_id', 'from_date', 'to_date', 'business_module', 'group_by'], 'vendor_tax_reports_settings_unique');
            $table->index(['seller_id', 'updated_at'], 'vendor_tax_reports_seller_updated_idx');
        });
    }
};
