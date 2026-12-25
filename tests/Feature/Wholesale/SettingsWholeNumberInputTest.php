<?php

namespace Tests\Feature\Wholesale;

use App\Http\Requests\BaseRequest;
use Illuminate\Validation\ValidationException;
use Modules\Wholesale\app\Http\Requests\Admin\BusinessSettings\ProductConfigUpdateRequest;
use Modules\Wholesale\app\Http\Requests\Admin\BusinessSettings\RefundConfigUpdateRequest;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class SettingsWholeNumberInputTest extends TestCase
{
    use RequiresWholesaleAddon;

    public function test_a_refund_validity_with_a_leading_zero_is_stored_as_a_whole_number(): void
    {
        $validated = $this->validate(requestClass: RefundConfigUpdateRequest::class, input: ['wholesale_refund_day_limit' => '02']);

        $this->assertSame('2', $validated['wholesale_refund_day_limit']);
    }

    public function test_a_refund_validity_of_zero_is_accepted(): void
    {
        $validated = $this->validate(requestClass: RefundConfigUpdateRequest::class, input: ['wholesale_refund_day_limit' => '000']);

        $this->assertSame('0', $validated['wholesale_refund_day_limit']);
    }

    public function test_a_refund_validity_that_is_not_a_whole_number_is_refused(): void
    {
        foreach (['2.5', 'abc', '-1'] as $value) {
            try {
                $this->validate(requestClass: RefundConfigUpdateRequest::class, input: ['wholesale_refund_day_limit' => $value]);
                $this->fail("{$value} was accepted as a refund validity.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('wholesale_refund_day_limit', $exception->errors());
            }
        }
    }

    public function test_a_stock_limit_with_a_leading_zero_is_stored_as_a_whole_number(): void
    {
        $validated = $this->validate(requestClass: ProductConfigUpdateRequest::class, input: ['wholesale_stock_limit' => '050']);

        $this->assertSame('50', $validated['wholesale_stock_limit']);
    }

    /**
     * @param  class-string<BaseRequest>  $requestClass
     * @return array<string, mixed>
     */
    private function validate(string $requestClass, array $input): array
    {
        $request = $requestClass::create('/', 'POST', $input);
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));
        $request->validateResolved();

        return $request->validated();
    }
}
