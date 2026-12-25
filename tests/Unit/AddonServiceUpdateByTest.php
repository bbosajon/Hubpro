<?php

namespace Tests\Unit;

use App\Services\New\AddonService;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;

class AddonServiceUpdateByTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const INSTALLED_ADDONS = [
        ['path' => 'Modules/Alpha', 'info' => ['name' => 'Alpha', 'is_published' => 0]],
        ['path' => 'Modules/Beta', 'info' => ['name' => 'Beta', 'is_published' => 0]],
    ];

    public function test_it_updates_the_first_addon_whose_info_matches_the_params(): void
    {
        $service = $this->serviceWithInstalledAddons();
        $updatedInfo = ['name' => 'Beta', 'is_published' => 1];

        $service->shouldReceive('update')->once()->with('Modules/Beta', ['is_published' => 1])->andReturn($updatedInfo);

        $this->assertSame($updatedInfo, $service->updateBy(params: ['name' => 'Beta'], data: ['is_published' => 1]));
    }

    public function test_an_array_param_matches_any_of_its_values(): void
    {
        $service = $this->serviceWithInstalledAddons();

        $service->shouldReceive('update')->once()->with('Modules/Alpha', ['is_published' => 1])->andReturn(['name' => 'Alpha', 'is_published' => 1]);

        $this->assertNotNull($service->updateBy(params: ['name' => ['Alpha', 'Beta']], data: ['is_published' => 1]));
    }

    public function test_it_returns_null_and_writes_nothing_when_no_addon_matches(): void
    {
        $service = $this->serviceWithInstalledAddons();

        $service->shouldNotReceive('update');

        $this->assertNull($service->updateBy(params: ['name' => 'Gamma'], data: ['is_published' => 1]));
    }

    private function serviceWithInstalledAddons(): AddonService&MockInterface
    {
        $service = Mockery::mock(AddonService::class)->makePartial();
        $service->shouldReceive('getList')->andReturn(self::INSTALLED_ADDONS);

        return $service;
    }
}
