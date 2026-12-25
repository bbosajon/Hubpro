<?php

namespace Tests\Feature\Admin;

use App\Enums\EmailTemplateKey;
use App\Models\EmailTemplate;
use App\Services\New\EmailTemplateService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmailTemplateImageFormatTest extends TestCase
{
    use DatabaseTransactions;

    public function test_an_uploaded_icon_is_stored_as_png_so_mail_clients_can_show_it(): void
    {
        config(['filesystems.storage_default' => 'public']);
        Storage::fake('public');

        $service = app(EmailTemplateService::class);
        $template = EmailTemplate::query()->create(
            $service->getDefaultAttributes(userType: 'customer', templateName: EmailTemplateKey::ORDER_PLACE)
        );

        $updated = $service->update(
            id: $template->id,
            data: [],
            images: ['icon' => UploadedFile::fake()->image('icon.jpg', 80, 80)],
        );

        $this->assertStringEndsWith('.png', $updated->image);
        Storage::disk('public')->assertExists('email-template/'.$updated->image);
    }
}
