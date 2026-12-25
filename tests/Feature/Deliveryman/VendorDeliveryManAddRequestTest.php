<?php

namespace Tests\Feature\Deliveryman;

use App\Http\Requests\Vendor\DeliveryMan\AddRequest;
use App\Services\New\DeliveryManService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Tests\TestCase;

class VendorDeliveryManAddRequestTest extends TestCase
{
    public function test_jpeg_identity_images_and_image_pass_validation(): void
    {
        $errors = $this->errors(files: [
            'image' => UploadedFile::fake()->image('rider.jpeg'),
            'identity_image' => [
                UploadedFile::fake()->image('front.jpeg'),
                UploadedFile::fake()->image('back.jpg'),
            ],
        ]);

        $this->assertFalse($errors->has('image'));
        $this->assertSame([], $this->identityImageErrors(errors: $errors));
    }

    public function test_each_identity_image_must_be_an_allowed_image_type(): void
    {
        $errors = $this->errors(files: [
            'image' => UploadedFile::fake()->image('rider.png'),
            'identity_image' => [
                UploadedFile::fake()->image('front.png'),
                UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
            ],
        ]);

        $this->assertTrue($errors->has('identity_image.1'));
        $this->assertFalse($errors->has('identity_image.0'));
    }

    public function test_identity_image_is_required(): void
    {
        $errors = $this->errors(files: ['image' => UploadedFile::fake()->image('rider.png')]);

        $this->assertTrue($errors->has('identity_image'));
    }

    private function errors(array $files): MessageBag
    {
        $request = AddRequest::createFrom(
            Request::create('vendor/delivery-man/add', 'POST', [], [], $files),
            new AddRequest(app(DeliveryManService::class)),
        );

        return Validator::make($request->all(), $request->rules(), $request->messages())->errors();
    }

    private function identityImageErrors(MessageBag $errors): array
    {
        return array_filter(
            $errors->toArray(),
            fn (string $key): bool => str_starts_with($key, 'identity_image'),
            ARRAY_FILTER_USE_KEY,
        );
    }
}
