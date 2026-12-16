# Parity checks

Some changes are correct in every file they touch and still break the application, because another file had to change with them. No error appears and no test fails. Richter compares the two sides for two of these cases.

| Check | Reported as |
|---|---|
| [Payload parity](#payload-parity): a field that only one side still has | A tier 2 [hazard](08-risk-levels.md#hazards), or a finding for a frontend change |
| [Sibling-read parity](#sibling-read-parity): a nullable value read without the fallback that the code beside it uses | A finding |

A finding never changes the risk level or a CI gate.

## Payload parity

| The diff | What richter finds |
|---|---|
| Adds a field to a model's `$fillable` or casts | A resource that exposes every other field of the model, but not this one |
| Removes a key from a resource's `toArray()` | A frontend file that still reads the key from a route that uses the resource |
| Removes a field from `rules()` or an inline `validate()` | A frontend file that still sends the field |
| Stops sending a field from a frontend file | A route that still requires the field. This one is a finding |

```text
  ! resources/js/Pages/Posts/Show.vue references GET /posts/{post} and reads 'published_at', which this diff removes from App\Http\Resources\PostResource (renamed to 'publishedAt'?)
```

The frontend checks need [`frontend.roots`](13-frontend.md) in the config. Inline scripts in Blade views are read without it, but not for the last row of the table.

**Richter stays silent when it cannot read a side in full.** That is the case for:

- a `toArray()` with a conditional, spread or computed key;
- a `rules()` that builds its array in steps, or an inline `validate($rules)` with a variable;
- a rule key with a dot, such as `items.*.name`;
- a frontend file that sends a spread (`{ ...form }`) or `new FormData(el)`.

A wrong result is possible too, because richter compares whole files. A field that moved to another file in the same diff can be reported as no longer sent, and an object that only looks like a payload can count as one.

To silence one field, or a whole class, use `payload_parity.ignore`:

```php
'payload_parity' => [
    'ignore' => [
        'App\Http\Resources\PostResource::published_at',
        'App\Http\Requests\StorePostRequest::subtitle',
        'App\Http\Controllers\PostController::store::subtitle', // an inline validate()
    ],
],
```

`--no-payload-parity` skips the check for one run, and `payload_parity.enabled` turns it off.

## Sibling-read parity

A column can be `null`, and the code beside your change already handles that. Your change reads the column directly:

```text
app/Actions/CreateTask.php: App\Actions\CreateTask::handle reads Order->external_id (bare);
App\Models\Order::resolvedExternalId reads it (fallback). Nullable per its docblock. Check whether this read
needs the same handling.
```

Richter compares each read in a changed method with the reads in the class that declares the property, and in the directories that the diff touches. It uses the version of those files before your change. A `??`, `?:`, `filled()` or truthiness test counts as handling the missing value. An `isset()` or `=== null` does not, because an empty string passes it.

It compares only nullable scalar properties, declared as `?string` or as `@property string|null`.

**The finding names two reads, and either can be the wrong one.** A generated docblock can also say `null` for a column that the database never leaves empty.

To silence a property, add `App\Models\Order::external_id` to `sibling_read_parity.ignore`. `sibling_read_parity.enabled` turns the check off.
