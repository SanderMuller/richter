# Dispatches richter cannot follow

`dispatch($job)` hides which job runs when richter cannot see what `$job` holds. A test that reaches your change through that job would then be missing. So the selection is not determinable when the app has such a dispatch and a job can lead to the change.

The same goes for `$bus->dispatch($job)` on a typed bus, `Queue::push($job)` and `Queue::later(60, $job)`.

The reason names each dispatch as `file:line (Class::method)`:

```text
the graph contains job dispatches that could not be followed:
app/Jobs/Fanout.php:88 (App\Jobs\Fanout::handle), app/Services/Importer.php:12 (App\Services\Importer::run)
```

The reason names at most 15. `unresolvedDispatchSites` in the [JSON document](12-affected-tests.md#the-json-document) has them all. The `richter://graph/stats` [MCP resource](14-mcp-server.md) lists every one in the project, whatever the diff.

## What to change

**Name the job in the dispatch.** Richter follows `SendInvoice::dispatch($order)` and `dispatch(new SendInvoice($order))`.

**Declare the return type of a factory method.** PHP enforces the type, so richter can trust it:

```php
public static function forOrder(Order $order): SendInvoice   // was: no return type
{
    return new SendInvoice($order);
}

dispatch(SendInvoice::forOrder($order));   // now followed
```

The type must be one class of your app, nullable or not. A union, `ShouldQueue` or another vendor type does not help. With a base class as the type, richter reads the `return` statements, or else links every job under that class.

No option marks a dispatch as harmless. A wrong mark would drop tests, and nothing would say so. A project that needs a dynamic dispatch keeps running its full suite when a job can lead to the change.

## Shapes richter follows

| Shape | Example |
|---|---|
| A job built in the same method, or in the same closure | `$job = new SendInvoice($order);` then `dispatch($job);` |
| A queue setting on the job | `dispatch($job->delay(5))`, `dispatch((new SendInvoice($order))->onQueue('low'))` |
| A list filled in the same method | `$chain[] = new FirstJob();` then `Bus::chain($chain)->dispatch();`, also after a test such as `if ($chain === [])`, `empty($chain)` or `count($chain)` |
| A mapped collection | `Bus::batch($orders->map(fn ($order) => new SendInvoice($order))->all())` |
| A parameter that every caller fills with named jobs | `$this->configureBatch([new SendInvoice($order)])`, for a private or protected method |
| A factory method with a declared type | `dispatch(SendInvoice::forOrder($order))`, `dispatch(ExportType::Csv->job())` |
| A closure | `dispatch(function () { … })`, also wrapped in `CallQueuedClosure::create()` |
| A string, which is an event and no job | `$this->dispatch('order-saved')` or `$this->dispatch("saved.{$field}")` in a Livewire component |

## What breaks a shape

Richter follows a shape only when it can prove what the variable holds. These are the usual causes when a dispatch is still listed:

- **The variable is written twice** in the method, closures included, or written inside an `if` or a loop. Appends to a list inside an `if` are fine.
- **The method uses the list or collection for anything else**, such as `$jobs->push($other)`, `array_push()`, `$chain[0] = …` or a pass to a helper.
- **The list comes from outside**, through `use ($chain)`, a spread such as `[...$others]`, or a public method's parameter.
- **The mapped closure does more than return one `new` job**, or a call after `map()` can change the items, such as `pluck()`, `flatMap()` or `toArray()`.
- **The job declares the queue method itself**, such as its own `delay()`, or the call is `chain()`, which adds jobs.
- **An event name comes from elsewhere**: `static::EVENT`, `parent::EVENT`, or a constant of a class or interface that richter cannot load. `self::EVENT`, `OtherComponent::EVENT` and a constant on an interface work.
- **The method reaches its variables by name**, with `compact()`, `extract()` or `$$name`.

## What richter misses

These shapes hide a job, and richter does not list them:

- A class of your own with a `map()` and an `all()` that do not work like those of a collection. Richter reads the method names, not the type.
- A method that replaces the job by reference, before a dispatch or in a factory method. In `$this->swap($job); return $job;`, richter links the job that `$job` held before.
- A job in a variable that goes through a bus or a queue whose type the class does not state: an untyped `$bus`, `app('queue')`, or a property of a parent class. Give the parameter or the property its type.
