<?php

namespace Tests\Feature\AI;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\AI\app\Utils\CurrentAuthUser;
use Tests\TestCase;

class AssistantApiCustomerTest extends TestCase
{
    public function test_an_app_customer_with_a_bearer_token_is_treated_as_a_customer(): void
    {
        $customer = new User;
        $customer->forceFill(['id' => 990011, 'f_name' => 'App', 'l_name' => 'Shopper']);

        $request = Request::create('/api/v6/wholesale/ai/assistant/sessions', 'POST');
        $request->headers->set('Authorization', 'Bearer app-customer-token');
        $this->app->instance('request', $request);
        Auth::guard('api')->setUser($customer);

        $this->assertSame('web', Auth::getDefaultDriver());
        $this->assertTrue(CurrentAuthUser::isCustomer());
        $this->assertSame(990011, CurrentAuthUser::id());
    }

    public function test_a_request_without_a_token_is_not_a_customer(): void
    {
        $this->app->instance('request', Request::create('/api/v6/wholesale/ai/assistant/sessions', 'POST'));

        $this->assertFalse(CurrentAuthUser::isCustomer());
    }
}
