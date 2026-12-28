# Coverage beyond Laravel Brain

[Laravel Brain](https://github.com/laramint/laravel-brain) follows the code from each route. Code that no route leads to directly, such as a job, a Livewire component or a class picked from a config file, then seems to have no callers. Richter reads the source files as well, and adds those links.

This page lists what richter follows, and [what it misses](#known-limits).

## What richter follows

### Calls

| Link | Example |
|---|---|
| Static calls, and calls on the class itself | `Foo::bar()`, `$this->publish()` |
| Calls on a value with a known type | `$post->archive()`, where a parameter, property, docblock, relation or `new` says that `$post` is a `Post` |
| Inherited and trait methods | `Status::sorted()`, where a trait of `Status` has `sorted()` |
| Overrides | A call on an interface method also reaches the classes that implement it |
| Object construction | `new SomeClass()` |
| Facades of your own | `Reports::generate()`, to the class behind the facade |
| Constants and enum cases | A changed constant reaches the methods that read it. A removed enum case reaches the readers of every case, unless [no code can read it now](24-selection-rules.md#a-removed-or-renamed-enum-case) |

### Classes that Laravel picks for you

| Link | Example |
|---|---|
| Jobs and events | `PublishPost::dispatch()`. See [Dispatches richter cannot follow](27-unfollowable-dispatches.md) |
| Container bindings | An interface bound to a class |
| Class registries in config | `config("calculators.{$id}")`, to the classes in `config/calculators.php` |
| Form requests | A controller action with a `StorePostRequest` parameter |
| Policies | `$this->authorize('update', $post)`, `Gate::allows()`, `$user->can(PostPolicy::UPDATE, $post)`, `@can` in Blade, and `can:update,post` on a route. See [Ability checks](#ability-checks-without-a-known-model) |
| Validation rules, API resources and casts | `casts()` with `Markdown::class` |
| A model's custom collection and query builder | `#[CollectedBy(PostCollection::class)]`, `$builder` |
| Old route actions | `'PostController@show'` |
| MCP servers | `Mcp::web()`, to the `handle()` of each tool, resource and prompt |

### Models

| Link | Example |
|---|---|
| Relations that the code walks or eager-loads | `$post->author->name`, `with('comments.author')` |
| Query scopes on a relation | `$post->comments()->published()` |
| Code that runs when a model is saved or deleted | Boot hooks, observers and event handlers. See [Models in tests](25-models-in-tests.md) |
| Route model binding | `show(Post $post)`, to `getRouteKeyName()` of `Post` |

### Views and frontend

| Link | Example |
|---|---|
| Views that code renders | `view('posts.show')`, `Route::view()`, `Fortify::loginView()`, or the `$view` property of a Filament page |
| Includes and Livewire components in a view | `@include`, `<livewire:post-comments>` |
| Class components in a view | `<x-alert>`, to `App\View\Components\Alert` |
| App classes that a view uses | `Status::cases()`, `new Invoice($order)`, `app(Printer::class)`, `@inject` |
| Frontend calls to a route | Off by default. See [Frontend changes](13-frontend.md) |

## Known limits

Richter does not guess. Where the code does not say which class it uses, richter adds no link, and the report shows fewer entry points than there are.

**So a short report is not proof that a change is safe.** A changed file that richter cannot place reads `UNRESOLVED`. A changed class that it can place, but that reaches nothing, reads `medium` unless a test imports it.

### Values without a type

A call on an untyped parameter, a `mixed` value or an untyped property adds no link. A type or a docblock solves it.

For a relation such as `$post->author`, richter also stops when `$post` gets its value inside an `if`, a loop or a `try`.

### Classes that only static calls use

Richter reads the methods that the static calls name, not the rest of the class. Set [`second_hop`](17-configuration.md) to `'class'` to read it all.

### Facades that pick a class at runtime

A `getFacadeAccessor()` with two possible classes, or a container key that two providers bind, adds no link.

### Service providers that configure something else

A `RateLimiter::for('login', …)` decides what your login route does, but nothing in the source connects the two. A change to such a provider reaches no entry point, and reads `medium` even when you have tests for the limit. `richter:affected-tests` [asks for the full suite](23-full-suite-runs.md#service-providers).

### Ability checks without a known model

A check such as `@can('update', $post)` in a view does not say which model `$post` holds. Richter then links the check to every policy with an `update()` method. `richter:affected-tests` can select more tests than the change needs, and a report shows these links [as context](05-detect-changes.md#entry-surfaces-reached-only-by-association). In a class, a type on the parameter or property makes the link exact.

Richter does not find:

- a check where richter knows neither the ability nor the model, as in `@can($ability, $post)`;
- in a view or a route closure, a short name such as `Ability::Update`, or `policy($post)->update()`;
- a check in a function outside a class, or in a channel closure;
- a check that a package runs, such as Filament or Nova for a resource;
- older code that already asks for the ability that you add to a policy.

A `can` middleware comes from the router, so only for the application that runs the command. A group that a controller's constructor names is not read.

### Classes that a provider gives to a package

A provider can hand an app class to Laravel or a package: `Fortify::createUsersUsing(CreateNewUser::class)` or `Request::mixin(new RequestMacros())`. Richter does not see where that code runs the class.

So `richter:affected-tests` [asks for the full suite](23-full-suite-runs.md#reasons-about-a-changed-file) when you change that class, its parent, or code that it calls. A route or a command that reaches the change clears this. A test that imports the class does not.

Models, commands, Livewire components, Filament and Nova resources, and bindings of your own classes or interfaces do not count.

Richter does not find a class that the provider:

- stores in a variable first;
- gives to an object of your own class, as in `app(Registry::class)->add(new Label())`;
- builds in the closure of such a binding, as in `singleton(Shelf::class, fn () => new Shelf(new Label()))`.

### Scheduled tasks in a console Kernel

Richter knows the schedule from `routes/console.php`. From an old `app/Console/Kernel.php` it knows only the commands, so a changed cron time reaches no entry point.

### MCP servers that build their lists in code

Richter reads a list of tools, resources or prompts when each item is written as `FindOrderTool::class`. A spread, a string or a `boot()` override leaves the list unread. A route in another file than `routes/ai.php`, or one with a computed URL, is not read.

### Route files

Richter compares the guards of a route, not who can reach it. It misses two cases:

- one of two identical route registrations loses its guard;
- one route file loses a guard while another gains the same one. That reads as a move.

### Migrations

Richter reads what a migration [drops, renames or overwrites](31-data-hazards.md#migrations). A column that you add and forget in the model raises nothing. The same holds for a squashed schema dump. A model outside `app/Models` is not connected to its table.

### Filament and Nova

Richter knows resources, pages and widgets. It does not know separate table actions, bulk actions or Nova fields.
