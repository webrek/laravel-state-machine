<?php

namespace Webrek\StateMachine\Tests\Feature;

use Closure;
use RuntimeException;
use Webrek\StateMachine\Exceptions\GuardFailedException;
use Webrek\StateMachine\Exceptions\StaleStateException;
use Webrek\StateMachine\StateMachine;
use Webrek\StateMachine\StateMachineHandler;
use Webrek\StateMachine\Tests\Support\Order;
use Webrek\StateMachine\Tests\TestCase;
use Webrek\StateMachine\Transition;

class ConcurrencyTest extends TestCase
{
    private function handlerFor(Order $order, Closure $effect): StateMachineHandler
    {
        $definition = new class($effect) extends StateMachine
        {
            public function __construct(private readonly Closure $effect) {}

            public function states(): array
            {
                return ['pending', 'done'];
            }

            public function transitions(): array
            {
                return ['finish' => Transition::from('pending')->to('done')->using($this->effect)];
            }

            public function initialState(): string
            {
                return 'pending';
            }
        };

        return new StateMachineHandler($order, 'status', $definition);
    }

    public function test_a_stale_snapshot_cannot_repeat_a_transition_effect(): void
    {
        $order = Order::create();
        $first = $order->fresh();
        $second = $order->fresh();
        $effects = 0;
        $effect = function () use (&$effects): void {
            $effects++;
        };

        $this->handlerFor($first, $effect)->apply('finish');

        try {
            $this->handlerFor($second, $effect)->apply('finish');
            $this->fail('Expected the stale snapshot to be rejected.');
        } catch (StaleStateException) {
            $this->assertSame(1, $effects);
            $this->assertSame('done', $order->fresh()->status);
        }
    }

    public function test_guards_see_fresh_untouched_attributes(): void
    {
        $order = Order::create(['status' => 'paid', 'address' => 'old address']);
        Order::query()->whereKey($order->id)->update(['address' => null]);

        $this->expectException(GuardFailedException::class);

        $order->stateMachine()->apply('ship');
    }

    public function test_pending_non_state_edits_are_preserved_for_guards_and_saved(): void
    {
        $order = Order::create(['status' => 'paid']);
        $order->address = 'new address';

        $order->stateMachine()->apply('ship');

        $this->assertSame('new address', $order->fresh()->address);
        $this->assertSame('shipped', $order->status);
        $this->assertFalse($order->isDirty());
    }

    public function test_effect_failure_restores_the_callers_dirty_attributes_and_original_snapshot(): void
    {
        $order = Order::create(['address' => 'original']);
        $order->address = 'pending edit';

        try {
            $this->handlerFor($order, function (Order $model): void {
                $model->address = 'effect edit';
                $model->save();
                throw new RuntimeException('effect failed');
            })->apply('finish');
            $this->fail('Expected the effect to fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('effect failed', $e->getMessage());
        }

        $this->assertSame('pending', $order->status);
        $this->assertSame('pending', $order->getOriginal('status'));
        $this->assertSame('pending edit', $order->address);
        $this->assertSame('original', $order->getOriginal('address'));
        $this->assertSame('original', $order->fresh()->address);
        $this->assertTrue($order->isDirty('address'));
    }

    public function test_cancelled_model_save_does_not_run_the_effect(): void
    {
        $order = Order::create();
        Order::saving(fn (): bool => false);
        $effects = 0;

        try {
            $this->handlerFor($order, function () use (&$effects): void {
                $effects++;
            })->apply('finish');
            $this->fail('Expected the cancelled save to abort the transition.');
        } catch (RuntimeException $e) {
            $this->assertSame('The model cancelled the state transition save.', $e->getMessage());
        }

        $this->assertSame(0, $effects);
        $this->assertSame('pending', $order->fresh()->status);
    }
}
