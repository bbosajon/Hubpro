<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class FileManagerDownloadScopeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_public_storage_download_serves_public_files_only(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('public/banner/summer.png', 'image-bytes');
        Storage::disk('local')->put('apple-login/AuthKey.p8', 'private-key');
        Storage::disk('local')->put('db-backups/backup.sql', 'dump');
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'master admin');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.settings.system-setup.file-manager.download', ['file_name' => base64_encode('public/banner/summer.png'), 'storage' => 'public']))
            ->assertOk();

        foreach (['apple-login/AuthKey.p8', 'db-backups/backup.sql'] as $privatePath) {
            $this->actingAs($admin, 'admin')
                ->get(route('admin.settings.system-setup.file-manager.download', ['file_name' => base64_encode($privatePath), 'storage' => 'public']))
                ->assertNotFound();
        }
    }
}
