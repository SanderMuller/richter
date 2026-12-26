# Tests that name an entry point

An entry point is a way into your app, such as a route, a command, a schedule or an MCP server. A test that names an entry point is [selected](24-selection-rules.md) when that entry point reaches the change.

These count as a name:

- a route name, also in `URL::signedRoute()`, a literal URI, or an Artisan command name;
- a URI with [a variable part](#a-uri-with-a-variable-part), such as `"/posts/{$post->id}"`;
- a method that returns a route, such as `$post->editUrl()` for `route('posts.edit', $this)`, when no other app method has that name;
- a string that equals a route name, in a test that calls `route($page)` with a variable;
- a Livewire component by class, or by string when it follows Livewire's default naming, such as `livewire('admin.dashboard')`;
- an import of the class behind a route, such as a Filament page, when no test names the route or its URI.

A scheduled command counts for the tests that run the command. A test that runs `scramble:export` or `scramble:analyze` counts for every route under Scramble's `api_path`.

When the change is in a middleware of a group, or reaches one, every route of that group counts. So does a test that registers its own route in the group, such as `Route::middleware('web')->get(...)`.

When only a trait, a base class or a helper names the entry point, the tests that [use that file](26-changes-outside-app.md#support-files-under-tests) are selected.

## A URI with a variable part

A test can build the URI from literals and variables, in a string, with a dot or with `sprintf()`. Richter ignores the host and the query, and matches the rest with the routes. A variable part fits each route parameter.

It can also stand for literal text of the route. `"/api/{$path}"` in a helper method counts for `/api/posts` when a string in the test, or in a support file it uses, starts with `posts` or has `/posts`. When no route fits that way, the URI counts for every route it can mean. An ID that fills a segment, such as `{$post->id}`, `{$postId}` or `%d`, never stands for literal text.

`implode('/', ['posts', $id])` and `url('/posts', [$id])` build a URI too. A constant, a property or a variable of the test counts as its text when it has one literal value. Richter does not read a URI that starts with a constant of another class and no slash. It takes a route parameter as one segment, also when `->where('path', '.*')` lets it hold more.

A route name with a variable part, such as `route("posts.{$action}")`, follows the same rules, with the parts between its dots in place of the segments.

The report does not use these tests, except for a string that starts with `/` and differs from the route only in its parameters, such as `"/posts/{$post->id}"`. It can still show another route as unreferenced.

## MCP servers

`Mcp::web('/mcp', OrderServer::class)` gives two entry points: the server and its route. A test that calls `OrderServer::tool(FindOrderTool::class)` names the first, and a test that posts to `/mcp` names the second. `Mcp::local()` gives the server alone.

On a `final` class, an edit to a `laravel/mcp` attribute such as `#[Description]`, or to the server's `$tools`, `$resources` or `$prompts` list, reaches the server too. Without `final`, a subclass can inherit the edit, so the selection is not determinable.
