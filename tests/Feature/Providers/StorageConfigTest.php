<?php

namespace Tests\Feature\Providers;

use App\Providers\AppServiceProvider;
use Tests\TestCase;

class StorageConfigTest extends TestCase
{
    public function test_every_disk_entry_is_an_array_after_boot(): void
    {
        foreach (config('filesystems.disks') as $name => $disk) {
            $this->assertIsArray($disk, "Disk {$name} must be an array");
        }

        $this->assertIsString(config('filesystems.storage_default'));
    }

    public function test_s3_choice_lands_outside_the_disks_array(): void
    {
        config(['filesystems.storage_default' => 's3']);

        foreach (config('filesystems.disks') as $name => $disk) {
            $this->assertIsArray($disk, "Disk {$name} must be an array");
        }

        $this->assertSame('s3', config('filesystems.storage_default'));
        $this->assertArrayNotHasKey('default', config('filesystems.disks'));
    }

    public function test_runtime_settings_write_the_choice_to_storage_default(): void
    {
        $provider = new class($this->app) extends AppServiceProvider
        {
            public function apply(): void
            {
                $this->applyRuntimeSettings();
            }
        };

        $provider->apply();

        $this->assertContains(config('filesystems.storage_default'), ['public', 's3', 'local']);
        $this->assertArrayNotHasKey('default', config('filesystems.disks'));
        foreach (config('filesystems.disks') as $disk) {
            $this->assertIsArray($disk);
        }
    }
}
