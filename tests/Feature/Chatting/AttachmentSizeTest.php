<?php

namespace Tests\Feature\Chatting;

use App\Models\Chatting;
use App\Services\BaseService;
use App\Traits\AttachmentStorageTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AttachmentSizeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        config(['filesystems.storage_default' => 'public']);
        Storage::fake('public');
    }

    public function test_stored_attachment_array_carries_size(): void
    {
        $file = UploadedFile::fake()->createWithContent('contract.pdf', str_repeat('a', 2048));

        $stored = $this->harness()->store(file: $file);

        $this->assertSame(2048, $stored['size']);
        $this->assertSame('public', $stored['storage']);
    }

    public function test_attachment_groups_render_stored_size_without_network_call(): void
    {
        Http::fake();
        $message = new Chatting;
        $message->attachment = json_encode([
            ['file_name' => 'with-size.pdf', 'storage' => 'public', 'size' => 2048],
            ['file_name' => 'without-size.pdf', 'storage' => 'public'],
        ]);

        $groups = $this->harness()->groups(model: $message);

        $this->assertSame('2 KB', $groups['documents'][0]['size']);
        $this->assertNull($groups['documents'][1]['size']);
        Http::assertNothingSent();
    }

    public function test_backfill_sizes_documents_once_and_is_idempotent(): void
    {
        Storage::disk('public')->put('chatting/report.pdf', str_repeat('b', 3000));
        $id = DB::table('chattings')->insertGetId([
            'user_id' => random_int(900000, 999999),
            'message' => 'hello',
            'attachment' => json_encode([['file_name' => 'report.pdf', 'storage' => 'public']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('attachments:backfill-size', ['--dry-run' => true])->assertSuccessful();
        $this->assertArrayNotHasKey('size', $this->storedItem(id: $id));

        $this->artisan('attachments:backfill-size')->assertSuccessful();
        $firstRun = DB::table('chattings')->where('id', $id)->value('attachment');
        $this->assertSame(3000, $this->storedItem(id: $id)['size']);

        $this->artisan('attachments:backfill-size')->assertSuccessful();
        $this->assertSame($firstRun, DB::table('chattings')->where('id', $id)->value('attachment'));
    }

    private function storedItem(int $id): array
    {
        return json_decode(DB::table('chattings')->where('id', $id)->value('attachment'), true)[0];
    }

    private function harness(): object
    {
        return new class(new Chatting) extends BaseService
        {
            use AttachmentStorageTrait;

            public function store(UploadedFile $file): array
            {
                return $this->storeRawAttachment(file: $file, directory: 'chatting/');
            }

            public function groups(Chatting $model): array
            {
                return $this->getAttachmentGroups(model: $model);
            }
        };
    }
}
