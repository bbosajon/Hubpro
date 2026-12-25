<?php

namespace Database\Seeders\LoadTest\Scenario;

class Context
{
    public function __construct(
        public readonly Volume $volume,
        public readonly RandomSource $random,
        public readonly Timeline $timeline,
        public readonly BulkWriter $writer,
        public readonly Registry $registry,
        public readonly ImagePool $images,
        public readonly string $passwordHash,
    ) {}
}
