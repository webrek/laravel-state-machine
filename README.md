# Laravel State Machine

[![Latest Version on Packagist](https://img.shields.io/packagist/v/webrek/laravel-state-machine.svg?style=flat-square)](https://packagist.org/packages/webrek/laravel-state-machine)
[![Total Downloads](https://img.shields.io/packagist/dt/webrek/laravel-state-machine.svg?style=flat-square)](https://packagist.org/packages/webrek/laravel-state-machine)
[![Tests](https://img.shields.io/github/actions/workflow/status/webrek/laravel-state-machine/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/webrek/laravel-state-machine/actions/workflows/tests.yml)
[![PHP Version](https://img.shields.io/packagist/php-v/webrek/laravel-state-machine.svg?style=flat-square)](https://php.net)
[![License](https://img.shields.io/packagist/l/webrek/laravel-state-machine.svg?style=flat-square)](LICENSE)

Declarative state machines for Eloquent models. Define the states a model can be
in and the transitions between them, and let the package guarantee that only
valid transitions ever happen — with guards, events and an optional audit trail.

## Quick start

```bash
composer require webrek/laravel-state-machine
```

Define a machine:

```php
use Webrek\StateMachine\StateMachine;
use Webrek\StateMachine\Transition;

class OrderStatus extends StateMachine
{
    public function states(): array
    {
        return ['pending', 'paid', 'shipped', 'delivered', 'cancelled'];
    }

    public function transitions(): array
    {
        return [
            'pay'     => Transition::from('pending')->to('paid'),
            'ship'    => Transition::from('paid')->to('shipped')
                            ->guard(fn ($order) => filled($order->address)),
            'deliver' => Transition::from('shipped')->to('delivered'),
            'cancel'  => Transition::from(['pending', 'paid'])->to('cancelled'),
        ];
    }

    public function initialState(): string
    {
        return 'pending';
    }
}
```

Bind it to a model attribute:

```php
use Illuminate\Database\Eloquent\Model;
use Webrek\StateMachine\Concerns\HasStateMachines;

class Order extends Model
{
    use HasStateMachines;

    public function stateMachines(): array
    {
        return ['status' => OrderStatus::class];
    }
}
```

Use it:

```php
$order = Order::create();          // status initialized to "pending"

$order->stateMachine()->can('pay');        // true
$order->stateMachine()->allowed();         // ['pay', 'cancel']
$order->stateMachine()->apply('pay');      // status is now "paid", persisted

$order->stateMachine()->apply('deliver');  // throws TransitionNotAllowedException
```

## Why a state machine instead of `if` statements

The state of an order, a subscription, a support ticket or a KYC request is
rarely a free-form string: it's a set of named states with strict rules about
which one can follow which. Encoding those rules as scattered
`if ($order->status === 'paid')` checks means the rules live in a dozen places
and nothing prevents an invalid jump like `pending → delivered`.

A state machine puts the rules in a single declaration and enforces them:

- **Invalid transitions can't happen.** Applying a transition from the wrong
  state throws an exception instead of silently corrupting your data.
- **Guards gate transitions on business rules.** "You can't ship without an
  address" becomes a guard, not a code review comment.
- **Every change emits an event.** Hook side effects (send the receipt, notify
  the warehouse) onto `StateTransitioned` instead of hunting down every setter.
- **You get an audit trail for free.** The optional history records who moved
  what, from where, to where and when.

## The handler API

`$model->stateMachine($attribute)` returns a handler. With a single machine the
attribute is optional.

```php
$sm = $order->stateMachine('status');

$sm->state();                  // 'paid'
$sm->is('paid');               // true
$sm->can('ship');              // bool — allowed from here AND the guard passes
$sm->allowed();                // ['ship', ... ] names of transitions available now
$sm->canTransitionTo('shipped'); // bool
$sm->apply('ship', ['carrier' => 'DHL']); // returns the model
$sm->history();                // Collection of recorded transitions
```

The context array passed to `apply()` reaches the guards and the dispatched
events, and is stored alongside the history row.

## Guards

A guard is a closure that receives the model and the context array. The
transition is only allowed when it returns `true`.

```php
'refund' => Transition::from('paid')->to('refunded')
    ->guard(fn ($order, array $context) => $context['approved_by'] ?? false),
```

`can()` returns `false` when a guard blocks it; `apply()` throws
`GuardFailedException`.

## Transition effects (atomic)

Attach a side effect to a transition with `->using()`. It runs inside the
**same database transaction** as the state change and the history record, so
everything is all-or-nothing: if the effect throws an exception, the state
never moves.

```php
'refund' => Transition::from('paid')->to('refunded')
    ->using(function ($order, array $context) {
        $order->payment->refund();          // if this throws an exception...
        $order->refund_reference = $context['reference'];
        $order->save();
    }),
```

If `payment->refund()` throws an exception, the transition is rolled back — the
order stays in `paid`, no history row is written and the in-memory model is
restored. No half-applied transitions.

## Diagram

Render any machine as a [Mermaid](https://mermaid.js.org) state diagram:

```php
$order->stateMachine()->toMermaid();
// or, for a definition class:
(new OrderStatus)->toMermaid();
```

```bash
php artisan state-machine:diagram "App\\States\\OrderStatus"
```

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> paid: pay
    paid --> shipped: ship
    shipped --> delivered: deliver
    pending --> cancelled: cancel
    paid --> cancelled: cancel
```

Paste the output into a ```mermaid Markdown block (GitHub renders it) or into
any live Mermaid editor.

## Events

Two events fire around every transition:

- `Webrek\StateMachine\Events\StateTransitioning` — before the new state is saved.
- `Webrek\StateMachine\Events\StateTransitioned` — after it is saved.

Both carry the model, the attribute, `from`, `to`, the transition name and the context.

```php
Event::listen(StateTransitioned::class, function ($event) {
    if ($event->transition === 'ship') {
        Notification::send($event->model->customer, new OrderShipped($event->model));
    }
});
```

## Transition history

### Concurrency and connection upgrade notes

`apply()` requires a saved model with an unchanged state attribute. It locks and
reloads the database row inside the transaction, then validates the current
state and guards. A snapshot whose state changed since it was loaded throws
`StaleStateException` before effects run; reload it and decide whether the new
state permits the intended operation. Pending non-state edits are retained,
while untouched attributes and relationships are refreshed before guards run.
An effect failure restores the caller's original attributes and pending edits.

History now defaults to `history.connection = 'subject'`: both reads and writes
use the subject model's database connection. **Before deploying this update**,
create the history table on every subject connection and migrate any historical
rows currently kept on another connection. For an intentional central history
store, explicitly set `history.connection = 'model'` to retain the configured
history model's connection; state and history then have no shared transaction
when their connections differ. This option preserves the previous behavior
without promising atomicity across databases.

Effects that write to the same database share the transaction. External effects
(HTTP calls, emails, other databases) need idempotency or an outbox. Dispatch
external work after the enclosing application transaction commits; a successful
inner transition does not prevent an outer transaction from rolling back.

History is optional. Publish and run the migration, then enable it:

```bash
php artisan vendor:publish --tag=state-machine-migrations
php artisan migrate
```

```env
STATE_MACHINE_HISTORY=true
```

Every applied transition is then recorded, and `->history()` returns the trail,
oldest to newest:

```php
$order->stateMachine()->history()->each(function ($row) {
    echo "{$row->from_state} → {$row->to_state} via {$row->transition}";
});
```

Each row stores the subject (morph), the field, `from_state`, `to_state`, the
transition name, the JSON context and the timestamps.

## Multiple machines per model

A model can drive several attributes at once:

```php
public function stateMachines(): array
{
    return [
        'status'         => OrderStatus::class,
        'payment_status' => PaymentStatus::class,
    ];
}

$order->stateMachine('payment_status')->apply('authorize');
```

## Requirements

| Component | Version |
| --------- | ------- |
| PHP | 8.2+ |
| Laravel | 12.x / 13.x |

## Tests

```bash
composer install
composer test
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## Security

Please review the [security policy](SECURITY.md) before reporting a
vulnerability.

## License

The MIT License (MIT). See [LICENSE](LICENSE).
