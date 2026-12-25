<?php

namespace Tests\Unit\LoadTest;

use Database\Seeders\LoadTest\Scenario\Builders\Builder;
use Database\Seeders\LoadTest\Scenario\BulkWriter;
use Database\Seeders\LoadTest\Scenario\Context;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\RandomSource;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\Scenario\Timeline;
use Database\Seeders\LoadTest\Scenario\Volume;
use PHPUnit\Framework\TestCase;

class BuilderStepsTest extends TestCase
{
    private array $generatedCounts = [];

    public function test_only_the_step_tables_without_generated_rows_are_built(): void
    {
        $this->generatedCounts = ['step_first' => 12, 'step_second' => 0, 'step_third' => 0];
        $builder = $this->builderWithSteps(stepTables: ['step_first', 'step_second', 'step_third']);

        $builder->build();

        $this->assertSame(['step_second', 'step_third'], $builder->builtTables);
    }

    public function test_steps_run_in_their_declared_order(): void
    {
        $this->generatedCounts = [];
        $builder = $this->builderWithSteps(stepTables: ['step_third', 'step_first', 'step_second']);

        $builder->build();

        $this->assertSame(['step_third', 'step_first', 'step_second'], $builder->builtTables);
    }

    public function test_a_builder_whose_step_tables_all_hold_rows_builds_nothing(): void
    {
        $this->generatedCounts = ['step_first' => 1, 'step_second' => 5];
        $builder = $this->builderWithSteps(stepTables: ['step_first', 'step_second']);

        $builder->build();

        $this->assertSame([], $builder->builtTables);
        $this->assertTrue($builder->isComplete());
    }

    public function test_a_builder_is_incomplete_while_any_step_table_has_no_generated_rows(): void
    {
        $this->generatedCounts = ['step_first' => 3, 'step_second' => 0];
        $builder = $this->builderWithSteps(stepTables: ['step_first', 'step_second']);

        $this->assertFalse($builder->isComplete());

        $this->generatedCounts['step_second'] = 1;

        $this->assertTrue($builder->isComplete());
    }

    public function test_a_builder_without_steps_is_complete_once_its_primary_table_has_generated_rows(): void
    {
        $this->generatedCounts = ['step_first' => 4, 'primary_rows' => 0];
        $builder = $this->builderWithSteps(stepTables: []);

        $this->assertFalse($builder->isComplete());

        $builder->build();

        $this->assertSame([], $builder->builtTables);

        $this->generatedCounts['primary_rows'] = 9;

        $this->assertTrue($builder->isComplete());
    }

    private function builderWithSteps(array $stepTables): Builder
    {
        $registry = $this->createStub(Registry::class);
        $registry->method('generatedCount')->willReturnCallback(fn (string $table): int => $this->generatedCounts[$table] ?? 0);
        $random = new RandomSource(seed: 1);
        $context = new Context(
            volume: new Volume(scale: 1.0),
            random: $random,
            timeline: new Timeline(random: $random, now: strtotime('2026-11-11 12:00:00')),
            writer: $this->createStub(BulkWriter::class),
            registry: $registry,
            images: $this->createStub(ImagePool::class),
            passwordHash: '',
        );

        return new class(context: $context, stepTables: $stepTables) extends Builder
        {
            public array $builtTables = [];

            public function __construct(Context $context, private readonly array $stepTables)
            {
                parent::__construct(context: $context);
            }

            public function name(): string
            {
                return 'steps';
            }

            public function primaryTable(): string
            {
                return 'primary_rows';
            }

            public function tables(): array
            {
                return $this->stepTables;
            }

            public function build(): void
            {
                $this->buildMissingSteps();
            }

            protected function steps(): array
            {
                $steps = [];

                foreach ($this->stepTables as $table) {
                    $steps[$table] = function () use ($table): void {
                        $this->builtTables[] = $table;
                    };
                }

                return $steps;
            }
        };
    }
}
