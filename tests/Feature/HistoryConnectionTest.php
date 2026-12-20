<?php

namespace Webrek\StateMachine\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Webrek\StateMachine\Models\StateTransition;
use Webrek\StateMachine\Tests\Support\Order;
use Webrek\StateMachine\Tests\TestCase;

class HistoryConnectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createStateTransitionsTable();
        config(['state-machine.history.enabled' => true]);
        config(['database.connections.business' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        Schema::connection('business')->create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('status')->nullable();
            $table->string('address')->nullable();
        });
        Schema::connection('business')->create('state_transitions', function (Blueprint $table): void {
            $table->id();
            $table->morphs('subject');
            $table->string('field');
            $table->string('from_state')->nullable();
            $table->string('to_state');
            $table->string('transition');
            $table->json('context')->nullable();
            $table->timestamps();
        });
    }

    private function order(): Order
    {
        $order = new Order;
        $order->setConnection('business');
        $order->save();

        return $order;
    }

    public function test_history_uses_the_subject_connection_for_writes_and_reads(): void
    {
        $order = $this->order();
        $order->stateMachine()->apply('pay');

        $history = $order->stateMachine()->history();
        $this->assertCount(1, $history);
        $this->assertSame('business', $history->first()->getConnectionName());
        $this->assertSame(0, StateTransition::query()->count());
    }

    public function test_outer_rollback_removes_history_on_the_subject_connection(): void
    {
        $order = $this->order();

        try {
            DB::connection('business')->transaction(function () use ($order): void {
                $order->stateMachine()->apply('pay');
                throw new RuntimeException('outer rollback');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('outer rollback', $e->getMessage());
        }

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertCount(0, $order->stateMachine()->history());
        $this->assertSame(0, StateTransition::query()->count());
    }

    public function test_model_connection_strategy_is_an_explicit_legacy_opt_in(): void
    {
        config(['state-machine.history.connection' => 'model']);
        $order = $this->order();
        $order->stateMachine()->apply('pay');

        $this->assertSame(1, StateTransition::query()->count());
        $this->assertCount(1, $order->stateMachine()->history());
        $this->assertSame(0, DB::connection('business')->table('state_transitions')->count());
    }
}
