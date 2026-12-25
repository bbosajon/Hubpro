<?php

namespace App\Utils\LoadTest;

class LoadTestTarget
{
    public const REQUIRED_DATABASE_MARKER = 'load_test';

    public const REASON_PRODUCTION = 'production';

    public const REASON_NOT_A_LOAD_TEST_DATABASE = 'not_a_load_test_database';

    public function getRefusalReason(): ?string
    {
        return match (true) {
            app()->environment('production') => self::REASON_PRODUCTION,
            ! str_contains($this->databaseName(), self::REQUIRED_DATABASE_MARKER) => self::REASON_NOT_A_LOAD_TEST_DATABASE,
            default => null,
        };
    }

    public function databaseName(): string
    {
        return (string) config('database.connections.'.config('database.default').'.database');
    }
}
