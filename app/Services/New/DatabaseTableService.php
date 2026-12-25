<?php

namespace App\Services\New;

use Illuminate\Support\Facades\DB;

class DatabaseTableService
{
    private const BASE_TABLE_TYPE = 'BASE TABLE';

    private const PROTECTED_TABLES = [
        'addon_settings',
        'admin_roles',
        'admins',
        'business_settings',
        'colors',
        'currencies',
        'failed_jobs',
        'migrations',
        'oauth_access_tokens',
        'oauth_auth_codes',
        'oauth_clients',
        'oauth_refresh_tokens',
        'password_resets',
        'personal_access_tokens',
        'phone_or_email_verifications',
        'social_medias',
        'soft_credentials',
        'users',
    ];

    /** @return array<int, array{name: string, count: int, protected: bool}> */
    public function getTableSummaries(): array
    {
        $tables = [];
        foreach ($this->baseTableNames() as $table) {
            $tables[] = [
                'name' => $table,
                'count' => DB::table($table)->count(),
                'protected' => in_array($table, self::PROTECTED_TABLES, true),
            ];
        }

        return $tables;
    }

    /** @return array<int, string> */
    public function getDeletableTables(array $tables): array
    {
        return array_values(array_diff(array_intersect($tables, $this->baseTableNames()), self::PROTECTED_TABLES));
    }

    /** @return array<int, string> */
    private function baseTableNames(): array
    {
        $tables = DB::table('information_schema.tables')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_type', self::BASE_TABLE_TYPE)
            ->pluck('TABLE_NAME')
            ->toArray();
        sort($tables);

        return $tables;
    }

    public function deleteTableRows(array $tables): void
    {
        DB::transaction(function () use ($tables): void {
            foreach ($this->getDeletableTables(tables: $tables) as $table) {
                DB::table($table)->delete();
            }
        });
    }
}
