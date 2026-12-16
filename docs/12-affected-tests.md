# Affected-test selection

`richter:affected-tests` turns the diff's reach into a test selection.

```bash
php artisan richter:affected-tests                        # human-readable selection
php artisan richter:affected-tests --base=origin/develop
php artisan richter:affected-tests --head=HEAD            # select against the committed tree
php artisan richter:affected-tests --json                 # {base, determinable, reasons, tests, testsTotal, testsShare, testsExcluded, frontendTests, unreferencedEntryPoints, unresolvedDispatchSites, unreadFiles}
php artisan richter:affected-tests --explain=tests/Feature/PostTest.php  # why is this file in, or out?
php artisan richter:affected-tests --diff-path=app        # select from the changes under app/ only
php artisan test $(php artisan richter:affected-tests --plain)   # simple form: coarse but safe
```

It selects the test files that reference any entry point the diff reaches, plus the tests that import a changed class or a class that reaches the change and use a member that changed or reaches it, plus the tests that call a changed method by a name only that method has, plus any test file the diff itself touched. That last one needs no graph reasoning and gets none, since `tests/` is outside every tree the analysis reads. It diffs the same way [`detect-changes`](05-detect-changes.md#which-diff-is-analysed) does, so staged and unstaged edits are included. Selection is reference-based recall, not proof of coverage.

## The exit-code contract

It fails safe, and the exit code is the contract:

| Exit | Meaning |
|---|---|
| `0` | Selection determined (possibly empty). |
| `2` | **Not determinable: run the full suite.** The tests the run did name are still printed, under a heading that calls them a floor rather than the selection, and `--plain` stdout stays empty so a shell fallback still runs everything. Any UNRESOLVED file, low-confidence seed, an unparseable app file, an unfollowable dispatch *that a possible dispatch target in the change's reach could hide*, an uncheckable entry point, [a changed file no analysis reads](#changed-files-no-analysis-reads), an [MCP server richter only half read](#mcp-servers), an untracked relevant file `git diff` cannot see, or a [`--diff-path`](#limiting-the-diff-to-some-paths) that names no file or directory trips this. The reasons are printed (text), carried in `reasons` (JSON), or written to stderr as one `! <reason>` line each (`--plain`), so a wrapper can show why the full suite runs without a second call. An unfollowable dispatch names each site as `file:line (Dispatcher::method)` so it can be restructured rather than only lived with, though [some shapes cannot be](#unfollowable-dispatches); a low-confidence seed names each member it could not pin as `file (Class::member, kind)`, and the kind is the part that says what to do: a `property` or a `class declaration` has no member node by design, so the verdict is right and there is nothing to restructure. |
| `1` | Usage or unexpected error. |

The simple form only ever errs toward running more: both an undetermined selection and a determined-but-empty one leave `$(…)` empty, and an argument-less runner executes the full suite.

To also skip the run when the selection is determined and empty, branch on the exit code:

```bash
tests=$(php artisan richter:affected-tests --plain); status=$?
if [ "$status" -eq 0 ] && [ -z "$tests" ]; then echo "No affected tests."
elif [ "$status" -eq 0 ]; then php artisan test $tests
else php artisan test; fi   # exit 2: not determinable, run the full suite
```

## How tests are selected

The command inverts the test-reference index into a selection: the test files that reference any entry point the diff reaches, plus the tests that import a changed class, or a class that **reaches** the change, and [use a member that changed or reaches it](#a-class-counts-for-the-tests-that-use-the-change) (a unit test of an intermediate caller never touches an entry point). That axis runs upward only, and [not downward](#why-the-import-axis-runs-one-way). A test naming a Livewire component by string (`Livewire::test('admin.dashboard')`, the `livewire()` helper) counts as referencing `App\Livewire\Admin\Dashboard` via the default naming convention.

A `schedule::` entry resolves through the command it runs, and a route matched by neither its name nor a literal URI resolves through the class handling it, so a test importing a Livewire component or a Filament page selects the route driven by it.

A test can drive a route through an app method that returns its URL, such as `$post->editUrl()` returning `route('posts.edit', $this)`. A method counts when it returns `route()`, `Uri::route()`, `URL::route()` or a signed route with a literal name. A test that calls it by name references that route, the same as a test that names the route. The match is by method name alone, so a name that any other app method also declares is not used: a shared name such as `url()` would match calls that have nothing to do with the route.

Two other ways of naming a class count as an import:

- A test that names a model factory class counts for the model the factory builds, as Laravel resolves it: the factory's `$model` property (a parent factory's included) or the model-name resolver. So `PaperbackFactory::new()->create()` counts as an import of `Book`, although the test never names `Book`. The test is selected when it also [uses the change](#a-class-counts-for-the-tests-that-use-the-change).
- A support file under `tests/` that imports the class, or names such a factory, stands for the tests that use it. A trait that builds the test data counts as an import for each test that `use`s it, under the same condition. These are the same tests that an entry point named only in a support file selects. A support file whose users cannot be listed, such as a trait a Pest `uses()->in()` call binds, adds nothing and blocks nothing: imports are a weak signal.

A base test class that imports a class and uses a member that changed or reaches the change therefore selects every test that extends it. That makes the selection larger, never smaller.

A test can also hold an instance of a changed class without importing the class: a factory builds a subclass (`DraftPost::factory()->create()`), a relation loads the model, or a helper of the test returns it. A test that calls a changed method by name on such an instance runs the change, so it is selected too. The match is by method name alone, so a name counts only when it can mean one method:

- Every class in the graph with a member of that name is the changed class or a class in its family: one that extends or implements it, that it extends or implements, that uses it as a trait, or that it uses as a trait.
- No parent, interface or trait from outside the app declares the name. A method that overrides a framework method, such as `toArray()` on a model, is not used, because a test calls it on every model.
- A call on `$this`, `self::`, `static::` or `parent::` does not count. In a test file these name the test case, not an app class.

A method the diff added is not matched: a test that exists before the diff cannot call it, and a test the diff changed is selected anyway. A removed method is matched, because a test that still calls it breaks. The axis reads test files only; a call in a support file under `tests/` is not followed to the tests that use it. The match can select a test that calls the name on an object that is not in the changed class's family. That error makes the selection larger, never smaller.

A test that calls `route($page)` takes the name from a variable, usually a data provider. In such a file, every string literal that equals a registered route name references that route.

A test that runs `scramble:export` or `scramble:analyze` reads every route under Scramble's `api_path` (`api` by default). It is selected for a change that reaches one of those routes, but it does not count as a reference in the report.

### MCP servers

A `laravel/mcp` server is an entry surface. `Mcp::web('/mcp', OrderServer::class)` gives the change two entry points: `mcp::App\Mcp\Servers\OrderServer` and `route::POST::/mcp`. A test that names the server class, as the package's helper does in `OrderServer::tool(FindOrderTool::class)`, references the first. A test that posts to the URL references the second. `Mcp::local()` gives the server node alone.

An edit to a `laravel/mcp` attribute such as `#[Description]` or `#[Name]` on a tool, resource or prompt counts as a change to its `handle()`, so it reaches the server and the route too. This holds when the class is `final`, declares `handle()` itself, and nothing else in its declaration changed. `laravel/mcp` reads these attributes up the parent chain, so an edit on a base class stays a class-level change.

A change to the `$tools`, `$resources` or `$prompts` list of a `final` server reaches the server and its route, so the tests that name the server or post to the route are selected. So does a change to the server's own `laravel/mcp` attributes, such as `#[Version]` or `#[Instructions]`, when nothing else in its declaration changed. On a server that is not `final`, a subclass can inherit the list or the attributes, so the change stays a class-level change.

The selection is not determinable when the change reaches a server whose URL richter could not read, because a test that posts to it cannot be matched. It is also not determinable when a server's tools could not be read and the change is, or is called by, a class that can be one. [Coverage](16-coverage.md#known-limits) says which registrations and lists are read.

Only conventionally-named `*Test.php` files are selected; helpers and fixtures under `tests/` never end up as runner arguments, and an entry point that no test names, but a support trait or base class does, selects each test that uses that support file: a test class that `use`s the trait, extends the base class or imports the class (a browser test's page object), directly or through another support file, or a Pest file that names it in `uses()`. Selection is reference-based recall, not proof of coverage: reached entry points nothing references contribute nothing, and the report says how many those are.

A file of helper functions selects each test that calls one of its functions, directly or through another helper or support class. The helper can also hold imports, upper-case constants and a `require_once __DIR__ . '/Other.php'` of a sibling that only declares functions, classes and constants. A test that reads one of the helper's constants counts as a user, and so does a file that includes the helper.

When the helper's includes change, a test that reads a constant or calls a function of the sibling counts too. A new file's includes count as a change only for files that no other test loads. A new file still makes the selection not determinable when an included file runs code on load, or declares a function or constant that another file declares too. When a Pest `uses()->in()` call applies it to a directory, or a file that is no test and declares nothing, such as a Pest dataset, calls the helper, the selection is not determinable.

An include by `base_path('<path>')` is followed only to a file that returns an anonymous class and does nothing else, such as a migration a test loads to run it. The class may extend Laravel's `Migration` but no other class, and may use no trait, because either could add a constructor. That file puts no name into the test process, so it reaches no other test. Any other include whose path is not `__DIR__ . '<path>'` keeps the selection not determinable when the file's includes change.

The reason names the file that stopped the mapping. A file with top-level code, such as a script a test starts in a child process, a data file or a Pest dataset, stops it unless a config key below lists it. The file can run in the test process, in a child process, through a directory loader or for every test, and a scan of `tests/` cannot list all of those.

Two config keys let you state where such code runs. `tests.subprocess_scripts` lists scripts a test starts as a separate PHP process. A listed script's users are the files that name its file name, so list one only when every starter names it. A script that an entry lists by its full path and that no file names, such as a script you run by hand, reaches no test. A script that only a wildcard entry matches and that no file names still makes the selection not determinable.

`tests.harmless_top_level_paths` lists support files whose top-level code, such as a `define()`, reaches only the tests that load the file or use what it declares. Any file that names a listed file's file name counts as a loader of it. The key does not apply to a file Pest loads for every test: `tests/Pest.php`, `tests/Helpers.php`, `tests/Helpers/`, a `Datasets/` directory, a file `tests/Pest.php` includes, or one with a Pest `uses()->in()` call.

```php
'tests' => [
    'subprocess_scripts' => ['tests/Support/*-worker.php'],
    'harmless_top_level_paths' => ['tests/Support/DatabaseSupport.php'],
],
```

A changed class with `#[TypeScript]` that no PHP outside `tests/` names has no graph node, but it does not block determination. The tests that name it, the tests that use a support file that names it, and the tests that run `typescript:transform` are selected. Any other mention of the class, even in a comment, keeps it UNRESOLVED. So does a support file whose users cannot be listed, and application code that runs `typescript:transform`.

## A class counts for the tests that use the change

A class can have many methods, and a diff often changes one of them, or changes code that one of them calls. Most tests that import such a class never run that method. So a test that imports a changed class, or a caller of the change, is selected only when it also uses a member of that class that changed or reaches the change.

A test uses a member when it writes the name anywhere except as a variable (a call, a property read, a string, a comment), or uses a support file under `tests/` that does. When a support file holds the name and its users cannot be listed, every test that imports the class counts. A class that takes members from a changed trait or parent is read as a changed class.

The same rule holds for each class that extends a changed class or a caller, at any depth, because a child runs the members it inherits. A test that builds an `Article`, which extends `Post`, runs `Post::booted()` and names only `Article`. A handler that another class registers with `Post::saved(...)` does not count for a child, because Eloquent fires the event under the name of `Article`.

```php
// Post::summary() changed, and only Digest::build() calls it.
new Post()->summary();   // selected
new Post()->slug();      // not selected by this import
new Digest()->build();   // selected
new Digest()->title();   // not selected by this import
```

Every import of the class still counts when a member that changed or reaches the change can run without its name:

- The member is not a public method, or is a constant, a property or an enum case.
- PHP or a package calls it: a type outside the app declares it (`JsonSerializable` included), it has an attribute, or it has a name that Laravel calls by convention, such as `boot()`, `handle()`, an accessor or a model event.
- It is a relation, which an eager load and a factory also run.
- The class name ends in `Controller`, or the class is built on a type outside the app other than an Eloquent model.
- The class itself is linked to the change, such as a model whose observer calls it.
- The class cannot be loaded, or is in the selection only because it names a changed file that richter does not read.
- A view or a method of the application uses its name, and the graph shows no call from there to a method of that name, such as `$post->summary()` in a Blade view or on an untyped variable. The check goes by name alone. So for a class that only calls the change, richter checks just the names that one class has, and just the calls on a value. For a changed class it checks every name, and also static calls and quoted words.

Every import of a changed class also counts when the diff does more to the class than change or add methods: it removes a method, changes a constant or a property, or adds the class.

Every import counts as well when the selection is not determinable. Richter then does not know every way to the change, so it cannot say that a test misses it.

A test that calls a method by a dynamic name (`$digest->{$method}()`) counts too. So does a test that imports one of the classes and calls a reached method of another class, when only that class has a method of that name: it can get the object from a relation. A test that runs the change in a way that shows none of these names is not selected by its import. For example, a package can look for a method of a model by name, with no type that declares it.

## Why the import axis runs one way

The axis selects tests importing a changed class, or a class that **reaches** the change, when they [use the change](#a-class-counts-for-the-tests-that-use-the-change). It does not select tests importing a class the change **calls**. The two look symmetric and are not.

A class that calls the changed code runs it. A test of that caller exercises the change even though it references no entry point, which is the whole reason this axis exists beside the entry-point one.

A class the change calls did not change. A test importing it exercises that class, and never touches the code the diff touched. Selecting it adds a test that cannot fail because of this change.

The downstream direction used to be included. It pulled in the change's dependency closure to a depth of six, which measured **97-99% of the entire suite** on four real diffs of different shapes — a controller, two enums, and a helper. Nothing replaced it, because every case it could have protected already belongs somewhere:

| A test that… | Selected by |
|---|---|
| imports the changed class, and uses a member that changed | the changed-class half of this axis |
| imports the changed class, and uses no member that changed | nothing, on purpose |
| imports a class that calls the change, and uses a member that does | the caller half of this axis |
| imports a class that calls the change, and uses no member that does | nothing, on purpose |
| imports a class that extends one of those | the same half, with the same rule |
| drives an endpoint reaching the change | the entry-point axis |
| calls a changed method by a name only it has | the [method-name axis](#how-tests-are-selected) |
| imports a class the change calls | nothing, on purpose |

The caller half skips three kinds of edge: `model-relationship`, `model-to-policy` and `relation-to-model`. A model that only relates to the changed model, or that a changed policy governs, does not run the change. Through the related models of one central model, a single change otherwise selected most of a real suite.

Loading a relation does run some of the related model's code: its casts, accessors and mutators, boot hooks and the `retrieved` method of its observers. Those are linked to each relation method that loads the model, so a change to a cast class or an accessor still selects the code, and the tests, that load the relation. A change to any other model method selects only the code that calls it, on both axes. A call the tracers cannot type, such as one on an untyped parameter or in a Blade view, is then not selected through the relation.

The caller half walks up to six hops, like the report. A hop that only says where code lives does not count: a method to its class, a class's method to the trait or parent that runs it, and a model's casts to a cast class. An entry point that the report reaches within six hops only through a relation is not selected, even when a longer path without the relation exists.

A middleware that a middleware group runs is connected to no route in the graph. When the change is in such a middleware, or the caller half reaches one, every route of the group is selected over, because a test of any of them runs the middleware. The routes come from the graph and, when the analysed project is the running application, from its registered route table. A test that registers its own route in the group, such as `Route::middleware('web')->get('_test/headers', …)`, is selected too. This does not change the report or the risk level.

A test that builds a model through its factory runs the factory's code, and that code is not in `app/`. The caller half follows `factory` links from `X::factory` to what the factory runs: the members its `definition()` and `configure()` call, the factories of the models it creates for its attributes, and the code that runs when those models are built: casts, boot hooks, mutators, the create and save handlers of their observers, and the methods a booted package trait calls back, such as `transformAudit()`. A test that imports `X` is then selected. A state method is not followed. These links do not count toward the impacted number or the risk level.

A model event handler that another class registers, such as `Post::saved(...)` in a service provider's `boot()`, runs each time the model is saved. The caller half follows `model-event` links from the code the handler calls to the model, to its factory node, and, for a handler registered in a loop over model classes, to the subclasses of the closure's parameter type. A test that imports `Post`, or builds one through a factory, is then selected. The [coverage page](16-coverage.md) lists what counts as a registration.

A test can also save the model through an action and name only the action. The caller half follows `model-write` links from a handler, an observer method, a boot hook or a package callback to each method that writes the model: `$post->saveOrFail()`, `Post::create()`, `$user->posts()->create()`, `$post->delete()`. The value must have a type that richter can read, and a bulk write (`Post::query()->update()`) is left out, because Eloquent fires no event for it. So is a write that fires none, such as `saveQuietly()`.

One consequence worth naming: for a controller change, the callers are `route::` nodes rather than app classes, so this axis contributes nothing and the entry-point axis carries the selection alone. That is correct, and it is why a controller diff selects so few tests by import.

## Classes the framework builds

Laravel and packages run some app code that no app code calls. A query on a parent model returns child models, and a package builds an action that a provider registers by class name, such as `Fortify::createUsersUsing(CreateNewUser::class)`. No edge leads to that code, so richter cannot find the tests that run it.

So a changed class makes the selection not determinable when all three are true:

- the class, or an app class it extends, extends, implements or uses a type from outside the app;
- the change in this file reaches no entry point, tested or not, and no test imports a class it reaches and uses a member that is on the way. A test that only names a factory or uses a support file does not count;
- no app code outside the class builds it, with `new` or with a static call to a method the class declares, such as a named constructor.

The reason names each such file. Any reach lifts it, because code that is reached and untested runs in no test. So a child model with its own unit test is selected through that test only, and a test that loads it through its parent is still missed. A class with no type from outside the app, such as a plain service, is not checked: code that nothing reaches there is taken as unused, and the selection stays determinable.

## Unfollowable dispatches

A dispatch whose target cannot be seen statically (a variable or a factory call) hides a
`dispatcher → job::handle` edge, so it makes the selection undeterminable whenever a possible dispatch
target sits in the change's reach. The reason names every such site as
`file:line (Dispatcher::method)`:

```text
the graph contains job dispatches that could not be followed:
app/Jobs/Fanout.php:88 (App\Jobs\Fanout::handle), app/Services/Importer.php:12 (App\Services\Importer::run)
```

The site is the dispatch statement, so two opaque items of one `Bus::chain([...])` are one place to
look rather than two. The rendered reason caps at 15 with an `… and N more` tail. `--json` carries the same
sites in full under `unresolvedDispatchSites` (`{file, line, dispatcher}`), so a script tracking them
does not have to read them out of the sentence, and does not lose the ones past the cap. It lists what
blocked *this* selection and is empty when nothing did; for every unfollowable dispatch in the project
regardless of the diff, read the `richter://graph/stats` MCP resource.

The reasons about changed files that no analysis reads, and about test files that lost an include, cap the
same way. `--json` lists every such file under `unreadFiles`.

There is deliberately **no way to acknowledge a site and have it stop blocking**. Suppressing it would
assert that the hidden edge is harmless, and a wrong assertion under-selects tests, the one direction
this command's exit-code contract exists to prevent. The remedy the named site makes possible is to
restructure the dispatch into a form the tracer can follow (a literal `Job::dispatch()`, or a
`new Job(...)` the tracer can see), which fixes the gap rather than silencing it. A project that
genuinely needs a dynamic dispatch keeps running its full suite, correctly.

**A factory call clears its site when its return type is declared.** In
`dispatch(SendInvoice::forOrder($order))`, PHP enforces the declared return type, so the dispatched
job is that type or a subtype. Richter reads the `return` statements of the called method, and of the
methods it calls, and links the dispatcher to the jobs they build: `return new SendInvoice($order)`
links that job alone. When a `return` does not say which job it gives, richter links every dispatch
target under the declared type. It then lists no site, unless one of those classes is no known dispatch
target. The call can be `SomeClass::make()`, `$this->make()`, `self::make()`,
`static::make()` or `SomeEnum::Case->job()`, written in the dispatch or bound once to a local above
it. The declared type must name one app class, nullable or not. A union, a builtin, a vendor type
such as `ShouldQueue`, or a missing type keeps the site. So does a type with no known dispatch target
under it. To clear a factory site, declare the factory's return type. Richter does not see that a
method replaces a job it takes by reference, so `$this->swap($job); return $job;` links only the job
that `$job` held before.

Seven shapes look unfollowable and are not counted, because none of them hides anything:

- A closure wrapped in the framework's own job. `dispatch(CallQueuedClosure::create(function () { … })->name('rebuild'))`
  queues the closure that is written there: `create()` only wraps it, and `name()`, `onQueue()`,
  `onConnection()`, `onGroup()`, `delay()`, `withoutDelay()`, `afterCommit()` and `beforeCommit()` return
  the same job. A closure that arrives in a variable keeps the site, and so does `chain()`, which adds jobs.
- A parameter that every caller fills with named jobs. A helper such as
  `protected function configureBatch(array $jobs) { return Bus::batch($jobs); }` names no job itself.
  Its callers do, and a private or protected method has a closed set of them: its class, the traits
  involved and, when protected, the parent classes and subclasses. The site goes when every mention of
  the method in that set is a plain `$this->configureBatch(...)` call, and each call passes an array
  richter can read. That is an array written at the call, an accumulator, a mapped collection, or the
  result of another `$this->` helper whose every declaration returns one of those.

  The bar is the accumulator's. The method must pass its parameter straight to the dispatch and
  mention it nowhere else. A public or static method keeps the site, because code that names no
  `$this` can call it. So does a first-class callable, a callable array, a call whose method name is
  computed, a renamed trait method, and a parent class or trait outside `app/`. A helper that returns
  another helper's result is not followed.
- An inline closure. `dispatch(function () { … })` queues the closure itself, and its body sits in the
  same source the tracers already read, so its work already appears as edges out of the dispatching
  member. There is no target to name. The same holds for a closure inside a `Bus::chain([...])`.
- A job the dispatching method built itself. `$job = new SomeJob(...); dispatch($job);` names its target
  one line up, and the graph already carries the edge, so there is nothing hidden and nothing to
  restructure. The bar for this is deliberately high: the method must write that variable exactly once,
  at the top level, before the dispatch. A conditional assignment, a reassignment, a `foreach` binding,
  a reference alias, a by-reference capture, a parameter of the same name, or a dynamic write anywhere
  in the method all leave the site listed, because the value reaching the dispatch is then no longer
  provable.

  A call that sets how the job is queued is read through, on the local or on the `new`:
  `dispatch($job->delay(5))` and `dispatch((new SomeJob(...))->onQueue('low'))` both dispatch the job,
  because `onQueue()`, `onConnection()`, `onGroup()`, `allOnQueue()`, `allOnConnection()`, `delay()`,
  `withoutDelay()`, `afterCommit()` and `beforeCommit()` return it. A job that declares one of these
  itself keeps the site, and so does `chain()`. A closure that captures the local by value holds the same
  job, so a dispatch inside it resolves too.
- A batch of mapped jobs. `Bus::batch($items->map(fn ($i) => new SendInvoice($i))->all())` proves its
  own contents: `map()` returns one item per input item, so the callable's return type is the item
  type whatever the source collection held, and the graph already carries the edge from the `new`
  inside the callable. Every call between the `map` and the dispatch has to be one that cannot change
  what the items are (`filter`, `values`, `sort`, `all` and the like); `pluck`, `flatMap` and
  `toArray` can, so they keep the site. The callable has to be written out at the call site and has to
  return in one place: an arrow function, or a closure whose whole body is a single `return` of a `new`
  dispatch target. A callable that returns a job on one branch and something else on another proves
  nothing about the batch, and one that can fall through returns `null` for some items.

  The chain does not have to be written at the dispatch: a batch of any size names its collection,
  because the code between the map and the dispatch needs it. `$jobs = $items->map(...);` then
  `Bus::batch($jobs->all())` resolves. The bar is the locally-built job's, and one guard stricter. The
  method must write that name exactly once, at the top level, before the dispatch, so a binding under
  an `if`, a rebinding, a `foreach` binding or a dynamic write anywhere keeps the site.

  It must also mention the name nowhere else: a collection is an object, and `$jobs->push($other)`
  changes what the batch holds without writing the name, so any other mention keeps the site as well: a
  mutator call, or a pass to a helper that could keep the handle. A method that reaches its own locals
  by name rather than by writing them proves nothing here either: `compact()` and `get_defined_vars()`
  hand the collection out with no mention to count, and `extract()` and `eval()` can replace it
  outright.

  The receiver is the one thing this does not check. It reads method names, not types, so a class of
  your own that spells `map()` and `all()` with different semantics is believed. Typing the receiver
  needs the inference the relation lane uses, and it is not wired here.

- An array the dispatching code filled itself. `$chain = []; $chain[] = new FirstJob(...); $chain[] =
  new SecondJob(...); Bus::chain($chain)->dispatch();` names every job right there, so the graph already
  carries the edges and there is nothing to restructure. Unlike the single local above, an append inside
  an `if` is fine: the claim is what the array *contains*, and a branch either appends a named job or
  appends nothing. Appending an inline closure is fine too, for the same reason a closure inside an
  inline `Bus::chain([...])` is, so a chain built only from closures resolves to no jobs and no site.

  **The array does not have to start empty.** `$chain = [new FirstJob(...)];` followed by appends reads as
  well, when every element of that first literal passes the same test an append passes. A key on an
  element is fine (`$chain[] =` appends past the highest integer key, so it cannot collide with one) but
  a spread is not, because `[...$others]` brings in contents from elsewhere.

  **It also does not have to sit in the method body.** Building the follow-up work inside `->then()` or
  `->finally()` is how queued work is normally sequenced, so the accumulator and its dispatch naturally
  end up in a closure together, and a closure body is read as its own scope. What it may NOT do is reach
  in from outside: a name arriving through `use ($chain)`, `use (&$chain)`, or a parameter keeps the site.

  A by-value capture is a second name for the array, so appends inside say nothing about what the outer
  name holds, and a by-reference capture is a mutation this proof cannot bound. For the same reason, a
  dispatch is only ever resolved against an accumulator its own immediate scope owns, never one from an
  enclosing scope, which the closure could not see without capturing it anyway.

  The bar is otherwise absolute, and it has to be, because `$chain[] = …` assigns to an array element rather than to the
  variable: the write counting that guards the shapes above cannot see an append at all, so leaning on it would accept a
  method that also mutates the array some other way.

  Instead every single mention of the name in the method must be one of three things: the `= []` that starts it, the left
  side of an append whose value is a `new` of a named class or an inline closure, or the read that dispatches it.

  A class that is no dispatch target adds no job, because Laravel fails it at dispatch before any application code runs.
  One mention that is none of those keeps the site, whatever it does. That is what makes `array_push($chain, $x)`, a keyed
  write like `$chain[0] = $x`, starting from a non-empty literal, starting inside a branch, a wholesale reassignment, a
  second read, and a scope handed out by `compact()` all keep the site without needing to be listed as special cases.

- A string argument. `$this->dispatch('some-event')` is not a job dispatch. `DispatchesJobs::dispatch()`
  takes a job *object*, so a string can never be one. The common case is a Livewire component emitting
  a browser event, which has no queue involvement. A constant the dispatching class itself declares as
  a string (`$this->dispatch(self::SOME_EVENT)`) counts as well. A typed constant works, and so does
  one of several names declared in a single `const` statement:

  ```php
  public const string
      SUBTITLE_CHANGED = 'subtitle-changed',
      SUBTITLE_DELETED = 'subtitle-deleted';
  ```

  Anything further does not: a constant inherited from a parent, one read off another class, or a
  `static::` reference whose value a subclass can replace. Each of those would need what this pass
  cannot see, and guessing risks dropping a genuine unfollowable dispatch, so they stay listed.

## Changed files no analysis reads

The analysis reads PHP under `app/`, routes, migrations, Blade views and the configured frontend roots. A diff can change other files that decide a test's result: the base test case, a model factory, a config file, `composer.lock`. Such a file gets one of these answers.

| The changed file is | Result |
|---|---|
| a support class under `tests/` (a trait, a base class, a page object) | the tests that use it are selected |
| a model factory under `database/factories` | the tests that name its model or the factory class are selected, those of every model whose factory builds it, and those that run a seeder that builds through it |
| a fixture or other file under `tests/` | the tests that name its file name or its directory are selected; a path to another file of that directory does not count |
| a config file that no package also ships | the tests that name its key are selected, and the code that names it is analysed as if it had changed |
| a seeder | the same for the tests and the code that name it, plus the tests that seed by default when `DatabaseSeeder` reaches it |
| outside the directories Laravel loads | the same for the tests and the code that name its directory as a path; inert when nothing does |
| anything else | not determinable |

A config file is reached through its key. `config/plans.php` is read by `config('plans.basic')`, so richter looks for a string that starts with `plans.` in your application and tests. That works for a file only your code reads.

When the file is one `return` of an array with string keys, richter compares the values at the base and the head, and only the keys that changed count. A change to `plans.basic.limit` reaches the key itself, a key above it such as `'plans.basic'`, a key under it, a string the code goes on to build such as `'plans.basic.' . $name`, and a call that asks for the whole file.

A whole key that only shares the start of the name, such as `config('plans.basic.lim')`, does not reach it. A test case that only sets `plans.pro.limit` reaches nothing. Each changed key needs something that names it. A comment or layout change reaches nothing.

richter falls back to the whole file, as if every key changed, when it cannot compare value by value:

- the diff adds, renames or deletes the file, or a statement beside the `return` changes, such as a variable or a `use`;
- a value can change state that another value reads: an assignment inside the array, a variable from outside it that can hold an object or that a call can change, a closure that captures a variable, `define()`, `putenv()`, `__LINE__` or `__FILE__`;
- the order of the file's own keys changes, more than 20 keys change, or a changed key is longer than 120 characters.

A variable that only ever holds a string, a number, a bool or an array is compared as part of the values, for example `$isLive = env('APP_ENV') === 'production'`. A value that reads static state another value changes, such as two calls to one counter class, is not detected.

`config/services.php` or `config/app.php` is read by the framework too, in code richter never scans, so a file that a package also ships under its own `config/` directory makes the selection not determinable. richter's own `config/richter.php` is the exception: only richter's commands read it, so it reaches only a file that names one of its keys or runs a `richter:` command.

A mapping holds only when richter can list everything it covers. These make the selection not determinable:

- a support file under `tests/` with top-level code that no config key lists, or a class or helper file that includes such a file, `tests/Pest.php`, a support class no test is seen to use, and one that a Pest directory call binds (`pest()->extend(TestCase::class)->in('Feature')`);
- a factory richter cannot tie to a model, and one that application code builds models through;
- a config key that nothing names, one named outside a `//` or `/* */` comment by a file richter cannot analyse, such as another config file or a provider's bootstrap, and a config file a package provider merges or publishes;
- a changed file under `tests/` that drops or rewrites an include, and one that adds an include while it includes a file by a path that is not a literal;
- a fixture under `tests/` that no test names, and one that a file richter cannot analyse names in code, such as a config file. A mention in a `//` or `/* */` comment of such a file does not count;
- a base test case that seeds by default.

A file that drops or rewrites an include gets a reason of its own, which names each include the file lost. Pest loads every test file into one process, so a test can call a helper that another file loaded and never include it. That test is found only in the base revision. A diff that moves helpers into a new support file therefore makes the selection not determinable. The next diff that keeps the includes as they are does not.

Some files are loaded whatever the code names, so they always make the selection not determinable: `composer.json`, `composer.lock`, the PHPUnit config, an `.env` file, language files, `bootstrap/`, the Vite manifest under `public/build`, and PHP under a path Composer loads outside `app/`, a path-repository package included.

`composer.lock` is the exception when every changed package is a dev package you list in `richter.tests.tooling_packages`, such as a PHPStan or Rector extension, and no test loads it. richter has no built-in list: the framework loads some dev packages, such as Faker, without your code naming them, and a test can run a tool's binary. With no list, a `composer.lock` change to any dev package keeps the selection not determinable. A listed package still counts as loaded when:

- Laravel discovers its service provider or alias, unless the package is richter. A package richter requires still counts as loaded;
- Composer autoloads its files or a classmap;
- it is a Pest or Composer plugin;
- it is a PHPStan or Rector extension, and your code or tests name `phpstan` or `rector` at the start of a word, as `PHPStan\`, `vendor/bin/phpstan` and `['phpstan', 'analyse']` do. A PHP comment, such as a `@phpstan-type` docblock, does not count. It also counts as loaded when one of your Composer scripts runs the tool, directly or through another script, and your code or tests run Composer or quote that script's name or alias. Composer counts as run where a command can start: at the start of a string, after a shell separator such as `&&` or a path, and after words that start a command, such as `php -d memory_limit=-1`, `sudo`, `timeout 60` or `XDEBUG_MODE=off`. `$composer`, `->composer`, `option('composer')` and a message such as `'run via composer'` do not count;
- it is richter, and your code or tests name one of its commands or its config, such as `richter:affected-tests` or `config('richter.tests')`. Another name that starts with `richter:`, such as a label, and a PHP comment do not count;
- the code of your application, config, routes, tests, views, PHPUnit config or autoload paths names its namespace, its package name or one of its binaries. A PHP comment does not count. A namespace your own `composer.json` autoloads too, such as `App\`, counts only when the installed package has a directory for it, or is not installed: a tool built as a Laravel application, such as Laravel Pint, maps `App\` but ships no code there. richter checks the version in `vendor/`, so run `composer install` before the analysis;
- a loaded package requires it.

richter does not read Laravel's `bootstrap/cache/` for this, because the cache names every discovered package and the discovery has its own check above. In `config/richter.php`, the `tooling_packages` list itself does not count. For richter itself, it does not read `config/richter.php` at all. Any Artisan call in a test, such as the `migrate:fresh` of `RefreshDatabase`, builds richter's commands, and the installed richter declares no constructor in them. A bump that also changes a package richter requires keeps the selection not determinable. A test that lists every Artisan command or prints the whole config still sees a richter bump without naming richter, so do not list richter when a test does that.

When it reads a folder, the scan reads only its PHP, `.phpt` and XML files. It cannot see every way a test runs a tool: another runner such as GrumPHP, CaptainHook, `make` or a shell script, a name built from parts, a command word before `composer` that richter does not know, and an `.env` value all hide it. A scan that finds nothing does not prove that no test runs the tool, so list an extension only when you know that none does.

Every production package counts as loaded. `composer.json` is the exception only when nothing but `require-dev` changes and `composer.lock` is committed on both sides, because the lock decides what is installed.

A route file, `bootstrap/app.php` and a migration make the selection not determinable too. richter reads them only for the hazards they raise, such as a lost guard or a dropped column, not for the tests they reach. A route's URI or middleware decides what a request test gets, and `RefreshDatabase` runs every migration before the tests run.

A file outside those directories, such as a script, a Dockerfile or another service of a monorepo, can only change a PHP test when PHP reads it, and code that reads a file names its path. So richter looks for a string that names the file's top-level directory as a path, such as `base_path('stubs/report.stub')`. A test that holds one is selected, the code that holds one is analysed as changed, and a file nothing names is inert.

"Analysed as changed" means the ordinary analysis runs for that code: the entry points it reaches select their tests, and so do the tests that import it. The code is a class under `app/`, a route file or a view. It does not show as a changed file in a report.

Add a path richter gets wrong to the inert list. The built-in list already holds prose (`docs/*` and Markdown in the project root), CI definitions, static-analysis and style config, editor and agent settings, and the frontend's packages, build config and sources. A glob without a `/` names a file in the project root only, so `*.md` does not cover `resources/skills/orders/SKILL.md`; a glob with one covers the tree under it:

```php
// config/richter.php
'tests' => [
    'inert_paths' => ['lang/vendor/*', 'stubs/*'],
],
```

Never list a file a test can read or load. A wrong entry drops tests with nothing to say so.

## Tests the runner cannot execute

Richter reads nothing from `phpunit.xml`. It scans the whole `tests/` tree, so a Dusk case is discovered like any other test — and a selection that names one hands `php artisan test` a file that dies in `DuskTestCase`, because passing explicit paths bypasses your testsuite definitions. One consumer measured 482 failures from a change that broke nothing.

Name those paths, and the selection stops including them:

```php
// config/richter.php
'tests' => [
    'unrunnable_paths' => ['tests/Browser/*'],
],
```

Globs are relative to the project root, and `*` crosses `/`, so `tests/Browser/*` covers the whole tree under it. The default is empty: an unconfigured project gets the selection it got before, byte for byte.

**Name the key for what the runner cannot execute, not for phpunit's `<exclude>` entries.** Those are different sets. A suite may exclude a directory that another suite runs — an `Api` directory excluded from `Backend` and run under `API` is the common shape — and excluding it here would drop tests that do run. That is under-selection, which is the failure this command exists to prevent. The question this key answers is narrower: can `php artisan test <path>` execute the file at all?

**An excluded test is still coverage.** The exclusion applies to the selection only, never to test discovery. A route covered only by a browser test keeps its `[test-referenced]` annotation in [`detect-changes`](05-detect-changes.md) and [`impact`](10-impact.md), and still feeds the [risk level](08-risk-levels.md). Only the list of files to run drops it. A Dusk test the diff itself touched is dropped too: it is in the diff and it still cannot run here.

## How large is the selection?

A selection can cover most of the suite and still report `determinable: true` with no reasons — correct by the contract, and useless to a caller who cannot see it. Three fields say how large it is:

| Field | Meaning |
|---|---|
| `testsTotal` | Runnable test files in the **suite**, after removing the unrunnable paths above |
| `testsShare` | `tests` divided by `testsTotal`, two decimals; `0.0` when the suite has no runnable files. JSON has one number type, so a whole value arrives without its fraction — `1.0` reads as `1` |
| `testsExcluded` | Files **this run** dropped as unrunnable |

`testsTotal` describes the suite and `testsExcluded` describes this run, so adding them together means nothing. Both sides of the share come from the same side of the exclusion filter — a numerator taken before it over a denominator taken after it would overstate every selection.

The prose report prints the same thing under the count. It is not printed in `--plain`, which stays one test path per line: that output feeds `php artisan test $(…)`, where an extra line arrives as a file argument.

**The share never withdraws a selection.** A selection covering most of the suite is large, not untrustworthy, and `determinable` already answers the second question — any reason it carries tells the caller to run everything. There is no threshold here, because the number that decides whether a selective run is worth it depends on your suite's wall-clock cost, which only you know. Branch on `testsShare` in your own wrapper with your own number.

## Why is this test in the selection?

`--explain=<test path>` answers that for one file, from the same run that produced the selection. It changes nothing else: the exit code is still the selection's, so a script that wraps the command keeps its contract.

```text
$ php artisan richter:affected-tests --explain=tests/Feature/PostTest.php
tests/Feature/PostTest.php IS in the selection.
  - the diff changed this file
  - it references entry point route::PATCH::/api/posts/{post}
  - it imports App\Services\PostPublisher (a caller of the change)
```

A test reached from a changed support file, factory, config file or seeder names that file: `it uses the changed support file tests/Support/BuildsPosts.php`. A test that reaches a class through a factory class or a support file says so: `it builds App\Models\Post through a factory class (a caller of the change)`, `it uses tests/Support/BuildsPosts.php, which imports App\Models\Post (a caller of the change)`. A test that calls a changed method by name names the method: `it calls App\Models\Post::publish() by name (a changed method)`.

Every reason is listed, not the first one that matched — the useful question is usually whether *one* of the reasons is the weak one. An import reason says whether the class changed, calls the change or extends a class that does either, because those warrant different amounts of trust.

The answer for a file that is not selected is deliberately bounded. There are five, and no sixth:

```text
tests/Browser/PostTest.php is NOT in the selection.
  - a configured tests.unrunnable_paths glob excludes it: tests/Browser/*
```

```text
tests/Support/InteractsWithPosts.php is NOT in the selection.
  - only conventionally-named *Test.php files under tests/, and frontend spec files, can be selected.
```

```text
tests/Feature/PriceTest.php is NOT in the selection.
  - the changed file tests/Fixtures/prices/basic.json would select it, but withdraws the selection:
    config/pricing.php names it, and the analysis cannot place that file
```

```text
tests/Unit/DigestTest.php is NOT in the selection.
  - it imports or builds App\Services\Digest (a caller of the change), but uses no member that reaches
    the change: build
```

```text
tests/Feature/OrderTest.php is NOT in the selection.
  - no axis matched it: the diff did not change it, it references none of the 2 reached entry
    point(s), it imports none of the 7 class(es) the change involves, and it calls none of the 1
    changed method(s) by name.
```

The third answer is for a changed file that tests reach by name, such as a fixture or a config file, when another file that names it makes the selection not determinable. It names that file: one the analysis cannot place, or a support file under `tests/` whose tests cannot be listed or that no test is seen to use.

The third answer also covers a test that the changed file reaches through an application file that names it, or names a seeder that runs it. The line then names that file: `would select it through app/Support/PriceList.php, but withdraws the selection`.

A config file can withdraw the selection because nothing names one of its changed keys. The test that names another changed key then gets the third answer too, with the line `nothing names the changed key pricing.basic.limit, so its readers cannot be listed`.

Past those five the honest answer is that the command does not know, and a diagnostic that guesses is worse than one that stops. A file the run never saw — including one that does not exist — gets the last answer, which is accurate.

`--explain` takes `--json` for the same answer as a sparse object: a key that does not apply is absent, never null.

| Key | Value |
|---|---|
| `test`, `selected`, `determinable` | the path, whether the selection holds it, and whether the selection is determinable |
| `reasons` | why it is selected, as `{axis, node?, class?, origin?, file?, via?}` |
| `notSelected` | the answer, in the order above: `excluded`, `not-a-test-file`, `withheld`, `import-not-used` or `no-axis-matched` |
| `excludedBy`, `withheld`, `unusedImports` | the detail of the answer: the glob, the files that withdraw the selection, or the classes it imports and the members it does not use |
| `entryPointsConsidered`, `classesConsidered`, `methodsConsidered` | the counts that the last answer prints |

It cannot be combined with `--plain`, for the reason `--json` cannot: that output feeds `php artisan test $(…)`, where an extra line arrives as a file argument.

When the selection is not determinable the explanation still answers, and says the selection it describes is a floor rather than the answer.

## Limiting the diff to some paths

`--diff-path=<path>` builds the selection from the changed files under that path alone. It is for a caller that acts on part of the tree only, such as mutation testing that mutates only `app/`.

```bash
php artisan richter:affected-tests --json --diff-path=app
php artisan richter:affected-tests --diff-path=app --diff-path=database/migrations
```

- A path is relative to the project root and covers itself and everything under it: `app` covers `app/Models/Post.php`, not `apple/Post.php`. It is not a glob. Repeat the option for more paths.
- A renamed file counts when its old or its new path is under one of the paths.
- A changed or untracked file outside the paths is dropped before the analysis reads it. It seeds no entry point and gives no reason of its own, and an untracked one gets no stderr note. This holds for test files and frontend files too.
- The code graph still reads the whole working tree. When a change under the paths reaches the analysis, an application file that does not parse still makes the selection not determinable, and a test of a class that calls the change is still selected.
- A path must name a file or directory in the working tree, with the same case, also under `--head`. It cannot start with `/` or `./`, or hold a `..` segment. Any other path makes the selection not determinable (exit 2), because a typo would otherwise give a determined selection that is too small.
- It works with `--json`, `--plain`, `--head` and `--explain`. The MCP tool does not take it.

`determinable` then speaks for the files under the paths only. Do not use the option to decide whether a change is safe to merge.

## Untracked files

An untracked (never `git add`-ed) file under a watched root is one `git diff` cannot see, so it makes the selection **undeterminable** (exit 2) rather than emit a narrowed set that silently omits it. That includes an untracked migration, which `detect-changes` does analyse: this command stays conservative because its contract is a test SELECTION, and the safe direction is the full suite. The stderr note still fires, and `git add`-ing the file includes it. The note is stderr-only, never on stdout, so `--plain`/`--json` stay clean.

## `--plain` degradation

In `--plain` mode an undeterminable run prints nothing on stdout, so the command-substitution form (`php artisan test $(php artisan richter:affected-tests --plain)`) degrades to the full suite by construction, as does a determined-but-empty selection, which is why the exit-code branch above is the precise form.

## Frontend tests

Frontend spec files referencing a touched route surface as an advisory `frontendTests` list for the JS runner, never in `--plain` (which feeds the PHP runner), and never a determinability input. See [Frontend changes](13-frontend.md).

A spec the diff itself changed is added to that list too, the way a changed PHP test is added to `tests` — otherwise a spec added by the diff is invisible while a PHP test in the same position is named. This one works on the path alone, so a spec outside every configured frontend path still counts, and a deleted spec is dropped rather than handed to a runner.

**The reference axis is endpoint-only by design.** A spec is suggested when it references a route the diff reaches. A spec for a pure function — a formatter, a threshold calculation — references no endpoint, so it is out of scope for that axis rather than missed. If the diff changes it, the seeding above names it; if the diff does not, nothing will.
