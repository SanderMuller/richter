# Which tests are selected

A test is selected when richter sees a link from the test to the change. This page gives the rules for each kind of link, and [what they miss](#what-is-not-selected).

| A test that | Is selected |
|---|---|
| names an entry point that reaches the change | yes |
| imports the changed class, or a class that calls the change, and uses a member that changed or reaches the change | yes |
| imports such a class and uses no such member | no |
| imports a class that extends such a class | by the same rule |
| calls a changed method by a name only that method has | yes |
| imports a class that the change calls | [no](#a-class-the-change-calls) |

## Tests that name an entry point

An entry point is a way into your app, such as a route, a command, a schedule or an MCP server. These count as a name:

- a route name, a literal URI, or an Artisan command name;
- a URI with [a variable part](#a-uri-with-a-variable-part), such as `"/posts/{$post->id}"`;
- a method that returns a route, such as `$post->editUrl()` for `route('posts.edit', $this)`, when no other app method has that name;
- a string that equals a route name, in a test that calls `route($page)` with a variable;
- a Livewire component by class, or by string when it follows Livewire's default naming, such as `livewire('admin.dashboard')`;
- an import of the class behind a route, such as a Filament page, when no test names the route or its URI.

A scheduled command counts for the tests that run the command. A test that runs `scramble:export` or `scramble:analyze` counts for every route under Scramble's `api_path`.

When the change is in a middleware of a group, or reaches one, every route of that group counts. So does a test that registers its own route in the group, such as `Route::middleware('web')->get(...)`.

When only a trait, a base class or a helper names the entry point, the tests that [use that file](26-changes-outside-app.md#support-files-under-tests) are selected.

### A URI with a variable part

A test can build the URI from literals and variables, in a string, with a dot or with `sprintf()`. Richter ignores the host and the query, and matches the rest with the routes. A variable part fits each route parameter.

It can also stand for literal text of the route. `"/api/{$path}"` in a helper method counts for `/api/posts` when a string in the test, or in a support file it uses, starts with `posts` or has `/posts`. When no route fits that way, the URI counts for every route it can mean. An ID that fills a segment, such as `{$post->id}`, `{$postId}` or `%d`, never stands for literal text.

A constant, a property or a variable of the test counts as its text when it has one literal value. Richter does not read a URI that `implode()` or `url('/posts', [$id])` builds, or one that starts with a constant of another class and no slash. It takes a route parameter as one segment, also when `->where('path', '.*')` lets it hold more.

The report does not use these tests, except for a string that starts with `/` and differs from the route only in its parameters, such as `"/posts/{$post->id}"`. It can still show another route as unreferenced.

### MCP servers

`Mcp::web('/mcp', OrderServer::class)` gives two entry points: the server and its route. A test that calls `OrderServer::tool(FindOrderTool::class)` names the first, and a test that posts to `/mcp` names the second. `Mcp::local()` gives the server alone.

On a `final` class, an edit to a `laravel/mcp` attribute such as `#[Description]`, or to the server's `$tools`, `$resources` or `$prompts` list, reaches the server too. Without `final`, a subclass can inherit the edit, so the selection is not determinable.

## Tests that import a class

A test counts for a class when it imports the class, names [a factory that builds it](25-models-in-tests.md#factories), or uses a support file under `tests/` that does either. When richter cannot list the tests that use a support file, the imports in it select nothing, and the run stays determinable.

Richter looks at each changed class, at each class that calls the change in up to six steps, and at each class that extends one of those. A child runs the members it inherits: a test of `Article`, which extends `Post`, runs `Post::booted()` and names only `Article`.

Code that builds an object with `new` counts as a caller of the methods that a package runs on the object: `handle()`, `__invoke()` and each method that a package type declares. So a change to `CheckStock::handle()` selects the tests of the code that calls `->through([new CheckStock()])`. When some code builds the object with `new`, richter does not see other code that names only the class, such as `->through([CheckStock::class])` or `app(CheckStock::class)`.

The test must also use a member that changed or reaches the change. It does when the name stands in the test, or in a support file it uses: as a call, a property, a string, even in a comment, but not as a variable. A dynamic call such as `$digest->{$method}()` counts for every name.

A reached method of another class counts too, when only that class has a method of that name. The test can get that object from a relation.

### When every import counts

Some members run while the test never names them. Every import of the class then counts:

- the member is not a public method, or it is a constant, a property or an enum case;
- PHP, Laravel or a package calls it: a type from outside the app declares it, it has an attribute, or it has a name such as `boot()` or `handle()`;
- it is a relation, an accessor or a model event handler;
- the class is a controller, or is built on a type from outside the app other than an Eloquent model;
- the diff adds the class, or removes a method from it;
- a view or untyped app code uses the name, such as `$post->summary()` in Blade, and richter cannot see which method it calls;
- the class cannot be loaded, or something other than its members links it to the change, such as an observer.

Every import also counts when the selection is not determinable, because richter then does not know every way to the change.

### A removed or renamed enum case

When the diff removes `Status::Closed` and changes its readers, the tests of the other cases are not selected.

Richter selects the tests behind every case when code can still ask for the old one: through `Status::cases()`, a `Status` type or the old value `'closed'`, for example. It does not see `$status::cases()`.

### A class the change calls

A test that imports a class the change calls is not selected. That class did not change, and the test never runs the code that did.

Richter used to include this direction. On four real diffs it selected 97% to 99% of the suite.

For a controller change the callers are routes, not classes. So the tests come from the entry points, and few come from an import.

## Tests that call a changed method

A test can hold an object of a changed class and never import the class: a factory builds a subclass, a relation loads the model, or a helper returns it. A test that calls the changed method by name is then selected, when the name can mean one method only:

- no class outside the family of the changed class has a member of that name. The family is its parents, children, interfaces and traits;
- no parent, interface or trait from outside the app declares it, as with `toArray()` on a model;
- the call is not on `$this`, `self::`, `static::` or `parent::`, which name the test case.

Richter reads these calls in the test file itself, not in the support files it uses. A removed method counts, because a test that still calls it breaks. An added method does not, because only a changed test can call it.

## What is not selected

A determined selection can still miss a test that gives no name to match:

- A package finds a method by its name, with no type that declares the method. Richter knows two such names on an object that app code builds: `handle()` and `__invoke()`.
- The entry point or the class is more than six calls away from the change.
- A test loads a child model through its parent, and something else already reaches the child. See [Classes the framework builds](23-full-suite-runs.md#classes-the-framework-builds).
- A test reaches a model only through a relation, and [the change is in another method of that model](25-models-in-tests.md#relations).
- A test builds a URI without a literal segment, such as `"/{$path}"`, or a route name, such as `route("posts.{$action}")`.

An entry point that no test names selects nothing. The report prints how many there are, and `unreferencedEntryPoints` holds the count.
