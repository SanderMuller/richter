# Migration, validation and model hazards

These [hazards](08-risk-levels.md#hazards) are about data: what a migration destroys, what a request accepts, and what a model exposes.

## Migrations

A migration is usually a new file, so no code calls it and no test names it. Richter reads what its `up()` does to data that already exists:

| Operation | Examples |
|---|---|
| A column dropped | `dropColumn()`, `dropTimestamps()`, `dropSoftDeletes()`, `dropConstrainedForeignId()` |
| A table dropped | `Schema::drop()`, `Schema::dropIfExists()` |
| A column renamed | `renameColumn()` |
| Existing rows changed | `update`, `upsert`, `delete` and `truncate` on `DB::table()` or a model, a pivot `sync()` or `detach()`, and raw SQL such as `UPDATE` |

Each is tier 2. Inserting rows raises nothing, and neither does a write to a table that the same migration creates. When `up()` starts with a return in `production`, its row changes do not count.

The report names the model that owns the table, and lists the `$fillable`, the casts and the resource keys that still name a dropped or renamed column. **Other code that uses the column is not listed.**

To silence a migration hazard, add `posts.subtitle` or the whole table `posts` to `hazards.ignore`.

**Richter does not see:**

- what `up()` starts elsewhere, such as a job, a command, a service or a parent class;
- an operation on another connection, through `DB::connection()` or `Schema::connection()`;
- SQL that `DB::statement()` gets from a variable or from `DB::raw()`;
- a migration that you delete.

## Validation

A dropped rule lets input through that the rest of the code does not expect. Richter compares the rules of each field and reports a lost constraint as tier 2:

```php
'title' => 'required|string|max:255', // before
'title' => 'required|string',         // after: `max` is gone
```

These rules count: `required`, `confirmed`, `max`, `min`, `size`, `in`, `exists`, `unique`, `mimes`, `image`, `url`, `email` and `uuid`.

Richter reads `rules()` in a form request and inline `validate([...])` calls. A field can use a pipe string, an array of strings, or a [`laravel-fluent-validation`](https://github.com/SanderMuller/laravel-fluent-validation) chain, also in a `RuleSet` or a `schema()` method.

**Richter skips a field or a method that it cannot read in full:**

- a `Rule::` object, a macro or a `when()`;
- rules inside `each()` and `children()`;
- rules that a class inherits from a parent or a trait;
- a `RuleSet` that code changes with `merge()`, `only()` or `modify()`.

Some changes get the wrong answer. Replacing `min` and `max` with `between` reads as a loss. Changing `string|max:10` to `numeric|max:10` raises nothing, although `max` now means another thing.

## Models

| Change | Tier |
|---|---|
| A column leaves `$hidden`, or `$hidden` is deleted | 3 |
| `$fillable` gains a column, or `$guarded` loses one | 2 |
| The cast of an existing column changes | 2 |

When you delete `$hidden` and hide the columns in another way, for example with `$visible`, the report is a tier 2 removed member.

## Queued jobs and public members

A queued job that is already on the queue was serialized with the old constructor. A change to that constructor is therefore tier 2, when the class itself implements `ShouldQueue`.

A removed public or protected member, or a deleted class, is tier 2. A changed parameter list is tier 1. Private members raise nothing.
