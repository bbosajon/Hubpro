<?php

namespace Tests\Feature\Auth;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PasswordComplexityMessageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CURRENT_PASSWORD = 'Current#2026';

    private const COMMA_JOINED_RULES = "/translate\\('One lowercase letter'\\)\\s*\\.\\s*','/";

    private const READABLE_MESSAGE = 'At least 8 characters. At least one uppercase letter. At least one lowercase letter. At least one number. At least one symbol. No spaces.';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function a_weak_admin_password_is_refused_with_a_readable_rule_list(): void
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
        $admin->forceFill(['password' => bcrypt(self::CURRENT_PASSWORD)])->save();

        $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->from(route('admin.profile.update', ['id' => $admin->id]))
            ->patch(route('admin.profile.update', ['id' => $admin->id]), [
                'current_password' => self::CURRENT_PASSWORD,
                'password' => 'weakpass',
                'confirm_password' => 'weakpass',
            ])
            ->assertSessionHasErrors(['password' => self::READABLE_MESSAGE]);
    }

    #[Test]
    public function no_request_or_view_joins_the_password_rules_with_bare_commas(): void
    {
        $offenders = [];

        foreach (['app/Http/Requests', 'resources/views', 'Modules'] as $directory) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if (str_ends_with($file->getFilename(), '.php') && preg_match(self::COMMA_JOINED_RULES, (string) file_get_contents($file->getPathname())) === 1) {
                    $offenders[] = str_replace(base_path().'/', '', $file->getPathname());
                }
            }
        }

        $this->assertSame([], $offenders);
    }
}
