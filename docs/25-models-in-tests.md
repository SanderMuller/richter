# Models in tests

A test often runs model code it never names. It builds a model through a factory, loads a relation, or saves a model that has an event handler. This page says which of those links richter follows.

These links select tests. Links between app code, such as from a method that saves a model to the event handler that runs, also count as callers in the report, so they can raise the impacted count and the risk level. Links from a test, a factory or an import do not.

## Factories

A test that names a factory counts for the model the factory builds. `PaperbackFactory::new()->create()` counts as an import of `Book`, when the factory's `$model` or Laravel's naming says so.

Building the model also runs code. Richter links `Post::factory()` to:

- the members that `definition()` and `configure()` call;
- the factories of the models it creates for its attributes;
- the code that runs when those models are built: casts, boot hooks, mutators, the create and save handlers of their observers, and the package methods that a custom query builder or collection overrides;
- the methods that a package trait calls back, such as `transformAudit()`.

So when one of those changes, a test that imports `Post` is selected. A factory state method is not followed, except where it writes a [pivot class](#pivot-classes).

A change to the factory file itself selects tests too. See [Changes outside `app/`](26-changes-outside-app.md).

## Relations

A model that only relates to the changed model does not run the change, so a relation alone selects nothing. The same holds for a model that a changed policy governs. Through one central model, a single change otherwise selected most of a real suite.

Loading a relation does run some code of the related model: its casts, accessors, mutators and boot hooks, its custom collection and query builder, and the `retrieved` method of its observers. A change to one of those selects the tests of the code that loads the relation. A query on the model itself, such as `Post::find()` or `Post::query()`, counts the same for its casts, accessors, mutators and boot hooks.

A change to the custom collection or query builder counts for the model by the kind of method:

- A package method that the class replaces, such as `get()`, runs on every query or list. A change to it selects every test that imports the model.
- A method that the class adds, such as `wherePublished()`, runs only when called. A change to it selects the tests of the calling code, and tests that [use the name](24-selection-rules.md#tests-that-import-a-class) and import the model or a related one.
- When richter sees no call to the added method from outside the class, the change counts as a change to the whole class.

A change to any other method of the model selects only the code that calls it. A call on the model, a query, a relation or a list of the model counts for its custom query builder and collection: `Post::wherePublished()` and `Post::query()->wherePublished()` both call `PostBuilder::wherePublished()`. When richter cannot see the type of the value, as with an untyped parameter or a Blade view, it misses that call. An [import of the class](24-selection-rules.md#when-every-import-counts) then still counts.

When the report reaches an entry point only through a relation, the tests of that entry point are not selected.

## Model events

A service provider can register a handler on a model:

```php
Post::saved(fn (Post $post) => PostCache::forget($post));
```

A static method of `Post` that registers the handler counts too. The handler runs each time a post is saved. So a change to `PostCache::forget()` selects the tests that import `Post` or build one through a factory. For a handler registered in a loop over model classes, the subclasses of the closure's parameter type count too.

A handler on `Post` does not count for a child such as `Article`, because Eloquent fires the event under the name of `Article`.

### Pivot classes

A many-to-many relation can name a class for its rows, with `->using(Membership::class)` or as the table: `belongsToMany(Member::class, Membership::class)`. A relation that narrows another one counts too, such as `admins()` with `return $this->members()->wherePivot(...)` and a declared return type. Then `$club->members()->attach($member)` saves a `Membership`, and a handler or an observer of `Membership` runs. The test names only `Club` and `Member`.

So a change to such a handler, or another change that counts for every import of `Membership`, also selects each test that writes a row through the relation. The test imports a model on either side, or a model whose factory writes the row:

- `attach()`, `detach()`, `sync()`, `toggle()`, `updateExistingPivot()` and their variants, on any relation;
- `$club->members()->create()`, `save()` and their variants, on that relation;
- `Club::factory()->hasAttached(...)`, `->has(Member::factory())` and `->hasMembers()`;
- a factory state that does one of these, such as `->withOwner()`;
- a factory of another model that builds one of the two this way, such as `Event::factory()` with `'club_id' => Club::factory()->withOwner()`;
- `->pivot->update()`, `->pivot->save()` and `->pivot->delete()`.

A change that also runs when a relation loads its rows, such as one to `Membership::booted()` or its casts, selects each test that imports a model on either side.

A change to another method of `Membership` itself makes the selection not determinable when only such writes reach it, because code such as `$member->pivot->label()` does not show which pivot it uses.

Richter misses a pivot with another name by `->as('membership')`, and a factory of another model that writes the row in an abstract parent factory or through a variable. An action that runs `->pivot->update()` does not count for its own tests.

## Tests that save through other code

A test can save the model through an action and name only the action:

```php
// The action calls $post->saveOrFail().
new PublishPost()->handle($post);
```

Richter links each method that writes a model to the code the write runs: an event handler, an observer method, a boot hook or a package callback. `save()`, `saveOrFail()`, `Post::create()`, `$user->posts()->create()` and `$post->delete()` all count. So does `$club->members()->attach()` when the relation names a [pivot class](#pivot-classes).

Three writes do not count:

- a write on a value whose type richter cannot read;
- a bulk write such as `Post::query()->update()`, because Eloquent fires no event for it;
- a write that fires none on purpose, such as `saveQuietly()`.
