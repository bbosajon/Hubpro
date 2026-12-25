<?php

namespace Tests\Feature\Order;

use App\Events\OrderEditDuePaymentEvent;
use App\Events\OrderEditEvent;
use App\Listeners\OrderEditDuePaymentListener;
use App\Listeners\OrderEditListener;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OrderEditListenerBindingTest extends TestCase
{
    public function test_due_payment_event_is_bound_to_due_payment_listener(): void
    {
        Event::fake();

        Event::assertListening(OrderEditDuePaymentEvent::class, OrderEditDuePaymentListener::class);
    }

    public function test_order_edit_event_has_exactly_one_listener(): void
    {
        $listeners = app('events')->getListeners(OrderEditEvent::class);

        $this->assertCount(1, $listeners);
        Event::fake();
        Event::assertListening(OrderEditEvent::class, OrderEditListener::class);
    }

    public function test_each_event_queues_one_call_for_its_own_listener(): void
    {
        Queue::fake();

        OrderEditEvent::dispatch();
        OrderEditDuePaymentEvent::dispatch();

        Queue::assertPushed(CallQueuedListener::class, 2);
        Queue::assertPushed(CallQueuedListener::class, fn ($job) => $job->class === OrderEditListener::class);
        Queue::assertPushed(CallQueuedListener::class, fn ($job) => $job->class === OrderEditDuePaymentListener::class);
    }

    public function test_due_payment_listener_handles_only_due_payment_event(): void
    {
        $parameter = (new \ReflectionMethod(OrderEditDuePaymentListener::class, 'handle'))->getParameters()[0];

        $this->assertSame(OrderEditDuePaymentEvent::class, $parameter->getType()->getName());
    }
}
