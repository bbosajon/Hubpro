<?php

use Alimrun\Ledger\Support\Table;
use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use MigrationReplacementTrait;

    private const CREATE_LEDGER_TABLES = '2026_01_01_000001_create_ledger_tables';

    private const ADD_IMMUTABILITY_TRIGGERS = '2026_01_01_000002_add_ledger_immutability_triggers';

    private const CREATE_VENDOR_CASH_COLLECTIONS = '2026_10_20_140000_create_vendor_cash_collections_table';

    private const CREATE_LEDGER_OUTBOX = '2026_11_05_090951_create_ledger_outbox_table';

    private const VENDOR_CASH_COLLECTIONS_TABLE = 'vendor_cash_collections';

    private const LEDGER_OUTBOX_TABLE = 'ledger_outbox';

    private const TRIGGERS = [['journals', 'no_update'], ['journals', 'no_delete'], ['entries', 'no_update'], ['entries', 'no_delete']];

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_LEDGER_TABLES, step: fn () => $this->createLedgerTables());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_IMMUTABILITY_TRIGGERS, step: fn () => $this->addImmutabilityTriggers());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_VENDOR_CASH_COLLECTIONS, step: fn () => $this->createVendorCashCollectionsTable());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_LEDGER_OUTBOX, step: fn () => $this->createLedgerOutboxTable());
    }

    public function down(): void
    {
        Schema::dropIfExists(self::LEDGER_OUTBOX_TABLE);
        Schema::dropIfExists(self::VENDOR_CASH_COLLECTIONS_TABLE);
        $this->dropImmutabilityTriggers();

        foreach (['reconciliation_issues', 'sequences', 'periods', 'balances', 'entries', 'journals', 'accounts'] as $table) {
            $this->ledgerSchema()->dropIfExists(Table::name($table));
        }
    }

    private function ledgerConnection(): Connection
    {
        return DB::connection(config('ledger.database.connection'));
    }

    private function ledgerSchema(): Builder
    {
        return Schema::connection(config('ledger.database.connection'));
    }

    private function createLedgerTables(): void
    {
        $schema = $this->ledgerSchema();

        if ($schema->hasTable(Table::name('journals'))) {
            return;
        }

        $schema->create(Table::name('accounts'), function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique(Table::key('accounts', 'code_unique'));
            $table->string('name');
            $table->string('type', 16)->index(Table::key('accounts', 'type_index'));
            $table->string('normal_side', 6);
            $table->foreignId('parent_id')->nullable()
                ->constrained(Table::name('accounts'), 'id', Table::key('accounts', 'parent_foreign'))
                ->restrictOnDelete();
            $table->string('role', 32)->nullable()->unique(Table::key('accounts', 'role_unique'));
            $table->string('party_types')->nullable();
            $table->boolean('is_group')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->char('currency', 3)->nullable();
            $table->text('description')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        $schema->create(Table::name('journals'), function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->nullable()->unique(Table::key('journals', 'number_unique'));
            $table->string('event', 100)->index(Table::key('journals', 'event_index'));
            $table->string('idempotency_key', 191)->unique(Table::key('journals', 'key_unique'));
            $table->char('payload_hash', 64);
            $table->string('source_type', 191)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->dateTime('occurred_at')->index(Table::key('journals', 'occurred_index'));
            $table->char('period', 7)->index(Table::key('journals', 'period_index'));
            $table->string('segment', 64)->nullable()->index(Table::key('journals', 'segment_index'));
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 30, 12)->default(1);
            $table->string('origin', 16)->default('live')->index(Table::key('journals', 'origin_index'));
            $table->string('description', 500)->nullable();
            $table->string('payment_method', 64)->nullable();
            $table->string('transaction_ref', 191)->nullable()->index(Table::key('journals', 'txref_index'));
            $table->foreignId('reversal_of_id')->nullable()
                ->unique(Table::key('journals', 'reversal_unique'))
                ->constrained(Table::name('journals'), 'id', Table::key('journals', 'reversal_foreign'))
                ->restrictOnDelete();
            $table->string('created_by_type', 191)->nullable();
            $table->string('created_by_id', 64)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['source_type', 'source_id'], Table::key('journals', 'source_index'));
        });

        $schema->create(Table::name('entries'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')
                ->constrained(Table::name('journals'), 'id', Table::key('entries', 'journal_foreign'))
                ->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')
                ->constrained(Table::name('accounts'), 'id', Table::key('entries', 'account_foreign'))
                ->restrictOnDelete();
            $table->string('party_type', 191)->nullable();
            $table->string('party_id', 64)->nullable();
            $table->decimal('debit', 30, 12)->default(0);
            $table->decimal('credit', 30, 12)->default(0);
            $table->string('tag', 64)->nullable()->index(Table::key('entries', 'tag_index'));
            $table->string('segment', 64)->nullable();
            $table->string('reference_type', 191)->nullable();
            $table->string('reference_id', 64)->nullable();
            $table->string('memo', 500)->nullable();
            $table->json('dimensions')->nullable();
            $table->dateTime('occurred_at');
            $table->char('period', 7);
            $table->string('origin', 16)->default('live');
            $table->index(['account_id', 'occurred_at'], Table::key('entries', 'account_date_index'));
            $table->index(['party_type', 'party_id', 'account_id'], Table::key('entries', 'party_index'));
            $table->index(['reference_type', 'reference_id'], Table::key('entries', 'reference_index'));
            $table->index(['segment', 'account_id', 'occurred_at'], Table::key('entries', 'segment_index'));
            $table->index(['period', 'account_id'], Table::key('entries', 'period_index'));
        });

        if (in_array($this->ledgerConnection()->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->ledgerConnection()->statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0))',
                Table::name('entries'),
                Table::key('entries', 'one_side_check'),
            ));
        }

        $schema->create(Table::name('balances'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')
                ->constrained(Table::name('accounts'), 'id', Table::key('balances', 'account_foreign'))
                ->restrictOnDelete();
            $table->string('party_type', 191)->default('');
            $table->string('party_id', 64)->default('');
            $table->decimal('debit_total', 30, 12)->default(0);
            $table->decimal('credit_total', 30, 12)->default(0);
            $table->unsignedBigInteger('last_entry_id')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['account_id', 'party_type', 'party_id'], Table::key('balances', 'row_unique'));
            $table->index(['party_type', 'party_id'], Table::key('balances', 'party_index'));
        });

        $schema->create(Table::name('periods'), function (Blueprint $table) {
            $table->id();
            $table->char('period', 7)->unique(Table::key('periods', 'period_unique'));
            $table->string('status', 16)->default('open');
            $table->unsignedInteger('close_count')->default(0);
            $table->foreignId('closing_journal_id')->nullable()
                ->constrained(Table::name('journals'), 'id', Table::key('periods', 'journal_foreign'))
                ->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_by_type', 191)->nullable();
            $table->string('closed_by_id', 64)->nullable();
            $table->timestamps();
        });

        $schema->create(Table::name('sequences'), function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique(Table::key('sequences', 'name_unique'));
            $table->unsignedBigInteger('value')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        $schema->create(Table::name('reconciliation_issues'), function (Blueprint $table) {
            $table->id();
            $table->string('reconciler', 100);
            $table->string('subject', 191)->nullable();
            $table->string('accounts')->nullable();
            $table->string('party_type', 191)->nullable();
            $table->string('party_id', 64)->nullable();
            $table->decimal('expected', 30, 12);
            $table->decimal('actual', 30, 12);
            $table->decimal('difference', 30, 12);
            $table->json('meta')->nullable();
            $table->timestamp('detected_at');
            $table->timestamp('resolved_at')->nullable()->index(Table::key('reconciliation_issues', 'resolved_index'));
            $table->string('resolution_note', 500)->nullable();
            $table->timestamps();
            $table->index(['reconciler', 'party_type', 'party_id'], Table::key('reconciliation_issues', 'party_index'));
        });
    }

    private function addImmutabilityTriggers(): void
    {
        if (! config('ledger.database.immutable_triggers')) {
            return;
        }

        $connection = $this->ledgerConnection();
        $journals = Table::name('journals');
        $entries = Table::name('entries');

        match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $this->addMysqlTriggers(connection: $connection, journals: $journals, entries: $entries),
            'pgsql' => $this->addPostgresTriggers(connection: $connection, journals: $journals, entries: $entries),
            'sqlite' => $this->addSqliteTriggers(connection: $connection, journals: $journals, entries: $entries),
            default => null,
        };
    }

    private function addMysqlTriggers(Connection $connection, string $journals, string $entries): void
    {
        $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: 'journals', suffix: 'no_update')}");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'journals', suffix: 'no_update')} BEFORE UPDATE ON {$journals} FOR EACH ROW BEGIN IF OLD.number IS NOT NULL OR NEW.idempotency_key <> OLD.idempotency_key OR NEW.payload_hash <> OLD.payload_hash THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger journals are immutable'; END IF; END");
        $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: 'journals', suffix: 'no_delete')}");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'journals', suffix: 'no_delete')} BEFORE DELETE ON {$journals} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger journals are immutable'");
        $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: 'entries', suffix: 'no_update')}");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'entries', suffix: 'no_update')} BEFORE UPDATE ON {$entries} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger entries are immutable'");
        $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: 'entries', suffix: 'no_delete')}");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'entries', suffix: 'no_delete')} BEFORE DELETE ON {$entries} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger entries are immutable'");
    }

    private function addPostgresTriggers(Connection $connection, string $journals, string $entries): void
    {
        $connection->unprepared("CREATE OR REPLACE FUNCTION ledger_refuse_change() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION 'Ledger entries are immutable'; END; \$\$ LANGUAGE plpgsql");
        $connection->unprepared("CREATE OR REPLACE FUNCTION ledger_refuse_journal_change() RETURNS trigger AS \$\$ BEGIN IF TG_OP = 'DELETE' OR OLD.number IS NOT NULL OR NEW.idempotency_key <> OLD.idempotency_key OR NEW.payload_hash <> OLD.payload_hash THEN RAISE EXCEPTION 'Ledger journals are immutable'; END IF; RETURN NEW; END; \$\$ LANGUAGE plpgsql");
        $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: 'journals', suffix: 'immutable')} ON {$journals}");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'journals', suffix: 'immutable')} BEFORE UPDATE OR DELETE ON {$journals} FOR EACH ROW EXECUTE FUNCTION ledger_refuse_journal_change()");
        $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: 'entries', suffix: 'immutable')} ON {$entries}");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'entries', suffix: 'immutable')} BEFORE UPDATE OR DELETE ON {$entries} FOR EACH ROW EXECUTE FUNCTION ledger_refuse_change()");
    }

    private function addSqliteTriggers(Connection $connection, string $journals, string $entries): void
    {
        foreach (self::TRIGGERS as [$table, $suffix]) {
            $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: $table, suffix: $suffix)}");
        }

        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'journals', suffix: 'no_update')} BEFORE UPDATE ON {$journals} WHEN OLD.number IS NOT NULL OR NEW.idempotency_key <> OLD.idempotency_key OR NEW.payload_hash <> OLD.payload_hash BEGIN SELECT RAISE(ABORT, 'Ledger journals are immutable'); END");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'journals', suffix: 'no_delete')} BEFORE DELETE ON {$journals} BEGIN SELECT RAISE(ABORT, 'Ledger journals are immutable'); END");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'entries', suffix: 'no_update')} BEFORE UPDATE ON {$entries} BEGIN SELECT RAISE(ABORT, 'Ledger entries are immutable'); END");
        $connection->unprepared("CREATE TRIGGER {$this->trigger(table: 'entries', suffix: 'no_delete')} BEFORE DELETE ON {$entries} BEGIN SELECT RAISE(ABORT, 'Ledger entries are immutable'); END");
    }

    private function dropImmutabilityTriggers(): void
    {
        $connection = $this->ledgerConnection();

        if ($connection->getDriverName() === 'pgsql') {
            $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: 'journals', suffix: 'immutable')} ON ".Table::name('journals'));
            $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: 'entries', suffix: 'immutable')} ON ".Table::name('entries'));
            $connection->unprepared('DROP FUNCTION IF EXISTS ledger_refuse_change()');
            $connection->unprepared('DROP FUNCTION IF EXISTS ledger_refuse_journal_change()');

            return;
        }

        foreach (self::TRIGGERS as [$table, $suffix]) {
            $connection->unprepared("DROP TRIGGER IF EXISTS {$this->trigger(table: $table, suffix: $suffix)}");
        }
    }

    private function trigger(string $table, string $suffix): string
    {
        return Table::key($table, $suffix);
    }

    private function createVendorCashCollectionsTable(): void
    {
        if (Schema::hasTable(self::VENDOR_CASH_COLLECTIONS_TABLE)) {
            return;
        }

        Schema::create(self::VENDOR_CASH_COLLECTIONS_TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->index();
            $table->decimal('amount', 30, 12);
            $table->unsignedBigInteger('collected_by')->nullable();
            $table->string('note', 191)->nullable();
            $table->timestamps();
        });
    }

    private function createLedgerOutboxTable(): void
    {
        if (Schema::hasTable(self::LEDGER_OUTBOX_TABLE)) {
            return;
        }

        Schema::create(self::LEDGER_OUTBOX_TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('observer');
            $table->string('event', 64);
            $table->string('source_id', 64);
            $table->string('idempotency_key', 191)->unique();
            $table->json('payload')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->index(['posted_at', 'next_attempt_at']);
            $table->index(['posted_at', 'attempts']);
        });
    }
};
