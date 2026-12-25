<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class LedgerBackfillBatchRequestedEvent
{
    use Dispatchable;

    public const DOMAINS = ['orders', 'refunds', 'payouts', 'cash', 'wallet', 'loyalty'];

    private static array $moduleDomains = [];

    public int $lastId;

    public int $processed = 0;

    public array $entries = [];

    public function __construct(
        public readonly string $domain,
        public readonly int $afterId,
        public readonly int $limit,
        public readonly string $origin,
    ) {
        $this->lastId = $afterId;
    }

    public static function registerDomain(string $domain): void
    {
        self::$moduleDomains[$domain] = $domain;
    }

    public static function domains(): array
    {
        return array_values(array_unique([...self::DOMAINS, ...array_values(self::$moduleDomains)]));
    }

    public function respond(int $lastId, int $processed, array $entries): void
    {
        $this->lastId = $lastId;
        $this->processed = $processed;
        $this->entries = $entries;
    }

    public function isDomainComplete(): bool
    {
        return $this->processed < $this->limit;
    }
}
