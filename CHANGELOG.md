# Changelog

All notable changes to `sandermuller/richter` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## v0.92.13 - 2026-12-28

### Changed

- `affected-tests` no longer asks for the full suite when a class gains an app interface that no app code checks for. It selects the tests that reach the class and the tests that name the interface. See [An added interface asks for the full suite](https://sandermuller.github.io/richter/troubleshooting#an-added-interface-asks-for-the-full-suite) for the conditions.

**Full changelog:** https://github.com/SanderMuller/richter/compare/v0.92.12...v0.92.13

## v0.92.12 - 2026-12-28

### Fixed

- Fixed `affected-tests` selecting needless tests for a route that is only a parameter, such as `/{page}`. A regex or a piece of HTML in a test, such as `'/>'`, counted as a request to it.
- Fixed `detect-changes` showing such a route as referenced by a test when no test requests it.

**Full changelog:** https://github.com/SanderMuller/richter/compare/v0.92.11...v0.92.12

## v0.92.11 - 2026-12-28

### Changed

- Reduced the CPU work of `affected-tests` and `detect-changes` by about 30% or more on a large application, on runs that use the cached graph.

**Full changelog:** https://github.com/SanderMuller/richter/compare/v0.92.10...v0.92.11

## v0.92.10 - 2026-12-28

### Changed

- Moved the graph cache to format 49, so the first run rebuilds the graph.

### Fixed

- Fixed a changed middleware missing the tests of `Route::view()` and `Route::inertia()` pages.
- Fixed missing exposure labels on those routes, which could report a guarded page as "no guard found".
- Fixed views given to Laravel Fortify, such as `Fortify::loginView('auth.login')`, having no link to their route.
- Fixed a determinable but empty selection for a view that a Fortify closure renders.
- Fixed classes used only in a single-file Livewire component reading as `UNRESOLVED` when a page embeds it.
- Fixed `affected-tests` missing tests that render a reached view or single-file component by name.

**Full changelog:** https://github.com/SanderMuller/richter/compare/v0.92.9...v0.92.10

## v0.92.9 - 2026-12-28

### Changed

- `Route::view()` routes now appear [as entry points](https://sandermuller.github.io/richter/coverage#views-and-frontend) in reports.
- Moved the graph cache to format 48, so the first run rebuilds the graph.

### Fixed

- Fixed a false `UNRESOLVED` for a Livewire component or class used only in the view of a `Route::view()` route.
- Fixed missing tests of `Route::view()` routes when their view changes.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.8...v0.92.9

## v0.92.8 - 2026-12-27

### Changed

- Moved the graph cache to format 47, so the first run rebuilds the graph.

### Fixed

- Fixed a needless full suite when a Livewire component [joins an event name from parts](https://sandermuller.github.io/richter/unfollowable-dispatches#shapes-richter-follows), such as `$this->dispatch("saved.{$field}")`.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.7...v0.92.8

## v0.92.7 - 2026-12-27

### Changed

- A check on an unknown model now links to [every policy with that ability](https://sandermuller.github.io/richter/coverage#ability-checks-without-a-known-model), as context.
- `richter:affected-tests` now exits 2 when a policy loses an ability that code still checks.
- Moved the graph cache to format 46, so the first run rebuilds the graph.

### Fixed

- Fixed missing tests of code that checks a changed policy, such as `$this->authorize('view', $post)`.
- Fixed missing tests of views that check a changed policy with `@can`.
- Fixed missing tests of routes that check a changed policy with `can` middleware.
- Fixed an incomplete selection when a provider [gives the changed class to a package](https://sandermuller.github.io/richter/coverage#classes-that-a-provider-gives-to-a-package), such as `Fortify::createUsersUsing()`.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.6...v0.92.7

## v0.92.6 - 2026-12-26

### Changed

- A new method that [Laravel calls by its name](https://sandermuller.github.io/richter/detect-changes#when-a-report-of-nothing-is-correct) now raises the risk level and selects tests.
- Moved the graph cache to format 45, so the first run rebuilds the graph.

### Fixed

- Fixed missing tests for a new framework method, such as `saved()` on an observer or `render()` on an exception.
- Fixed missing tests for a new accessor that replaces a column.
- Fixed missing tests of [class components](https://sandermuller.github.io/richter/coverage#views-and-frontend) that a view renders, such as `<x-alert>`.
- Fixed missing tests of classes that a view uses through `new`, `app()`, `@inject` or an enum case.
- Fixed missing tests of an exception that `throw_if()` or `throw_unless()` builds.
- Fixed missing tests that request a route through [`URL::signedRoute()`](https://sandermuller.github.io/richter/entry-point-tests) or `URL::temporarySignedRoute()`.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.5...v0.92.6

## v0.92.5 - 2026-12-26

### Changed

- Changing a method that a custom query builder or collection adds now [selects fewer tests](https://sandermuller.github.io/richter/models-in-tests#relations).
- `richter:detect-changes` now lists fewer entry points for such a method.
- Moved the graph cache to format 44, so the first run rebuilds the graph.

### Fixed

- Fixed missing tests that request a [URL or route name with a variable part](https://sandermuller.github.io/richter/entry-point-tests#a-uri-with-a-variable-part), such as `"/posts/{$id}"`.
- Fixed missing tests of code that gives an object or class to a package, such as `->through([new CheckStock()])`.
- Fixed missing tests that write a [pivot class](https://sandermuller.github.io/richter/models-in-tests#pivot-classes) through a relation or a factory.
- Fixed missing tests behind a relation to `self::class` or one that narrows another relation.
- Fixed a trait method that replaces one from a nested trait not counting as a change.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.4...v0.92.5

## v0.92.4 - 2026-12-24

### Changed

- Changing a config key or a [file outside `app/`](https://sandermuller.github.io/richter/changes-outside-app) that a service provider uses now makes `richter:affected-tests` exit 2.
- Renaming a file now also counts as deleting it under its old path.
- `richter:affected-tests --explain` now names the service provider that asks for the full suite.

### Fixed

- Fixed an incomplete selection with exit 0 when only a comment names the changed file or config key.
- Fixed an incomplete selection with exit 0 when a class moves out of `app/` to a directory without autoloading.
- Fixed missed changes to a method: a space inside a string, a moved statement, and a line deleted from a repeated name.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.3...v0.92.4

## v0.92.3 - 2026-12-24

### Changed

- Changing a [service provider](https://sandermuller.github.io/richter/full-suite-runs#service-providers) under `app/` now makes `richter:affected-tests` exit 2, so more diffs run the full suite.

### Fixed

- Fixed missing tests in the selection after a service provider change.
- Fixed a comment inside a service provider method counting as a code change.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.2...v0.92.3

## v0.92.2 - 2026-12-24

### Changed

- Reworded the `richter:affected-tests` reasons, so update scripts that match them (#26).
- Moved the graph cache to format 43, so the first run rebuilds the graph (#27).

### Fixed

- Fixed unfollowable dispatches after a test of the job list, such as `if ($jobs === [])` (#26).
- Fixed unfollowable dispatches of a job built in the same closure (#26).
- Fixed a dispatch naming the wrong job after `[&$job]` let other code replace it (#26).
- Fixed a renamed enum case selecting the tests of every other case, [unless code can still reach it](https://sandermuller.github.io/richter/selection-rules#a-removed-or-renamed-enum-case) (#26).
- Fixed long reasons: each file appears once, and deleted files get their own (#26).

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.1...v0.92.2

## v0.92.1 - 2026-12-21

## Fixed

- A class whose diff changes only attributes listed in `tests.tooling_attributes`, their imports and blank lines no longer selects the tests that import it. The tests that run the tool are selected instead, as the docs describe. A change to a comment, a docblock or a string in the same file still selects those tests.
- The reason for a listed attribute whose globs match no runnable test now names the entries after each file, for example ``app/Enums/OrderState.php (`Vendor\Attributes\Exported`)``.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.92.0...v0.92.1

## v0.92.0 - 2026-12-21

## Added

- A new `tests.tooling_attributes` key lists attributes that only a dev tool reads, such as a TypeScript generator, with the globs of the tests that run the tool. A change to a listed attribute selects those tests and no longer makes the selection not determinable. See [Attributes that only a tool reads](https://sandermuller.github.io/richter/tune-selection#attributes-that-only-a-tool-reads).

## Changed

- The graph cache format moved to 42, so the first run after the upgrade rebuilds the graph.

## Fixed

- A deleted class no longer makes the selection not determinable when the diff also removes the last PHP code that names it. A class that Laravel or a package can reach without its name, such as a listener, a policy or a guessed JSON resource, stays UNRESOLVED.
- A model's custom query builder and collection now link to the model, so a change to one no longer falls back to the full suite.
- A static model query such as `Post::find()` now links to the model's casts, accessors and boot hooks.
- A one-line change to an enum no longer selects the tests of every enum that shares its interface.
- Blade views now link the app classes that they name with `::`, and read grouped imports such as `@use('App\X\{A, B}')`.
- A test that names a support class without an import, or only in a type declaration, an attribute or an anonymous subclass, now counts as a user of that class.
- Three more property changes keep the selection determinable: a property of a Livewire component that no class extends, a default with the same value on both sides, and model `$attributes` defaults for fields that the same diff adds.
- An event name given as the string constant of another class or an interface is now an event, not an unfollowable job dispatch.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.91.4...v0.92.0

## v0.91.4 - 2026-12-16

## Changed

- A gate on hazards or on the risk level can now fail on a controller change that passed before, because of the first two fixes below. See [Guard and rate-limit hazards](https://sandermuller.github.io/richter/guard-hazards).

## Fixed

- Removing a guard from the static `middleware()` method of a `HasMiddleware` controller is now a tier 3 hazard. So is an `only` or `except` that leaves out an action the guard ran for. A raised rate limit is tier 2. Before, richter reported none of these.
- The same holds for the Laravel 13 `#[Middleware]` and `#[Authorize]` controller attributes.
- A guard that moves from a controller constructor or a route to the `middleware()` method, or to one of these attributes, no longer reads as a removed guard.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.91.3...v0.91.4

## v0.91.3 - 2026-12-16

## Changed

- A selection can now be not determinable (exit 2) because of the first fix below. See [Dispatches richter cannot follow](https://sandermuller.github.io/richter/unfollowable-dispatches).
- The first run after the update rebuilds the cached graph.

## Fixed

- `richter:affected-tests` now reports a job it cannot see in `Queue::push($job)`, `$this->dispatchSync($job)`, or `$bus->dispatch($job)` on a typed bus. Before, it missed the tests of that job without a warning.
- A class that calls its own `dispatch()` method no longer makes the selection not determinable.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.91.2...v0.91.3

## v0.91.2 - 2026-12-15

## Changed

- The impact report now counts code that saves a model when a package callback on that model changes.
- The first run after the update rebuilds the cached graph.

## Fixed

- `richter:affected-tests` no longer misses tests that save a model without a factory when a package callback, such as `transformAudit()`, changes.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.91.1...v0.91.2

## v0.91.1 - 2026-12-15

## Changed

- Some selections get slightly larger, because of the two fixes below. See [A class counts for the tests that use the change](https://sandermuller.github.io/richter/affected-tests#a-class-counts-for-the-tests-that-use-the-change).
- `--explain` now says when a test is selected because it uses a class that extends one the change involves.
- The first run after the update rebuilds the cached graph.

## Fixed

- `richter:affected-tests` no longer misses tests that use only a child of a changed class. Before, a change to a member that runs without its name, such as `booted()` or `casts()` on a parent model, left them out.
- `richter:affected-tests` no longer misses tests that run a package callback through a factory. Before, a change to a method such as `transformAudit()` or `toSearchableArray()` left out tests that create the model only through another model's factory.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.91.0...v0.91.1

## v0.91.0 - 2026-12-15

## Added

- `richter:affected-tests` now selects tests that reach a class through a factory class or a support file.
- Tests that call a changed method by a name only it has are now selected without an import.
- The graph now follows calls on typed values, such as `$post->archive()` on a parameter, property or local.
- Methods that save, delete or restore a model now link to the hooks, observers and event handlers that run.
- Event handlers that a service provider registers, such as `Post::saved(...)`, are now linked to the model.
- `--explain` now names the members a test does not use. Its JSON adds `methodsConsidered`, `unusedImports` and the `method-call` axis.

## Changed

- `richter:affected-tests` now selects a test that imports a changed or reaching class only when it uses a member that changed or reaches the change. Selections get smaller.
  Every import still counts when that member can run without its name, or when the selection is not determinable.
  A test that runs the change without showing a name richter can match is not selected. See [A class counts for the tests that use the change](https://sandermuller.github.io/richter/affected-tests#a-class-counts-for-the-tests-that-use-the-change).
- A relation now links to the code that runs when it loads a model, not to the whole related model.
- A dispatched factory call now links to the jobs its `return` statements build, not to every job under the declared type.
- The first run after the update rebuilds the cached graph.

## Fixed

- A job queued through a fluent call, such as `dispatch($job->delay(5))`, no longer makes the selection not determinable.
- A change in `database/factories`, or to the installed Laravel version, now rebuilds the cached graph.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.90.1...v0.91.0

## v0.90.1 - 2026-12-11

## Fixed

- A check that moved from `auth()->user()->can(...)` to a helper such as `$this->viewer()->can(...)` read as a removed authorization check, a false tier 3 `auth` hazard. `can()`, `cannot()`, `cant()` and `canAny()` on any receiver now count as a check when the ability is written out as a string, a class constant or an enum case. A computed ability still needs a receiver that richter can prove is a user.
- Removing such a check is now a tier 3 hazard too. Before, richter did not see a check on a receiver it could not prove, so its removal went unreported.
- `cant()` now counts as an authorization check, on a user and on `$this`.
- A relation built by a package method, such as `hasManyDeep()` from `staudenmeir/eloquent-has-many-deep`, was reported as "is not a relation on" its own model when another model declared a relation with the same name. The finding now needs the model to have no method of that name.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.90.0...v0.90.1

## v0.90.0 - 2026-12-09

## Added

- `richter:affected-tests --diff-path=<path>` builds the selection from the changed files under that path alone. Use it when a caller acts on part of the tree only, such as mutation testing that mutates only `app/`. Repeat the option for more paths.
  - A path is relative to the project root and covers everything under it, at a directory boundary. It is not a glob.
  - A changed or untracked file outside the paths adds no test and no reason of its own, so `determinable` then speaks for the files under the paths only. The code graph still reads the whole working tree.
  - A path that names no file or directory, with the same case, makes the selection not determinable (exit 2).
- `AffectedTests::selectForCurrentDiff()` takes the same paths as `diffPaths:`.

## Fixed

- With `diff.mnemonicPrefix` set in your git config, changed files were read under a wrong path, and no analysis read them. richter now sets the diff prefixes itself.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.9...v0.90.0

## v0.89.9 - 2026-12-05

### Added

- `richter:affected-tests --plain` now writes each reason to stderr as one `! <reason>` line when the selection is not determinable (exit 2). Stdout stays empty, so `$(…)` still runs the full suite, and a wrapper can show why without a second call. `Artisan::call()` has no separate stderr, so it gets no reason lines.

### Fixed

- `tests.tooling_packages` now makes a `composer.lock` change inert in more projects. A listed package no longer counts as loaded when only these name it:
  - the `tooling_packages` list in `config/richter.php`;
  - a PHP comment;
  - a namespace your `composer.json` also autoloads, when the installed package ships no folder for it, as with the `App\` map of Laravel Pint.
  
- A PHPStan or Rector extension no longer counts as loaded because of code that only mentions Composer, such as a `$composer` variable, `option('composer')` or a message such as "run via composer". Composer now counts as run where a shell command can start, after prefixes such as `php -d …`, `sudo`, `timeout 60` or `XDEBUG_MODE=off`.
- A listed `sandermuller/richter` no longer counts as loaded because of a comment or a name such as `richter:tier-0`. A richter command call or a `richter.*` config key still counts.

### Changed

- For a shared namespace, richter checks the package version installed in `vendor/`. Run `composer install` before the analysis.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.8...v0.89.9

## v0.89.8 - 2026-12-02

### Changed

- A changed file under `tests/` that loses an include still makes `richter:affected-tests` not determinable. A test that used what the include loaded is found only in the base revision. The reason no longer calls such a file one that no analysis reads. It now has its own reason, which names each include the file lost:
  
  ```
  changed file(s) under tests/ lost an include, so a test that used what it loaded is found only in the base revision: tests/Feature/InvoiceTest.php (drops `require_once __DIR__ . '/OrderTest.php'`)
  ```
  The files that make a selection not determinable are the same as before, and they are still listed under `unreadFiles`.
  
- For a diff that changes only test and factory files, `unreadFiles` and the files in its reason are now sorted. Before, they came in diff order.
  

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.7...v0.89.8

## v0.89.7 - 2026-12-02

### Fixed

- `richter:affected-tests` could miss a test when a changed method is called only on a receiver with no type, such as `$widget->label()` on an untyped `$widget`. The graph has no edge for that call, so the method looked unused. richter now seeds every node the file defines for such a method, as it already did for a file it cannot place.
- A trait that calls its own abstract method, such as `$this->label()` next to `abstract public function label()`, now reaches the body that implements it in the using class, a parent or a subclass.
- Trait methods are now linked in more cases:
  - a method name in a different letter case, since PHP matches method names in any case;
  - a method taken through `insteadof` or an `as` alias, static methods included;
  - a call to the alias name.
  

### Changed

- A selection can now be larger. A change to a method that only untyped calls reach selects the tests of every member of its file. On a model, that is every route a sibling method reaches. A method with one typed caller counts as reached, so an untyped call beside that caller is still not seen.
- An override group counts "types" instead of "classes", since one of them can be a trait.
- The graph cache format changed, so the first run after the upgrade rebuilds the graph.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.6...v0.89.7

## v0.89.6 - 2026-12-02

### Fixed

- `richter:affected-tests` could select no tests for a change to a trait method when the caller holds the parent or interface type. For example, `Widget extends Base` uses a trait that replaces `Base::label()`, and a method typed `Base $widget` calls `$widget->label()`. The trait method now counts as the class's override of the parent method:
  
  - `insteadof` decides which trait's method runs;
  - an `as` alias gives the method under its new name, and makes a private trait method count once the alias makes it public or protected;
  - a method that replaces one the parent gets from its own trait is linked too.
  
- A one-line method that builds an anonymous class, such as `getRouteKeyName()` returning `(new class {})::class`, was read as a member of the anonymous class. It now belongs to the class around it.
  

### Changed

- An override group in the reports now reads "each has its own version of the member", since one end can be a trait method that the class does not declare.
- The graph cache format changed, so the first run after the upgrade rebuilds the graph.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.5...v0.89.6

## v0.89.5 - 2026-12-02

### Fixed

- `richter:affected-tests` could select no tests for a method added to a class that already inherited a method of that name. Adding `getRouteKeyName()` to a model changes how every route binds it, and adding `booted()` can change every query, but both read as a new method with no callers. Such a method now counts as a change to the inherited one:
  
  - a method that replaces one from the parent or a trait, including a trait alias and a private method of the class's own trait;
  - a method added to a trait, when a class in `app/` that uses the trait inherits a method of that name, or when no class in `app/` uses the trait.
  
  When richter cannot load or read a parent or a trait, it assumes the method is inherited, so it can select extra tests. A method with a new name stays additive.
  

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.4...v0.89.5

## v0.89.4 - 2026-12-02

### Fixed

- `richter:affected-tests` could report a determinable selection that left out tests running code that Laravel or a package builds and that no app code reaches. Two examples: a child model that a query on its parent returns, and a Fortify action that a provider registers with `Fortify::createUsersUsing(...)`. The selection is now not determinable when a changed class meets all three conditions:
  
  - it has a parent, an interface or a trait from outside the app, directly or through an app parent;
  - the change in that file reaches no entry point and no test;
  - app code does not build it with `new` or a static call to one of its own methods.
  
  A class that is reached, even through an untested route or command, stays determinable. So does a plain class that nothing reaches.
  

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.3...v0.89.4

## v0.89.3 - 2026-12-01

### Fixed

- A change to a model method that the router calls to bind a route parameter, such as `resolveRouteBinding()` or `getRouteKeyName()`, reached no route. `richter:affected-tests` could then report a determinable selection that left out the tests requesting a route that binds the model. A method with a parameter typed as an app model, such as `show(Post $post)`, now links to those methods, including one that a trait or an app parent class declares.
  
  Closure routes, `Route::model()` without a typed parameter, the parent relation that a scoped binding reads, and `getRouteKey()` are not linked yet.
  

The graph cache format changed, so the first run after the upgrade rebuilds the graph.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.2...v0.89.3

## v0.89.2 - 2026-12-01

### Fixed

- On Windows, `richter:affected-tests` could report a selection as determinable while it missed a test. richter keys files by paths with `\` there, and those paths do not match the paths git reports. Every test selection now reports not determinable on Windows: `richter:affected-tests`, `richter:task-slice` and their MCP tools. Run the full suite there.

### Changed

- The installation docs now say that richter supports macOS and Linux. On Windows the other reports can be incomplete.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.1...v0.89.2

## v0.89.1 - 2026-11-30

### Fixed

- On macOS and Linux, the scan for a listed tooling package skipped a file in `bootstrap/` whose name contains a backslash, such as `cache\boot.php`, as part of Laravel's package cache. A `composer.lock` change could then keep the `richter:affected-tests` selection determinable when only that file names the package. richter now reads the file.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.89.0...v0.89.1

## v0.89.0 - 2026-11-30

### Added

- You can list `sandermuller/richter` itself in `tests.tooling_packages`. A `composer.lock` change that bumps only richter then keeps the `richter:affected-tests` selection determinable, unless a test names a richter command or config key. A bump that also changes a package richter requires keeps the veto. [Affected tests](https://sandermuller.github.io/richter/affected-tests) lists the limits.

### Changed

- A listed PHPStan or Rector extension now counts as loaded in more cases: when your code or tests name the tool, run Composer while one of your Composer scripts runs the tool, or quote that script's name. Comments do not count. A project that listed an extension on 0.88.0 can see more lock changes stay not determinable.
- The scan for a listed package also reads `.phpt` tests and `phpunit.dist.xml`, and skips Laravel's `bootstrap/cache/`.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.88.0...v0.89.0

## v0.88.0 - 2026-11-30

### Added

- `tests.tooling_packages` config key. When a `composer.lock` change bumps only dev packages listed there, such as a PHPStan or Rector extension, `richter:affected-tests` keeps the selection determinable. A listed package that a test can still load keeps the veto; [affected tests](https://sandermuller.github.io/richter/affected-tests) lists how richter decides that. With no list, a lock change to any dev package stays not determinable.

### Changed

- A `composer.json` change that touches only `require-dev` no longer makes the selection not determinable, when `composer.lock` is committed on both sides.

### Fixed

- A closure route that reads a changed config key or fixture now selects the tests that request it. Before, a route that called nothing richter tracks selected no tests.
- A route file or migration renamed to a path richter does not read, `app/` included, now counts as deleted from its old path and keeps the selection not determinable. A copy, whose source still exists, does not.
- `richter:affected-tests --explain` now prints why the selection is not determinable, under the warning.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.87.0...v0.88.0

## v0.87.0 - 2026-11-29

### Fixed

- `richter:affected-tests` now reports not determinable when the diff changes, deletes or renames a route file, `bootstrap/app.php` or a migration, and names the file in the reason. Before, these files selected no tests and the result stayed determinable, so a diff of only a route file or a migration selected nothing. A route file that only reads a changed config key or fixture still selects through its routes.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.86.0...v0.87.0

## v0.86.0 - 2026-11-29

### Changed

- A new or changed test that loads a migration with `require base_path('…')` now keeps the selection determinable, when the migration only returns an anonymous class. That class may extend Laravel's `Migration` but no other class, and may declare no constructor and use no trait. Before, the include made the selection not determinable. An include of any other file by a path that is not `__DIR__ . '…'` still does.

### Fixed

- An import swap that changes what the header of a `laravel/mcp` tool or server names, for example in `implements`, now counts as a change to the whole class. Before, the change could read as an attribute-only change and select too few tests.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.85.0...v0.86.0

## v0.85.0 - 2026-11-29

### Changed

- A change to a `laravel/mcp` attribute of a `final` server, such as `#[Version]` or `#[Instructions]`, now selects the tests that name the server or post to its route, and keeps the selection determinable. Before, the change withdrew the selection.

### Fixed

- A swapped or removed `use` import now counts as a change to every member that still uses the short name. When the class header uses the name, for example in `extends` or `implements`, the whole class counts as changed. Before, `richter:affected-tests` read the diff as cosmetic and left out the tests behind those members. A reordered import or an import nothing uses is still cosmetic.
- An edit to a top-level function in an `app/` file now withdraws the selection. Before, the file read as cosmetic and selected nothing.
- A changed `namespace` line now counts as a change to the class.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.84.0...v0.85.0

## v0.84.0 - 2026-11-29

### Changed

- A config file whose returned array reads a variable is compared key by key again when that variable only ever holds a string, a number, a bool or an array. For example, `$isLive = env('APP_ENV') === 'production'` passed to `env('X', $isLive ? 'a' : 'b')`. A variable that can hold an object still makes richter read the whole file as changed.
- A change to `config/richter.php` alone no longer withdraws the selection. Only richter's commands read that file, so it now reaches only a file that names one of its keys or runs a `richter:` command.
- A change to the `$tools`, `$resources` or `$prompts` list of a `final` `laravel/mcp` server now selects the tests that name the server or post to its route, and keeps the selection determinable. On a server that is not `final`, the change still withdraws it.

### Fixed

- A diff that only deletes lines from a method, such as removing an `authorize()` call, now counts as a change to that method. Before, `richter:affected-tests` read it as cosmetic, reported a determinable selection and left out the tests behind the method.
- When a changed config key has no reader and the selection is withdrawn, `--explain` now still names the tests the other changed keys reach. The answer names the key without a reader.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.83.0...v0.84.0

## v0.83.0 - 2026-11-29

### Changed

- A changed config file now reaches only what can read a key whose value changed. richter compares the file's values at the base and the head. A string reaches a changed key when it is that key, a key above or under it, a start the code goes on to build, or a call for the whole file. A base test case that sets other keys of the same file no longer withdraws the selection. Each changed key still needs something that names it.
- richter reads the whole config file as changed when it cannot compare the values one by one. That happens for a new or renamed file, a changed statement beside the `return`, a variable from outside the array, `define()`, `__LINE__` or `__FILE__`, a reorder of the file's own keys, or more than 20 changed keys. [The docs](https://sandermuller.github.io/richter/affected-tests) list every case.

### Fixed

- When a changed fixture or config file withdraws the selection, `richter:affected-tests --explain` now also names a test that the file reaches through an app file that reads it. The answer names that app file. Before, such a test got "no axis matched it".

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.82.0...v0.83.0

## v0.82.0 - 2026-11-29

### Added

- `richter:affected-tests --explain` now has a fourth answer for a test that is not selected. When a changed fixture or config file would select the test but withdraws the selection, the answer names that file and the file that blocked it. The blocker is a file the analysis cannot place, or a support file under `tests/` whose tests cannot be listed. Before, such a test got "no axis matched it".

### Changed

- A script that `tests.subprocess_scripts` lists by its full path, and that no file under `tests/` names, now reaches no test. A smoke script you run by hand no longer makes the selection not determinable, whether it changes or reads a changed fixture. A script that only a wildcard entry matches keeps the old result.
- A file the analysis cannot place, such as a config file, no longer withdraws the selection when it names a changed fixture or config key only in a `//` or `/* */` comment. A docblock still counts. A fixture named only in such comments still withdraws it.

### Fixed

- The config-key scan now finds `config ('key')` with a space before the parenthesis, and `config(key: 'key')`.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.81.0...v0.82.0

## v0.81.0 - 2026-11-29

### Added

- `tests.subprocess_scripts` lists scripts under `tests/` that a test starts as a separate PHP process. A listed script's users are the files that name its file name, so its top-level code no longer makes `richter:affected-tests` not determinable.
- `tests.harmless_top_level_paths` lists support files whose top-level code, such as a `define()`, reaches only the tests that load the file or use what it declares. A listed file is followed like a file that only declares. The key does not apply to a file Pest loads for every test.

### Changed

- A new test file no longer makes the selection not determinable only because it includes support files. Its includes count as a change only for files that no other test loads.

### Fixed

- A file that includes a changed support file under `tests/` now counts as one of its users. Before, a test that loaded a helper only to reach another file's functions was missing from a determinable selection when the helper stopped loading.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.80.0...v0.81.0

## v0.80.0 - 2026-11-28

### Added

- `richter:affected-tests --json` and the MCP tool list every changed file that no analysis reads under `unreadFiles`. The reason text still names only the first 15.

### Changed

- A changed test file now selects itself and leaves the selection determinable. It counts the callers of the files it includes only when its includes changed.
- A path to another file of a fixture directory no longer counts as a read of the changed fixture, so a change to one fixture no longer selects the readers of every fixture beside it. A file that names the changed fixture, directly or through other data files under `tests/`, still counts.
- The graph cache format changed, so the first run after the upgrade rebuilds the graph.

### Fixed

- A change to a console command's `handle()` now selects the tests that run the command by its name or by an alias. Before, `affected-tests` could report a determinable selection without them.
- A command class that is listed as its own entry point is now answered by its artisan name. When the console cannot name it, the selection is not determinable.
- These now make the selection not determinable instead of missing tests:
  - a support class under `tests/` that runs code when it loads, or includes a file that does;
  - a changed file under `tests/` that drops or rewrites an include;
  - a changed file that adds an include while it also includes a file by a path that is not a literal.
  

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.79.0...v0.80.0

## v0.79.0 - 2026-11-28

### Changed

- A file of helper functions under `tests/` can now also hold upper-case constants and a `require_once __DIR__ . '/Other.php'` of a sibling that only declares functions, classes and constants. `richter:affected-tests` still maps it to its tests. A test that reads such a constant, or calls a function of the sibling, now counts as a user of the helper.
- When a support file cannot be mapped to tests, the reason now names the file that stopped the mapping and what that file uses, for example `tests/Support/worker.php runs top-level code, so the tests it reaches are not known (it uses runmaintenance() from tests/Support/Maintenance.php)`.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.78.0...v0.79.0

## v0.78.0 - 2026-11-28

### Changed

- `richter:affected-tests` now selects tests for an edit to a `laravel/mcp` attribute such as `#[Description]` on a final tool, resource or prompt that declares its own `handle()`. The edit counts as a change to `handle()`, so it reaches the server and its route. Before, it was not determinable (low confidence).
- A changed class with `#[TypeScript]` that no PHP outside `tests/` names no longer makes the selection not determinable. The tests that name it, the tests that use a support file that names it, and the tests that mention the type generator are selected. Any other mention of the class, a support file whose users cannot be listed, or application code that runs `typescript:transform` keeps it UNRESOLVED.
- A file of helper functions under `tests/` now maps to the tests that call its functions, directly, through another helper or a support class, or through a `use function` import. A helper with top-level code, or a caller that is neither a test nor a support file, still makes the selection not determinable.

### Fixed

- A file that is not a test and only imports a support class, such as a Pest dataset, now makes the selection not determinable. Before, it was dropped and its tests could be missed.
- An entry-point reference in a support file that cannot be followed, such as a hook in `tests/Pest.php`, is no longer dropped when another support file for the same entry point can be followed.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.77.0...v0.78.0

## v0.77.0 - 2026-11-28

### Added

- Added `laravel/mcp` servers as entry surfaces. A `Mcp::web()` or `Mcp::local()` registration links the server to the `handle()` of every tool, resource and prompt it lists, and a web registration links its `POST` route to the server. A change behind a tool now reaches `mcp::{server}` and the route, and a test that posts to the endpoint is selected.
- Added test selection for changed files that no analysis reads. A support class under `tests/` selects the tests that use it. A model factory selects the tests that name its model or the factory class. A config file that no package ships, a seeder, a fixture, and a file outside the directories Laravel loads select the tests that name them, and the code that names them is analysed as changed.
- Added the `tests.inert_paths` config key: more globs for changed files that cannot change a PHP test's result.
- Added `mcp-unread::` markers for an MCP server that richter could not read in full: a URL that is not a literal, a primitive list that is not all `X::class`, a list filled in code, a trait on the server, or a listed skill.

### Changed

- `richter:affected-tests` is no longer determinable (exit 2) for a diff that changes `composer.json`, `composer.lock`, the PHPUnit config, an `.env` file, a language file, `bootstrap/`, a config file that a package also ships, PHP under a Composer autoload path outside `app/`, or a file under `tests/` whose users richter cannot list. It returned a determined selection that ignored these files.
- A closure wrapped in `CallQueuedClosure::create()` is no longer an unresolved dispatch site, with or without `name()`, `onQueue()`, `onConnection()`, `onGroup()`, `delay()`, `withoutDelay()`, `afterCommit()` or `beforeCommit()` on it.
- A dispatch of a private or protected method's own parameter, such as `Bus::batch($jobs)` in a helper, is no longer an unresolved dispatch site when every caller passes an array of named jobs. The dispatching method now has an `action-to-job` edge to each of those jobs.
- A Pest `pest()->extend()` or `->use()` chain now binds a support class as `uses()` does, so a route that only such a class names makes the selection not determinable.
- A changed test that other tests extend now selects those tests.
- `--explain` names the changed support file, factory, config file, seeder or path that put a test in the selection.
- The graph cache format changed, so the first run after the upgrade rebuilds the graph.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.76.0...v0.77.0

## v0.76.0 - 2026-11-25

### Added

- Added a tier-2 migration hazard for a migration that changes existing rows: an update, upsert, delete or truncate, a pivot sync or detach, or the same statement in raw SQL. Inserts, writes to a table the migration creates, and an `up()` that first returns in `production` draw nothing.
- Added a check of where a moved authorization check runs. When a diff removes a check and adds it elsewhere, richter reports a finding that names both places where every controller action reaches the new one, and keeps the tier-3 hazard where an action does not.
- Added route-file middleware for files with a `namespace` line, and `Gate::forUser()`, `Gate::inspect()` and `can()` on a user variable to the auth lane. A check whose answer nothing uses guards nothing.
- Added test-selection links from model factories to the app code they run, from a view to the Livewire components it embeds, from a test to a route its URL helper or data provider names, and from a trait method to the using class.
- Added `casts` and `hydrates` edges, so a change to a cast class, accessor, boot hook or observer reaches the relations that load its model.

### Changed

- A route whose only auth middleware is an optional login, one that provably lets every guest through, now reads as `public` instead of `authed`. A write behind it gets a `PUBLIC_WRITE` unless Brain's trusted route settings list it. This applies only when richter reads the booted router.
- A class that extends a framework auth middleware but that richter cannot show refuses a guest no longer counts as a guard in the cross-checks.
- A form request's deleted `authorize()` and a model's deleted `$hidden` are now tier 3. They were tier-2 contract breaks.
- The text, Markdown and HTML reports print one entry for a middleware that several routes of one file lost. JSON, the gate and the risk level still see every hazard.
- Test selection no longer selects every test that loads a relation to a changed model, and a support file's tests count only when no test names the entry point.
- The minimum `laramint/laravel-brain` version is now 2.7.1.
- The graph cache format changed, so the first run after the upgrade rebuilds the graph.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.75.0...v0.76.0

## v0.75.0 - 2026-11-20

### Added

- Added call edges for a method called on a model that a relation loaded: `$post->author->notify()` links `User::notify`, and so does `$author->notify()` after `$author = $post->author`.
- Added the value of a `foreach` over a to-many relation as a typed model: in `foreach ($post->comments as $comment)`, `$comment->publish()` links `Comment::publish`.
- Added scope edges on a relation's query builder: `$post->comments()->published()->get()` links `Comment::scopePublished`, or a `published()` method with the `#[Scope]` attribute. A scope declared on a parent model or a trait is found too, and builder calls such as `where()` or `orderBy()` can come before it.

### Changed

- The graph cache format changed, so the first run after the upgrade rebuilds the graph.

### What's Changed

* Update boundwize/structarmed requirement from ^0.19 || ^0.20 to ^0.19 || ^0.20 || ^0.21 by @dependabot[bot] in https://github.com/SanderMuller/richter/pull/12

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.74.0...v0.75.0

## v0.74.0 - 2026-11-20

### Added

- Added reach through a dispatched factory call that declares an app return type, such as `dispatch(SendInvoice::forOrder($order))`. The call links to every dispatch target under that type and no longer counts as an unfollowable dispatch, so `affected-tests` can stay determinable.
- Added reach from a method to a form request its parameter is typed as, and to an app class a contextual attribute names (`#[Give(ReportGenerator::class)]`). A change to the request's `rules()` now reaches the action that receives it.
- Added call edges for a method called on a new instance: `new Formatter()->format()`.
- Added relation chains that start at an own method with a declared model return type: `$this->post()->author`.

### Changed

- `affected-tests` no longer selects a test only because it imports a model that relates to the changed model, or a model that a changed policy governs. A change to a model with many relations now selects far fewer tests.
- The graph cache format changed, so the first run after the upgrade rebuilds the graph.

### What's Changed

* chore: use sandermuller/rector-preset by @SanderMuller in https://github.com/SanderMuller/richter/pull/9
* Bump zizmorcore/zizmor-action from 0.7.1 to 0.8.1 by @dependabot[bot] in https://github.com/SanderMuller/richter/pull/10
* Update boundwize/structarmed requirement from ^0.19 to ^0.19 || ^0.20 by @dependabot[bot] in https://github.com/SanderMuller/richter/pull/11

### New Contributors

* @SanderMuller made their first contribution in https://github.com/SanderMuller/richter/pull/9

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.73.0...v0.74.0

## v0.73.0 - 2026-10-29

### Added

- Added reading of the other `laravel-fluent-validation` forms: `RuleSet::from([...])`, `RuleSet::define(fn (FluentSchema $r) => [...])` and `RuleSet::make()->field(...)` returned from `rules()`, and a `schema(FluentSchema $rules)` method whose chains start from `$rules`. Each form is read whole or not at all.
- Added reading of keys written as string constants of the class, through `self::`, or through `static::` when the class or the constant is final.

### Changed

- The boundary hazard and the dropped request field finding now cover requests written in those forms, so both can appear where they were silent.
- Fields under constant keys are compared for the first time, so the boundary hazard can also appear on string rules written under `self::` keys.
- A field both `rules()` and `schema()` declare is read from `schema()` when the class itself uses `HasFluentRules`, and is not compared when the trait comes from elsewhere.

### Internal

- Pinned the dev dependency `phpstan/phpstan` below 2.3.4, where Rector crashes; consumers are not affected.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.72.0...v0.73.0

## v0.72.0 - 2026-10-28

### Added

- Added reading of `laravel-fluent-validation` chains, such as `FluentRule::string()->required()->max(255)`, as the rules they compile to. A chain richter cannot read with certainty still reads as unknown: a macro, `when()`, a rule object, a chain inside an array, or a bare `accepted()` or `declined()`.

### Changed

- The boundary hazard (a validation constraint dropped) and the dropped request field finding now cover fields written as FluentRule chains, so both can appear on applications that use them.

### Internal

- Bumped the zizmor action.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.71.0...v0.72.0

## v0.71.0 - 2026-10-28

### Added

- Added a finding for a field a changed frontend file stops sending while the route's form request or inline validation still requires it. It never moves the risk level, and `payload_parity` settings and `--no-payload-parity` cover it. Rules written as FluentRule chains are not read yet, so the finding stays silent on them.

### Changed

- A named `--head`, `--head=HEAD` included, no longer checks test references, because `tests/` describes the working tree, not that commit. Entry points carry no test tag, and a no-hazard change that reaches a surface reads `medium`, so `--fail-on=medium` with `--head` can now fail.
- Under a named `--head`, `task-slice` lists every kept surface in `unreferencedKept`.

### Fixed

- Fixed a `--head` replay marking a route as test-referenced through a test added after the replayed commit.

### Internal

- Aligned the CI workflows, Dependabot and zizmor config with the repo-init template, and applied pending Rector rewrites.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.70.0...v0.71.0

## v0.70.0 - 2026-10-19

### Added

- Added the risk cause under the stat tiles in the HTML report, as the text and markdown reports print it.

### Changed

- A removed member's hazard now takes the reach of its class's surviving members, so its risk level can rise.
- A changed `ShouldQueue` or `Dispatchable` class outside `\Jobs\` now reads `unresolved` when the graph has unresolved dispatches.
- `entryPointKeepSet.kept` and the task-slice `kept` list now follow the order of `entryPoints`.
- A spread in a dispatched array is now an unresolved dispatch site.
- A `new` of a non-dispatchable class in an accumulated job array is no longer an unresolved dispatch site.
- Middleware groups apply `bootstrap/app.php` calls in Laravel's order, and `group('name', [...])` is now read.
- A `bootstrap/app.php` that calls `withMiddleware` now hides the app's Kernel groups, as in Laravel 11+.
- The graph cache format is now 28, so existing caches rebuild once.
- A cache entry with a missing or mis-typed unparseable-files flag, or no node metadata, is now refused.

### Fixed

- Fixed task-slice grading every kept surface as unproven, which kept the risk at medium or higher.
- Fixed model hazards reading the wrong array in a combined declaration such as `$fillable = [...], $guarded = [...]`.
- Fixed a sibling read on a parameter taking the type of a same-named property.
- Fixed a local tested two ways keeping one absence style; sibling-read findings can appear or disappear.
- Fixed missing group-size notes for `appendToGroup`, `prepend`, a second call on one group, and `group()`.
- Fixed a tier-3 middleware hazard for a guard that a group both appends and removes.

### Internal

- Added StructArmed to the QA workflow (#3), thanks @samsonasik.
- Raised the dev floor of `symplify/phpstan-rules` to `^14.19`.
- Tests now fail on any process they do not fake.

**Full changelog:** https://github.com/SanderMuller/richter/compare/v0.69.0...v0.70.0

## v0.69.0 - 2026-09-15

Three dependency releases landed at once. `laravel/mcp` reached 1.0, Laravel Brain moved the edge
that links an event to its listener, and `nikic/php-parser` added a node type that broke the hazard
lanes' types. This release takes all three.

### Changed

**Brain 2.7 draws the listener link from the event class, and Richter's floor moves with it.** The
link used to run from the event's `__construct` under the type `action-to-listener`. It now runs
from the event CLASS under `event-to-listener`. Richter passes Brain's edges through, so the graph
changed shape without a line of graph code changing.

The new source is the better one. Someone asking what a listener answers to wants the event, and the
constructor was a hop that carried no meaning of its own — a reach query for the event class already
had to walk one `declares` edge further out to find the listener at all.

| | Source node | Edge type |
|---|---|---|
| Before | `App\Events\PostPublished::__construct` | `action-to-listener` |
| After | `App\Events\PostPublished` | `event-to-listener` |

**This raises the `laramint/laravel-brain` floor to `^2.7.0`.** Brain 2.6 does not draw the new edge,
so the two cannot be supported at once. If your lock pins an older Brain, take it along in the same
command — Composer will not upgrade a package Richter does not force:

```bash
composer require --dev sandermuller/richter -W
```
The graph cache format version moves to 27, so no cached graph survives the change. Nothing to do:
the next run rebuilds.

### Added

**`laravel/mcp` 1.0 is supported.** The supported range is now `^0.8||^0.9||^1.0`, and `composer.json`
carries a matching `conflict` entry so an unvalidated release still fails at resolution time rather
than at boot. Richter's MCP surface needed no code change: 1.0's breaking changes are the protocol
handshake, HTTP header validation, session IDs and OAuth, and Richter only defines `Tool`, `Resource`
and `Server` classes.

The tools and resources were verified against `laravel/mcp` v1.0.0, v0.9.5 and v0.8.0.

One note if you also run `laravel/boost`: Boost v2.9 is the first release that permits
`laravel/mcp` 1.0. An older Boost holds you at `^0.9`, which Richter supports just the same.

### Fixed

**The hazard lanes read a call's arguments through the type every placeholder shares.**
`nikic/php-parser` 5.9.0 added `ArgPlaceholder` — the `?` of PHP 8.5 partial function application —
and widened a call's argument list to carry it. The lanes named the older union, so static analysis
reported an error at every call site the moment a project resolved the new parser. They now name the
supertype, which holds across the whole supported `^5.0` range. No behaviour changes; the lanes
already read nothing but real arguments.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.68.0...v0.69.0

## v0.68.0 - 2026-09-03

`richter:affected-tests` selected far too much, and could not tell you why. This release fixes the
first and answers the second.

### Changed

**The import axis runs one way now, and your selections will get smaller.** It selected every test
importing any class in the change's callers **and** its dependencies. The dependency half is the
reverse relation: the changed code calls Y, Y did not change, and a test importing Y exercises Y
rather than the change.

Measured across four diffs of different shapes — a controller, two enums called from throughout an
application, and a small helper — the dependency half accounted for **97-99% of the entire
selection**. One diff went from 776 test files to 2.

Nothing replaces it. Every case it could have protected already belongs somewhere:

| A test that… | Selected by |
|---|---|
| imports the changed class | the changed-class half of this axis |
| imports a class that calls the change | the caller half of this axis |
| drives an endpoint reaching the change | the entry-point axis |
| imports a class the change calls | nothing, on purpose |

A narrower rule — keeping dependencies at depth 1 — was considered and rejected on the same ground:
the callee still did not change.

**Read this if you have tuned around the old breadth.** Selecting fewer tests is the point, but it
is a real change to what the command returns. The half had never been exercised by a test — the
result builder hard-coded an empty dependency list — so no case it was protecting was ever written
down. Both directions are pinned now. If your selection loses a test that genuinely exercises a
change, that is a bug worth reporting: under-selection is the one direction this command must not
fail in.

### Added

**`--explain=<test path>` — why is this file in the selection, or why is it not?**

```text
$ php artisan richter:affected-tests --explain=tests/Feature/PostTest.php
tests/Feature/PostTest.php IS in the selection.
  - the diff changed this file
  - it references entry point route::PATCH::/api/posts/{post}
  - it imports App\Services\PostPublisher (a caller of the change)
```
Every reason is listed, not the first that matched — the useful question is usually whether *one* of
them is the weak one. An import reason says whether the class changed or merely calls the change,
because those warrant different amounts of trust.

The answers for a file that is not selected are deliberately bounded to three: a configured
`tests.unrunnable_paths` glob excluded it, it is not a file any axis could name, or no axis matched
it — the last naming how many entry points and classes were consulted. Past those the command does
not know, and a diagnostic that guesses is worse than one that stops.

It takes `--json` for the same answer as a sparse document, refuses `--plain` for the reason `--json`
does, and never changes the exit code — asking about one file must not change what the command says
about the whole diff.

### Internal

`SelectionProvenance` records why each file was selected as the axes run, rather than recomputing it
afterwards: a second pass deriving "which axis would have matched this" is a second implementation of
the selection rule, and two implementations of one rule drift. It reaches the command through an
out-param rather than a document key, so it cannot leak into MCP structured content the way a
document field does. The class is `@internal`.

`AffectedTests::select()` takes one more optional by-reference parameter; existing callers are
unaffected.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.67.0...v0.68.0

## v0.67.0 - 2026-09-02

`richter:affected-tests` selected tests a runner cannot execute, could not say how much of the suite
it had selected, and dropped frontend specs the diff itself added. All three are fixed. Sourced from
production dogfooding: a consumer running the command as a real pre-commit gate.

### Added

**`tests.unrunnable_paths` — the tests your runner cannot execute.** Richter reads nothing from
`phpunit.xml`. It scans the whole `tests/` tree, so a Dusk case is discovered like any other test —
and passing explicit paths to `php artisan test` bypasses your testsuite definitions, so every
selected browser file dies in `DuskTestCase`. One consumer measured **482 failures from a change that
broke nothing**.

```php
// config/richter.php
'tests' => [
    'unrunnable_paths' => ['tests/Browser/*'],
],
```
Globs are relative to the project root, and `*` crosses `/`. The default is empty: an unconfigured
project gets the selection it got before, byte for byte.

Two design calls worth knowing about.

**The key is named for what the runner cannot execute, not for phpunit's `<exclude>` entries.** Those
are different sets. One testsuite may exclude a directory that another testsuite runs — an `Api`
directory excluded from `Backend` and run under `API` is the common shape — and keying on the excludes
would drop tests that do run. That is under-selection, the failure this command exists to prevent.

**An excluded test is still coverage.** The exclusion applies to the selection, never to test
discovery. A route covered only by a browser test keeps its `[test-referenced]` annotation in
`detect-changes` and `impact`, and still feeds the risk level. Only the list of files to run drops it.

**Three fields saying how large the selection is.** A selection can cover most of the suite and still
report `determinable: true` with no reasons — correct by the contract, and useless to a caller who
cannot see it.

| Field | Meaning |
|---|---|
| `testsTotal` | Runnable test files in the **suite**, after removing the unrunnable paths |
| `testsShare` | `tests` divided by `testsTotal`, two decimals |
| `testsExcluded` | Files **this run** dropped as unrunnable |

The prose report prints the same thing under the count, and `--plain` does not: that output feeds
`php artisan test $(…)`, where an extra line arrives as a file argument to the runner.

The share never withdraws a selection. A selection covering most of the suite is large, not
untrustworthy, and `determinable` already answers the second question. There is no threshold, because
the share worth acting on depends on a suite's wall-clock cost — a number only the caller knows.
Branch on `testsShare` in your own wrapper.

### Fixed

**A frontend spec the diff itself changed was never selected.** Changed PHP test files seed the
selection; frontend specs had no equivalent, so a spec added by the diff was invisible while a PHP
test in the same position was named. They are seeded now, matched on the path alone, so a spec
outside every configured frontend path still counts.

The endpoint-reference axis is unchanged and now documented rather than quietly assumed: a spec is
suggested when it references a route the diff reaches, so a spec for a pure function has no endpoint
to match. If the diff changes it, the seeding names it.

### Internal

`AffectedTests::select()` takes three new optional parameters (the changed specs, the suite's runnable
files, the unrunnable globs); existing callers are unaffected. `TestReferenceIndex::runnableFiles()`
and `FrontendTestIndex::isSpecFile()` are new. The three fields reach MCP structured content and the
`affected-tests` output schema, since that tool passes the selection through wholesale.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.66.0...v0.67.0

## v0.66.0 - 2026-09-01

Nothing built the graph on purpose. `richter:warm` does, and `--check` tells you whether the one you
baked is actually being used.

### Added

**`richter:warm` — build the graph deliberately, and check the stored one still matches.** Every
build was a side effect of a report, so a consumer who wanted a graph baked at deploy time had no way
to ask for one. Worse, no way to find out whether the baked one was being used: the cache is
failure-tolerant by design, so a hosted process whose entry no longer matches rebuilds on every cold
container with nothing in the logs to say so.

```bash
php artisan richter:warm          # build it and store it
php artisan richter:warm --check  # does the stored entry still match this tree?
php artisan richter:warm --json   # for a deploy step to branch on
```
`--check` names the input that differs rather than reporting that one does:

```text
The cached entry does NOT match this tree — every run rebuilds.
  reason       inputs-changed
  differing non-file inputs: php (8.5.8 → 8.5.9)
```
That example is the one worth knowing about. The PHP version is part of the fingerprint at full patch
precision, so a build container on 8.5.8 and a runtime on 8.5.9 miss on **every request, forever**,
silently. `--check` is how you see it, and it exits non-zero so a deploy step can gate on it.

It also separates a **stale** entry from a **broken** one. A corrupt entry reports `UNUSABLE`,
because a rebuild will not fix it and someone has to remove the file — the opposite response from
waiting for the next build.

A matching entry is not rebuilt: the fingerprint sweep is already the currency check, so `warm`
reports `already current` rather than implying a build. `--check` builds nothing and writes nothing,
though it does revive the stored graph — the verdict is the path a real run takes, not a cheaper
approximation of it.

[The graph-cache page](https://sandermuller.github.io/richter/graph-cache#baking-an-entry-at-deploy-time)
now covers baking an entry at deploy time, including what a prebuilt cache buys and what it does not:
it removes the build, not the fingerprint sweep, which runs on every call in every process.

### Fixed

**A partially written cache entry could replace a good one.** The write renamed its temp file
whenever `file_put_contents()` returned anything but `false`. That value is a byte count, not a
success flag, so a full disk or a killed process renamed truncated JSON over the previous entry.

The trade was bad in both directions: the old entry decoded and cost nothing, while the truncated one
decodes to nothing — so every subsequent run rebuilt, until someone deleted the file by hand. A
failed write should cost one rebuild, not every future one. Now the complete payload lands or nothing
does. A failed rename also left its temp file behind; those are cleaned up.

**A cache read said only "no", never why.** It refused an entry for six different reasons — absent,
undecodable, a fingerprint mismatch, and three separate payload rejections — while the merge-base
read validated a smaller set. So an entry whose inputs were current but whose edge list was corrupt
could be reported as a fingerprint mismatch: a false statement about a file whose fingerprint is
fine, pointing at a rebuild that cannot fix it. Reads now carry their reason, which is what lets
`--check` tell stale from broken.

### Internal

The cache file is now decoded once per call and shared between the two readers, instead of being
opened separately by each. A caller wanting a verdict from one and a reason from the other could
otherwise straddle a concurrent write and describe two different entries as one.

`GraphCache::warm()`, `GraphCache::inspect()` and the four new value types are `@internal`.
`mergeBase()` takes an optional decoded entry; existing callers are unaffected.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.65.0...v0.66.0

## v0.65.0 - 2026-09-01

`impact` and `trace` both need an exact node id, and until now nothing cheap produced one. `locate`
is the orientation step that does.

### Added

**`locate` — where a symbol or a file is, with no walk.** Every existing tool that reports a
location computes something expensive first: `impact` pays a full blast-radius walk, `trace` needs a
second symbol, and the entry-points resource covers entry surfaces only. So a caller who did not
already know the exact FQCN had to guess it, or run `impact` to discover it and discard the rest.

`locate` takes a symbol (an FQCN or substring) or a project-relative file, and returns the matching
node ids with their kind and defining `file:line`. It walks no edges, so it costs nothing beyond the
graph load a session has already paid for. It ships as an MCP tool and as `richter:locate`, with
prose, `--json` and `--markdown` output.

```bash
php artisan richter:locate --symbol="App\Models\Post"
php artisan richter:locate --file=app/Models/Post.php
```
Four things about how it answers are worth knowing before you use it:

**A miss is data, not an error.** `richter:locate` exits 0 when nothing matches. That is deliberately
the opposite of `richter:trace`, which errors on an unresolvable symbol because an empty trace would
read as "no path" — the one misleading answer it must never give. "Nothing named X, nearest are Y and
Z" has no such second reading; it answers the question that was asked. Every miss carries a lead: the
nearest node ids, a known file sharing the queried name, or the denominator that separates a wrong
name from an empty graph (`graphNodeCount` for a symbol, `graphFileCount` for a file). The lead
reaches the `--json` document and the MCP structured content too, so a script never sees a bare empty
list where a reader gets an explanation.

**`kind` is omitted when it cannot be proven.** It labels what an id addresses — a vocabulary prefix
(`route`, `model`, `command`, …), `class`, or `member` — but Laravel Brain owns the node vocabulary,
and some id shapes are genuinely ambiguous. `A::m` is a global-namespace class member and a prefix
richter does not know, at the same time. An absent `kind` means "richter cannot prove it", never
"this has no kind".

**Two surfaces, two defaults for `limit`.** The MCP tool caps at 15 by default, because a tool
response lands in an agent's context window. The command applies no default cap, because a CLI
`--json` document is a complete machine contract — a script has a disk. `total` and `bounded` are on
both, so a capped list can never read as complete.

**A file path is matched exactly before anything is normalised.** The graph records an absolute path
whenever the build root was empty or the file sat outside it, so normalising an input first would
rewrite such a path into a relative form the graph does not hold, turning a hit into a miss. The
accepted grammar is deliberately narrow — a project-relative path, a `./` prefix, or an absolute path
the graph holds — and repeated separators, `..` segments and backslash separators are not resolved.
Resolving path forms inconsistently is how a file that *is* in the graph comes to look absent.

`locate` matches node **ids**, not source text, at identifier boundaries. `Post` matches
`App\Models\Post`, never `PostContainer`. It finds a symbol; it cannot find a behaviour.

### Fixed

**`task-slice` is named in the MCP server instructions.** It had been missing since the tool shipped,
so an agent reading only the server instructions could not discover it. The tool-name assertions are
literal strings, which is why the omission passed the suite.

### Internal

Matches are sorted by node id before the cap is applied, so the visible page does not depend on the
order the graph was built in. `CodeGraph::definedFiles()` and the widened
`MarkdownFormatter::pathCell()` are both marked `@internal` — shared inside the package, not a
consumer promise.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.64.0...v0.65.0

## v0.64.0 - 2026-09-01

The MCP tools now return bounded responses an agent can actually carry, exposure annotations gained
runtime router evidence that can lower a false HIGH, and the laravel-brain floor moves to 2.6.

### Changed

**MCP structured content is bounded by default.** The full `impact` document on a hub symbol of a
large application measures in megabytes — several times an agent context window. The `impact` and
`detect-changes` tools now cap their breadth arrays at 15 entries in their existing order and
restrict the per-entry maps to the entry points still shown. The bound is honest: `bounded` says
whether anything was held back, and every capped array carries its full count in a `…Total` field
(`entryPointKeepSet` carries `keptTotal`). Hazards, `verification`, and the risk verdict are never
capped.

Two new optional tool arguments drill down: `full: true` returns the uncapped lists and maps —
**pass `full: true` for the previous payload** — and `entries: [...]` keeps named entry points
visible past the cap, deduplicated, with their map values intact. Invalid argument types are
rejected as tool errors, also on an empty diff.

The prose caller/dependency hop sections (the CLI text report and the MCP text block) now cap at
the same 15 with an "… and N more" tail. CLI `--json` is unchanged: the complete, uncapped machine
contract.

**`laravel-brain` floor raised to `^2.6`.** Brain 2.6 widened its exposure classification — the
ancestry walk covers all four framework auth bases, named middleware groups are expanded, and
`auth.basic` joined the auth patterns. Richter's contract tests, cross-check lanes and docs now pin
that behaviour; supporting 2.5 beside it would leave the upstream contract unpinnable. Run
`composer update laramint/laravel-brain` when upgrading.

### Added

**Runtime router evidence on exposure — levels can move DOWN.** When the analysis runs against the
booted working tree, richter reads the router's fully expanded middleware stack for every
`[public]`-classified route and every `PUBLIC_WRITE` carrier. A recognized guard that survives the
stack is noted beside Brain's finding with the group it arrived through (`the booted router shows Authenticate (via middleware group 'web') on this route`), lands in `--json` and MCP structured
content as `entryPointRuntimeGuards`, and feeds the hazard reach class through the existing
cross-check door — `public-write` can become `gated`, HIGH become MEDIUM.

This is the opposite of richter's usual upward level drift: benchmark controls pinning
`public-write` reach should be re-graded rather than read as a regression. The lane is fail-closed
— silent under a named `--head`, on a foreign checkout, in benchmark replays, on colliding
registrations with differing guards, on excluded (`withoutMiddleware`) guards, on unresolvable
aliases, and on every router failure. It sees what no static parse carries: runtime-registered
groups and aliases, controller `HasMiddleware`, and exclusions.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.63.1...v0.64.0

## v0.63.1 - 2026-08-31

A test in 0.63.0 read the repository it ran in, and turned five matrix legs of that release red. No shipped behaviour changes.

### Fixed

**A test asserted against real git instead of a fake.** The new MCP `head` coverage called `detect-changes` with no git fake, so it ran a real diff against the configured `origin/main`. That ref resolves in a branch checkout and does not in a tag-ref checkout, where no remote-tracking ref exists — so the test passed on the push that introduced it and failed on the tag-ref re-run of the very same commit.

Git is faked now, and the assertion is the one that was always meant: omitting `head` produces the same document as passing `HEAD` explicitly. Verified in a detached checkout of v0.63.0 with its remote removed, which is the tag-ref shape — the old test fails there with the exact message CI reported, the new one passes, and so does the rest of the suite.

### Upgrade note

Test-only. No source, payload, configuration, exit code or documentation changes, and nothing about 0.63.0's behaviour was wrong: `richter:task-slice`, the keep set and the MCP `head` argument all work as that release describes. This exists so the released tag has a green matrix.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.63.0...v0.63.1

## v0.63.0 - 2026-08-31

Richter can now say which entry surfaces the work in front of you owns, and give an agent one document to act on. Sourced from production dogfood.

### Added

**A keep set: the surfaces this task owns.** `detect-changes` reports what a diff reaches. On a change that touches a widely referenced class that is most of the application, and 0.61.0's ranking only decides which of those rows you meet first — not which of them belong to the work in front of you. Answering that second question has meant dropping hub fan-out by hand.

Richter now learns hubs from configuration:

```php
'task_slice' => [
    'hub_paths' => ['app/Providers/AppServiceProvider.php'],
    'hub_path_prefixes' => ['app/Admin/'],
],
```
**Both lists empty means off**, and that is the default. A project that has not described its hubs keeps every surface. No measurement produced a rule for hub-ness — two applications gave no defensible threshold, and a real hub list names a service provider, a shared client and one model, a set the measurement explicitly could not derive — so a shipped default would be a guess presented as a finding.

The machine payload carries the split as `entryPointKeepSet`; `entryPoints` still carries every surface, and the count beside the list is still the full total. The prose reports fold hub-reached rows under their shared cause, in the register the association fold already uses: it names the cause rather than saying "more".

Two kinds of surface are always kept. One whose **own file is in the diff** — you edited that class, you did not merely touch the hub behind it. And one **nothing explains**: the routes a changed frontend file references are never attributed, so a rule that dropped the unexplained would drop exactly what a frontend change owns.

**`richter:task-slice` composes the rest.** One command, one graph walk: the kept surfaces, which of them no test PROVES, the hazards, the findings, what the risk level graded and did not verify, and the test list.

```bash
php artisan richter:task-slice --base=HEAD~1 --head=HEAD
```
"No test proves it" is deliberately wider than "no test references it": a surface reached only by a test with no behavioural assertion the scan recognises is reported too. When the keep set is empty and the diff is not, `runImpact` names the classes to analyse instead — a loader or a data object is not an entry surface, and answering "nothing" there would be worse than answering with the fan-out.

The command is available over MCP as `task-slice`.

**The MCP `detect-changes` tool takes a `head` ref.** The CLI has had `--head` for as long as the option has existed; the tool accepted only `base`, so an agent analysing a task parent against a committed state could not use it at all.

### Fixed

**A PHPStan bootstrap fix shipped in 0.62.0 was itself intermittent.** It defined `LARAVEL_VERSION` from `Application::VERSION` behind a `class_exists()` gate; reading that constant needs the class to autoload inside PHPStan's own process, and where that did not happen the define was skipped and the analysis aborted on the undefined constant again. Composer's installed-versions map is now the fallback, which needs no autoload. Affects contributors running the suite, not consumers.

### Upgrade note

No exit code changes, and **nothing is folded, dropped or re-graded unless a project configures `task_slice` hub paths.** With the default empty configuration every report is byte-identical to 0.62.0 apart from one added payload key.

**`entryPointKeepSet` is a new key on the `detect-changes` document**, present whether or not hubs are configured. A consumer asserting an exact key set sees it; every existing key keeps its meaning and position.

**Once hubs ARE configured**, the prose reports move: hub-reached rows leave the inline list and appear as a folded line naming their cause. The count beside the list does not move, and `entryPoints` still carries every surface.

**The `affected-tests` selection is never narrowed by a hub list.** `richter:task-slice` can report a selection as *less* determinable — the list is computed for the whole diff, so it is not complete for a folded keep set — and that is the only direction a hub list can move a test decision. Nothing here reaches `risk`, `--fail-on` or the gate.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.62.0...v0.63.0

## v0.62.0 - 2026-08-30

The machine payload now lists entry surfaces in the order the reports print them. Sourced from production dogfood and an external review.

### Changed

**`entryPoints` is in reading order.** The prose formats have ranked entry surfaces by how specifically the diff explains them since 0.61.0. The `--json` document and the MCP tool kept the raw graph-walk order, and nothing said which was which. On a report with hundreds of surfaces the two lists could share no prefix at all: an agent reading the machine list from the top met the label order 0.61.0 set out to replace, while the attribution that would have reordered it sat unused in the same document.

A prefix of `entryPoints` is now the prefix a human sees. `entryPointTestReferences` is keyed off the same ordered list. `richter:impact` is ordered too — it analyses a single symbol and has no attribution to rank on, so its rows keep the plain label order they have always had, but its payload copied the walk order, so one command printed its two outputs two ways.

There is one implementation of that order, called by both surfaces. A shared sort KEY would not have prevented this divergence; only a shared call does.

### Fixed

**The ordering was not total.** `command::` surfaces render without their arguments, so two commands differing only there produce one label between them. They tied, and a stable sort then returned whatever order the walk supplied — the reported order depending on graph traversal rather than on the ranking. The key now ends on the node id.

### Added

**The array order is documented where an agent looks.** The MCP `entryPoints` field had no description at all. It has one now, and the detect-changes and output-format pages say the array carries the reading order rather than the walk order.

**What ranking does not do is documented as well.** `ownReach` ranks how specifically the diff explains a surface, not how much the surface has to do with the task. A changed Livewire class or enum that reaches a single surface ranks alongside a command the same commit added, so the first rows are not a checklist of what a feature owns. Nothing is folded, and that remains deliberate.

### Internal

The sibling-read taxonomy's own history argued for an entry the table forbids: it listed `isset()` among the soft forms found one spelling at a time, which 0.61.3 reclassified as a null test. A later edit reading the history rather than the table is how the entry would return. Both comments also wrote `isset('')`, which is not valid PHP.

A PHPStan bootstrap file now guarantees `LARAVEL_VERSION` before Larastan's stub-file extension reads it. Larastan defines it from an application it boots; on this repository's CI runner the constant was undefined by the time the extension ran, aborting the analysis before a single file was read. Why that boot leaves nothing behind there is not established — the same versions and command pass locally from a wiped `vendor/` — so this removes the dependency on it rather than repairing it.

### Upgrade note

No payload key, exit code or configuration changes, and no surface is added, folded or dropped: the same entry points are reported, in a different array order.

**`entryPoints` array order changes for machine consumers.** A test pinning a JSON row by index, or code taking the first N entries expecting walk order, sees different values. That order was never a documented contract, and taking a prefix is now the supported thing to do rather than a mistake. `entryPointTestReferences` key order follows it; JSON object key order carries no meaning, and no other key moves.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.61.3...v0.62.0

## v0.61.3 - 2026-08-30

The sibling-read lane now decides every guard by one rule instead of by a list of spellings, which closed a gap and removed two entries that never belonged. Sourced from production dogfood and an external review.

### Fixed

**`== null` and `!= null` were not recognised at all.** They match `''`, `0` and `false` as well as `null`, so they tolerate an absent value the way `! $x` does, and a read guarded by one was reported as bare. `=== null` matches `null` alone and correctly stays hard.

**`isset()` never belonged in the tolerance set.** `isset('')` and `isset(false)` are both true, so an empty string passes it exactly as it passes `=== null`. A read guarded only by `isset()` has been suppressed since this lane shipped — the founding defect class, written with a different function.

**A nullsafe `?->` did not belong either.** It short-circuits on `null` and on nothing else; an empty string continues into the call and fails there.

### Changed

**One rule now decides the whole guard vocabulary, and it is written down.** It asks two questions in order. Does the construct SUPPLY a value where the property is absent? Then it is soft, and nothing else matters — `??` hands the caller something usable, which is this lane's founding shape. Otherwise: does it TOLERATE an absent value, treating it the same as an empty one, or DISCRIMINATE it, detecting `null` while an empty string walks past?

Every construct is now classified against that rule in the source, including the hard ones, so an omission is a visible gap in a stated decision rather than a silent absence. Five soft spellings had arrived one at a time from outside; applying the rule to everything found the sixth gap and — more usefully — the two entries that should never have been in the set, which no amount of adding entries would have surfaced.

### Upgrade note

No payload key, exit code, configuration or contract changes.

**Both reclassifications make the lane report MORE**, and this is the first movement in that direction in this sequence. A read guarded only by `isset()` or only by `?->` was silently suppressed before and is now reported. The `== null` change moves the other way, adding a tolerated form.

**The size of that movement is unmeasured, and this note is not going to guess at it.** Two production corpora were checked: neither writes loose null comparisons at all, and both write `isset()` only where this lane records nothing — on untyped decoded-JSON receivers in one, inside generated struct classes in the other. Measuring the guard vocabulary needs a codebase with looser style, not a bigger one. Until then these entries are justified by the rule rather than by a base rate.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.61.2...v0.61.3

## v0.61.2 - 2026-08-30

The sibling-read lane knew some of PHP's ways of tolerating an absent value and not others, so it reported reads the source had already guarded. Sourced from a 120-commit consumer sweep and an external review.

### Fixed

**`$this->flag ??= false` read as an unguarded read.** It reads the property and supplies a default when the value is absent, which is exactly what makes a read soft. PHP's coalesce operator and its coalesce-assign operator are different node types, and only the first was recognised — on the property itself and on a local it had been assigned to alike. In a consumer's sweep of 120 commits this produced the only false positive, and it happened to be the only finding the declared-type nullability source has yet produced.

**Truth was sampled rather than enumerated.** `!`, a ternary condition and `if` counted as tolerance of an absent value; `elseif`, `while`, `do-while`, `for` and the boolean operators `&&`, `||`, `and`, `or` and `xor` did not, although `null` and `false` answer alike in every one of them. All are now recognised, both operands of each boolean operator included, along with `(bool)` casts, `match (true)` arms and `switch (true)` cases.

The two subject-gated forms are deliberately narrow: only `match (true)` and `switch (true)` use their arm and case expressions as predicates. Over any other subject they compare values and say nothing about absence.

**A `for` loop's earlier conditions are not tests.** PHP continues on the last condition alone, so `for ($i = 0; $a, $b;)` tests `$b` and merely evaluates `$a`. Treating every condition as a test would have silenced a read the loop never examined.

### Notes

**What is deliberately not treated as a guard**, now recorded in the code so it is not re-argued: `assert()` demands presence rather than tolerating absence, and is compiled out in production, so it guards nothing at runtime; `match` and `switch` over any subject other than `true` compare values; a callback passed to `array_filter()` takes its tolerance from the calling API rather than from the expression; and coalescing the result of a call guards that result, not the property handed to it.

**This was the fourth soft form found one spelling at a time**, after boolean negation, a plain `if`, and `empty()`/`isset()` reached through a local. None was a wrong idea about absence; each was one spelling of an idea already implemented, which is the standing risk of enumerating language constructs by hand. The parity test now spells every operator in both operand positions and every construct in both its direct and its through-a-local form, and removing any single entry from the table fails it.

### Upgrade note

No payload key, exit code, configuration or contract changes.

The finding count can move in BOTH directions, and this note originally claimed otherwise. A read newly recognised as guarded removes a finding when it is on the CHANGED side, and creates one when it is on the EVIDENCE side, because the lane fires as soon as a single sibling reads the property softly. A consumer measured 8 findings before and 11 after on the same 120 commits: one removal, four additions, all of them true statements of the same kind as the rest. Net movement is not predictable from the release alone.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.61.1...v0.61.2

## v0.61.1 - 2026-08-30

The sibling-read lane judged the same code differently depending on how the guard was spelled, and three of those differences changed what it reported. Sourced from production dogfood and an external review.

### Fixed

**A truthiness test read as a bare read.** `! $question->timer_enabled` answers the same for `null` as for `false`, which on a tri-state boolean column is how code says an absent value is fine. The lane called that unguarded and raised a finding on it. Worse, the same test applied to a local the property was assigned to already counted as a guard, so the lane reported the direct form and stayed silent on the identical thing written the other way round:

```php
if (! $order->flag) { }              // read as unguarded, and reported
$f = $order->flag; if (! $f) { }     // read as guarded, and silent
```
`! $x`, `if ($x)` and a ternary condition are now soft wherever they appear, on the fetch itself or on a local it was assigned to.

**A `=== null` on a local read as soft, and suppressed a real finding.** Every guard on a local was recorded as tolerance of absence, so a read assigned to a local and then compared to null silenced a finding that the same comparison written directly would report. A null comparison distinguishes `null` from `false` rather than folding them together, and that is what makes it a hard read; it now stays hard on both paths. A comparison whose other side is not the null literal guards nothing at all.

**Nullability from a declared type never worked, so the lane only ever looked at models.** The nullable test accepted only a `null` member of a union, so `?string` — the form every promoted constructor property uses — read as non-nullable. In practice that confined the lane to properties described by a generated `@property ...|null` docblock, which in a Laravel application means Eloquent models and nothing else. One consumer measured 80 models carrying such docblocks against 310 nullable declared-type properties across `app/`; every one of the 310 was unreachable. Data objects, actions and transformers are now in scope, which is where declared types actually live.

**A guard is recorded only against the expression it is applied to.** `if (accepts($order->external_id))` tests what `accepts()` returned, and that function is free to reject `null`, tell it from `false`, or hand it on. Marking the nested read there suppressed findings on the changed side and manufactured soft evidence on the other side, which is a claim the source does not make.

**Nullability provenance is read, not inferred.** `@property ?string` is valid PHPDoc, and the finding reported it as "Nullable per its declared type" although no declaration existed. The source now travels with the type.

### Changed

**The documentation said "column" where the code says property.** The lane is not restricted to Eloquent models, and the report annotations page now says so, along with the split that follows from it: a model's columns are described by a generated docblock, while a data object's promoted properties carry real declared types.

**The installation page documents the `-W` upgrade path.** A project whose lock pins an older `laramint/laravel-brain` than richter's floor cannot resolve a plain `composer require`, because Composer will not upgrade a package the requested one does not force.

### Internal

`Changes\AbsenceTests` now holds the one taxonomy both halves of the classifier read, with the style each test implies, resolved per node — `filled()` and `is_null()` are both function calls and say opposite things about absence. The parity test enumerates every soft form in both spellings and asserts both are soft, with a mirror asserting the null tests stay hard on both. Three asymmetries shipped before that test existed; it is what stops a fourth.

### Upgrade note

No payload key, exit code or configuration changes. The sibling-read lane reports fewer false findings on tri-state booleans and on values guarded through a local, and reports a class of finding it previously could not: a nullable property proved by a declared type rather than by a docblock, on any application class rather than only on models. A project that pinned expectations to 0.61.0's output of this lane will see both movements.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.61.0...v0.61.1

## v0.61.0 - 2026-08-30

The report now leads with the surfaces the change is actually about, and a new advisory lane names a nullable column the code beside your change already resolves. Sourced from production dogfood.

### Changed

**Reached entry points are ordered by how specifically the diff explains them.** A change that touches one widely-referenced class reaches most of the application, and the report cannot print all of it. The rows a reader met first were whichever surfaces sorted first by name, which on a real feature commit meant admin panels and list screens while the routes the commit added sat below the cut. Measured on two production applications: the fifteen inline rows held none of the commit's own routes.

Each surface is now attributed to the changed file with the smallest reach of its own, and rows are ordered on that. A changed controller reaching nine surfaces explains its own route better than a changed model reaching ninety. Replayed on one of those commits, the inline fifteen goes from 0 of 10 feature-owned rows to 10 of 10.

Nothing is hidden or folded. The same surfaces are reported, the count beside the list is unchanged, and a surface no per-file walk explains, such as a changed class that is itself an entry point, carries no attribution and sorts last rather than being dropped. `richter:impact` analyses a single symbol, has no attribution to make, and renders exactly as before.

### Added

**`entryPointAttribution` in the `detect-changes` JSON and MCP payload.** Per reached entry point, `{via, ownReach}`: the changed file path that explains it most specifically, and how many entry points that file reaches on its own. The smaller `ownReach`, the more the surface is about this diff rather than about something the diff happens to touch. `via` is a path and never a class name, because a route file or a file declaring two classes has no single FQCN. Advisory: never an input to `risk`, the gate, or `affected-tests` selection. A consumer may narrow its own test run on it; Richter will not, because `affected-tests` is contracted to fail toward running more.

**A sibling-read parity lane.** New code reads a nullable column raw where the code already beside it resolves that same value through a fallback. The value is simply absent at runtime: nothing throws, no test fails, the diff is internally consistent, and every existing lane is silent. Two production reviews found this shape by hand before Richter could name it.

```
app/Actions/CreateTask.php: App\Actions\CreateTask::handle reads Order->external_id (bare);
App\Models\Order::resolvedExternalId reads it (fallback). Nullable per its docblock. Check
whether this read needs the same handling.
```
The lane compares a changed method's reads against base-tree reads of the same property: the receiver's own declaring class, plus files in directories the diff touched. Evidence comes from the base tree because the claim is about the code that was already there, while nullability comes from head because the reported read is a head-side read.

It is a finding and never a hazard. A hazard says something breaks; this proves only that two named sites treat one value differently, and the sibling may be the one that is wrong. It never reaches `risk`, `--fail-on` or `affected-tests`, and the wording names both observed reads and claims nothing more. A `=== null` in the changed code is reported as a null-test, not as "no fallback".

Only a nullable scalar column is compared, and that was measured rather than chosen: read literally, a generated `@property ...|null` block marks relations, cast objects, primary keys and timestamps nullable too, which accounted for 17 of 25 findings and none of the defect class. `id`, `created_at`, `updated_at` and `deleted_at` are never reported. Across two applications the lane fires on 12 to 13 percent of commits.

Disable it with `richter.sibling_read_parity.enabled`, or silence one pair with `'App\Models\Order::external_id'` (or a whole type) in `richter.sibling_read_parity.ignore`.

### Notes

**A fold was specified alongside the ordering and deliberately not built.** Five commits measured with member-precise seeds could not defend a threshold: seeding by member shrinks the hub files from 220 reached surfaces to 90 and from 265 to 143, the surviving margin in one corpus is 25 against 90 with a non-hub enum at 24, and three of the five commits contain no hub at all. The ordering delivers the benefit without a constant that evidence cannot support, so no threshold ships and nothing is configurable for it.

**`richter:affected-tests` skips the attribution walks entirely.** It reads the entry-point set and never the order, so it does not pay one upward graph walk per changed file for a map it discards. The same bargain the parity lanes already strike there.

### Upgrade note

`detect-changes` gains one payload key in both the JSON document and the MCP output schema, including the empty-diff document. A consumer that asserts an exact key set for that command will see it; `entryPoints` and every other key are unchanged, and `impact` gains nothing. The rendered reports list the same surfaces with the same count in a different order, so a test pinning the first rendered row by name will move.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.60.0...v0.61.0

## v0.60.0 - 2026-08-28

`affected-tests` could drop the tests for a Livewire or Filament route — an under-selection, which is
the failure this package exists to prevent. Found by a structural audit of the codebase.

### Fixed

**`affected-tests` selected no tests for a route driven by a class.** A Livewire component or a
Filament page is reached by neither its route name nor a literal URI, so the test index resolves it
through the class that handles it — but only when it has the code graph, and `affected-tests` never
handed it over. Every such route counted as unreferenced and contributed no tests. A run could report
`determinable`, exit 0, and leave the tests for a whole admin panel unselected.

`impact` and the MCP `impact` tool had the same gap, so they disagreed with `detect-changes` about the
same route: one reported it referenced, the others did not. All three now answer alike.

**A reference living only in a test-support file read as no reference at all.** A shared trait, a base
test case or a helper importing the handler class IS a reference — it just cannot be handed to a test
runner. Matched by name or URI, that case correctly blocks determination and falls back to the full
suite. Resolved through the handler it silently vanished instead, leaving the selection determinable
and short. The two paths now agree, and the fail-closed one wins.

The distinction they exist for is preserved: a fixture importing a page class still never grades the
surface `[test-referenced]`, because a fixture is not coverage and a false `LOW` is the one direction
the risk ladder must not fail in.

**The HTML report could contradict itself.** Under "What to focus on", an entry point could be counted
as having no test referencing it and, on the very next line, as a *referenced* entry point with no
behavioural assertion found. The second line now requires the entry point to be referenced, matching
the per-row badges.

### Changed

**`RouteHandlerReferences::testsDriving()` returns every importing test file**, runnable or not, where
it previously filtered to `*Test.php` before returning. The runnable subset now decides the boolean
the report renders; the full list is what a caller selecting tests reads. Both callers in this package
were updated. The method is public but undocumented, and nothing in the package's own surface exposes
it — if you call it directly, filter with `TestReferenceIndex::runnableOnly()` to get the old result.

**`unreferencedEntryPoints` drops and the selected test list grows** for a project with class-driven
routes. That is the safe direction — `affected-tests` is contracted to fail toward running more — but
a CI assertion pinning either number will move.

### Internal

The schedule resolution `affected-tests` carried by hand is gone; the shared console lane already did
that work, and only the missing graph kept the copy alive. Deleting it is what the graph handover made
safe, and an existing schedule test proves the two are equivalent — it fails if the handover is
removed.

The scoped AST traversal three tracers depend on — prune a named nested class, descend an anonymous
one and flag what is inside it, walk parameters and attributes after the body — now has a test where
those rules are stated, rather than only in the lane fixtures where a mistake resurfaces as a phantom
edge. Each rule was verified by breaking it and watching the test fail.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.59.0...v0.60.0

## v0.59.0 - 2026-08-27

Richter now requires Laravel Brain 2.5.0, which classifies a subclassed authentication middleware for itself. The report says what that leaves richter to catch, instead of the story that was true before it.

### Changed

**`laramint/laravel-brain` now requires `^2.5.0`** (was `^2.4.0`). Take it with `composer update sandermuller/richter`. The floor is what makes the two behaviours below true for every install rather than for whichever Brain a lockfile happened to resolve.

**Fewer false "requires no authentication" findings.** Brain classifies a route's exposure from its middleware, and it now walks a middleware class's `extends` chain to `Illuminate\Auth\Middleware\Authenticate`. An application middleware named for itself — `TenantAuthenticate`, `EnsureUserIsAuthenticated` — is recognised as authentication, where before only its name was read. Every route behind one stops reading `[public]`, and the `PUBLIC_WRITE` finding on a mutating route behind one stops being raised at all.

**Scoped graph rebuilds survive a path written another way.** Brain resolves a caller's path form against the paths a build recorded, and refuses a scope naming a file that is not in the project rather than returning the previous graph as though it were current. Both were richter's to guard alone before.

**Faster analysis**, all inside the Brain pass: the facade scan reads a fraction of `app/` where it used to read most of it, the "does this file declare `rules()`" question is answered once per file instead of once per graph edge, and a build runs with PHP's cycle collector off.

### Fixed

**The auth-middleware note said the wrong thing about why a finding was wrong.** When richter contradicts a `PUBLIC_WRITE` finding, it now explains the real remainder: Brain's chain walk stops at `Authenticate`, so a middleware descending from one of the three other framework auth middlewares — `AuthenticateWithBasicAuth`, `EnsureEmailIsVerified`, `ValidateSignature` — under a name of its own is still read as public, and so is a guard that reaches the route through a named middleware group. The text formatter, the markdown formatter and the HTML report carry one explanation between them rather than three.

The severity in that area was also stated wrongly in the documentation: a `PUBLIC_WRITE` is `high` for `DELETE` and `medium` for `POST`, `PUT` and `PATCH`, never `high` for all four.

### Internal

The Brain behaviour richter compensates for is now pinned by a contract test that runs Brain's own security analysis over four middleware fixtures. It records what that walk reaches and what it does not, including the two alias forms that read differently once an application registers them. The day upstream widens its walk, the test fails and the compensating lane can shrink — instead of quietly becoming dead code.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.58.0...v0.59.0

## v0.58.0 - 2026-08-25

A model's first declaration of a property Eloquent reads is no longer treated as an addition with no callers. Sourced from production dogfood.

### Fixed

**A one-line commit could redirect every query on a model and select no tests.** An added member is additive because nothing called it at base, so it seeds nothing and raises no risk floor. A model's first `protected $table = 'legacy_articles';` breaks that premise: it redirects every query untouched code already makes. The run reported `determinable`, exit 0, zero impacted nodes — an under-selection, which is the failure this package exists to prevent. `$perPage` repaginates existing callers, `$timestamps = false` stops writes they depend on, and a first `$fillable` narrows what every existing `create()` call persists.

Such a first declaration now classifies as a modification. A property has no member node either way, so the change seeds the class coarsely and `richter:affected-tests` names it in the low-confidence reason:

```
a changed member could not be pinned to a graph node (low confidence):
app/Models/Article.php (App\Models\Article::table, property)
```
The rule covers the 25 properties the base `Model` declares that an application sets to change behaviour — among them `$table`, `$connection`, `$primaryKey`, `$keyType`, `$incrementing`, `$timestamps`, `$perPage`, `$with`, `$appends`, `$hidden`, `$visible`, `$fillable`, `$guarded`, `$casts` and `$touches`. The runtime caches Eloquent writes are excluded.

**Two cases stay additive**, and the line between them is the point: adding a column to a `$fillable` or `$casts` that already exists is still the addition-only edit richter has always read as harmless, and any property on a class that is not a model is an ordinary new member. Whether the class is a model is decided from the analysed source, so replaying a historical range is never answered by the working tree.

### Upgrade note

This widens selection for one shape. A commit whose only change is a model's first declaration of one of these properties now reports low confidence and exits 2, where it reported `determinable` and exit 0 before. A CI gate on that exit code runs the full suite for such a commit. Every other diff is unaffected: no payload key moves, no exit code changes for any other shape, and the risk ladder is unchanged.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.57.1...v0.58.0

## v0.57.1 - 2026-08-24

The named low-confidence reason from 0.57.0 now names the right kind. Sourced from production dogfood.

### Fixed

**`richter:affected-tests` no longer reports `class declaration` for a declaration that did not change.** Adding two ordinary methods to a class — nothing else touched, not the class line, its attributes, its `extends`, its `implements`, nor its docblock — withdrew the selection and read:

```
a changed member could not be pinned to a graph node (low confidence):
app/Models/Post.php (App\Models\Post, class declaration)
```
The threshold was the member count, not the declaration. Git puts a blank separator line above each added or removed member, and that line sits outside every member span, so it counted as a class-level edit. One blank normalized to the empty string and compared equal to the other side, so a single added method stayed determinable; two blanks did not compare equal, so two added or removed members reported the class declaration as unpinnable. Additions and deletions both tripped it; one deletion paired with one addition did not.

**This mattered more than a wording nit, because the kind is what tells the reader whether there is anything to fix.** 0.57.0 states that a `property` or a `class declaration` has no member node by design, so the verdict is correct and there is nothing to restructure. Applied to two ordinary methods that reading was the opposite of the truth, and a reader who trusted the kind stopped investigating at the point where investigating would pay. Any feature commit that adds a second method to a class hit it.

A whitespace-only line is now skipped in the class-level scan, by the same whitespace class the comparison already strips, so the two rules cannot disagree. A real declaration change in the same diff — a new attribute beside two new methods — still seeds coarsely.

### Upgrade note

Nothing moves. A change that only adds or removes members now reports `determinable` where it reported low confidence, so a selection is returned where the full suite was demanded before. Exit codes, `--plain` stdout, the payload keys and the risk level are unchanged.

Reach and impact numbers narrow on a diff that used to trip the bug, because a coarse class-level seed is what the fix removes. The change seeds its own members instead of the whole class, so `richter:detect-changes` reports fewer graph nodes for that file, fewer impacted nodes and fewer entry surfaces reached only by association. The risk level is unchanged, and a diff that was never coarse-seeded reports the same figures as before.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.57.0...v0.57.1

## v0.57.0 - 2026-08-24

A low-confidence verdict now names the member it could not pin, so the one reason that could not be investigated can be. Sourced from production dogfood.

### Fixed

**`richter:affected-tests` no longer withdraws a selection over a member it will not name.** The reason read "a changed member could not be pinned to a graph node (low confidence)" and stopped there — no member, no file, no kind. A reader could not find what failed, could not judge whether the verdict was right, and could not tell whether there was anything to fix. It was the only reason in the command that could not be investigated, sitting next to an unfollowable dispatch that names `file:line (Dispatcher::method)`.

It now names each one:

```
a changed member could not be pinned to a graph node (low confidence):
app/Models/Post.php (App\Models\Post::perPage, property)
```
**The kind is the part that says what to do.** A `property` or a `class declaration` has no member node by design — the graph pins methods, class constants and enum cases — so the verdict is correct and there is nothing to restructure. That is a materially different message from a name alone, and it is the difference between a reader eliminating possibilities by hand and reading one line. A class-declaration change carries no member name at all, so it reads as the class rather than as `Class::`.

Internally, `needsCoarseSeed()` now asks the same list the reason is built from rather than repeating its predicate, so the two cannot name different sets.

### Notes

No payload key was added, and that was measured rather than assumed. The unpinnable member is a property of the diff, available where it is needed from data the command already holds, and `reasons` is the channel the docs already document for exactly this. The comparison that suggests otherwise does not hold: `unresolvedDispatchSites` is a key because it originates in the code graph, is carried across the tracer-branch process boundary, and backs an MCP resource describing graph completeness — none of which applies here. Adding one would have been the nine-place payload fan-out for no consumer.

### Upgrade note

The `reasons` entry for a low-confidence run gains a suffix after a colon. Nothing else moves: `determinable`, the exit codes, `--plain` stdout, the payload keys and the risk level are all unchanged. A pipeline matching that reason on its leading text is unaffected; one matching the whole string exactly is not.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.56.0...v0.57.0

## v0.56.0 - 2026-08-24

An accumulator is now read wherever it is built — including inside a `->then()` or `->finally()` closure — and it no longer has to start empty. Sourced from production dogfood.

### Fixed

0.55.0 began reading `$chain = []; $chain[] = new FirstJob(...); Bus::chain($chain)->dispatch();`. Two shapes it still refused turn out to occur together in one dispatch site, so each alone left that site standing and would have read as an ineffective fix.

**An accumulator no longer has to start empty.** `$chain = [new FirstJob(...)]` followed by appends reads when every element of that first literal passes the same test an append passes. That is not a new rule but a composition of two that existed: the inline form `Bus::chain([new FirstJob(), fn () => null])` already resolves this way, and the two disagreeing about the same array would be the defect.

A key on an element is fine — `$chain[] =` appends past the highest integer key, so it cannot collide with a seeded one. A spread never is, and unconditionally: `[...$others]` brings in contents from elsewhere, and `[...new SomeJob()]` is legal too, where the value *is* a `new` dispatch target while a Traversable job spreads what it yields rather than itself.

**An accumulator no longer has to sit in the method body.** Building the follow-up work inside `->then()` or `->finally()` is how queued work is normally sequenced, so the accumulator and its dispatch naturally end up in a closure together. The proof is now stated per scope — every function-like in the method, closures and nested named functions alike.

Four rules keep that sound, and they are worth knowing because each marks something that still keeps a site:

- A name arriving through `use ($chain)`, `use (&$chain)`, or a parameter is not the scope's own local. A by-value capture is a second name for the array, so appends inside say nothing about what the outer name holds; a by-reference capture is a mutation this proof cannot bound.
- Mentions are counted over the whole scope subtree, so a nested closure that captures by reference still rejects.
- Appends are read only from the scope's own body, so an uncaptured nested `$chain[] =` — a different variable that happens to share a name — is never attributed to the enclosing array.
- A dispatch resolves only against an accumulator its own immediate scope owns, never one from an enclosing scope. Without a capture a closure cannot see that array at all, so resolving against it would claim jobs the dispatch does not send and take a `not determinable` reason with it.

The full list of shapes that look unfollowable and are not counted is in [affected-tests](https://sandermuller.github.io/richter/affected-tests).

### Performance

None. Measured on a 1,613-file corpus, alternating runs in one sitting: 606–609 ms with the scope work against 604–607 ms without it. The per-scope walks only happen for a method that could hold an accumulator at all, which one predicate-only pass decides.

### Upgrade note

`richter:affected-tests` may become determinable where it previously always exited 2. The direction is safe: these jobs were already in the graph, so this removes a *reason* rather than adding reach, and no selection narrows because of it. Nothing else moves — no payload key changes, no risk level changes.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.55.0...v0.56.0

## v0.55.0 - 2026-08-24

A chain built by appending jobs to a local array is now followed, so it no longer vetoes `richter:affected-tests`. Sourced from production dogfood.

### Fixed

**`$chain = []; $chain[] = new FirstJob(...); Bus::chain($chain)->dispatch();` is no longer an unfollowable dispatch.** Every job is named right where it is dispatched, so the graph already carried the edges — but the dispatch itself read as unfollowable, and a single unfollowable site makes *every* run in the project report `not determinable`. An unread shape here therefore costs the command everywhere, not only in the method that holds it. This is the plain accumulator, joining the single local (`$job = new SomeJob(...); dispatch($job);`) and the mapped collection (`Bus::batch($items->map(...)->all())`) that were already read.

Two rules are worth knowing, because both differ from the shapes beside it:

- **An append inside a branch is fine.** For a single local, a conditional assignment is fatal: the claim is what the variable *is*, and a branch not taken leaves it holding something else. For an accumulator the claim is what the array *contains*, and a branch either appends a named job or appends nothing.
- **An appended inline closure is fine**, for the reason a closure inside a literal `Bus::chain([...])` was already exempt — the closure is the queued work and its body is in the source the tracers read. So a chain built only from closures resolves to no jobs and no site, which is correct rather than a gap.

The bar is otherwise absolute, and has to be. `$chain[] = …` assigns to an array element rather than to the variable, so the write counting that guards the other shapes cannot see an append at all. Instead every mention of the name in the method must be one of three things: the `= []` that starts it, the left side of an append whose value is a `new` dispatch target or an inline closure, or the read that dispatches it. One mention that is none of those keeps the site, whatever it does — which is what makes `array_push($chain, $x)`, a keyed write like `$chain[0] = $x`, a start from a non-empty literal, a start inside a branch, a wholesale reassignment, a second read, and a scope handed out by `compact()` all fail closed without being special-cased.

Read the full list of shapes that look unfollowable and are not counted in [affected-tests](https://sandermuller.github.io/richter/affected-tests).

### Considered and declined

**Scoping the unfollowable-dispatch reason to what the diff can reach.** The reason already is scoped, as far as it soundly can be: the hidden edge is `dispatcher → unknownJob::handle`, and it matters exactly when that job sits upstream of the change, which is the question `AffectedTests::changeReachesDispatchable()` asks. Narrowing it to "the job *this* site could dispatch" needs the target, and not naming a target is what made the dispatch unfollowable in the first place — for a chain of closures there is no class to name at all. In a large application with jobs throughout, the honest answer to the sound question is simply yes.

So the lever is not a looser rule on the reporting side but a stricter reader on the tracing side: a shape that can be followed stops being a site at all. That is what this release does, and the reasoning is recorded next to the code rather than only here.

### Upgrade note

`richter:affected-tests` may become determinable on a project where it previously always exited 2, which is the point. The direction is safe: the accumulator's jobs were already in the graph, so this removes a *reason* rather than adding reach, and no selection narrows because of it. Nothing else moves — no payload key changes, no risk level changes.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.54.0...v0.55.0

## v0.54.0 - 2026-08-24

Richter's documents are now written beneath Laravel's console writer, so a host package that rewrites Artisan output cannot alter them. Sourced from production dogfood.

### Fixed

**A package that rewrites console output can no longer mangle a richter report.** `--markdown`, `--json`, `--plain` and the config stanza `richter:benchmark-add` prints are written to the `OutputInterface` underneath the `OutputStyle`, where a container rebinding of that class does not reach them.

The case this came from is `laravel/pao`. It rebinds the console writer when it detects an AI agent, and its cleaner collapses every run of spaces, deletes every blank line, and strips box-drawing, arrow and warning glyphs. That is deliberate and it saves the agent tokens. It is also invisible: off in a human terminal, off in CI, so a maintainer running the same command sees a correct report every time while the agent reading it does not.

Measured on richter's own contract fixture, cleaning the markdown report saves 2.8% and costs 25 arrow and warning glyphs, every nested list item, and the member grouping that two releases were spent building — a `<details>` fold GitHub can no longer parse, and group headings that read as if they were members.

**The default text report is deliberately left alone.** The same measurement puts the cost there at half a line's indentation and a few glyphs, in a report these docs already tell you not to parse. Compacting prose for an agent is what such a package is for, and richter has no business overriding it.

If a captured report ever looks wrong and richter's own output does not, compare `richter:detect-changes --markdown | cat -A` at the point of capture against the bytes your pipeline finally posts.

### Notes on `--json`

Protected, though the numbers argued both ways and are worth stating. Cleaning a `--json` payload saves 24.5% and leaves the decoded values identical, because only whitespace *inside* string values matters and richter's own templates emit none.

It is protected regardless, for two reasons. Error documents embed an exception message verbatim, and payloads embed repo-derived paths and findings that quote your source — none of which richter controls, so losslessness cannot be promised for the one surface that is a semver-governed machine contract. And the saving lands only on an agent running `--json` through the console, which is the single caller with a strictly better option: the MCP tools return structured content without touching the console at all. In CI, where `--json` is actually parsed, such a package stays inactive, so nothing was lost there either.

### Upgrade note

Nothing changes for a consumer without such a package installed, which is every consumer today: these documents reach the same stream they always did. No payload key moves, no output format changes, no risk level moves, and `--html` is untouched — it is written with `file_put_contents` and never went through the console.

If you install one of these output rewriters and *want* richter's reports compacted along with everything else, the default text report still is.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.53.0...v0.54.0

## v0.53.0 - 2026-08-24

A member group holding one class no longer costs two lines, and a bare `--html` is a usage error instead of a silent no-op. Sourced from production dogfood.

### Changed

**A lone override sits on its member's own line.** 0.52.0 gave every group a heading and a sub-list, so a group of one spent a line saying "1 class" and a second naming it. On the application this came from that was most of the fold: 17 of 21 groups held exactly one class, and the grouped body ran *longer* than the flat list the grouping replaced. Single-class groups now read `- `member`—`App\Some\Class``, and multi-class groups keep the nested list.

This is line economy, not a new claim. The same two names on one line, and nothing the multi-class shape does not also say.

### Fixed

**A bare `--html` no longer does nothing quietly.** `--html` takes an optional value, so passing it with no path resolved to `null` — indistinguishable from an absent flag — and the command fell through to the text report: no file written, nothing said. A reader who asked for an HTML report got a different format and no explanation. It is a usage error now:

```
The --html option requires a path: --html=<path>.
```
This is the rule `--fail-on` and `--fail-on-hazard` already apply, through the same mechanism: a flag the user actually typed fails closed rather than being silently ignored. `--open` without `--html` was already guarded for exactly this reason; `--html` itself was the gap.

The four rules governing `--json`, `--markdown`, `--html` and `--open` now live together in `Console\OutputFormatRules`, which is `@internal`.

**The two-space indent GFM needs to nest a list item is pinned by its own test.** It was asserted only incidentally, by a test about singular wording, so narrowing it to one space would have kept the suite green while silently flattening every member group back into the list the grouping replaced — the headings then reading as if they were members. The blank lines inside a `<details>` got the same treatment in 0.51.0, after the same kind of gap.

### Investigated, not a defect

A report of one-space indents and missing blank lines in captured `--markdown` stdout does not reproduce. Measured through the whole chain: the formatter emits two spaces, `collapsed()` writes the blank lines, and `$this->line()` — the console layer, which earlier rounds had not tested — preserves both byte for byte. The bytes richter writes are correct, so the loss happens after it. To localise it, compare `richter:detect-changes --markdown | cat -A` at the point of capture against the file the pipeline ultimately posts.

### Upgrade note

If a pipeline passes a bare `--html` with no path today, it currently gets the text report on stdout and exit 0. It will now get exit 1 and a usage error. Either give the flag a path, or drop it to keep the text report.

Nothing else moves: no payload key changes, no risk level changes, and `--json` is unaffected.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.52.0...v0.53.0

## v0.52.0 - 2026-08-23

The inheritance list is split by what each entry claims: a class that runs the changed code stays in front of the reader, and the overrides fold, grouped by member name. Sourced from production dogfood.

### Changed

**"Related by inheritance, not by a call" no longer prints one flat list.** The section reports two edge types that do not make the same claim, and the walk already recorded which one reached each entry:

- A `uses-trait` entry has the changed method copied into it, so the changed code runs there. It stays inline, named, with its reason.
- An `override` entry declares its own version of the member. `ClassHierarchyTracer::overrideEdges()` draws that edge from a method the class writes out and from nothing else, so the entry has a body of its own. These fold under one summary, grouped by member name, with every class kept nested under its group.

A change to a widely implemented hook used to fill the section with entries that all said the same thing. Now one line says it once, and the classes are a click away rather than a scroll away.

**The summary claims only that each entry declares the member itself.** The stronger sentence — that the changed body does not run in them — is true in almost every case: an override delegating to `parent::m()` draws a `static-call` edge, which is risk-bearing, so that entry is never in this section to begin with. It is not universal. The model-static-method dedup in `StaticCallEdgeTracer::isBrainsToDraw()` suppresses that edge and leaves the hop to laravel-brain, and whether that edge is risk-bearing is not traced. A universal claim with a known exception is the falsely-reassuring line this package refuses to print, so the narrow claim is the one that ships.

**Every string in the section is direction-agnostic on purpose.** A folded entry is the *ancestor*, not a descendant, whenever the changed member is the concrete override — the graph walk allows a hierarchy hop out of a seed in both directions, which is what keeps Class-Hierarchy Analysis working from either end. The claim holds either way, because an `override` edge needs the method declared at both ends.

**Two descriptions that were wrong are corrected.** The MCP `traitAndOverrideReach` schema description called these "classes that run the changed member without calling it". True of the trait lane, false of the override lane — which is the distinction this release exists to draw.

### Upgrade note

`traitAndOverrideReach` and `traitAndOverrideReachVia` are unchanged. Both keys carry every entry, ungrouped, exactly as before: the split and the grouping are rendering decisions and never remove a name. `--json` remains the machine output.

What changes is the prose. A consumer reading the text report's inheritance list will find member-grouped lines where it previously found one line per entry, and the format's list cap now bounds member names rather than siblings of the same member — fifteen lines that describe fifteen members instead of fifteen implementations of one. The markdown and HTML reports fold that lane instead of printing it inline. The markdown and text reports are documented as prose rather than a contract; parse `--json`.

### Fixed

- The section appeared in no cross-format contract test, so its text and markdown wording was pinned by nothing and only the HTML card had a presence check. All three formats are covered now, both lanes and both single-lane cases — including the one where a markdown report with no override lane would have opened an empty fold.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.51.0...v0.52.0

## v0.51.0 - 2026-08-23

A fan-out is named only where a surface depends on one, and the fold summary stops saying "more" when nothing stayed inline. Sourced from production dogfood.

### Changed

**`associationEntryPointsVia` now reports the path a surface DEPENDS on, not the shortest one that reached it.** This changes the values that key returns, which is why this is a minor rather than a patch — see the upgrade note.

`callerPathsTo()` answers with one shortest route. Reading the association edge types off it meant a surface reachable *both* through a registry fan-out and through a named relation reported the fan-out whenever that route happened to be shorter, and was then folded on evidence about a path it does not depend on. Two corrections:

- A second path walk, taken with `config-registry-fanout` excluded, is the proof that a surface does not require a fan-out. Where such a route exists, its edge types are the ones reported.
- A UI surface is reported class-level while the walk reaches its **members**, and the reason lane looked up only the first member reached — the chain donor, which is right for drawing one shortest explain chain and wrong for asking whether the class depends on a fan-out. Every reached member is now a candidate, and any route without a fan-out beats every route with one.

Together these mean a fan-out is named — and the surface folded — only where every route to it, through every one of its members, carries one.

**The fold summary no longer says "N more".** On an application whose association reach is entirely registry fan-out nothing stays inline, and "more" than an empty list invites the reader to hunt for the list it contrasts with. The text report keeps "… and N" only where entries did stay inline.

**The markdown and text reports are documented as prose, not a contract.** Both are written for a reviewer, and their headings and summary lines change whenever a clearer sentence is found — this release changes one of them. `--json` is the machine output and carries every value those reports render; the docs now name the keys that answer the same questions.

### Upgrade note

If you adopted `associationEntryPointsVia` on 0.50.0, its values can change: a surface that reported `config-registry-fanout` will stop reporting it wherever a fan-out-free route exists. The key's shape is unchanged, and the four possible edge types are unchanged. Nothing else in the payload moves, and no risk level moves — the key feeds a rendering decision, never the ladder.

Measured on the application this came from: no change at all. All 44 association surfaces still fold, because there every member of every surface genuinely requires the registry hop. The correction shows up on codebases where a surface has a second, cleaner route.

### Fixed

- A `<details>` block reported as rendering raw markdown on GitHub was investigated and is not a defect: `collapsed()` is the only markdown emitter of that construct and already writes a blank line after `</summary>` and before `</details>`. GitHub's own renderer, given the real output, returns a proper list — including nested inside an outer `<details>` wrapper.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.50.0...v0.51.0

## v0.50.0 - 2026-08-23

The association section says why each surface is listed, and folds the entries that only say "this class is in a registry". Sourced from production dogfood on a large admin-panel application.

### Added

**`associationEntryPointsVia`** — a new `--json` and MCP structured-content key: association surface => the association edge types on the path that reached it. It mirrors what `traitAndOverrideReachVia` has answered for its own section since 0.39. The `reach` values are unchanged; this is an additive key.

### Changed

**The association section ranks its entries instead of listing them flat.** Every entry in it is context rather than reach, but they are not equally informative, and one flat list spends a reviewer's attention as though they were.

A `model-relationship` or `model-to-policy` link names ONE model or policy: it says something true of this change and not of every sibling. A `config-registry-fanout` names no single class — the surfaces behind it are identical for every class the registry lists, which is exactly why the edge is excluded from reach in the first place. A change to one registered class was reporting dozens of admin surfaces that are one fact about a registry, not dozens of facts about the diff.

The three prose formats now keep the discriminating surfaces inline and fold the fan-out group under the single cause it shares:

```text
### Entry surfaces reached only by association (13)

- `App\Livewire\QuoteBuilder`

<details><summary>12 more, reached only through a registry lookup that names no single class — the same surfaces answer for every class it lists</summary>
```
**Nothing is dropped.** The section still counts every surface, and the collapsed group states its own count, so the report cannot read as shorter than the reach it found. A surface whose reason the walk could not record stays inline: absence of a reason is not evidence of a weak one.

The weakest link on a path decides. A fan-out hop anywhere on a path means the identical path exists for every class the registry names, so a named relation further along does not restore what the fan-out destroyed.

**The inheritance section's heading was overclaiming.** It read "Runs this code without calling it (trait users and overrides)". For a changed class that list holds the ancestor member an override dispatches through **and** a trait the class itself uses — and a trait does not run its user's code. It now reads "Related by inheritance, not by a call", and each entry still carries `override` or `uses-trait`.

### Upgrade note

`--json` and MCP structured content gain one key. Nothing existing changes shape, and no risk level moves: this release only changes which entries a prose report shows inline. A consumer that renders `associationEntryPoints` itself is unaffected and can adopt the new key when it wants the same split.

### Known limit

The inheritance section can still be long on an application with a wide hierarchy behind an abstract base. That is a reach question rather than a rendering one — the walk reaches sibling overrides the changed class never runs — and it is specced separately, because fixing it changes the impacted count and belongs behind a benchmark corpus.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.49.0...v0.50.0

## v0.49.0 - 2026-08-22

A dropped column now names what still refers to it, so the report says who has not been told rather than only that the column is gone.

### Added

- **A dropped or renamed column names what still refers to it.** The migration lane reported that a column was gone; it now says where the code still expects it, on the same hazard:
  
  ```
  ! [tier 2 migration] App\Models\Post — column `posts`.`subtitle` dropped, still named by
    App\Models\Post's own $fillable/$casts, a `subtitle` key in app/Http/Resources/PostResource.php
  ```
  Two surfaces are read: the owning model's own `$fillable`/`$casts`, and the `toArray()` keys of the API resources that belong to that model and mirror it. A resource match means the resource still carries a key of that name, not that it reads the column, and the sentence says so.
  
  Evidence only. The tier and the reach are decided from the diff, and a reference found here moves neither. A surface that cannot be read is skipped in silence: the hazard has already fired, so a missed reference under-informs rather than letting a destructive change go unreported.
  
  Which resources belong to a model is the resolution the payload-parity lane already made — wiring first, names only where the graph gave nothing — now shared between the two rather than written a second, weaker time. A resource must mirror the model before its keys count, because one controller may touch several models and return several resources.
  
  Form requests are deliberately not read. The graph carries no model-to-request association, and a name-based one would be the weakest evidence here rather than the strongest.
  

### Fixed

- **A `$table` declared with no value no longer takes the table away.** Eloquent reads `$this->table ?? convention`, so `protected $table;` sets nothing. The inheritance walk read a base model's bare declaration as a value it could not resolve and refused the table, which cost every subclass relying on the convention its reach. The reverse holds too: a subclass redeclaring the property with no value overrides an inherited string with null, so it falls to its own convention rather than taking the parent's table.

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26. A migration hazard's `evidence` string may now carry a trailing clause naming what still refers to the column; its `tier`, `reach`, `member` and suppression keys are unchanged.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.48.1...v0.49.0

## v0.48.1 - 2026-08-22

The migration lane missed Laravel's shorthand column drops, and the table-level `hazards.ignore` entry the documentation promised did not work.

### Fixed

- **Laravel's shorthand column drops are read.** `dropTimestamps()`, `dropTimestampsTz()`, `dropSoftDeletes()`, `dropSoftDeletesTz()`, `dropRememberToken()`, `dropMorphs()` and `dropConstrainedForeignId()` each forward to `dropColumn()` in the framework's own body, so a migration written with one reported nothing at all. A shorthand is a column drop written shorter, and a silent miss on a destructive operation is the direction this lane must not fail in. Each now reports the columns the framework removes for it.
  
- **A table silences its own column hazards.** `hazards.ignore` matches exactly, so an entry naming a table never silenced a column drop on it, although the configuration reference and the risk-levels page both said it would. A project quietening a queue table or a pivot had to list every column. A hazard can now name further entries that silence it, and `posts` silences every hazard on `posts`.
  
- **Table ownership follows Eloquent.** A `$table` declared on a project base model is inherited by its subclasses, and the scan read only the subclass's own declaration, so the subclass took a conventional table it does not map to. A `$table` written as a constant fell back to the same convention the declaration overrides, claiming a table the model does not use. An abstract base model claimed the table its subclasses inherit and poisoned it as ambiguous, costing every one of them its reach. A class under `app/Models` that is not an Eloquent model at all — a helper, a DTO — claimed a conventional table on the same terms.
  
  Ownership is now decided from the class: reflection answers where the class loads, and the parsed parent chain answers where it does not. A base class the scan cannot see is accepted rather than refused, because a base model outside `app/Models` is an ordinary layout and refusing it would cost every model behind it its reach.
  
- **An unloadable model no longer aborts the run.** Resolving a model by reflection autoloads it, which runs the file, and a model whose parent or trait is missing from the analysed checkout throws while it loads. One such class took the whole analysis down. A throw now falls back to the parsed source.
  

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26. A migration that reported nothing may now report a tier-2 column drop, and a hazard that named a table may now name the model owning it.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.48.0...v0.48.1

## v0.48.0 - 2026-08-22

An untracked migration is analysed rather than only named, and a stale warning stops naming roots it no longer covers. Sourced from production dogfood on a large Laravel 12 application.

### Fixed

**An untracked migration is analysed.** A file that was never `git add`-ed is invisible to `git diff`, so it was listed in the untracked-file note and nothing more — which left the `migration` lane silent in the one place it is needed most.

Every other watched root holds files that are normally *edited*, so a diff sees them. A migration is normally a brand-new file, so the untracked gap fell on this lane's whole subject at exactly the moment the migration is newest: the pre-commit or pre-push check on the migration just written. The lane worked in CI, where everything is committed, and was silent locally.

An untracked migration is now read from the working tree and analysed as what it is — a new file, so everything its `up()` does, against no base — and it raises its hazards like any other migration. It is no longer named in the untracked note, which would otherwise report a gap that is closed. Under `--head` it is skipped along with everything else untracked, because an explicit head names a committed tree that an un-added file cannot be part of.

`richter:affected-tests` deliberately keeps treating every untracked file as undeterminable (exit 2). Its contract is a test *selection*, and the safe direction there is the full suite.

**The untracked-file note stopped naming roots that had drifted.** It read "untracked file(s) under app/, resources/views/, or a configured frontend root", while the roots it actually collects had grown twice — `routes/` and `bootstrap/app.php`, then `database/migrations/`. So it named a file under a rule that did not cover it, which reads as a bug in the matching rather than a stale sentence. The note no longer enumerates the roots; the paths follow it, which is what a reader needs. Same correction in the `richter:affected-tests` note and in its undeterminable reason.

### Corrected

The 0.47.0 release notes and CHANGELOG entry claimed "untracked migrations ride along", which read as "are analysed". They were not, on that version — they were named in the untracked note. Both have been corrected in place, and this release is what makes the original claim true.

### Upgrade note

A working-tree run (`richter:detect-changes` with no `--head`) can now report a tier-2 `migration` hazard for a migration you have written but not yet `git add`-ed. That is the point of the change, and it is the same hazard the run would have raised after `git add`. Nothing moves for a committed diff, and no CI run changes behaviour: on CI the file is committed either way.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.47.0...v0.48.0

## v0.47.0 - 2026-08-22

Migrations are read for what they destroy, and a hazard's reach now says where it came from.

### Added

**A `migration` hazard lane.** `database/migrations/*.php` is compared for the destructive schema operations its `up()` performs: a dropped column, a dropped table, a renamed column. Each is tier 2 whether or not anything still names the column — losing the data is the break, and richter cannot see the rows.

- **Only `up()` is read.** A conventional `down()` reverses `up()`, so it holds a `dropColumn` for every column `up()` adds; reading the whole file would report a destructive operation on every migration ever written.
- **Head minus base**, so a new migration reports everything it does and a migration edited for an unrelated reason does not re-report what it already held.
- **Deleting a migration raises nothing.** Rolling an unrun migration back out of a branch is routine, and whether it already ran against a real database is not something richter can see.
- **The hazard is named for the model that owns the table**, so the entry points reaching that model answer for it. The table is derived the way Eloquent derives it: an explicit `$table` wins, otherwise the snake-cased plural of the class name. Two models claiming one table resolve to neither, and a table no model claims keeps its own name and grades `no-known-path`.
- **An untracked migration is named, not analysed.** A file that was never `git add`-ed is invisible to `git diff`, so it is listed in the untracked-file note on stderr and no hazard is raised for it. `git add -N` makes it visible. (Corrected after release: the original note claimed these were analysed, which they are not on this version. Fixed in 0.48.0.)
- A migration seeds no reach of its own. It names a table, not a class.

`hazards.ignore` silences a migration hazard by table (`posts`) or by table and column (`posts.subtitle`) — that is how a framework table, a queue table or a pivot is quietened, rather than richter curating a list of table names to skip.

### Changed

**A hazard's reach says when it came from a class rather than from the walk.** Two lanes answer a hazard's reach: the walk's own entry-point chains, and — for a member that sits in no chain — the callers of its class. The second lane answers precisely where the diff's own counts cannot corroborate it, and the report used to print both answers with no way to tell them apart. An additive `$fillable` edit seeds no walk, so it reports zero entry points and zero impacted nodes while its reach class stands on real evidence, and the pair read as a contradiction: `no-guard-found` beside `0 entry point(s)` looked like richter calling the same absence two different things.

It never was. `no-guard-found` says a reaching surface was found and at least one of them showed no guard; `no-known-path` is the answer when nothing was found, and the two have always been graded apart. The prose formats now name the lane:

```text
Hazards (1):
  ! [tier 2 model CWE-915] App\Models\Post::$fillable — $fillable gained owner_id
      reach: gated (via its class)
```
The suffix says "via its class" rather than naming a declaring class, because a `migration` hazard is named for a model and a `contract` hazard can name a class deleted whole — neither has a declaring class to point at.

The `reach` field in `--json` and in MCP structured content is unchanged and still carries one of the four states, so a consumer matching on them keeps working. `riskCause` keeps the bare value too: it explains the level, and the provenance moves no cell.

### Upgrade note

A diff that touches a migration can now carry a tier-2 hazard where it previously carried none. Tier 2 is `medium` at every reach class except `public-write`, so a migration-only diff that used to pass `--fail-on=medium` or `--fail-on-hazard=2` can now trip it. That is the lane doing its job — a dropped column is a destructive change — but it is worth knowing before the first pipeline run on this version. Where a table is expected to lose columns, name it in `hazards.ignore`.

### Limits worth knowing

- A column **added** is not read at all, so a column added to the schema and never added to the model stays invisible: a column reaches richter through the model's `$fillable` or `$casts`.
- A column name built at runtime still reports the drop, under a name richter could not read — silence on a destructive operation is the wrong direction to fail in. A table name built at runtime is refused instead, because the operation cannot be placed at all.
- A squashed schema dump under `database/schema/` is not PHP and holds no `up()`, so a project that squashes has no migration file to read for the squashed range.
- The model owning a table is looked for under `app/Models` only. An application that keeps its models elsewhere gets the table name as the hazard's member and `no-known-path` as its reach: the hazard still reports, with less reach than the graph could give it.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.46.1...v0.47.0

## v0.46.1 - 2026-08-21

Two routes mounted at the same path under different prefixes were one route to the guard reader, so a guard deleted from one read as still present.

### Fixed

- **A route is keyed by what it runs, not only by where it is mounted.** The key was the verb and the URI as written, so two endpoints each mounted at `'/'` under their own `prefix()` group collapsed into one and their guards were read as a single set. Deleting the rate limit from one of them reported nothing, because the other still had one. Where those endpoints accept an unauthenticated POST and the rate limit is the whole guard, the report read `low`, "no analysable change" — the falsely reassuring direction the model exists to avoid.
  
  The guard's form had nothing to do with it, although the symptom said otherwise: deleting a string `'auth'` from the same route reported correctly, because no sibling carried `auth`, while deleting a throttle did not, because the sibling did.
  
  The action is part of the key now. Keying on the enclosing group instead would lose the commoner case of a route lifted out of a prefixed group, whose key would change and read as a deletion; the action survives that.
  
  Two ordinary edits do change the action or the URI, so pairing runs in passes: the exact key, then the verb and URI (which survives repointing a route at another controller), then the action (which survives a renamed URI). Each pairs only where its identity names exactly one unmatched route on each side, so a controller method serving several routes pairs nothing rather than pairing the wrong two. Two registrations sharing verb, URI and action are still one route written twice, and still read as one set.
  

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26. A diff that reported nothing may now report a tier-3 guard removal, which is the point; nothing that already reported changes its level.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.46.0...v0.46.1

## v0.46.0 - 2026-08-21

A guard written as `->middleware(ThrottleRequests::with(30, 1))` drew nothing at all, removal included. It is read now, which closes the family: the guard as a string landed in 0.43, as a class constant in 0.44, and as a builder here.

### Added

- **A guard built by a static call is read as that guard**, with its arguments as the parameter. `ThrottleRequests::with(30, 1)` is `throttle:30,1`, so it feeds the rate comparison 0.45 introduced: dropping it is a removed guard at tier 3, raising the limit is tier 2, and tightening it says nothing.
  
  An argument becomes part of the parameter only where it can be evaluated where it is written: a scalar, or a `::class` constant. The constant counts because `Authorize::using('update', Post::class)` names an ability and a model the way `can:update,post` does, and reading it as a bare `can` would collapse two different authorization checks onto one token.
  
  Anything else answers the bare guard, which is present-or-absent rather than nothing. `ThrottleRequests::using(Limiter::GuestVerification)` names a limiter whose rate lives in a `RateLimiter::for()` closure nothing here follows; a named argument read positionally would invent a limit; a variable is not a value. A removal is still tier 3 in all of those, and only the rate comparison drops out. An unmapped class draws nothing at all, as before.
  

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26. No level moves on anything previously reported; what changes is that a guard richter could not read is now read.

One seam stays open, and closing it needs route-model binding: the string form writes `can:update,post` against a binding key while the builder writes the model's fully qualified name, so the two spellings produce different tokens and a refactor between them reads as a removal. Each spelling compares correctly against itself.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.45.0...v0.46.0

## v0.45.0 - 2026-08-21

Tightening a rate limit reported a tier-3 HIGH saying the limit was gone. A guard's parameter is now read as part of the guard only where it names who gets in.

### Changed

- **A parameter belongs to the guard only when it names WHAT is authorized.** `can:update,post` and `role:admin` are compared with their parameters, because `can:view,post` is a different check and `role:editor` admits different people. `auth:sanctum` is compared as `auth`, because there the parameter picks a driver rather than an audience. Where the parameter is a set it is sorted first, per the separator its package uses: spatie's roles are pipe-separated and take a positional guard name after a comma, so only the pipes sort, and `can` keeps its order entirely since its parameters name an ability and then a model.
  
  Comparing the written form verbatim made every parameter change a removal. Tightening `throttle:60,1` to `throttle:30,1` reported tier 3, and since 0.44.0 it reported CWE-770 — a limit went missing — about a limit that got stricter. Switching `auth` to `auth:sanctum` read the same way.
  
  The same change fixes a move that was reported as a removal: a route losing `auth:sanctum` while a middleware group gains `Authenticate::class` now produces one token on both sides, so the moved-not-removed guard matches it.
  
- **A raised rate limit is a weakened constraint, not a missing guard.** Dropping `throttle:` stays a removed guard at tier 3. Raising the limit is tier 2, CWE-770, with both values named:
  
  ```
  the rate limit on the GET /search route in routes/api.php rose from `throttle:60,1` to `throttle:120,1`
  ```
  Tightening it says nothing. Neither does anything the reader cannot compare: a named limiter such as `throttle:api` keeps its rate in a `RateLimiter::for()` closure nothing here follows, several throttles on one surface bind at the strictest, and two limits counting over different windows have no ordering at all — `throttle:100,60` allows a burst of a hundred in one minute where `throttle:2,1` allows two, yet the second averages the higher rate. Routes, middleware groups and controller constructors share the rule, so a rate change is never a removal on one surface and a change on another.
  

### Added

- **The guard vocabulary runs past the framework's own.** `role`, `permission` and `role_or_permission` from spatie/laravel-permission, and `client`, `scope`, `scopes`, `ability` and `abilities` from Passport and Sanctum, all CWE-862. An application gating on `role:admin` previously got no report at all when that guard was removed. These are curation of the same kind the package already does for the framework's own classes, and they carry real CWE mappings.

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26.

`removedTokens` values change for parameterised guards. A removed `auth:sanctum` now reports `middleware:auth`, and a removed `throttle:60,1` keeps its limit as `middleware:throttle:60,1`. A `hazards.ignore` entry naming a member is unaffected; nothing keys on these tokens outside the package.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.44.0...v0.45.0

## v0.44.0 - 2026-08-21

A guard written as an application middleware class drew nothing. The project already declares which class is its `auth` guard, in a file richter was reading for something else.

### Changed

- **A removed guard carries the CWE for the guard it names**, rather than one CWE for all of them. `auth` and `password.confirm` are CWE-306, `can` and `verified` are CWE-862, `signed` is CWE-345, and `throttle` is CWE-770. A lost rate limit reporting as Missing Authentication for Critical Function was the stretched mapping the hazard table's own rule warns about. Anything reading the `cwe` field will see different values for `throttle:`, `signed` and `verified` removals; the tier and the level are unchanged. This applies to the controller-constructor lane as well, which had reported CWE-306 for every middleware since long before the route-file work.

### Added

- **An application's own guard middleware resolves through the alias map the project registers.** `$middlewareAliases` on a legacy Kernel, or `$middleware->alias([...])` in `bootstrap/app.php`. Only seven framework classes were mapped before, so a route written `Route::middleware(Authenticate::class)` against the stock `App\Http\Middleware\Authenticate` scaffolding reported nothing at all when its guard was removed, and every route inside such a group went with it.
  
  A project that writes `'auth' => Authenticate::class` has said which class is its `auth` guard, so the class form and the string form are the same guard and losing either is the same removal. That is declared intent, not an inference from an `extends` clause, which would reach the same answer on weaker evidence.
  
  The refusals hold. A class two guard aliases both name is skipped rather than resolved one way, the same refusal the group reader already makes for a name that is both a group and an alias. A class the project registers under no guard alias draws nothing, and an unmapped class draws nothing.
  
  The map is read from the working tree, so it answers for both sides of the diff, and it is re-read per run: a long-lived process that analysed one checkout does not answer for the next with the first one's map.
  

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26. No level moves. What changes is that a guard removal previously invisible is now reported, and that some `cwe` values are more exact.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.43.0...v0.44.0

## v0.43.0 - 2026-08-21

A guard leaves a route in two directions, and richter watched neither. It can leave the route, and it can leave the middleware group the route runs in. Both are read now, and a hazard on a member of a class that is itself an entry surface stops grading as unreachable.

### Changed

- **A level moves.** A hazard on a member of a class that is ITSELF an entry surface graded `no-known-path`, and a tier-1 hazard on it `low` — the only LOW cell in the matrix. Reach is computed from a member's callers, and a Livewire page, a Filament resource or a Nova resource has none in application code, because the framework calls it. The class's own nodes now ride along as depth-0 hops before entry-point classification, the same rule the removal lane already took for callers. A tier-1 hazard on such a class reports `medium` instead of `low`, and a tier-2 one reports `no-guard-found` instead of `no-known-path` at the same level. This is the false-LOW direction the model exists to avoid, so the correction is the point rather than a side effect. A plain service class still answers `no-known-path`.

### Added

- **`routes/*.php` is compared route by route for the guard middleware a route lost.** Tier 3, `auth` lane, CWE-306 — or CWE-862 where the guard is a `can:` check. A route file declares no class, so the hazard lanes never reached it: they run behind a class-like gate.
  
  Each route's EFFECTIVE guard set is resolved on both sides — the middleware written on the route, plus every enclosing `Route::middleware(...)->group()` and `Route::group(['middleware' => ...], ...)` wrapper, minus its own `->withoutMiddleware()` — and those are diffed. A file-wide token comparison would report every route as newly unguarded the moment they were wrapped in a guarded group, which is the commonest edit these files see. The chain is read in call order, so `->middleware('auth')->withoutMiddleware('auth')` does not read as guarded; the registration is found anywhere in the chain, so `Route::middleware('auth')->get(...)` is read like the chained form; and a route renamed in the same edit that drops its guard is paired by its action rather than read as deleted.
  
  A route the head no longer declares raises nothing. Deleting a route leaves nobody able to reach it unguarded. The hazard resolves through the route's action where the file names one, so the entry points reaching it answer for it; a closure route falls back to its own node id.
  
- **`bootstrap/app.php` and a legacy `app/Http/Kernel.php` are compared per middleware group.** Removing `auth` from the `web` group unguards every route in that group at once. Tier 3, named for the group (`middleware group 'web'`), silenced with `hazards.ignore` under `middleware-group:web`.
  
  The comparison is shape-aware where the arrivals are not. A literal comparison would call swapping `'auth'` for `Authenticate::class` an authentication removal, so only two shapes are read — the Kernel's `$middlewareGroups` array, and the `withMiddleware` calls (`web(append:)`, `api(remove:)`, `appendToGroup`, `prependToGroup`, `removeFromGroup`, `replaceInGroup`) — and an unrecognised shape produces a finding instead of a hazard. A guard newly named under `remove:` counts only when the base group actually ran it, because `remove:` subtracts from a default set richter does not model.
  
- **A guard moved between a route, a controller constructor and a middleware group is not a removal.** All three surfaces now speak one vocabulary, so the whole-diff moved-not-removed guard matches across them. That vocabulary also gained the parameterised forms (`auth:sanctum`, `can:update,post`) and the framework guard classes, which the controller-constructor lane had been missing. A guard lost by one route while another route in the same file gains one is still reported: `middleware:auth` names no particular surface, so treating that as one guard moving would silence every guard removal in any diff that also adds a guarded route.
  

### Fixed

- **Documentation claims re-traced against the source.** The weak-assertion tag prints with an em dash, not a comma. JSON `verification` reads `null` when a state could not be checked, where `false` means unreferenced. `richter:impact` entry-point hops carry no `depth`. The empty-diff message names the base ref. Middleware group membership comes from Brain's analyzer, and the file the app carries decides which shape is read, not its framework version. The `richter://config` resource exposes only the cache-enabled flag. The hazard table gained the deleted-class lane, and a paragraph now states the no-double-report rules and the gutted-guard (`return true;`) hazard.

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26. The two performance changes in this release — one descent instead of three in the relation-traversal tracer, and resolving each distinct node id once when declaring member edges — leave the graph's shape untouched.

Levels move only in the direction described above. A route file that carries no hazard still reads as nothing to assess, exactly as it did when it was reported as out of scope.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.42.0...v0.43.0

## v0.42.0 - 2026-08-21

The reach class a hazard carries had a name that asserted more than it knew. `gated` was a fallthrough — everything that was not proven `public-write` landed in it, including surfaces where no guard exists and some where none could exist. It is now a finding, and what falls out of it has a name of its own.

### Breaking

- **`reach` gains a fourth value, `no-guard-found`.** A consumer matching on the three previous values will not recognise it. Nothing that was `public-write` or `no-known-path` moves; what changes is that the old `gated` splits in two.

### Changed

- **`gated` has to be earned now, and by every reaching entry point.** It requires evidence: an exposure Brain read off the middleware surface (`authed`, `admin`, `internal`), or a guard the cross-check correlated to the route. Previously it keyed only on the cross-check, whose two maps are populated *only* for routes Brain flagged `PUBLIC_WRITE` — it exists to contradict Brain, so it never runs anywhere else. A `command::` node, a Livewire surface Brain never classified, and a genuinely authenticated route all graded `gated` together, under a name claiming a guard was visible.
  
  One reaching route without a visible guard is the way in, so a set where the others are guarded grades `no-guard-found`. Averaging would hide the surface that matters.
  
- **`no-guard-found` is the leftover, and it scores exactly as `gated` does.** An admission has to move the level in neither direction: raising it would report `high` across every codebase whose surfaces Brain cannot classify, punishing a coverage gap as though it were a security one, and lowering it would read absence of evidence as evidence. **No level moves in this release.** What changes is what the report says.
  

### Fixed

- **A scheduled entry point resolves through what it runs.** `TestReferenceIndex` handled `route::` and `command::` nodes and app classes, and let `schedule::` fall through to "could not be checked". A schedule id is `md5(type.target.frequency)` — an opaque hash — so it is resolved through the graph's `schedule-to-command` edge to the command behind it, and a test driving that command now references the scheduled surface. A schedule reaching no command, a scheduled closure among them, stays unanswered rather than claiming no test drives it.
- **A removed member keeps reach through a class-based entry point.** Deriving a removal's reach from its declaring class filtered callers to the `route::`/`command::`/`schedule::` prefixes, which dropped Livewire, Filament and Nova classes — entry surfaces in their own right. A removed member reached only that way graded `no-known-path`, and a tier-1 hazard on it `low`. It now uses the analyzer's own entry-point classification rather than a second, narrower copy of it.

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26. Levels are unchanged; a `schedule::` surface that previously read "could not be checked" now reports whether a test drives the command behind it, which can move a change from `medium` to `low` where one does.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.41.0...v0.42.0

## v0.41.0 - 2026-08-21

Two rounds of consumer dogfooding found three defects in the 0.40 risk model, and each was caught by a person reading source rather than by anything in the suite. This release closes the reasons for that: the level stops making a claim it never checked, and the benchmark corpus gains the assertion that would have caught the worst of them.

### Breaking

- **`verification` is now a tri-state.** `true` referenced, `false` unreferenced, **`null` not checked** — in `--json` and in the MCP `detect-changes` schema, where it was `bool`. A consumer reading it for truthiness is unaffected: `null` and `false` both mean "not verified", and the level treats them identically. A consumer distinguishing the two now can.

### Fixed

- **The level no longer claims tests it never read.** With no test index, every surface graded `false` and the cause line read "3 of 3 reached surfaces have no test referencing them" — a statement about tests that nothing consulted. That is evidence-shaped where there is an absence of evidence, the same falsely-reassuring move this package refuses everywhere else. It also hid a defect: a caller that forgot to pass the index produced a report indistinguishable from a project with no tests at all, which is exactly how that omission survived a release.
  
  Unchecked is now its own state. The level is unchanged — a surface nothing looked at is not a verified one — but the sentence is honest: *"test references were not checked, so nothing here is verified"*, or, where both apply, *"1 of 3 reached surfaces have no test referencing them, and 1 could not be checked"*.
  
- **`expect_finding` matches a hazard as well as a finding.** The three payload-parity checks were findings until 0.40 made them tier-2 hazards, so a benchmark fixture pinning one by its message became unmatchable and failed with "no finding contains …" — which reads as lost coverage rather than a relocation, and sends the reader hunting a graph regression that never happened. A fixture pins that the report SAYS the thing; which section carries it is Richter's business.
  

### Added

- **`max_hazard_tier` on a benchmark case** — `0` to `3`, default `3`, so an absent one constrains nothing. It caps the worst hazard a change may produce, and `0` allows none, which is what a control usually wants to say.
  
  It is not the same guard as `max_risk`, and the difference is the point. The tier × reach matrix maps a tier-2 at `gated`, a tier-1 at `public-write`, and a hazard-free change with unverified reach all onto `medium`. A case whose honest answer is `medium` therefore stays green while a spurious hazard appears underneath it, and only a tier-3 false positive is caught by a level cap at all — because tier 3 is `high` everywhere. Capping the tier constrains the hazards directly.
  
  `richter:benchmark:add --control` now pins the tier a control produces today, for the same reason it already pins the level.
  

### Internal

- The hazard lanes are exercised against the fixture project's real source, not only against source written for the occasion. That distinction is not academic: the policy-constant idiom that broke the `auth` lane in 0.40.0 was already sitting in that project, one line above the synthetic guard the end-to-end test injected instead. Three tests now use it — removing the guard fires, rewriting it between call shapes does not, and the file compared with itself is silent — and each asserts the shape is still present before relying on it.
- A sixth entry in [Known limits](https://sandermuller.github.io/richter/coverage): a provider that CONFIGURES a route it does not declare is connected to nothing, so a rate limiter registered in a service provider has no edge to the routes it throttles. That used to cost only reach. Since 0.40 it costs a level too, because a changed class reaching nothing is graded on whether a test imports the class itself — and tests that drive a throttled route import the route helpers, not the provider. The fix is coverage, not a cap.

### Compatibility

No graph-cache bump: `FORMAT_VERSION` stays at 26. Levels do not move.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.40.2...v0.41.0

## v0.40.2 - 2026-08-21

Three callers built a test-reference index for the report's renderers and handed none of it to the analysis. Before 0.40 that was harmless — test references were annotation. In 0.40 they decide the risk level wherever a change carries no hazard, so those three graded every surface as unreferenced and floored at `medium`.

### Fixed

- **The MCP `detect-changes` tool contradicted itself.** It built the index on the line after the analysis and passed it to the formatters alone. One report therefore rendered entry-point rows as `referenced` beside a cause line calling those same surfaces unreferenced, and the level came from the second reading. Both now come from the same index.
- **`richter:benchmark` graded every fixture blind.** It passed no index at all, so every replayed case reported at least `medium` whatever its tests say. That matters beyond the printed level: `max_risk` is asserted against it, so a corpus could stay green while measuring a level computed without the input the level depends on.
- **`richter:benchmark:add` captured a control's cap from that same blind level**, writing an inflated `max_risk` into the scaffolded stanza.

A historical replay is graded against the CURRENT `tests/` directory. That is the trade `richter:benchmark` already makes for the graph, which is likewise built from the current checkout, and it is the same reason `--head` grades against today's tests: pointing at an old commit deliberately leaves the working tree alone.

### Upgrading

If you keep a [benchmark corpus](https://sandermuller.github.io/richter/benchmark), re-check it after upgrading. Cases that reported `medium` only because the level could not see your tests will now report what they earn, and a control whose `max_risk` was captured by `richter:benchmark:add` on 0.40.0 or 0.40.1 may be capped higher than the change deserves.

The 0.40.1 notes suggested setting `max_risk` on signal fixtures so the corpus checks the level and not only the reach. That advice holds, but do it on this version — a cap chosen on 0.40.1 was chosen against a level computed without the test index.

### Compatibility

No API, config or output-shape changes, and no graph-cache bump: `FORMAT_VERSION` stays at 26. Levels can move DOWN on the surfaces above, wherever a test reference existed that the level was not being shown.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.40.1...v0.40.2

## v0.40.1 - 2026-08-21

A consumer audit of 0.40.0 found the `auth` lane reporting the one thing the release notes single out as the worst kind of mistake: a false "authorization guard removed", at tier 3, HIGH. The cause is one line, and it disables the defence entirely for any codebase that names its abilities with policy constants.

### Fixed

- **A policy constant counts as an ability.** The moved-not-removed guard compares the ABILITY a check names, so that rewriting `Gate::denies('publish')` as `$user->cannot('publish')` keeps the same token and does not read as a removal. Only a string literal formed that token. A class constant is not a literal, so it fell back to the call's own name — `call:can` against `call:cannot` — which can never match.
  
  A project following Laravel's own convention writes `can(PostPolicy::UPDATE, $post)` everywhere and has no string abilities at all, so the defence was switched off for every check it has. Inverting `cannot(Policy::DELETE)` to `can(Policy::DELETE)` — the same ability, on the same policy, in the same callback — reported a removed guard at tier 3.
  
  A constant now tokenises on its resolved class and its own name. That needs no value resolution: two references to one constant agree wherever they are written, which is all the comparison asks for.
  
- **The same fallback hid a real removal.** Two DIFFERENT constant abilities on one call shape also both tokenised as `call:can`, so exchanging one for another cancelled out and reported nothing at all. Distinct tokens make the swap visible.
  
- **A removed policy method is named both ways.** It emitted its own name only, which a caller writing `can(PostPolicy::DELETE)` could never match — the same gap one layer down. It now also emits every constant in its class whose literal value is that method name, read from the policy's own source. That is a value comparison, not a guess at `DELETE` standing for `delete`.
  

### Also in this release

Work that landed alongside the fix above, extending the dispatch-resolution lane 0.39 introduced.

- **A batch of mapped jobs resolves when the collection is bound to a local.** `Bus::batch($items->map(fn ($i) => new SendInvoice($i))->all())` already proved its own contents at the dispatch site. The chain no longer has to be written there: `$jobs = $items->map(...);` followed by `Bus::batch($jobs->all())` resolves too, because the code between the map and the dispatch has to name the collection. The bar is the locally-built job's, one guard stricter — the method must write that name exactly once, at the top level, before the dispatch, and mention it nowhere else, since a collection is an object and `$jobs->push($other)` would change what the batch holds without writing the name. Anything looser keeps the site unresolved.
- Consequently, dispatch sites that read as unfollowable on 0.40.0 can now resolve, which is what lets `richter:affected-tests` reach a determinable verdict on a diff that one such site was holding back.

### Compatibility

- **The graph cache rebuilds once.** `FORMAT_VERSION` moves 25 → 26. The batch lane draws edges a 25 entry does not carry, so an entry written by an earlier version would under-report them.
- The risk-model work in this release adds no edges of its own; hazards are read from the diff's two sides, not from the graph.

### Internal

- `Hazard::$removedToken` is now `$removedTokens`, a list. One removal can be named more than one way, and the guard has to recognise any of them. The field is internal to the hazard record; the flattened `hazards[]` entries in `--json` and over MCP are unchanged.
- Benchmark guidance gained a note worth acting on: `max_risk` is checked on every case, but it defaults to `high`, so a signal fixture that never sets it can never trip the cap — and a level that is wrong for the right reach passes green. Setting it on signal fixtures turns the corpus into a check on the LEVEL rather than only on reach. The 0.40.0 upgrade note is also corrected: the controls needing a re-grade from `low` to `medium` are the ones Richter cannot place, not additive-only ones, which stay at ladder step 0.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.40.0...v0.40.1

## v0.40.0 - 2026-08-21

The risk level scored three things: impacted nodes, entry points reached, and whether the diff touched an entry-point class. All three measure how BIG a change is. A change that removes an authorization check and a change that renames a method on a popular class scored the same, because the model had no notion of what KIND of change it was looking at. The counts also moved on their own — every release that taught Richter to follow more edges raised them for an unchanged diff, so a threshold pinned to them drifted.

This release replaces that model. A level is decided by the HAZARD a change carries — an exact, tiered property of the diff — and, where it carries none, by whether anything would catch a regression in what it reaches. The breadth numbers stay in the report, under `Impact`, where they describe the change instead of grading it.

Every level now prints the reason for itself. A bare `MEDIUM` is not a result this report will render.

### Breaking

- **`risk` changes meaning, so `--fail-on` gates a different thing.** Read [Risk levels](https://sandermuller.github.io/richter/risk-levels) before a gated build meets this release. Four named behaviours flip: an additive `$fillable` entry moves from `low` to `medium` (it is now a hazard); a change reaching only surfaces no test references moves to `medium`; a change reaching nothing richter can place moves to `medium`; and a broad change whose every surface is test-referenced can move DOWN to `low`. That last one matters most — a team using `--fail-on=high` as a breadth alarm loses that alarm.
- **`risk_thresholds` is retired.** Nothing reads it. The key is accepted and ignored for one release so an upgrade does not fail on it; remove it. There is nothing to calibrate any more, which was the point.
- **Three keys leave `--json` and the MCP `detect-changes` schema**: `scoredEntryPoints`, `scoredImpacted` and `coarseCapApplied`. They existed to name the counts the level was scored on, and nothing is scored on counts now. `lowConfidence` stays — it describes the seeding, not the scoring.
- **A benchmark control capped at `max_risk: low` needs re-grading to `medium`.** A benign change Richter cannot place reports `medium` by design. That is an intended over-report, not the unintended kind a control exists to catch.

### Added

- **Change hazards.** Seven lanes, tiered 1 to 3, each naming something that may break rather than something Richter could not see: an authorization guard or authentication middleware removed, `$hidden` narrowed, a mass-assignment surface widened, a `$casts` value changed on a surviving key, a validation constraint dropped, a queued job's constructor changed, a public or protected member removed, and a surviving member's signature changed. They print under `Hazards`, above `Findings`, with the CWE where a clean mapping exists.
- **Every predicate is exact.** A lane that cannot read both sides of a comparison in full reports nothing rather than guessing: an unparseable side, a spread in a `$fillable`, a rule list holding a `Rule::unique(…)` object, a validation array passed as a variable. A false "authorization removed" is worse than the number it replaces, because over-reporting is what trains a reader to ignore a report.
- **A guard that MOVED is not a guard that was removed.** Authorization migrates — a controller's `authorize()` becomes a form request's, a policy method becomes a `Gate::authorize()` call. Every removal predicate is evaluated against what the whole diff ADDED, counted per member so that neither an untouched duplicate elsewhere in the file nor a genuine move between two methods is read the wrong way.
- **A reach class per hazard.** `public-write`, `gated`, or `no-known-path`, combined with the tier to give the level. Tier 3 is `high` at every reach class: the graph's inability to name a caller is Richter's limit, not evidence of safety, and `no-known-path` means unmeasured, never proven-internal.
- **`--fail-on-hazard=<1|2|3>`** blocks on hazards alone, whatever the level. Blocking a removed guard and blocking a missing test are different policies, so each has its own flag. `--no-hazards` skips the lanes.
- **`riskCause`, `hazards` and `verification`** in `--json` and over MCP. `verification` names exactly what the level graded and whether a test references each entry — which is narrower than the printed entry-point list, on purpose.

### Fixed

- **A class-driven surface no longer reads as untested.** The test-reference matcher recognised a route two ways: by route name and by literal URI. A Livewire component or Filament page driven by `livewire(SomePage::class)` is named by neither, so a surface a test genuinely exercises graded `unreferenced`. A route now resolves through its handler edge to the class that serves it — two hops where a Filament resource route needs them — and an import of that class counts. On one audited application, 16 test files drove surfaces that way.
- **Only a runnable test file counts as a reference to the level.** Richter indexes every PHP file under `tests/`, fixtures and base cases included. A fixture holding `route('posts.edit')` or a literal URI would otherwise verify a surface no test exercises, which is a falsely reassuring `low` — the one direction this model must not fail in. The per-row annotation keeps its broader reading.
- **A state that could not be checked counts as unverified.** A route miss while the router was unavailable means the check never ran. Reading it as "not unreferenced" would open the `low` path on a surface nothing checked.
- **Payload parity is a hazard, not a finding.** A payload key a consumer still reads, a model field that never reached the resource mirroring its siblings, a form-request field that stopped being validated: each is a thing that breaks. The three checks keep their predicates and their `payload_parity` config keys unchanged; only the destination moved, and with it their effect on the level.
- **"Nothing to assess" and "could not place this" are separate answers.** An empty, cosmetic-only or additive-only diff reports `low` because there is no question to answer. A real change to a class the graph never charted reports `medium`, because failing to place a change is a placement failure. Collapsing the two would have reported `medium` for a whitespace commit.

### Compatibility

- **The graph cache is unaffected.** Hazards are read from the diff's two sides, not from the graph, so `FORMAT_VERSION` does not move for this work.
- **A frontend-only change still cannot move the level.** Its routes are touched surfaces, never walk seeds, so such a diff has nothing to assess and reports `low` — the promise the config has always made, now kept by construction.
- **Coverage and the level stay separate gates.** An UNRESOLVED file never floors the level; `--fail-on-unresolved` covers it, and the unresolved file still prints its own finding.

### Internal

- Brain's per-route security surface and the test-reference annotation were both documented as never feeding the risk level. Both now do — the first through a hazard's reach class, the second through the verification ladder — and every place that claimed otherwise has been corrected. Pennant gates and middleware group membership genuinely still feed nothing.
- Matching an imported facade on its bare AST token silently never fires. Two lanes were caught doing it, and the resolved-name helper is now used wherever a lane names a class.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.39.0...v0.40.0

## v0.39.0 - 2026-08-20

An instance method call drew no edge in any earlier version. Brain resolves calls along its route-anchored lanes only, and Richter's own tracers covered static calls, constants, relations, facades and dispatches — so for every class no route reaches, `$this->doTheWork()` was invisible. That gap, and three narrower ones beside it, came out of a consumer audit of 0.38 on a 4,000-file application.

Counts move in both directions again. A class that calls its own methods gains callers; an application driven by a dynamic config registry loses entry points it never earned. Re-check `risk_thresholds` against a benchmark corpus before reading a level shift as a regression.

### Added

- **Calls a class makes on itself.** `$this->doTheWork()` links the two members. The receiver is the enclosing class by definition, so this needs no type inference — a call on a property, a parameter or a local is a receiver-typing problem and is still not drawn. The target may be inherited rather than declared, in which case the inherited-method lane connects it to the ancestor whose body runs. A method no app class in the chain declares is a framework method (`$this->hasMany(…)`) and draws nothing: on the audited application, 9,262 such calls resolved to 4,695 real edges and 4,567 framework calls that draw none.
- **Why each context entry is listed.** The "Runs this code without calling it" section named classes and nothing else, so telling a trait user from an override implementor meant reading the source. Each entry now carries the edge types that put it there, in every format and as `traitAndOverrideReachVia` in `--json`.
- **A test file the diff itself touched is selected.** It is affected by definition, and no lane could find it — `tests/` sits outside every tree the analysis reads.

### Fixed

- **An inherited method no longer drags in its siblings.** 0.38 stopped a structural path from fanning out through `override` and left `inherits` reaching the same cousins from the other side: every class that inherits an ancestor member rather than overriding it. Both edges are refused out of a structural-only path now. A seed-adjacent hop stays legal, so a changed member still reaches the ancestor whose body runs and a changed ancestor still reaches every descendant.
- **A batch built by mapping is followed.** `Bus::batch($items->map(fn () => new SomeJob(…))->all())` read as a dispatch whose target could not be followed, which taints `richter:affected-tests` for a whole project — while the graph already carried the edge from the `new` inside the closure. `map` returns one item per item in, so the callable's return type is the item type whatever the source held. Every step is checked: the calls between the map and the dispatch must preserve the item type (`toArray()` does not — it converts an `Arrayable` job into an array), the callable must be written out at the call site, and its single return must be a `new` of a dispatch target. Anything else keeps the doubt it had.
- **A dynamic registry lookup is context, not a caller.** A `config()` read whose key the build can enumerate names one class, and a surface behind it calls the change. A key it cannot enumerate falls back to every class the config file names, and the surfaces behind that are identical for each of them — so on an engine with hundreds of registered classes, a change to any one reported the same admin pages. Those surfaces move to the association list, which already says context rather than reach. Affected-test selection still walks them: the dispatch is real, and skipping it would under-select.
- **An undetermined test selection names what it found.** The verdict blocks the selection from being trusted; it does not make the tests it did find disappear. They print under a heading that calls them a floor. `--plain` stdout stays empty and the exit code is unchanged, so a shell fallback still runs the full suite.

### Compatibility

No breaking changes; every public signature is unchanged.

- **The graph cache rebuilds once.** `FORMAT_VERSION` moves 23 → 25. Instance-call edges are additive, so a 0.38 entry under-reports them; the registry split changes an edge's type, so a 0.38 entry would also classify those surfaces the old way.
- **Entry-point lists shrink on registry-driven applications, and caller counts rise where classes call their own methods.** Both are the intended corrections. See [Risk levels](https://sandermuller.github.io/richter/risk-levels) before adjusting thresholds.
- **New edge types** appear in `richter:trace` chains and in graph output: `instance-call`, and `config-registry-fanout` beside the existing `config-registry`.

### Internal

- The docs site now publishes a plain-text surface: `llms-full.txt` behind one URL, and each page as `<slug>.md` beside its HTML.
- Two limits are documented where the code makes the choice: the mapped-batch proof reads method names rather than the receiver's type, so a collection-shaped class with its own `map()` could defeat it; and a trait that calls a method its consuming class supplies draws no edge, since the honest target is one node per consumer.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.38.0...v0.39.0

## v0.38.0 - 2026-08-20

Two halves of the same promise: reach what the code really runs, and report nothing it does not. Relation traversals now start from any root the source types, so four everyday shapes that drew nothing resolve. In the other direction, a change to one class in a wide interface hierarchy stops reporting every sibling implementor as reached.

Counts move both ways in this release. A relation-heavy application gains reach; an application with wide interface or template-method hierarchies loses the sibling fan-out it never earned. Re-check `risk_thresholds` against a benchmark corpus before reading a level shift as a regression.

### Added

- **Relation chains start from any root the source types.** `Post::find(1)->comments`, `new Post`, a local bound from a previous hop, and a `@var` docblock all resolve now, where only `$this` and a typed property or parameter did before. A static that returns one model (`find`, `first`, `create`, `firstWhere`, `findSole`, `updateOrCreate` and the rest of that family) types the chain it starts; `query()` and `where()` return a builder, so a chain through them still stops.
- **Statements are read in control-flow terms, not source order.** A local carries a type only after the line that bound it. A binding under an `if`, a loop, a `try`, a `match` or a ternary clears the variable instead of typing it, because a sibling branch may bind another model and the source cannot say which one ran. A closure keeps its bindings to itself in both directions. `find`, `findOrFail` and `findOrNew` resolve only for a scalar literal id, since Laravel hands an array id to `findMany()` and returns a collection.
- **`@var` docblocks are keyed by the assignment they annotate.** They were collected method-wide before, so a later annotation typed an earlier read and two annotations for one variable collapsed into the last. Names in a docblock resolve through the file's imports, including `use function` aliases.

### Fixed

- **A wide hierarchy no longer drags in every sibling.** The walk reached an interface method through `implements` then `declares` and left it through the `override` edges, so a change to one implementor listed every other one under "Runs this code without calling it" and counted them as impacted. On a large application a two-file change listed 473 such cousins and counted 1203 impacted nodes against 631 real ones. An `override` hop out of a node whose whole path from the change was structural is now refused. The rule reads the path, not the last edge: a call chain that happens to end on a `declares` hop is real dispatch and still fans out, which is what Class-Hierarchy Analysis is for. A changed override still climbs to its abstract call site, and a changed abstract still reaches its overrides.
- **A change that pins to no member no longer walks the class sideways.** A removed method leaves nothing for the graph to seed against, so the class node stands in. Upstream it answers the question that fallback exists for, who uses this class. Downstream it left the change entirely, through `implements` and `uses-trait` into everything the class is merely related to. The dependency walk now starts from the changed class's own members; the caller walk keeps the class node.

### Compatibility

No breaking changes. `CodeGraph::reachedViaTypes()` gained an optional trailing parameter, and every other public signature is unchanged.

Two things to expect on the first run after upgrading:

- **The graph cache rebuilds once.** `FORMAT_VERSION` moves 22 → 23. An entry written by 0.37 under-reports every relation chain the new roots resolve, so it is discarded rather than served.
- **Counts move in both directions.** Relation-heavy code gains reach; code with hub interfaces or template-method base classes loses the sibling fan-out. See [Risk levels](https://sandermuller.github.io/richter/risk-levels) before adjusting thresholds.

### Internal

- Type reading moved to `Support\DeclaredTypes`: reading a type and walking a relation chain are separate jobs, and only the second needs the relation index.
- The BFS carries one traversal rule for every walk, so entry points, chains, the drawn region and the impacted count cannot disagree about what the change reaches.
- [Coverage](https://sandermuller.github.io/richter/coverage) lists the known limits, now including the one this release's walk rule leaves: where a node is reached first through type structure and later through a call, the chain printed for it keeps the first route. Reach, counts and risk are unaffected.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.37.0...v0.38.0

## v0.37.0 - 2026-08-19

Relations are now followed, not only declared. A body that walks `$this->post->author`, a nested eager-load path, and the model a relation returns all draw edges, so a change to a model reaches the code that reads it instead of stopping at the model class. Two other blind spots close with them: a facade whose accessor names a container key, and a class whose statically-called methods were the only ones ever read. The documentation moves to a site of its own.

Impacted counts rise on relation-heavy applications — that is the point of the release, and it is also a reason to re-check `risk_thresholds` before treating a level shift as a regression.

### Added

- **Relation traversals.** `$this->post->author` links the relation methods it walks. A relation names its target in the `hasMany(Comment::class)` argument, so no hop needs type inference — only the start of the chain does: `$this`, a typed property, or a typed parameter. An untyped property, a `mixed`, a union type, or a query-builder result ends the chain before it starts, and a chain also ends after a to-many hop, since `$post->comments` is a collection and what follows belongs to the collection rather than to `Comment`.
- **Whole eager-load paths.** `with('comments.author')` links `Post::comments` **and** `Comment::author`. Only the first segment was linked before.
- **Per-model eager-load validation.** A segment is checked against the model that segment actually belongs to, so a name that is a relation on some *other* model is now reported against the model it was written on. Where the receiver cannot be resolved, the previous check against all model methods still applies, and a relation the scan cannot read (a string class argument, a macro) is never reported.
- **Relation methods link to the models they return** (`relation-to-model`). Brain's model-to-model edge is class to class, which stopped one hop short of the member that reads the relation: changing the model a traversal arrived at reported nothing. On this package's own fixture project the change moves a leaf model from 2 callers and no entry points to 18 and 3.
- **Container-key facade accessors.** A facade whose `getFacadeAccessor()` returns `'reports'` rather than `Reports::class` resolves through the bindings registered under `app/Providers`. A key nothing binds, or one two providers bind to different classes, still draws nothing.
- **`second_hop` takes `'class'`.** The walk then reads every traceable method of a statically-called class, not only the methods those calls name — measured at ~8.0s against the default's ~4.5s on a 4,000-file application. `true` and `false` behave exactly as before, and `'methods'` is rejected so each scope keeps one spelling.
- **Self-referential dispatches resolve to their declaring class.** `self::dispatch()` and `static::dispatch()` no longer produce a node named after the literal keyword. `parent::`, a file declaring more than one class-like, and a trait are refused rather than guessed at, and `new self()` draws nothing while `new static()` keeps its edge.
- **A documentation site**, published at [sandermuller.github.io/richter](https://sandermuller.github.io/richter/), including a troubleshooting symptom index and an `llms.txt` for agents.

### Compatibility

No breaking changes. Every addition is additive to the graph, and the `--json` contract is unchanged.

Two things to expect on the first run after upgrading:

- **The graph cache rebuilds once.** `FORMAT_VERSION` moves 20 → 22. An older entry under-reports the reach this release adds, so it is discarded rather than served.
- **Impacted counts and risk levels can rise** wherever code reads relations, since a relation the graph previously ignored now carries reach. Calibrate against a benchmark corpus before changing `risk_thresholds`; a level that shifts right after an upgrade is a coverage change first. See [Risk levels](https://sandermuller.github.io/richter/risk-levels).

New edge types appear in `richter:trace` chains and in graph output: `loads-relation` for a relation a body walks or an eager-load path names, and `relation-to-model` for the model a relation returns.

### Internal

- The provider scan that feeds container bindings is shared with the facade lane, so `app/Providers` is walked once rather than twice.
- The MCP server inherits its `$tools` type from the framework instead of narrowing it.
- Rector's `EncapsedStringsToSprintfRector` is no longer skipped.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.36.0...v0.37.0

## v0.36.0 - 2026-08-14

A class you construct is a class you depend on, and the graph now says so.

### Added

#### `new SomeClass(...)` links the building method to that class's constructor

A value object, DTO or element class with no route of its own had no caller in the graph at all — not because its caller was exotic, but because no lane drew the edge. A diff landing on such a class reported `0 entry points, 0 impacted, LOW`: the same thing a change that affects nothing reports.

Sampling one production codebase put roughly **one app class in six** with no graph node. The rate is not the problem; the interaction is. A missing node only matters when a diff lands on it, and then it takes the whole report to zero rather than degrading it.

**The edge targets the constructor, not the class.** That is what keeps it affordable. A class-level link would make every method of a widely-constructed class reach every place that builds one — the over-reporting shape that trains reviewers to skip the check. Depending on a constructor is the narrower and truer claim: changing it changes what every construction site gets, and changing some other method of that class does not.

Measured on a 1,613-file corpus, the graph grows 1.5% in nodes and 2.3% in edges.

An unqualified name that resolves against the file's own namespace without existing — `new DateTimeImmutable()` missing its import reads as `App\Services\DateTimeImmutable` — draws nothing rather than inventing a node. That rule was already carrying the static-call lane and is now shared between them.

### Documentation

**Some unfollowable dispatch sites cannot be cleared from the application side.** A named constructor on the job's own class stays listed however the call site is rewritten, because nothing proves the method returns an instance of its own class. Since one site is enough to make every `richter:affected-tests` run report `not determinable`, a project whose remaining sites are all of that kind gains nothing by restructuring the others. `docs/affected-tests.md` now says so — worth knowing before that work is planned.

### Upgrading

**Your cached graph rebuilds once on first run.** `GraphCache::FORMAT_VERSION` moves 19 → 20. The new edges are purely additive, so a graph written by 0.35.0 lacks that reach and under-reports until it is rebuilt.

No configuration changes.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.35.0...v0.36.0

## v0.35.0 - 2026-08-14

A dispatch whose job the same method just constructed is not an unfollowable dispatch, and this release stops counting it as one.

### Fixed

#### A job the dispatching method built itself no longer blocks test selection

```php
$job = new SendInvoice($order);
dispatch($job);
```
That was recorded as a dispatch whose target could not be followed — and the taint is global, so one of them makes every `richter:affected-tests` run report `not determinable` and fall back to the full suite. The graph has carried the edge for this shape all along: the instantiation is in the same method, right above the dispatch. The site pointed at a place to restructure where nothing was hidden and nothing needed restructuring.

The bar for "provably this job" is deliberately high, because the cost of getting it wrong is a selection that omits a real test. The method has to write that variable **exactly once**, at the top level of the method, before the dispatch. Everything else keeps the site:

| Shape | Why it still counts |
|---|---|
| `if (…) { $job = new SendInvoice(); }` | Assigned only on one path — the variable may still hold what it held before |
| `$job = new SendInvoice(); $job = $factory->make();` | Reassigned |
| `$alias = &$job; $alias = …` | Rebound through a reference |
| `foreach ($queue as $job)` | Rebound by the loop |
| `function (…) use (&$job)` | Capturable by reference |
| `public function handle($job)` | A parameter of the same name |

The one residual is a callee taking the variable by reference and replacing it between the construction and the dispatch, which needs that callee's signature to see.

#### `dispatch(SomeJob::for($x))` draws its edge

A named constructor names its class in the receiver, so a change to that job now reaches the dispatching member. The site stays listed: nothing in this pass proves the method returns an instance of its own class, and a wrong "resolved" would drop a real target from a selection.

#### Reach that does not count is now reported

A change to a hub trait used to report `0 entry points, 0 impacted, LOW` — the same thing a change that
affects nothing reports — while `richter:impact` on that very member listed every using class.

`uses-trait` and `override` are excluded from the impacted count deliberately: fifty using classes must
not decide a risk level. That has not changed. What changed is that excluding them from the count is no
longer taken as a reason to exclude them from the report. They appear on their own line — in the text,
markdown and HTML reports, and as `traitAndOverrideReach` in `--json` and the MCP tool — out of the
count and out of risk, exactly as `relatedModels` has worked since 0.26.0.

A class that also arrives by a real call stays where it was: in the impacted number, not in this list.

#### A level computed over nothing says so

When not one changed file could be placed in the graph, the report now says that beside the level.
`UNRESOLVED` already appeared next to each file, but the bottom line read `Risk: LOW`, and the bottom
line is what gets read.

The level itself is unchanged. Risk is a function of the graph by contract, and a report that withheld
one would break every `--fail-on` in CI.

### Performance

**The graph build is about a quarter faster.** Every command pays that build on a cache miss, and a
diff is a miss by definition, so this is the wall-clock cost of a normal run.

Measured over a 1,613-file synthetic corpus: 697 → 530 ms, with the built graph byte-identical. The
two changes that carried it were duplicated work rather than slow work — a php-parser instance was
being constructed for every file under `app/`, and the per-file node buckets were collected by
descending each tree a second time after name resolution had just walked it. The rest is work that
was being done per name and only needed doing once, plus three tracers that now ask a cheap question
of the raw source before walking a file at all.

Nothing about the graph changes: same nodes, same edges, same order, asserted rather than assumed.

### Upgrading

**Your cached graph rebuilds once on first run.** `GraphCache::FORMAT_VERSION` moves 18 → 19, and this one is stale in both directions: a graph written by 0.34.1 keeps sites this version does not record, and lacks the edges a named constructor now draws.

`traitAndOverrideReach` is a new key in the `--json` payload and the MCP `detect-changes` output. It is
additive — every existing key keeps its position and meaning — but anything asserting on the exact key
set will see it.

No configuration changes.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.34.1...v0.35.0

## v0.34.1 - 2026-08-14

Two follow-ups to 0.34.0's refusal reasons, both from using them.

### Fixed

#### `--profile` printed nothing when there was nothing to build

A diff with no PHP under `app/` returns before the graph is ever built, so the flag produced no table at all — which reads as a broken flag rather than as an empty diff. It now says what happened:

```
Build profile: nothing was built — the diff holds nothing the graph is built from.
```
On stderr, like the table it stands in for, and before the payload in `--json` mode so stdout stays one document. Building anyway was the alternative, and it would make a no-op run pay for an analysis nothing asked for.

#### `no-change` did not say what it was comparing against

The reason means every hashed input matches the cached graph, and the cached graph is whatever the last build stored — not any git ref. That is easy to walk into from a tree that genuinely changed: re-running an experiment that re-applies the same edit reproduces content an earlier run already built, so `git diff` shows a change while the cache holds its graph already. The refusal is correct, but the reason read as though it could not be.

The detail line now names the comparison, and the README covers both shapes as one rule: to measure a scoped build, make the edit new, and make it after the run that warmed the cache.

### Documentation

An event named by a class constant resolves in **any** declaration form, including a typed one and several names in one `const` statement:

```php
public const string
    SUBTITLE_CHANGED = 'subtitle-changed',
    SUBTITLE_DELETED = 'subtitle-deleted';
```
That always worked. 0.34.0's note described the narrow case, and a reader with this style would reasonably conclude their code was not covered.

### Upgrading

Nothing to do. No configuration changes, no cache rebuild — `GraphCache::FORMAT_VERSION` stays at 18.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.34.0...v0.34.1

## v0.34.0 - 2026-08-14

0.33.0 taught `--profile` to name the analysis path a build took. It turned out that naming the path answered only half the question anyone asks of an incremental rebuild.

### Added

#### `--profile` says why a scoped rebuild did not run

The label reads `full` for eleven different reasons, and they call for opposite responses. Nothing cached yet is an ordinary first run that resolves itself. A stored graph this version cannot revive repeats on every run, forever. A precondition that genuinely fails is a fact about the project. From outside the process all three looked identical, so "the scoped rebuild never engages" was not a diagnosable report.

`--profile` now prints the reason under the timing table, with a sentence naming the specific input:

```
Build profile (forced rebuild):
  brain-analyze (full)       1.21s  31.4%
  …
  total                      3.85s
  no scoped rebuild: non-app-change
    config/services.php differs from the cached graph and sits outside app/
```
Where a changed file is absent from the stored graph's provenance, the reason also prints a provenance path sharing its basename. Two forms differing only by prefix — a resolved path against an unresolved one, a symlinked project root — otherwise look exactly like a file the graph has never seen, and the two have nothing in common as problems.

One reason is worth knowing in advance: **warming the cache and then profiling the same tree reports `no-change`**, whatever the project looks like. `--profile` refuses the cache hit so there is a build to time, but the stored record still matches the tree byte for byte, and a scope of zero files would re-emit the previous graph unchanged. To see a scoped build, the edit has to come after the run that warmed the cache.

#### An event named by a class constant is no longer an unfollowable dispatch

0.33.0 stopped counting `$this->dispatch('some-event')` — a Livewire browser event, never a job. The same event named through a constant still counted, and the taint is global: one unfollowable dispatch makes every `richter:affected-tests` run report `not determinable`.

`$this->dispatch(self::SOME_EVENT)` is now read the same way, when the dispatching class itself declares that constant as a string. Nothing beyond that: a constant inherited from a parent, one read off another class, or a `static::` reference whose value a subclass can replace all stay listed. Each would need what this pass cannot see, and guessing risks dropping a genuinely unfollowable dispatch — the one error direction that costs a project real test coverage.

Constants are matched against the class that declares them rather than by name across the file, so a file declaring several classes resolves each one's constants for its own methods.

### Upgrading

**Your cached graph rebuilds once on first run.** `GraphCache::FORMAT_VERSION` moves 17 → 18. Resolving a constant-named event shrinks the recorded site list for unchanged files, and nothing the cache fingerprint hashes changed — so without the bump a graph written by 0.33.0 would keep sites this version does not record, and the blocked test selection would survive the upgrade.

**Two internal signatures changed.** `CodeGraphBuilder::buildDetailed()` takes a `ScopedRebuildDecision` as its fourth argument instead of a list of paths, and `GraphCache::mergeBase()` returns a `MergeBase` instead of an array or `null`. Both exist for richter's own graph cache, both arrived in 0.32.0, and both are now marked `@internal`. Code going through the commands, the MCP server, or `CodeGraphBuilder::build()` is unaffected. Note that `^0.33` does not resolve this version, so no project receives it without asking.

No configuration changes.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.33.0...v0.34.0

## v0.33.0 - 2026-08-14

0.32.0 taught `richter:affected-tests` to name the dispatches it could not follow. The first thing that revealed was how many of them were not dispatches at all.

### Fixed

#### Two shapes were blocking test selection for no reason

The taint from an unfollowable dispatch is global: one of them makes *every* run report `not determinable`, so the full suite runs. Two of the shapes counted as unfollowable were never hidden in the first place.

**A Livewire component event.** `$this->dispatch('close-modal')` is Livewire's browser-event dispatch, a different method that happens to share a name with the queue one. `DispatchesJobs::dispatch()` takes a job *object*, so a string literal can never be one. These were counted, and unlike a genuinely dynamic dispatch there was nothing a project could do about it: the release's own advice is to restructure the dispatch into a followable form, and a browser event has no followable form because it was never a job.

**An inline closure.** `dispatch(function () { … })` queues the closure itself, and its body sits in the same source the tracers already read, so the work it does already appears as edges out of the dispatching member. Nothing is hidden and there is no target to name. The same now holds for a closure inside a `Bus::chain([...])`.

Reported together as roughly two-thirds of the blocking sites on one production codebase — that is, two-thirds of the cases where the remedy the previous release proposed did not apply.

#### `--profile` could not show the path it was extended to report

0.32.0 added the analysis path (`full`, `scoped`, `scoped-rejected`) to the `brain-analyze` line so you could tell whether the partial rebuild engaged. It could not: `--profile` forced a fully fresh build, which discards the merge base a scoped run needs, so the path was `full` by construction.

It now refuses the cache *hit* — a hit leaves nothing to time — while still reusing the stored merge base, so both the timings and the label describe the build the project actually gets. `--no-cache` alongside `--profile` still measures a cold one.

### Added

#### `--head` analyses a committed tree

`richter:detect-changes --head=<ref>` and `richter:affected-tests --head=<ref>` analyse that ref's committed tree instead of the working tree, for a run in a dirty checkout whose uncommitted work is not the subject. `--head=HEAD` resolves to the commit, so it means the last commit rather than the working tree.

Untracked files are ignored in this mode rather than blocking the selection, since a file never `git add`-ed cannot be part of a committed tree.

#### `unresolvedDispatchSites` in the `affected-tests` payload

The reason string names the sites, but it caps at 15, and that capped sentence was the only place the CLI reported them — a project with more than fifteen could not reach the rest from `--json` at all.

`--json` and the MCP tool now carry the full list as `{file, line, dispatcher}`, uncapped, while the reason stays capped for readability. It lists what blocked *this* selection and is empty when nothing did; for every unfollowable dispatch in the project regardless of the diff, read the `richter://graph/stats` resource.

### Upgrading

**Your cached graph rebuilds once on first run.** `GraphCache::FORMAT_VERSION` moves 16 → 17. The two dispatch fixes above shrink the recorded site list for unchanged files, and nothing the cache fingerprint hashes changed — so without the bump a cache written by 0.32.0 would keep sites this version does not record, and the blocked selection this release fixes would survive the upgrade.

No configuration changes. `AffectedTests::select()` gained a parameter, which affects only code calling it directly rather than going through the commands or the MCP server.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.32.0...v0.33.0

## v0.32.0 - 2026-08-13

Two features that had been waiting on each other's cache-format change, shipped together so the rebuild happens once: an unfollowable dispatch now tells you where it is, and a warm cache can rebuild only the part of the graph that changed.

### Added

#### An unfollowable dispatch names the line it sits on

A dispatch whose target cannot be seen statically — a variable, a factory call, a closure — hides an edge, so `richter:affected-tests` reports the selection as not determinable and you run the full suite. That was the right verdict and an unusable one: the reason said a dispatch somewhere could not be followed, and left you with nowhere to go.

It now names every site:

```
the graph contains job dispatches that could not be followed:
app/Jobs/Fanout.php:88 (App\Jobs\Fanout::handle), app/Services/Importer.php:12 (App\Services\Importer::run)
```
The dispatching member and the line were already known at the point the old code incremented a counter, and were simply discarded. The site is the dispatch statement, so two opaque items of one `Bus::chain([...])` are one place to look rather than two; long lists cap at 15. The MCP graph-stats resource carries the same list as `unresolvedDispatchSites`.

**There is deliberately no way to acknowledge a site and have it stop blocking.** Suppressing it would assert that the hidden edge is harmless, and a wrong assertion runs fewer tests than it should — the one direction this command's exit-code contract exists to prevent. What the named site makes possible is the actual repair: restructuring the dispatch into a form the tracer can follow. A project that genuinely needs a dynamic dispatch keeps running its full suite, correctly.

#### A warm cache can rebuild only what changed

Laravel Brain 2.4.0 can re-trace the controllers a changed file declares and merge the result into a previous graph. Richter could not use it, for a structural reason: a cache hit builds nothing, and a miss left no previous graph to merge into, so the merge base never existed.

The cache entry now stores Brain's graph and a record of the inputs it was built from. A miss can then ask *which* inputs differ rather than only whether any did. When every difference is a changed file under `app/` — nothing added, nothing deleted, no config or package change, nothing outside `app/` — the rebuild is scoped to those files. Everything else is a full build, as before.

On a 541-file synthetic corpus, `brain-analyze` went **52 ms → 27 ms** for a changed controller, with the merged graph identical to a full build's. Two things are worth knowing before you expect it:

- **It helps a changed file that declares a controller.** A diff touching only services, models or jobs has no controllers to re-trace and is refused — at no extra cost, measured at 52.5 ms against the full path's 52.3 ms.
- **`brain-analyze` is a minority of the build.** About a quarter on that corpus, so roughly −6% end to end there. A real application should see more of it, since this corpus over-weights richter's own per-file work.

`--profile` now names which path ran (`full`, `scoped`, or `scoped-rejected`) on the `brain-analyze` line, because "did it engage?" is the first question anyone asks.

Every ambiguous case is refused. A wrong refusal costs one full build, which is what every run cost before; a wrong acceptance would produce a graph quietly missing edges. `--no-cache` still forces a full analysis.

### Fixed

#### A corrupt cache entry could quietly drop the unfollowable-dispatch warning

A cache file whose stored dispatch data was malformed but whose fingerprint still matched was served with that data silently treated as "none". The unfollowable-dispatch taint disappeared with it, and a test selection that should have reported *not determinable* reported a narrower set instead — the one failure direction `affected-tests` is built to avoid. A malformed list now fails the whole read and the graph is rebuilt, which is what a malformed edge list already did.

The same read path now also rejects a stored Brain graph that decodes to fewer nodes or edges than its own payload claims, rather than accepting a structurally valid but short graph as a merge base.

### Upgrading

**Your cached graph rebuilds once on first run.** `GraphCache::FORMAT_VERSION` moves 15 → 16, covering both features above — that is why they ship together rather than in consecutive releases. No action needed; the rebuild is automatic and happens once.

No configuration changes. Two internal constructor signatures changed (`CodeGraph`, and `AffectedTests::select()`), which affects only code constructing those directly rather than going through the commands or the MCP server.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.31.0...v0.32.0

## v0.31.0 - 2026-08-13

A count that could exceed the list it describes, traced to its cause and fixed. The correction moves risk levels on one narrow shape, so read the upgrading note if you gate CI on `--fail-on`.

### Fixed

#### `scoredEntryPoints` could exceed the printed entry-point list

Reported from production dogfooding across three releases and not reproducible until the report arrived with a reading of the code beside it. The conclusion was right; the cause turned out to be one layer down.

A graph walk never reports its own seeds as reached — a change is not something the change reaches. When a low-confidence `high` is re-scored, the walk narrows to the precisely-seeded half of the diff, and at that moment the *other* half stops being seeds. A co-changed entry surface — a Livewire, Filament or Nova component that also happens to sit upstream of the precisely-changed code — was then counted as a surface the change reached. The printed walk had correctly suppressed it, so the scored count came out above the printed one.

The rescore now narrows which nodes it walks *from* without narrowing which nodes count as changed. Nothing in the diff can read as reach.

Two things made this survive earlier releases. The invariant was argued in a release note before anything checked it, and the test written to check it later used fixtures that could not produce the shape — it passed both before and after the fix. And the memo that caches these walks was keyed on the seed set alone, so the unsuppressed answer computed earlier in the same run could be handed straight back to the rescore. Both halves now have a test that fails when the fix is removed.

### Changed

#### A low-confidence `high` can now be capped where it previously stood

The counts the rescore produces are what decide whether a coarse `high` survives, so removing co-changed surfaces from them can take a confirmed `high` down to `medium` — with `coarseCapApplied` reporting `true` where it reported `false`.

This is the correction working as intended: the surface that propped the level up was part of the change, not something it reached. But it is a level moving, not only a number, and a `--fail-on=high` gate that tripped on such a diff will no longer trip. It affects one narrow shape — a low-confidence `high` whose precise seeds reach a co-changed entry surface — and no other report changes.

#### `coarseCapApplied` says whether the cap fired, never whether the rescore ran

Every low-confidence `high` is re-scored; the flag reports only whether that rescore *downgraded* the level. A `high` the rescore confirms comes back with the flag `false` and still carries the rescore's counts — so `coarseCapApplied: false` never means "the printed counts are the scored ones". That was the flag a consumer checked first and reasonably misread. The reference and the JSON key table now say so directly, and point at `scoredEntryPoints` / `scoredImpacted` as the only answer to that question.

#### The risk table listed six of the eight entry-point classes

A diff that changes an entry-point class holds the level at `medium`, and the README's table named jobs, listeners, commands, observers, middleware and Livewire — omitting Filament and Nova, which the check has always covered. A reader with an admin-panel resource in their diff would not have expected the floor to apply.

### Upgrading

Nothing to do. No `GraphCache::FORMAT_VERSION` change, so no rebuild is triggered and no cached graph is stale, and there are no configuration or API changes.

If you gate CI on `--fail-on=high`, see the level-movement note above: a diff matching that one shape can now report `medium` where it reported `high`. Pin the version if you need a `--fail-on` verdict to stay comparable across the upgrade.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.30.0...v0.31.0

## v0.30.0 - 2026-08-13

A faster graph build, a claim from the last release walked back to what is actually guaranteed, and a new test that catches the class of change none of the existing ones could see. No behaviour change: the graph this version produces is byte-identical to 0.29.0's.

### Changed

#### The build stopped doing the same work twice

Three duplications, found by profiling rather than by reading. On a 1,600-file synthetic corpus the build went **864 ms → 660 ms, −24%**, measured back to back on the same machine state.

- **The member-declaration pass re-parsed every app class file.** The pass that links each class to the members it declares read and parsed every file a second time, straight after the tracer pass had parsed all of them. It now derives those edges from the AST already in hand and carries the map across the process boundary with the rest of the tracer branch's output, falling back to a read only for a file the tracers never visited. That phase went 172 ms → 60 ms.
- **Two tracers walked each method more than once.** `NodeFinder::findInstanceOf()` is a full traversal, and the reference lane ran three per method — names, method calls, static calls — while the dispatch lane ran two, for calls and instantiations. Each now descends once and buckets what it finds.

The parse itself is now the floor: php-parser's own cost is most of what remains, so this is close to the end of what can be won without changing what the build reads.

#### `scoredEntryPoints` is described as what it is, not as an absolute

0.29.0's notes stated that `scoredEntryPoints <= entryPoints` holds *by construction*. That is what the code derives, and it is now pinned by a test rather than argued in a release note — but a consumer has reported a counterexample that does not reproduce here and that the current code has no path to produce.

Rather than restate the absolute, the documentation now says what the number is: a subset of the printed entry-point list, so a report where it exceeds that list is a bug worth sending in. If you have one, the JSON payload and the changed-file list are what would settle it.

### Added

#### A test that pins the whole graph's shape

Every lane already had tests for the edges its own tracer draws. None of them can see the merged result: an edge a lane stops drawing, one it starts drawing, or one whose type changes leaves every per-lane test green so long as that lane's own fixture is unaffected.

The fixture project's complete edge list is now committed and compared on every run. It is what made the three optimisations above safe to take, and it is why this release can claim byte-identical output rather than merely intend it.

It also corrected a misconception while being written. The test initially claimed to pin edge *order*; replacing its assertion with one that actually proved that — rendering one edge set in two orders and requiring the results to differ — failed, because `CodeGraph` sorts every edge set canonically in its constructor. That is deliberate: it is what stops a cache-revived graph from tie-breaking its walks differently to a fresh build, so `--explain` cannot show one chain on a warm cache and an equal-length different one under `--no-cache`. The test guards content, not sequence.

### Upgrading

Nothing to do. No `GraphCache::FORMAT_VERSION` change, so no rebuild is triggered and no cached graph is stale. No configuration changes, no API changes, and no report should differ from 0.29.0 in any way other than arriving sooner.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.29.0...v0.30.0

## v0.29.0 - 2026-08-12

Two ways the report named a surface that does not run the changed code, or failed to name one that does. Both move risk levels, and neither touches the graph. Sourced from a consumer usage audit that put 0.28.0's own new output to work: one of these was found by following up an observation the reporter had filed as "not a defect".

### Fixed

#### The coarse cap no longer rescores against association reach

0.26.0 took association reach out of the entry-point count, on the grounds that a screen sitting beside the changed model is not a caller of it. One path kept walking those edges: `riskInputs()`, which is what the low-confidence cap consults when it decides whether a coarse `high` survives. So the reach that had been removed from the level could still hold a change at `high` through the back door — the same over-reporting that split was for, on the one path it did not cover.

It had a second, visible symptom. `scoredEntryPoints` could come out **above** the printed count, which inverts what the report says that number is: the narrower set the level was measured against. With this fix `scoredEntryPoints <= entryPoints` holds by construction, since the rescore now walks the same excluded set on a subset of the seeds.

The exclusion is fixed rather than a parameter. The memo behind these walks is keyed on depth and the seed set, so two callers asking with different exclusions would alias onto one entry.

If you have tuned `risk_thresholds`, this is worth a look: on a report where the cap binds, the scored counts get smaller, so a change that sat at `high` can now report `medium`.

#### A Nova resource is an entry surface

`\Filament\` was in the entry-surface vocabulary and `\Nova\` was not, though the two are the same shape: an admin panel built from resource classes the framework routes to, with no route in the application's own files. On an application whose admin is Nova, every change to it reported reaching nothing at all.

Added to both vocabularies — the entry-class one, so a changed resource self-lists as its own surface and carries the `medium` floor, and the UI-component one, so a resource *upstream* of a change counts as a surface rather than a plain caller. Same treatment Livewire and Filament already had.

Two deliberate non-changes:

- **Not gated on Nova being installed.** The test is a substring match on the application's own `App\Nova\` namespace, not on the vendor package. Filament is not gated either, and a project that names a namespace after a panel it does not use is not a case worth a runtime check for.
- **`Nova` is not added to the `entry_point_roots` defaults.** Measured against a real application, adding it changes no report — those classes already arrive through ordinary call edges. Tracing was never what was missing; the vocabulary was. This is now written down in the configuration reference, since it is a reasonable thing to try first.

### Also in this release

The setup skill's replay warning names the config. A tracked `config/richter.php` is reverted by the same checkout that reverts `composer.json` and `composer.lock`, so a tuned `risk_thresholds` silently does not apply during a replay and every level it reports comes from package defaults. Fine when comparing versions against each other; misleading when the calibration is the thing being checked.

### Upgrading

No `GraphCache::FORMAT_VERSION` change — both fixes are analyzer-side, so no rebuild is triggered and no cache is stale.

Risk levels can move in both directions: down where the cap now binds on a low-confidence report, and up where a changed Nova resource picks up the `medium` entry-class floor. Nothing else about how a level is computed changed.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.28.0...v0.29.0

## v0.28.0 - 2026-08-12

A recall fix for applications that still route through the legacy string action, the second half of the view lane, and the report finally naming the counts its risk level was decided on. Sourced from a consumer usage audit — one of whose findings turned out to be wrong, and the reproduction that disproved it found the real bug beside it.

### Fixed

#### A legacy string route action no longer strands its controller

`Route::get('/x', 'FooController@bar')` reaches the graph under-qualified. The bare-basename form was already rewritten onto its FQCN. The partially qualified one — what a `->namespace('Foo')` group produces when the provider supplies the root — was not, because it is FQCN-shaped and survives canonicalisation as a node in its own right.

That is worse than an id nobody can open. Both nodes exist. The route reaches the phantom while every code edge hangs off the real class, so the controller reports no entry surface, the security annotations never arrive, and the payload-parity request lane cannot fire for it. Nothing in the report looks broken; the chain is simply cut, and a change to such a controller reads as inert.

The rewrite now narrows on the namespace the id did carry, so a duplicated basename still resolves when exactly one candidate ends that way — which is the common case, since the missing part is a shared root and the surviving part is what tells the candidates apart. An id that already names a controller is left alone outright: a deeper class can nest another's whole path, and the boundary test on its own would move a route off the class it had correctly reached.

An id whose basename matches no controller, or matches several equally, stays verbatim rather than claiming a class.

#### A request-parity finding names the verb it actually saw

The sentence was written for the form-request lane and said the consumer file "posts to" the route. The matcher was never POST-only — a `params:` object on a GET route matches — so a query-parameter finding read "posts to GET /posts", contradicting itself in a report whose value rests on being trusted. The route's own verb is printed now, and none is assumed.

### Added

#### The view lane reads the `$view` property, not only the `view()` call

0.26.0's lane named page components among its targets, and covered them only where they call `view()` themselves. A page component commonly does not: it declares `protected static string $view = 'pages.settings';` and a base class renders it. Reading calls alone covered none of those, so their Blade files kept reporting UNRESOLVED.

The edge is anchored on the class rather than a member — there is no method to name, and inventing one would send a reviewer to a symbol that does not exist. The same no-guess bar as the call form applies: a literal string, and only when the Blade file exists in the project.

#### `scoredEntryPoints` and `scoredImpacted` — the counts the level was decided on

`risk_thresholds` shipped with guidance to calibrate against the counts your own reports print. On some reports those are not the counts the level was measured against, which makes the instruction silently false exactly where a reader follows it — and following it there sets the bar around an order of magnitude too high, collapsing everything to `medium`.

Two things pull the counts apart:

- A low-confidence `high` is re-scored against the precisely-seeded subset alone. `coarseCapApplied` already reported that a substitution happened, without saying what was substituted.
- The entry-point list gains self-listed and frontend surfaces **after** the level is scored. Those are deliberately excluded from `risk` — a frontend change does not alter backend behaviour — but it means the printed count can exceed the scored one on a report that is not low-confidence at all.

Both counts are now on every report and in the JSON and MCP output. The text, markdown and HTML reports name them only where they differ from the printed counts; a line repeating the same two numbers on every run teaches its reader to skip it. The calibration guidance in the README, the configuration reference, the published config file and the setup skill now all point at these.

No verdict moves: the level is computed exactly as before.

### Also in this release

- The config comment explains why `benchmark:add` writes `'max_risk' => 'high'` on a signal fixture — the cap is checked on every fixture and simply does nothing at the default — and documents the ignore form for a field validated inline (`App\Http\Controllers\PostController::store::subtitle`).
- The setup skill's post-checkout warning gains the case that disabling the hook does not cover: replaying a ref reverts `composer.json` and `composer.lock` while `vendor/` keeps the version under test, so a version bump made on the branch is silently undone. Measurements stay valid; the manifest is what to re-check.

### Upgrading

`GraphCache::FORMAT_VERSION` moves 14 → 15, so the first run after upgrading rebuilds the graph. A stale entry lacks both new sets of edges: the route chains that used to end on a phantom controller, and the views a page component declares rather than renders.

No configuration changes are required. If you have tuned `risk_thresholds`, re-read the calibration note — the numbers to tune against are now printed when they differ from the ones beside them.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.27.0...v0.28.0

## v0.27.0 - 2026-08-12

Two coverage gaps closed, and the risk-threshold guidance corrected twice — once for citing evidence it should not have, and once for replacing it with reasoning that did not hold. Sourced from a consumer usage audit, which confirmed 0.26.0's changes measurably and found the advice that needed fixing.

### Added

#### Validation written inline is covered by the payload-parity lane

The request side of payload parity read a form request's `rules()` and nothing else. A form request is the documented convention, not the only place validation lives: an action validating a handful of fields commonly does it in the controller, and dropping a key from that array stops validating the field exactly as dropping it from `rules()` does — silently, with the frontend still sending it into nothing.

Both call forms are read:

- `$request->validate([...])`
- `$this->validate($request, [...])`, but only where the class pulls in `ValidatesRequests` itself. `validate` is an ordinary method name, and a class with its own would otherwise have an unrelated options array read as request fields.

Findings anchor on the fully qualified member holding the call, not the file, so a controller's other actions are not implicated in a field one of them dropped, and two classes in one file cannot overwrite each other. The `ignore` entry takes the same shape against that member (`App\Http\Controllers\PostController::store`).

Enumeration is as strict as the `rules()` parse. A method passing rules it cannot read is skipped entirely — reporting its base fields as removed would assert something unknowable, since the variable may still hold every one of them. An empty array is the opposite case and counts: it enumerates successfully to nothing, which against a base that validated something is the removal of everything, as is deleting the call outright.

### Fixed

#### Static calls no longer hang off a class that has no name

The last lane using an anonymous class as an edge source. Taking the file's primary class instead invented `Class::method` ids for members that need not exist — a caller a reviewer opens and cannot find. 0.26.0 fixed this for the config-registry and view lanes and left this one; the shared helper introduced there makes the same fix small here.

Calls inside such a class are attributed to the method that builds it, which is the real owner. Scope-relative receivers are dropped rather than carried over: `self::`, `static::` and `parent::` inside an anonymous class name that class, so resolving them against the enclosing one would draw a confidently wrong edge — worse than none, because the target exists and the chain reads as real.

#### The risk-threshold calibration advice was wrong, and its first correction was too

0.26.0 shipped `risk_thresholds` with guidance to raise them until a routine change reports `medium`. Read as "move the `medium` bar", which is the reading it invites, that can demote real defects to `low` — the level a reviewer skips.

The advice now rests on how the levels are actually decided rather than on any claim about where defects land. Raising the `high` thresholds leaves the `medium` test untouched, so the most it can do is move a change from `high` to `medium`. Raising `medium` is the only edit that can push something to `low`. Move `high` first for that reason alone.

Whether moving `medium` would cost you a real defect is not something the package can assert on your behalf: impacted counts measure graph reach, not how large a change is, so a one-line fix in a widely called method can outrank a broad but shallow one. If you keep a benchmark corpus, running it before and after is the only check that answers it. Corrected in the README, the configuration reference, the published config file and the setup skill.

### Upgrading

`GraphCache::FORMAT_VERSION` moves 13 → 14, so the first run after upgrading rebuilds the graph. A stale entry carries edges out of the phantom `Class::method` ids and lacks the same calls under their real owner, so both directions are wrong until it does.

No configuration changes are required. If you set `risk_thresholds` after reading the 0.26.0 guidance, re-read the corrected version — raising `medium` is the case worth revisiting.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.26.0...v0.27.0

## v0.26.0 - 2026-08-12

A precision release, driven by a consumer usage audit across two production applications. 0.25.0's config-registry lane over-reported; the entry-point list counted things that were not callers; and on a large codebase the risk level had stopped discriminating. All three are addressed, and one new lane closes a recurring class of UNRESOLVED.

### Fixed

#### The config-registry lane over-reported on ordinary config reads

Shipped in 0.25.0, this lane linked a `config('x.y')` lookup to every app class `config/x.php` names, on the reasoning that cohesive config files made the file-level match harmless. `config/app.php` is the counter-example every Laravel application ships: it names app classes in its `aliases` map, so an ordinary `config('app.timezone')` fanned out into all of them and on through their real edges, multiplying the reported reach of a routine change with no true positive behind any of it.

A fully literal key needs no approximation — it is knowable at build time. It is now looked up in the config file's own returned array and draws only the app classes that key's value actually names.

- File granularity remains where the key genuinely cannot be enumerated: an interpolated key (`config("calculators.{$id}")`, the shape the lane exists for), and a file whose array is built by a loop, spread from a default, or keyed by a constant. That is the safe direction for a lane that adds reach.
- Position decides where a spread is involved: `['a' => X::class, ...$extra]` is uncertain because the spread can overwrite the key, while `[...$extra, 'a' => X::class]` is not.
- A repeated key resolves to the last value, as PHP's own array semantics do.
- A key naming a class inside a call (`env('DRIVER', Basic::class)`) still links — that default is what the application uses unless the environment overrides it.

**If you upgraded to 0.25.0, expect impacted counts to fall back to roughly their 0.24.0 levels.** That is the over-reporting going away, not coverage being lost.

### Changed

#### Entry points are callers again

An entry point in the reached list is supposed to be something that **calls** the changed code. A surface connected only through an Eloquent relation is not, and listing the two together produced the most misleading output this report can give: on one application a model change named six admin resources as reached surfaces while the routes that actually run the changed code reported no path at all.

Entry-point discovery now walks call edges only. Surfaces reached solely by association are reported in their own section — present and labelled, never silently dropped, and out of the count that drives the risk level. The impacted total has always drawn this line ("Related models (association reach — context, not risk)"); the entry-point list draws it now too.

The demoted set is deliberately narrow: `model-relationship` and `model-to-policy`, the two edge types that associate rather than invoke. `override` and `config-registry` are over-approximated **calls** — the dispatch is real, only the target is uncertain — so a surface behind one stays in the main list. Explanation chains use the same exclusions, so `--explain` can never present a relation as the reason a listed caller calls the change.

**This narrows what `entryPoints` means.** Consumers parsing the report should know:

- `entryPoints` (text, markdown, HTML, JSON, both MCP tools) no longer includes association-only surfaces.
- A new `associationEntryPoints` list carries them, in the same position across every format. It is a new key in the `detect-changes` and `impact` JSON payloads and in both MCP output schemas.
- Risk levels may drop for changes whose reached count was inflated by relations.

#### Risk thresholds are configurable

Every non-blank report captured on a large application came back HIGH — twelve of twelve, across four unrelated changes and three versions. `impacted >= 20` is a rounding error where a routine change reaches thousands of nodes, and a level that never varies trains reviewers to skip the line.

`risk_thresholds` in `config/richter.php` sets the counts at which each level steps up. They stay **absolute** rather than becoming a percentile of your graph: a gate whose meaning shifts with the repo's own distribution is not one anyone can reason about in CI. Raise them until a middling change on your repo reports `medium` — the impacted count printed on every run is the calibration data.

Defaults are unchanged, so nothing moves unless you set the key.

### Added

#### Views rendered outside a route

Laravel Brain connects a controller to `view('posts.show')` by walking the body a route led it to. A class no route resolves to — a Livewire component, a Filament page, a mailable, an action — never gets its body walked, so the view it renders has no caller and every diff touching that view read UNRESOLVED.

The render call is written out in the source, so it is read directly. Literal names only, and only when the Blade file exists under `resources/views` — a package-namespaced name (`mail::message`) resolves elsewhere and would mint a node nothing else shares. Brain's own `action-to-view` type is reused, so a controller both lanes see yields one edge rather than two hops in every chain.

#### `richter:trace --depth`

The miss message already said the walk had run out of depth; there was no way to ask the follow-up question, so "no path" and "path deeper than 6" read identically. `--depth` sets the search limit, validated before the graph is built so a mistyped flag does not cost a scan first.

### Internal

- An anonymous class is no longer used as an edge source in the config-registry and view lanes. Naming it after the file's primary class invented a member that may not exist — a caller a reviewer opens and cannot find. Its calls are attributed to the method that builds it, which is both true and openable.
- `config/*.php` gained a graph-build input in 0.25.0; that still holds, so a config change costs one rebuild.
- The `PUBLIC_WRITE` auth cross-check is **not** superseded by Brain 2.4.0. Brain added a class-basename match, which its own source describes as "a name match, not a verified subclass check" — a middleware subclass named anything other than the framework's own basename still draws the false finding that richter's ancestry walk catches.

### Upgrading

`GraphCache::FORMAT_VERSION` moves 12 → 13, so the first run after upgrading rebuilds the graph. The config lane's change removes edges and the view lane adds them, so a stale entry would be wrong in both directions.

No configuration changes are required. If you parse the JSON or MCP payloads, see "Entry points are callers again" above for the one narrowed key and the one new key.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.25.0...v0.26.0

## v0.25.0 - 2026-08-12

Richter follows config-keyed class registries now, and several places where the report claimed more coverage than it had were corrected. Sourced from a consumer usage audit across two production applications.

### Added

#### Config-registry edges

A subsystem dispatched by looking a class up in `config/x.php` was reachable from nothing. No static call connects `config("x.{$id}")` to that file's array of `::class` constants, so every class in the registry had no caller, and a change to one reported zero entry points however central it was. Richter links the lookup to every app class the config file names.

- Both call forms are recognised, including the interpolated key this shape exists for (`config("calculators.{$id}")`): the key is dynamic, the file is not. A fully dynamic argument (`config($key)`) names no file and draws nothing rather than guessing at one.
- The match is at file granularity, deliberately. A registry's keys are frequently built at runtime; its class list never is.
- The fan-out is excluded from the risk count, on the same grounds as `override`. It carries reach and entry-point discovery, which is the whole point, without letting one edit to the resolver saturate the level on breadth alone.
- Only app classes are linked. A vendor class named in a config file is reached from everywhere, and linking one would attach the framework to any method that reads a config value.

#### `config/*.php` is a graph-build input

Nothing the build read lived under `config/` before this lane, so adding a class to a registry would have served the previous graph and left the new class still reporting no callers. Every config change now costs one graph rebuild. That is the deliberate trade: a false miss costs a rebuild, a false hit would be the falsely reassuring stale report this package exists to prevent.

#### Changed files no lane analyses are named

A diff of nothing but a stylesheet, a CI workflow and a lockfile printed `No changed PHP files under app/`. That is accurate about the analyser and reads as "no impact" to whoever changed those files. The count is now named on stderr beside the report:

```text
Note: 2 changed file(s) are outside the analysed scope (not PHP under app/, a Blade view, or a configured frontend root) and were not analysed: resources/sass/app.scss, vapor.yml
```
Stderr, like the untracked-file note, so `--json` and `--markdown` stdout stay exactly the report. Frontend sources the configuration declines to scan are not counted: generated Wayfinder output under `frontend.generated_paths` and `.d.ts` declarations were silenced on purpose, and a note that fires loudest on regeneration churn is one people stop reading.

`ChangedSymbols::resolveWithScope()` and `FrontendChanges::isDeliberatelyIgnored()` are the new public entry points behind it. `ChangedSymbols::resolve()` is unchanged and still returns the changed members alone.

### Changed

#### UNRESOLVED wording, in all three renderers

A changed file could read "in an area not yet graphed" while having a graph node and being listed as an entry point two lines below. That is the job-flip lane, where the file is placed but its dispatchers could not be enumerated. All three renderers now say the reach could not be fully determined, which holds in both lanes. If you match on the report text, these strings moved:

| Renderer | Before | After |
|---|---|---|
| text, per file | `(UNRESOLVED: coverage incomplete for this area)` | `(UNRESOLVED: reach for this file could not be fully determined)` |
| text, summary | `(some changed files are in an area not yet graphed …)` | `(some changed files could not be fully placed …)` |
| markdown, table cell | `⚠️ **UNRESOLVED** (not placed in the graph)` | `⚠️ **UNRESOLVED** (reach not fully determined)` |
| markdown / HTML, note | `… could not be placed in the graph` | `… could not be fully placed` |
| HTML, badge | `UNRESOLVED (not placed in the graph)` | `UNRESOLVED (reach not fully determined)` |

The JSON payload is unchanged: `coverage` still carries `analyzed` or `unresolved`.

#### Risk levels are documented as version-sensitive

The thresholds are absolute, which is what keeps `--fail-on` predictable, and it has a consequence worth knowing before gating CI on it: every release that teaches Richter to follow more edges raises the impacted-node count for the same diff, so a change that sat under a threshold can cross it on an upgrade with nothing in your application having changed. Treat a level shift right after a version bump as a coverage change first. Pin the version in CI if a `--fail-on` verdict has to stay comparable across releases.

### Fixed

#### Middleware group route counts were an order of magnitude low

The note reading `runs in middleware group 'web', which guards N routes` counted purely off graph edges, and a `route:: → middleware::<group>` edge exists only where a route file applies the group in its own `->middleware()` call. A provider that loops over route files and groups them there, the shape Laravel's own `RouteServiceProvider` ships, draws no such edge for any of them. On one application the graph knew 36 of 420. The count now comes from the application's registered route table, and falls back to the graph subset only when the run is pointed at a checkout other than the running application. That whole note exists to stop a reviewer under-sizing a change, so a number that errs downward defeated its purpose.

#### `richter:benchmark:add --control` refuses a change that already reports HIGH

A control caps the risk a harmless change may report. HIGH is the top of the scale, so such a cap asserts nothing and the case passes forever. Whoever runs this command is usually triaging a control that just went red, where pasting the green no-op is both the obvious move and the one that destroys the fixture.

#### `entry_point_roots` was documented as promoting classes

The key was described as making a directory "traced as entry points" and recommended by name for registry-dispatched subsystems. It traces, never promotes: whether a reached class counts as an entry surface of its own is a fixed vocabulary that no config key extends, so listing a directory there makes its classes reachable and countable and never entry points. Corrected in the README, the configuration reference and the shipped config file.

#### The defined-node fallback was documented as covering routes files

It claimed a `routes/api.php` change was placeable through it. Such a file never enters the changed set, so no lane sees it. It is out of scope, and now says so.

### Internal

Setup guidance warns about `post-checkout` hooks that reinstall dependencies. Comparing several refs in one session (replaying branches, walking commits, bisecting) lets such a hook install each ref's own lockfile and swap the Richter version mid-comparison.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.24.0...v0.25.0

## v0.24.0 - 2026-08-11

One new advisory lane, and a README that finally leads with what the package is for.

### Added

- **A middleware change that runs through a group is now sized.** Route middleware is resolved by *alias* and never by group. `->middleware('auth')` reaches the graph as `middleware::auth` and Richter rewrites that onto the FQCN, so an aliased middleware is connected to the routes it guards. `->middleware('api')` reaches it as a bare `middleware::api` node, and the classes inside that group are connected to nothing.
  
  The group is still not expanded into edges — mapping a global group onto every route would make each of its members report every route in the app as an entry point. But the middleware self-lists as an entry point anyway, so the report read "one entry point: the middleware itself" for a change that runs on every route in the group. The answer was wrongly *sized* rather than missing, and this supplies the size:
  
  ```text
    ! App\Http\Middleware\EnsureTenant runs in middleware group 'api', which guards 142 routes; group membership is not drawn as edges, so those routes are not in the reach above
  ```
  The count comes off the `route:: → middleware::<group>` edges already in the graph, so it counts endpoints only: a controller-level attachment of the same group does not inflate it. Membership is read from `$middlewareGroups` on a Laravel 10 Kernel or the `->web(append: [...])` form in a Laravel 11+ `bootstrap/app.php`. A member written as an alias resolves through the same alias map, parameters are cut first (`tenant:strict` is one alias with an argument), and a group that names another group is expanded transitively, since Laravel runs the inner group's middleware on the outer group's routes too.
  
  Silence is the answer wherever the size cannot be vouched for: a group no route references, a middleware in no group, a name that is both a group and an alias, an unreadable Kernel, or an upgraded app that kept an empty `app/Http/Kernel.php` stub beside its bootstrap groups. Advisory like the rest of the annotation family — it never moves the risk level, and the test suite pins that risk and entry points are identical with the Kernel present and absent. Full detail in [the detect-changes reference](https://github.com/SanderMuller/richter/blob/main/docs/detect-changes.md#middleware-group-membership).
  

### Changed

- **The README leads with what Richter does for you, and the reference depth moved to `docs/`.** It had grown to 636 lines, with the pitch buried under an insider comparison of what Richter adds over Laravel Brain, and the install command sitting below seventy lines of prose. It now opens with the six differentiators and puts `detect-changes` first under Usage. The annotation lanes, payload-parity mechanics, frontend scan details, JSON contract, and the full configuration table move verbatim into six files under `docs/`, which ship in the dist archive and are linked from the README. `/docs` was ignored by the original package scaffold's template `.gitignore`; that entry is gone, since nothing had ever lived there and it would have 404'd every one of the new links.

### Internal

- Plan 051 is closed. Levers A and C — routing Richter's parsing through Brain's shared parse cache, and a per-file tracer cache — were deferred until Brain's performance work released. It has, and the win expired anyway for an unrelated reason: the tracer branch now runs in a child process, where Brain's `analyze()` never ran, so the re-parse those levers remove is cross-process and no in-process cache reaches it. Measured on a 1,340-file synthetic application rather than argued: Brain parses 262 of them (the route-reached fraction, and the ceiling on convertible cache hits), its parser is 6% *faster* cold so the swap is never a regression, and the whole change is worth 2% of build time on the default path. The numbers are kept in the plan file for whoever asks again.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.23.0...v0.24.0

## v0.23.0 - 2026-08-10

Two silent-failure shapes that richter used to miss: a call through an application facade, and a validation field a frontend still sends after the rule was dropped. Both were found by auditing what Laravel Brain covers that richter does not — and both turned out to be places where the overlap looks like coverage and is not.

### Added

- **A call through an application facade now reaches the class behind it.** A facade is an app class like any other, so `Reports::generate()` drew a static-call edge to `App\Facades\Reports::generate` — a member the facade does not declare — and nothing linked it to the class its accessor names. Changing that class reported no callers at all, while every call site sat in a file richter had parsed. The new `facade-resolves-to` edge carries the facade member over to the concrete's member, and the concrete joins the second-hop walk for the same reason a static-call target does: otherwise its node exists and nothing reads its body.
  
  The facade member is bridged, not rewritten away. That is what makes a change to the facade itself — a repointed accessor — reach the callers, and what lets `richter:trace` show that the call goes through a facade.
  
  Scope is deliberate. `getFacadeAccessor()` returning `Concrete::class` is carried over; returning a container key (`return 'reports'`) draws nothing, because resolving it would need a string-keyed binding registry richter does not keep, and the wrong concrete sends a reviewer to the wrong file. An accessor naming a vendor class, and a facade method the concrete does not declare (`__call` magic), likewise draw nothing rather than a phantom node — as does an accessor that can return two different classes, where the concrete is chosen at runtime and naming one of the two would be a guess dressed as a fact.
  
- **A validation field removed from `rules()` is flagged when a consumer still sends it.** The payload-parity family covered the response side twice — a model field never mirrored into its resource, a resource key removed while a consumer still reads it — and the request side not at all. Dropping a rule silently drops the field: it stops being validated and stops appearing in `validated()`, so the value never arrives and nothing reports an error.
  
  ```text
    ! resources/js/Pages/Posts/Create.vue posts to POST /posts and sends 'subtitle', which this diff removes from App\Http\Requests\StorePostRequest::rules() (renamed to 'sub_title'?)
  ```
  Matching is send-shaped where the response lane is access-shaped: an object-literal key, a `FormData`/`URLSearchParams` `append`/`set` with a literal name, a bracket write, a payload assignment. The object-literal pattern is the one the response lane names as its own false-positive class — a destructure of a response and an object literal being built are the same tokens — which is why the two lanes match separately instead of sharing a predicate. The residual cost is the mirror image, and the per-field `ignore` entry (`App\Http\Requests\StorePostRequest::subtitle`) carries it.
  
  The `rules()` parse is as strict as the resource one: a method that builds its array up, a spread, or a constant key makes the side unenumerable and the lane stays silent rather than name a field that was never removed. A dotted rule key (`items.*.name`) matches nothing on purpose — its segments appear separately in a payload, and matching the last one would fire on every unrelated `name` in the file. Advisory only, like the rest of the family: never `risk`, `--fail-on`, or `affected-tests`. Shares the `payload_parity.enabled` switch and the `--no-payload-parity` flag.
  

### Fixed

- **One semantically invalid `use` alias no longer aborts the whole run.** A file can parse and still be invalid — two `use` statements binding the same alias is the common shape — and name resolution ran with the default throwing error handler. The resulting `PhpParser\Error` came out of `AppFiles::parseResolved()`, which no call site catches: one such file anywhere under `app/` took down the entire graph build, and one inside a diff took down `detect-changes`. Errors are collected now, as Laravel Brain's own parser already does, so the rest of the file's names still resolve. The file is not counted unparseable either — that flag is a global determinability blocker, and treating it as one would make a single invalid alias enough for `affected-tests` to refuse to answer.

### Why these lanes stayed richter's

Both edges exist upstream in some form, and neither could be handed over.

Brain emits a `facade-resolves-to` edge, but only for a `CallChainEdge` — a facade call inside a route-reached body. That is precisely the half richter does not need; the gap lives where no route reaches.

Brain's `ValidationRulesExtractor` reads `rules()`, but both of its entry points are gated on a file path, and this lane needs the *base* side of a diff, which exists only as a git blob. Even with a source-string entry point it would not serve: the lane must be able to conclude that a side cannot be enumerated and stay silent, and a `list<RuleRow>` cannot express that — a keyless item comes back as the field `'*'`, a value rather than a signal.

### Internal

- Graph cache `FORMAT_VERSION` 10 → 11, for the facade edges: they grow the edge set for identical file inputs, so a stale entry served to the new code would under-select. The request lane touches no edge and needs no bump.
- `ArrayReturnKeys` is the key enumeration `ResourceKeyParser` already performed, lifted out with the method name as a parameter — the resource and form-request parsers ask one question of a different method. `ResourceKeyParser` keeps its public API and its behaviour unchanged.
- `FrontendConsumerLane` holds what the two consumer-facing lanes share: the routes upstream of a class, the files consuming them, their scannable content, the ignore forms, the rename hint. One instance serves both checkers, so a diff that trips both lanes still walks the frontend once.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.22.0...v0.23.0

## v0.22.0 - 2026-08-10

Raises the Laravel Brain floor to `^2.4.0` and hands one lane back to it. Brain's release fixes the name-resolution bug behind the last reported reach gap, which is what makes this one worth taking rather than deferring.

### Changed

- **`laramint/laravel-brain` now requires `^2.4.0`.** The floor is load-bearing, not housekeeping: a class built by a same-namespace sibling was invisible to the graph until Brain resolved unqualified names against the file's own namespace, so the regression test covering it fails on 2.3.1 and passes on 2.4.0. In practice that shape is a value object or DTO living beside the factory that builds it — constructed several times and reporting that nothing referenced it.
  
- **Event → listener links are Brain's now.** Richter carried its own `EventServiceProvider::$listen` reader, with `$subscribe` and `#[AsEventListener]` recorded in its docblock as a known gap. Brain reads all three, so the reader is gone. Reach is preserved and slightly sharper — Brain points the edge at the event's constructor, where the event is actually built, so the event class reaches its listener one hop further out. The `Class@method` form the old reader handled survives too.
  
- **`model-to-policy` does not count toward risk.** Brain added the edge in 2.4.0. It says which policy governs a model, which is a governs-relation rather than a call: changing a policy leaves the model working. Counting it would have raised the risk level of every policy edit by the model it governs — a change the version bump would have made silently. It joins `model-relationship`, `declares`, `uses-trait` and `override` as reach that is context, not impact.
  

### What did not change, and why

Brain 2.4.0 also gained Blade view composition, resource references, queue dispatches and observer links — territory richter already covers. Those lanes stay, because the overlap is narrower than it looks: **Brain's analysis is anchored on routes, richter's tracers scan files.** A class no route reaches yields no Brain edges at all. The Blade case shows the trap: on a route-reachable fixture Brain emitted exactly the same `view-to-view` edges as richter's tracer, same ids and same type, and in a project without routes it emitted none while richter still found every component and include.

The `PUBLIC_WRITE` cross-check stays for the same kind of reason. A route behind an app middleware that extends `Illuminate\Auth\Middleware\Authenticate` is still classified public, because the auth match remains name-based with no ancestry walk — so the note contradicting that finding is still the only thing covering it.

### Internal

- Graph cache `FORMAT_VERSION` 9 → 10. The listener edges left the graph and Brain's took their place. The Brain version in the cache fingerprint already invalidates every entry for this particular change; the bump covers the general case, since a richter-only graph change would not.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.21.0...v0.22.0

## v0.21.0 - 2026-08-07

Closes the last reach gap real-world adoption feedback had left open, and it turned out to be one cause behind two symptoms: a `new X` inside a statically-called method drawing no edge, and an inherited method's work never becoming reachable through the subclass.

### Added

- **Statically-called method bodies are now read.** A class reached only through `Foo::bar()` — a static registry, a named constructor, a factory — had its node placed by richter's own static-call edge and nothing more: Laravel Brain's call-chain analysis is anchored on routes and never walks such a class, and the entry-point tracer only walks what `entry_point_roots` names. So everything the class constructed or called was invisible, and `impact` on the constructed class came back empty. Richter now reads the methods those static calls name.
  
  The inherited-method gap closes with it, and for a reason worth stating: reading the body puts the subclass member node into the edge set, which is the only condition under which an `inherits` edge to the parent's work is ever drawn. A caller arriving at a subclass now reaches what the inherited method actually does, not just the parent's node.
  
  **`richter.second_hop`** (default `true`) turns the walk off, trading that reach for build time — measured at ~4.5s on a 4,000-file application. It participates in the cache fingerprint, so a graph built with the walk on is never served to a run configured with it off.
  
  Scope was chosen by measurement. On that same application: walking every app class costs ~78s, adding the class-hierarchy `override` targets ~41s, the static-call target *classes* ~8.0s, and the *called methods* of those classes ~4.5s. Only the last is affordable — and it is also the most precise, since a method nobody calls has no reason to be read.
  

### Documentation

- The 0.20.1 boundary note "a class placed through richter's own edges is not re-walked for what it constructs" is now narrower and stated as such: the called method is read, the rest of such a class still is not. The relation boundary (declarations, not property-chain traversals) is unchanged.

### Internal

- Graph cache `FORMAT_VERSION` 8 → 9. The walk only ever adds edges, so a stale entry would under-select. Existing caches invalidate on first run; no action required.
- The build emits a `second-hop-walk` phase under `--profile`, with the edge count and the number of methods that could not be read, so the cost is measurable on a real application rather than estimated.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.20.1...v0.21.0

## v0.20.1 - 2026-08-07

Fixes an over-report 0.20.0 introduced. The new defined-node lane placed a file by the graph nodes pinned to it — and then walked all of them, which is the wrong reading for a file that merely registers things.

### Fixed

- **A one-line edit to a registry file no longer reports HIGH.** Adding a command to a legacy `app/Console/Kernel.php`'s `$commands` array walked the ten commands registered beside it and every schedule declared in the same file, reached 211 nodes, and rated the change HIGH — enough to fail a `--fail-on=high` gate over an edit that cannot break any of them. The lane now splits the nodes it finds by what they mean for the change. An entry-prefixed node is a surface the file *declares* — a `$commands` entry, a `schedule()` call, a route definition — so it is treated the way a frontend-referenced route already is: listed as touched, and never walked or counted toward risk. Everything else the file defines stays a walk seed, because a `middleware::` node is the changed class rather than something it declares.
  
  This restores a rule the analyzer already had: the risk inputs freeze before self-listed entry classes and frontend routes are appended, precisely so a declaration cannot move the risk level. Coverage, the changed-node count and `richter:affected-tests` are unaffected — a declared surface places the file just as a walk seed does, and the entry-point list test selection reads still carries it. The breadth note that already accompanied a large reach is unchanged.
  
- **A new file that declares surfaces no longer reads as referenced by nothing.** The same guard now covers the new-file finding, which would otherwise tell a brand-new routes file that no traced edge reaches it while it declares a dozen routes.
  

### Documentation

- Two boundaries the coverage list let a reader infer past are now stated. **Relations are traced as declarations, not as traversals** — a method body walking `$this->a->b->c->d` to reach a model is not followed, because resolving it needs the type of every hop. And **a class placed through richter's own edges is not re-walked for what it constructs** — Laravel Brain's call-chain analysis is anchored on routes, so a class reached only through a static call has its method bodies left unread, and a `new SomeDto(...)` inside one draws no edge. Both are gaps in reach, never in honesty: nothing is reported as unaffected on their account.

No graph-format change; existing caches stay valid.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.20.0...v0.20.1

## v0.20.0 - 2026-08-06

One theme: a report that is quieter than the truth, with nothing in the output saying so. Two edge types were missing from the graph, one class of file could not be placed in it at all, and three diagnostics stayed silent where they had something to say. Real-world adoption feedback surfaced all of them; the graph work is the substantive half, the diagnostics are what turn the remaining gaps from puzzling into legible.

### Added

- **Static-call edges.** A class reached only through `Foo::bar()` — the shape a static registry, named constructor, or factory is used through — got no node at all, so `detect-changes` did not merely stay quiet about it: it actively reported that nothing referenced a class two graphed callers did reference. The tracer is class-scoped rather than a flat method bucket, so `self`/`static`/`parent` resolve against the right class and a file declaring several classes stays correct. An unqualified plain name is trusted only when it resolves to a loadable class, so an unimported `Carbon::now()` no longer invents an `App\Services\Carbon`.
- **Inherited-method edges.** A method a class inherits without overriding runs in the parent, so the parent is now connected to the subclass its callers actually go through — the same declaring-class resolution the class-constant lane already applied. Together with the above, a four-link chain (entry point → service → inherited method → static collaborator) that was broken in two places is walkable end to end.
- **A defined-node seeding lane, as the last resort before UNRESOLVED.** Not every entry surface has a class name to look up: a scheduled task is identified by what it runs and how often, and a routes file is not a class at all. Such a file read UNRESOLVED despite defining surfaces the graph already knew — which also made test selection non-determinable for any change touching a legacy `app/Console/Kernel.php`. It now seeds the nodes the graph pins to that exact file, and lists the entry surfaces among them as touched. Gated on every other lane coming up empty, so member-level precision is untouched: a one-method change to a controller still seeds that method, not the class its file also defines. Restricted to nodes that appear in an edge, so "couldn't place this" never quietly becomes "placed, reaches nothing".
- **An entry-point coverage note.** When an `app/` directory holds classes and *none* of them reach the graph, `richter:impact`, `richter:trace` and `richter:detect-changes` say so on stderr and name the `richter.entry_point_roots` entry that would fix it. This is the shape a subsystem takes when it is dispatched through a registry or factory richter cannot follow — and it is invisible to the UNRESOLVED signal, which only ever describes a *changed* file, never a subsystem missing as a consumer of the change. Measured against the graph rather than diffed against the configured roots: that diff would fire on `Models`, `Services`, `Http` and most of a conventional app, and a note that fires everywhere is one its reader learns to skip. Only total absence is reported, and only from five classes up.
- **An auth-middleware cross-check on `PUBLIC_WRITE` findings.** Brain matches auth middleware by name, so an app whose own `Authenticate` subclasses the framework's matches none of the known names — the default skeleton shape — and every route behind it reads `[public]`, with a mutating verb drawing a `high` "requires no authentication". Richter now walks the class ancestry that match cannot and notes the applied middleware beside the finding. Evidence, never a suppression: the finding stays shown, on the same terms as the existing policy-gate cross-check. A route gated only by a member of a *named* middleware group remains out of reach — no lane expands those, deliberately, since mapping a global group onto every class in its stack would flood each of them with every route.

### Fixed

- **`richter:trace` errors are a lead rather than a dead end.** An unresolvable symbol now carries the same nearest-node suggestions `richter:impact` already rendered — or, when nothing in the graph resembles it, how many nodes were scanned. A trace needs *both* arguments to resolve before it can report anything, which makes it the surface where a typo costs the most.
- **A console command's entry-surface label no longer breaks across lines.** The node id embeds the command's whole `$signature`, and the existing display trim split on a literal space — so a multi-line signature kept its newline inside the first token and wrapped the columnar read anyway, in text and in markdown, where it also split the checklist item into two list lines. One shared helper now splits on any whitespace and is used by every renderer.
- A new file that no traced edge reaches states which of the two it is — nothing calls it yet, or the call shape is one richter does not trace — instead of asserting the first.

### Internal

- Graph cache `FORMAT_VERSION` 7 → 8. Both new edge types grow the edge set for identical file inputs, so a stale entry would be served to the new code and under-select. Existing caches invalidate on first run; no action required.
- The parallel tracer branch now carries the class-inheritance map, validated fail-closed like the edge payload — a mis-shaped record falls back to an in-process rebuild rather than drawing edges to methods that do not run.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.19.0...v0.20.0

## v0.19.0 - 2026-08-05

Two themes. First, the analysis a coding agent can *reach* now matches the analysis richter computes: tracing, test selection, and orientation data were CLI-only or nowhere — they are now first-class over MCP, and `richter:impact` reports the entry surfaces a symbol reaches instead of leaving them buried in the callers list. Second, payload parity learned the consumer direction: removing a resource key now warns when a frontend file that consumes the affected routes still reads it.

### Added

- **`richter:trace` and a `trace` MCP tool.** The shortest call-direction path between two symbols — "does FROM reach TO, and through which chain?" — strictly directional (swap the arguments to query the reverse; a reversed answer you might misread is never returned silently). A miss is data, not an error (exit 0) and reports the deepest caller reached from the target within the depth limit — how far upstream connectivity extends — while an unresolvable symbol *is* an error, deliberately stricter than `richter:impact`'s empty result: an empty trace would read as "no path".
- **An `affected-tests` MCP tool.** The same fail-safe selection the CLI computes, over MCP: every non-determinable cause — an untracked relevant file, an unresolvable base, UNRESOLVED coverage — returns `determinable: false` with its reasons, never a tool error, because "run the full suite" must stay the visible, actionable answer. The selection assembly now lives in one shared implementation for both surfaces.
- **Three read-only MCP resources** for orientation without a tool call: `richter://graph/entry-points` (every statically-known entry surface with kind and location), `richter://graph/stats` (node/edge counts plus the honesty flags), and `richter://config` (the effective analysis configuration).
- **Entry surfaces on `richter:impact`.** The report names the routes, commands, schedules, and Livewire/Filament components the callers walk reaches — with the same location, security-exposure, feature-gate, and test-reference annotations `detect-changes` carries, and the same advisory limits (routes-only classification; absence means *not classified*). `--explain` renders the chain from each surface down to the symbol; the JSON and MCP structured content gain the `detect-changes` vocabulary verbatim (`entryPoints`, `entryPointPaths`, `entryPointLocations`, `entryPointSecurity`, `entryPointGates`, `entryPointAuthGates`, `entryPointTestReferences`), so a consumer parses both reports identically. Additive keys; existing fields are unchanged.
- **Consumer-direction payload parity.** A `toArray()` key a diff removes from an API resource is flagged when a frontend file consuming one of the routes the resource reaches still reads it — with a deterministic rename hint when exactly one key was removed and one added. Consumers are the configured `frontend.roots` JS/TS files plus every Blade view's inline `<script>` blocks, so the lane works for pure-Blade apps too; matching is access-shaped only, and the key diff is stricter than the model→resource side (a `mergeWhen` or constant-keyed entry makes the side unenumerable — silence, never a guessed removal). Shares the `payload_parity.enabled` switch and `--no-payload-parity` flag; the `ignore` list gains a per-key form (`App\Http\Resources\XResource::key`).
- **Two agent-skill additions.** `/richter-review` reviews the current branch graph-first (report → entry-point triage → findings → test selection → advisory verdict; it recommends, never gates), and `/richter-setup` gains an opt-in step that registers the MCP server in `.mcp.json` (merge, never overwrite; proposes `composer require --dev laravel/mcp` when absent).

### Changed

- **`richter:affected-tests` no longer runs the payload-parity lanes.** Findings were never an input to the selection, and the consumer lane's frontend-tree scan has no place on a CI hot path whose output discards them. Selection output is byte-identical.
- The `impact` MCP tool's output schema widened with the entry-point keys above, and both new tools advertise full output schemas; `composer.json`'s `laravel/mcp` suggest text now names the four tools and the resources.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.18.0...v0.19.0

## v0.18.0 - 2026-08-05

Three fixes from real-world adoption feedback, all of them cases where the report was quieter than the truth. An application whose classes are not under `App\` had every reachability check miss; a brand-new file read as "no impact" even when its class was in the graph and was itself an entry surface; and a result of zero gave no thread to pull. A silently thin report is the one failure mode this package exists to prevent, so all three are treated as correctness bugs rather than polish.

### Changed

- **A diff that only adds files can now report `medium`/`high` and trip `--fail-on`.** Previously any brand-new file was classified additive and contributed nothing to risk (see Fixed below). If your CI gate is tuned against the old behaviour, expect adds-only branches — a new command, job, listener, or an added class reached from existing code — to report a real risk level for the first time. There is no config flag to opt out: the old result was a false negative, not a quieter setting.

### Added

- **`root_namespace` config key.** Left `null` (the default), richter derives the application root namespace from the PSR-4 entry in your `composer.json` that maps to `app/` — so a conventional app still resolves `App\` and needs no change. Set it explicitly (e.g. `'Acme\\'`) when two or more PSR-4 roots map to `app/`, which the derivation cannot disambiguate.
- **A root-namespace sanity note.** Every command warns on stderr when the root it traced matches no `app/` mapping in `composer.json`, and when `composer.json` maps `app/` under two-plus roots (only one is traced). The `--markdown` report carries the same note inside the document, since stderr never reaches a posted pull-request comment.
- **Nearest-node suggestions on a miss.** `richter:impact` on a symbol that matches nothing now names the closest node ids — ranked by shared identifiers, then by edit distance on the class basename — or reports how many nodes were scanned when nothing in the graph resembles the symbol. A lookup under the wrong root namespace surfaces the real node first.
- **The derived FQCN in the changed-files list.** `richter:detect-changes` echoes the fully-qualified name a changed path resolved to (`app/Services/Inspector.php → App\Services\Inspector`) for any file that reads UNRESOLVED, and for every changed file under `--explain`. That one line separates a coverage gap from a wrong root namespace.
- **A `[new file]` marker** in the text, markdown, and HTML reports, so a whole-class seed reads differently from a member-level one.

### Fixed

- **A non-`App\` root namespace made the analysis miss almost everything.** Path → FQCN, the FQCN → path inverse, every "is this an app class?" gate, the `Policies\` / `Models\` / `Http\Resources\` / `Rules\` / `Actions\` prefixes, and the test-reference index's source scan all compared against the `App\` literal. On an application mapping another PSR-4 root to `app/`, no changed file resolved to a node, the source tracer traced nothing, and the `[test-referenced]` coverage tags could only under-report. All of them now derive from the resolved root. `App\` still wins when an application maps both it and another root to `app/`, so a partially-migrated codebase keeps tracing the half it traced before.
- **A brand-new file reported `0 graph nodes` and `LOW`, even when its class was in the graph.** A new file has no base side to diff against, so every member of it classified as *added* — which made the whole file read as additive, seeding nothing, skipping the entry-point risk floor, and never self-listing as its own entry surface. A new console command whose node `richter:impact` found happily came back as no impact. A genuinely new file now seeds its class node as a precise seed (no low-confidence flag, no capped risk), so its reach, its own entry surface, and its risk level all report. A new file that resolves to no node reads `analyzed` with a finding rather than UNRESOLVED, so `--fail-on-unresolved` does not fail on a class nothing references yet. Adding a member to an *existing* class is unchanged — nothing called it before, so it still seeds nothing.
- **The `--json` impact document could have gained report-only fields.** `JsonPresenter::impact()` passed the analyzer result straight through; it now selects its three keys, so a field added for the human-readable reports can never widen the machine contract (the MCP tool validates its structured content against a declared schema).

### Notes

- The graph cache invalidates itself: the fingerprint now includes the effective root namespace, so the first run after upgrading rebuilds and every later run is served normally. No `--no-cache` needed.
- Installation gained a note: richter requires `laravel/mcp >= 0.8`, which `laravel/boost` only pulls from v2. Composer will not upgrade a package richter does not depend on, so an existing `laravel/boost` v1 install must take that major in the same `composer require`.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.17.5...v0.18.0

## v0.17.5 - 2026-08-02

A setup release: richter now ships a guided way to configure itself for a new project, so a fresh install stops reading `UNRESOLVED` on subsystems the defaults can't see (runtime-dispatched Forms, registry-dispatched calculators) and stops scoping the report against the wrong base branch. No analysis behaviour changed — the engine is byte-identical to 0.17.4.

### Added

- **`richter-setup` skill (invoke-only).** A new boost skill that inspects a Laravel project and *proposes* `config/richter.php` — `default_base`, `entry_point_roots`, `dispatch_helpers`, frontend roots, and the relevant Laravel Brain `security.*` / discovery levers — then, only on explicit opt-in, scaffolds an advisory PR-comment workflow from a shipped template. It never auto-activates (run `/richter-setup` or ask an agent to "set up richter"), reads existing config before proposing, and confirms every write; reading config never publishes it. To make it available: boost-core consumers add `sandermuller/richter` to `withAllowedVendors([...])` and run `boost sync`; laravel/boost discovers it as a third-party AI package.
- **README "Set up richter for your project" section.** Two paste-able prompts for agents without the skill — one to configure `config/richter.php`, one to add the CI advisory comment — kept separate so the CI step stays opt-in.
- **Advisory CI workflow template** (`richter-report.yml`, shipped beside the skill). A non-blocking `pull_request` job with least-privilege permissions (`contents: read`, `pull-requests: write`) that runs `richter:detect-changes` and posts the report as a sticky PR comment via first-party `actions/github-script`. Advisory by contract — nothing in it can fail a PR.

### Notes

This release adds shipped resources and documentation only; there are no code or public-API changes, so existing installs need no action to upgrade.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.17.4...v0.17.5

## v0.17.4 - 2026-08-02

The report now cross-checks a route's `PUBLIC_WRITE` security finding against richter's own authorization edges, flagging a likely false positive when the route is in fact policy-gated.

### Added

- **`PUBLIC_WRITE` cross-check against `authorizes` edges.** richter surfaces Laravel Brain's per-route security findings as advisory annotations. Brain classifies a route's exposure from its static middleware surface, so it can flag `PUBLIC_WRITE` ("requires no authentication — anyone can call this endpoint") on a route that is in fact gated by a policy-constant check (`Gate::authorize(PostPolicy::UPDATE, …)` / `$user->can(PostPolicy::UPDATE, …)`) or a middleware group it cannot see. richter's own graph already records that gate as a `PolicyEdgeTracer` `authorizes` edge. For a route carrying a `PUBLIC_WRITE` issue, richter now checks whether the route's reach authorizes a policy and, on a hit, adds a note naming it — evidence for you to verify, not a verdict. It **contradicts, it never suppresses**: the Brain finding stays shown, so a genuinely public write is never hidden. Throttle and middleware-group auth are still not verified, so a `MISSING_THROTTLE` (and a group-only auth gate) is left to stand.

### Internal

- Analyzer/report only — it reads existing graph edges and adds an `entryPointAuthGates` annotation; it never seeds a walk or influences the risk level, so warm caches stay valid (no `GraphCache` format-version bump).
- Suite: 848 tests / 1,975 assertions, including the reachable-set ∩ `authorizes` intersection (guarded against a BFS-tree edge-drop), the routes-only + `PUBLIC_WRITE`-only trigger, an end-to-end route→controller→policy join on the fixture app, and the contradiction note across the text, Markdown, and HTML formatters (HTML-escaped).

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.17.3...v0.17.4

## v0.17.3 - 2026-08-02

A precision fix: constructing a value object that merely carries a `handle()`/`__invoke()` method is no longer read as dispatching a job, so a change to such a class no longer fans out across every method that builds one.

### Fixed

- **A bare instantiation of a `handle()`-shaped class is no longer treated as a job dispatch.** The dispatch tracer links a `new X(...)` to `X` to catch the shapes static analysis can't otherwise follow — `$job = new X(...); dispatch($job)`, and dispatches through a project-custom helper. But it linked *any* instantiation of a class matching the dispatch predicate, and that predicate matches any class with a `handle()` or `__invoke()` method — the shape of a self-handling bus command, but also of countless plain value objects. So a method that merely built and returned a value object (a calculator returning a result object, say) read as dispatching it, and one widely-constructed object became a phantom hub inflating the reached-entry-point and impacted-node counts across every method that constructed it. Now an intrinsic dispatch target — a `\Jobs\`-namespaced class, a `ShouldQueue` job, a `Dispatchable` command, or one that can't be resolved — is still linked from a bare instantiation unconditionally, so a dispatch through an unrecognised helper stays caught; a class that matches *only* via the `handle()`/`__invoke()` shape is linked from an instantiation only inside a method that actually dispatches.
  
  If you dispatch a plain (non-`Dispatchable`) command through a project-custom helper function, register that helper in `richter.dispatch_helpers` so it is recognised as a dispatch verb — otherwise that shape is no longer linked from a bare `new`.
  

### Internal

- `GraphCache` format version bumped: the change shrinks the edge set for identical file inputs, so warm caches invalidate rather than serving a pre-fix graph carrying the phantom dispatch edges.
- Suite: 839 tests / 1,961 assertions, including a regression that a `handle()`-only class constructed with no dispatch verb draws no edge, and that an intrinsic job through an unrecognised helper still does.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.17.2...v0.17.3

## v0.17.2 - 2026-08-02

A precision fix: changing or adding one constant in a grouped `const A = …, B = …;` declaration no longer treats every co-declared constant as changed, so the blast radius stays scoped to what actually changed.

### Fixed

- **Grouped constant and property declarations are pinned per item.** A multi-item declaration — `const A = …, B = …;` or `public $a, $b;` — gave every item the whole statement's line span. Touching one item, or adding a sibling to the group, then fell inside every item's span, so richter marked every co-declared member changed. Since 0.17.0 seeds constants precisely, adding one constant to a large group (e.g. a company- or identifier-style enum) fanned the blast radius out to every constant's readers — a long, misleading list of reached entry points and impacted nodes. Each item now gets its own line span, so a change pins to the item that actually changed.
  
- **A comment between members is no longer a class-level change.** A comment-only line sitting outside every member — for example, documenting one entry of a grouped declaration — previously registered as a coarse class-level modification and lowered confidence. It is now recognised as the non-behavioural change it is.
  

### Internal

- Diff-classification only — the graph output is unchanged, so warm caches stay valid (no `GraphCache` format-version bump).
- Suite: 837 tests / 1,954 assertions, including regressions that adding one constant to a group is additive, that modifying one flags only that constant, and that a comment between members is not a change.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.17.1...v0.17.2

## v0.17.1 - 2026-08-01

A precision fix: adding a new, documented method no longer makes a diff read as a coarse class-level change and raise a false low-confidence flag.

### Fixed

- **A documented new method no longer lowers confidence.** When a diff added a method together with its `/** … */` docblock, the docblock lines — which sit above the `function` keyword — fell outside the method's span and were read as a class-level modification. That forced a coarse, class-level seed and raised a false "low confidence: a changed member could not be pinned to a graph node" warning on an otherwise precise, method-only diff. A member's span now includes its leading doc comment, exactly as it already did for `#[Attribute]` groups, so a documented new method reads as one additive member and the surrounding method changes seed precisely.

### Internal

- Diff-classification only — the graph output is unchanged, so warm caches stay valid (no `GraphCache` format-version bump).
- Suite: 833 tests / 1,945 assertions, including regressions that a new method added with its docblock stays additive, and that a member span starts at its leading doc comment.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.17.0...v0.17.1

## v0.17.0 - 2026-08-01

More precise change impact: a change to a class constant or enum case now pins to the code that reads it, instead of coarsely flagging the whole class.

### Added

- **Class-constant and enum-case member references.** A changed class constant or enum case could not be pinned to a member node — only methods could — so the impact walk seeded the whole class and reported "low confidence: a coarse class-level estimate". richter now gives constants and enum cases their own graph nodes and draws a `references-constant` edge from every method that reads one, so a change to a constant or case pins to its actual readers and drops the low-confidence flag. Reads resolve to the constant's **declaring** class through the hierarchy, so a constant read via `self::`/`static::` in a subclass still connects to the ancestor that declares it. The edge feeds the blast radius, `richter:affected-tests`, and the risk level (a constant read is a real value dependency). Documented under "Coverage beyond Brain".
  
  Scope, kept honest: a constant read whose owner can't be resolved to a scanned class (a dynamic `$var::CONST`, a vendor constant) reads UNRESOLVED, never "no impact"; a trait constant, a property (`$fillable`/`$casts`), and a class-level modifier still resolve coarsely to the class.
  

### Internal

- `GraphCache` format version bumped: constants and enum cases are new graph nodes/edges, so warm caches invalidate rather than serving a pre-feature graph.
- Suite: 831 tests / 1,942 assertions, including declaring-class resolution (inherited/interface constants), parameter-default and nested-anonymous-class reads, and a reachability check that a constant change pins to its readers without low confidence.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.16.0...v0.17.0

## v0.16.0 - 2026-07-31

Wider graph coverage: the change graph now follows polymorphic dispatch, so a concrete override reached only through an abstract class or interface is no longer invisible. Plus a plainer report.

### Added

- **Class-hierarchy analysis.** A call that resolves to an abstract-class or interface method now also reaches the concrete overrides in every subclass/implementor, drawn as a new `override` edge. This connects handlers chosen at runtime — a driver registered in a config array, a factory, `app()->make($runtimeClass)`, constructor-injected polymorphism — that a static call graph otherwise leaves orphaned, so a change to one of their overrides no longer reads as "unreachable" or "no entry point". Reachability only: the edge feeds the blast radius and `richter:affected-tests`, never the risk level (it is an over-approximated association, not a direct call). It reads only the class hierarchy — no configuration to add. Documented under "Coverage beyond Brain".

### Changed

- **Plainer report copy.** The detect-changes report drops the em-dash asides and double negatives (`(advisory — not a gate)`, `UNRESOLVED — not graphed, never "no impact"`) in favour of plain wording. The `UNRESOLVED` status token itself is unchanged — only the surrounding prose — and the `--json` contract is untouched.

### Internal

- The graph cache format version was bumped: the new `override` edges change the graph for identical file inputs, so warm caches invalidate automatically rather than serving a pre-CHA graph.
- Suite: 812 tests / 1,900 assertions, including class-hierarchy unit coverage, a graph-build reachability test, and a reachability-not-risk pin for the new edge.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.15.1...v0.16.0

## v0.15.1 - 2026-07-31

### Internal

- **HTML report escaping hardened — no output change.** The `--html` report was already safe; this closes the fragilities that would let a future edit reintroduce a hole. Added adversarial coverage for the editor-link `href` at both the unit and integration levels; routed every remaining interpolation in the blast-radius SVG through the central escape helper so the renderer keeps no silent exception to its own "escape everything" rule; and corrected the docblocks to state that the editor `href` is kept URL-safe by `rawurlencode` plus a fixed scheme allow-list, with HTML-escaping only the attribute layer — not a substitute for encoding the URL. The rendered report is byte-for-byte identical.
- **Dropped the abandoned `rector/type-perfect` dev dependency.** Abandoned upstream, it had begun colliding with current PHPStan and broke the static-analysis job on every push. Removed it along with its two rules (`null_over_false`, `narrow_return`); the maintained `tomasvotruba/type-coverage` stays. Dev-only — nothing a consumer installs changes.
- The CHANGELOG decorator now sanitises the release body before prepending it, so internal markers no longer leak into `CHANGELOG.md`.
- Suite: 798 tests / 1,864 assertions.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.15.0...v0.15.1

## v0.15.0 - 2026-07-25

A new advisory payload-parity check plus a set of graph-build performance improvements. No breaking changes — every new behaviour is advisory or output-invariant, and the new config keys default to sensible values.

### Added

- **Payload-parity detection.** A new advisory lane flags a model field added to `$fillable`/`$casts`/`casts()` that is *not* mirrored into a resource which already mirrors the model's other fields — the exact shape behind a payload field silently going missing from an API response. It is advisory only: it never feeds the risk level, `--fail-on`, or `richter:affected-tests`, only the report's findings list. Tunable via the `payload_parity` config (`enabled`, `mirror_threshold`, `ignore`) and suppressible for one run with `--no-payload-parity`.
- **Parallel graph build.** Every command that builds the graph now runs Brain's route-anchored analysis and richter's own source-tracers **concurrently** — the tracers run in a child `artisan` process — instead of sequentially, shortening a cold build on a multi-core machine. The merged graph is identical to the serial build (edge order included); any child-process failure transparently falls back to the serial build, and `--profile` forces serial so the phase split stays measurable. Controlled by the new `parallel` config key (default on).

### Fixed

- **`richter:affected-tests` now fails closed on git-quoted untracked paths.** An untracked file whose pathname git quotes (non-ASCII or special characters) is unquoted before the fail-closed check, so it can no longer slip past and yield a falsely-narrow test selection.

### Internal

- **Faster repeated fingerprinting.** The graph cache's content fingerprint reuses a file's hash across repeated builds within one process (e.g. a long-lived MCP session re-checking a mostly-unchanged tree) when the file's stat signature — inode, size, mtime, and ctime — is unchanged and not racily-recent, skipping the re-read. The fingerprint value stays byte-identical to hashing every file: staleness is still designed out, not heuristically hoped out.
- **Fewer entry-point traces.** The entry-point tracer skips a method whose body contains none of the AST nodes Brain's `MethodTracer` draws an edge from, cutting redundant per-method traces with no change to the graph.
- Suite: 796 tests / 1,858 assertions, including a byte-identical parallel-vs-serial build gate, fingerprint transparency + change-detection tests, and adversarial coverage of the worker payload validation.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.14.0...v0.15.0

## v0.14.0 - 2026-07-24

<!-- verified-sha: f281c2c16644c138f14c8ad1e7aa7fd07733a00b -->
### v0.14.0

Adds a payload-parity findings lane: richter now notices when a model field is added but never reaches the API Resource that renders it — the shape behind a setting that saves fine yet silently reverts on the client. Sourced from production dogfood, where this was the single most-reproduced defect class. Advisory only; nothing about the risk level, the `--fail-on` gate, or `affected-tests` changes.

#### Added

- **Payload-parity detection.** When a diff adds a name to a model's `$fillable`, `$casts`, or `casts()`, richter checks the resources that render that model and reports — under Findings — any that mirror the model's other fields but omit the newly added one. Findings are advisory strings only; they never feed `risk`, `--fail-on`, or `affected-tests`.
  
  - Candidate resources are matched by graph wiring first (the controllers/actions that touch the model and the resources they return), falling back to conventional names (`App\Http\Resources\PostResource`, `PostCollection`, or the model name as a namespace segment) and `App\Transformers` only when nothing is wired.
  - Deliberately no-guess: the default `mirror_threshold` of `1.0` fires only on an exact mirror, and any resource whose `toArray()` the parser cannot statically enumerate — a spread, `array_merge`, `mergeWhen`, `parent::toArray()`, `only()`, or a dynamic key — is skipped rather than guessed at. Constant-based field names and keys (`Post::TITLE`) are resolved on both sides.
  
- **Configuration:** `payload_parity.{enabled, mirror_threshold, ignore}` in `config/richter.php`. On by default. `ignore` suppresses a specific field (`App\Models\Post::internal_flag`) or a whole resource (its FQCN).
  
- **`--no-payload-parity`** on `richter:detect-changes` disables the lane for a single run.
  
- **`expect_finding`** on benchmark cases (and a `--expect-finding` option on `richter:benchmark:add`) asserts that a replayed case surfaces a finding containing a given substring — scoring a checker's *identification*, not just the blast radius it elevates.
  

#### Compatibility

No breaking changes. The lane is purely additive: the `--json` contract is unchanged (`findings` remains a `list<string>`), and existing reports read identically with the lane disabled. A project that wants it off sets `payload_parity.enabled` to `false` or passes `--no-payload-parity`.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.13.0...v0.14.0

## v0.13.0 - 2026-07-23

<!-- verified-sha: 1fd5e6b52db368dc789063b5bdcb5fd4d3e642d8 -->
Change detection now works when the Laravel app lives in a **subdirectory** of its git repository — a monorepo — not only when the app root and the repo root are the same directory. Every command that reads a diff (`detect-changes`, `impact`, `affected-tests`, `benchmark`) is covered. This release also closes a latent `affected-tests` gap around unreadable base revisions.

### Added

- **Monorepo / nested-app support.** Richter replays git (`git diff`, `git show`, `git status`) from the Laravel project root, which until now had to *be* the git repository root. When the app is nested — e.g. `packages/api/` inside a larger repo — those git paths resolved against the repo root instead of the app, and change detection came back empty. Richter now re-roots them, so a nested app is analysed correctly. At the repo root the behavior is byte-for-byte identical, so the common case is unchanged.

### Fixed

- **A modification whose previous revision can't be read is no longer mistaken for new (additive) code.** When a changed file's base revision could not be read — a `git show` failure, or the mis-rooted path the monorepo case exposed — the file's members were classified as newly added, i.e. no-impact, which could silently narrow `affected-tests` selection. Such a change now fails closed to a coarse, impactful classification. Only a genuinely new file (added against no base — its diff starts from `/dev/null`) stays additive, as before.

### Internal

- Richter's own change-impact accuracy is now self-testable: a test runs a real, unfaked `richter:benchmark` replay against a throwaway git repository, at both the repo-root and nested-app layouts — the machinery that was previously only exercised with faked git.
- Suite grows to 725 tests / 1,736 assertions, including adversarial guards for the re-rooting (a nested untracked file still forces an undetermined result; a sibling package's file is ignored) and for the unreadable-base classification (both the removed-line and addition-only shapes).

### What's Changed

* Bump actions/checkout from 6 to 7 by @dependabot[bot] in https://github.com/SanderMuller/richter/pull/2
* Bump actions/cache from 5 to 6 by @dependabot[bot] in https://github.com/SanderMuller/richter/pull/1

### New Contributors

* @dependabot[bot] made their first contribution in https://github.com/SanderMuller/richter/pull/2

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.12.0...v0.13.0

## v0.12.0 - 2026-07-22

<!-- verified-sha: b9b369df2b53f9c29fe3642d132cfc08da213083 -->
A recall improvement for `richter:affected-tests` and `richter:impact`, from the same real-world adoption feedback that shaped v0.10.0 and v0.11.1. Richter now follows a *dispatched command* all the way to its handler even when that command is not a queued job — closing a blind spot in the change-impact graph.

### Fixed

- **A dispatched command's handler is no longer a hidden caller.** The dispatch tracer drew a `dispatcher → handler` edge only when the dispatched or instantiated target *looked like a queued job* — namespaced under `Jobs\`, or implementing `ShouldQueue`. A resolved `dispatch(new SomeCommand())` whose target is a `Dispatchable` command, or a plain self-handling command (a `handle()`/`__invoke()` class with no queue trait, which Laravel still runs synchronously through the bus), drew **no** edge. A change to such a handler could then drop the dispatching action's test from `affected-tests` selection — but only when the graph contained no *other* unfollowable dispatch — and `richter:impact` under-reported the change's blast radius. Both now recognise the command handler as a real caller.
  
- **A queued job with an unloadable ancestor no longer silently disappears from the graph.** The previous job check swallowed autoload failures and concluded "not a job", so a `ShouldQueue` job whose parent class or trait could not be loaded drew no dispatch edge at all. The shared dispatch-target predicate now resolves that uncertainty toward drawing the edge, so an unclassifiable target is over-approximated (a caller is shown) rather than dropped.
  

### Changed

- **`richter:impact` and `detect-changes` may report more reach — and occasionally a higher risk level — for code that dispatches commands.** This release only ever *adds* edges to the graph, so `affected-tests` can select the same tests or more, never fewer, and impact reports become more complete. If a change dispatches `Dispatchable` or self-handling commands, expect its reported reach to grow to include those handlers. This is the intended, more-honest behavior; it lands as a minor version because the output shifts for a real class of applications.

### Internal

- The dispatch tracer and the `affected-tests` determinability blocker now share one definition of "dispatch target", so edge-drawing and change-scoping recognise exactly the same set of shapes.
- No cache-format bump was needed: the richter package version is part of the graph fingerprint, so upgrading invalidates any cached graph and rebuilds it once, automatically, on first use — the wider edge set appears immediately, no action required.
- Suite grows to 717 tests / 1,649 assertions, including new coverage that a resolved dispatch of a self-handling command and of a `Dispatchable` command each draw the handler edge, and that a genuinely non-dispatchable class still draws none.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.11.1...v0.12.0

## v0.11.1 - 2026-07-22

<!-- verified-sha: cd89bce118650b14d9360ec2847ec6feefa9acff -->
A correctness fix for `richter:affected-tests`, from the same real-world dogfood that shaped v0.10.0. The test selection no longer collapses to "run the full suite" on every change just because the codebase dispatches a job somewhere it can't statically follow — while never selecting fewer tests than a change actually needs.

### Fixed

- **`affected-tests` is usable on real applications again.** An unfollowable job/command dispatch anywhere in the graph previously made *every* change undeterminable ("run the full suite"), because the "unfollowable dispatch" signal was graph-global. It is now **change-scoped**: an unfollowable dispatch only blocks a change that could actually be reached through it — i.e. when a possible dispatch target (a queued job, a `Dispatchable` command, or a plain self-handling `handle()`/`__invoke()` command) sits in the change's caller closure, or is the changed class itself. A change with no dispatch target upstream — a read-only controller path, a model method, a Livewire component — now narrows to the tests it can reach.
  
  This never trades away safety. The signal that a file could not be parsed at all is kept as a separate, **global** block (an unreadable file could hide anything), and the scoped-dispatch rule fails toward blocking on any uncertainty. The one narrow, documented gap — a command wired through `Bus::map` to a separate handler with none of the recognised markers — only affects a codebase with *no* unfollowable dispatch at all, and is a pre-existing analysis limitation, not a regression.
  

### Internal

- The graph's on-disk cache format is bumped, so a consumer's cached graph rebuilds once, automatically, on first use after upgrading — no action required.
- Suite grows to 715 tests / 1,647 assertions, including five adversarial guards that pin every path where the scoped selection must still block (a changed job, a job/command reached by the change, an unclassifiable caller, an unparseable file, and the unlock case where it correctly narrows).

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.11.0...v0.11.1

## v0.11.0 - 2026-07-21

<!-- verified-sha: cc1cabb9eb2ed126dd508f58351f5219cf8c2688 -->
### Added

- **`richter:detect-changes --html=<path>`.** Writes the report as one self-contained HTML file — every style and script inline, nothing fetched — so it opens offline from `file://` and travels as a CI artifact you can link from a pull request. Five tabs: **Overview** (a Files / Impacted / Depth / Risk stat row, the reached entry points, and what to focus on), **Graph** (the blast radius drawn as concentric rings, one per BFS depth from the change, with hover/focus tooltips and connected-edge highlighting), **Paths** (how each entry point reaches the change), **Changes** (the member-level diff, naming the member that drove a low-confidence verdict), and **Advisory** (findings, route security issues, test references, and the gate). `--open` launches it in the default browser afterwards; a failing opener is a warning, never a failed run. The diagram caps at 300 nodes and says so when it does — the counts above it are never capped. It composes with `--fail-on`: `--html` replaces the text report on stdout but never touches the gate or the exit code. The HTML is a rendering surface, not a contract — its markup may change in any release; `--json` remains the semver-governed machine output.
- **Clickable editor links in the report.** Every `file:line` opens your editor at that line. `richter.editor` reuses debugbar's / Ignition's env chain (`CODE_EDITOR`, then `DEBUGBAR_EDITOR`, then `IGNITION_EDITOR`) and, like debugbar, defaults to `phpstorm`, so an existing setup needs no new variable. PhpStorm, the VS Code family (`vscode`, `vscode-insiders`, `vscode-remote`, `vscodium`), Sublime, TextMate, Emacs, MacVim, Atom, Nova, NetBeans, and Xdebug are supported. Set `richter.editor` to `null` to keep the file references plain text — worth doing for a shared CI artifact, where a link would point every reader at an absolute path only present on the machine that generated the report.

### Internal

- The blast-radius diagram is laid out in PHP — depth is the radius — so it is deterministic and snapshot-testable, and the package still ships no JavaScript build step. The graph the report draws is carried alongside the report only: `--json` and the MCP output schema are byte-unchanged.
- Suite grows to 700 tests / 1,613 assertions.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.10.0...v0.11.0

## v0.10.0 - 2026-07-20

<!-- verified-sha: aadac5f8bbe2a116a3cfdc71c5f512b7e40c7023 -->
A precision-and-completeness release sourced from a full-feature dogfood of 0.9.0 against a large production Laravel application. `richter:affected-tests` now reflects your working tree and never silently narrows past a change it cannot see; the frontend bridge only treats genuine HTTP/route calls as route references; and Pennant feature flags are recognised behind the common enum-wrapper convention. All changes are additive or behaviour-refining — there are no breaking changes.

### Added

- **`richter.feature_gate_methods`.** Recognise feature-flag checks written as an enum wrapper (`FeatureToggle::SomeFlag->isActive()`), not only the `Laravel\Pennant\Feature` facade or the `@feature` Blade directive. Register your project's `Enum\Class::method` wrappers and a change behind one is annotated as flag-gated. Annotation only — it never feeds `risk`, the `--fail-on` gate, or `affected-tests` selection.
- **`richter.frontend.http_callees`.** A frontend string literal counts as a backend route reference only when it is the first argument of an HTTP/route callee. The built-in allowlist covers `route`, `fetch`, `axios`, `useFetch`, `$http`, `$` (jQuery), `window`, and `page` / `cy` (Playwright / Cypress spec navigation); register custom HTTP wrappers through config. This removes false route seeds from unrelated calls such as `translate('/settings')` or `console.log('/…')` that previously inflated the touched-route surface.

### Changed

- **`HEAD`-mode diffs now analyse the working tree.** `detect-changes` and `affected-tests` compare the working tree against the merge-base with `--base`, so uncommitted and staged edits are included — running either *before* you commit now sees your actual changes rather than only what is committed. Passing an explicit non-`HEAD` ref still replays that ref's committed tree, so historical and benchmark replays are unchanged, and CI (which checks out clean) is unaffected.

### Fixed

- **`affected-tests` no longer silently under-selects around a file it cannot diff.** An untracked (never `git add`-ed) file under `app/`, `resources/views/`, or a configured frontend root is invisible to `git diff`; the selection now fails closed (exit 2 — "run the full suite") instead of emitting a narrowed set that omits it. `git add` the file to include it. `detect-changes` keeps its advisory stderr note.
- **Hunk/source desync in `HEAD` mode.** With uncommitted edits stacked on committed ones, added/removed line numbers and member spans now come from a single tree, so a hunk can no longer map to the wrong member.

### Documentation

- Exposure classification (`[public]` / `[authed]` / `[admin]`) is route-only. A Livewire, Filament, or queue entry point carrying no exposure tag means "not classified," never "public" or "unauthenticated" — its real exposure comes from mount-time authorization, middleware, or route placement the graph does not model.

### Internal

- Test fixtures were migrated to a neutral, synthetic domain, and a guideline was added to keep fixtures, documentation examples, and specs free of any consumer's product vocabulary. Development scaffolding (`plans/`, `specs/`) is now excluded from the Composer dist archive.
- Suite grows to 608 tests / 1,351 assertions.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.9.0...v0.10.0

## v0.9.0 - 2026-07-20

<!-- verified-sha: 8c35afcd6c22fc82367428d61b43030cbba18399 -->
Two advisory additions from real-world adoption feedback: the test-reference tag now grades whether a referencing test asserts anything, and a `--profile` flag exposes where graph-build time goes.

### Added

- **Assertion-graded test references.** A reached entry point that a test references but whose referencing tests contain no behavioural assertion the scan recognises is now tagged `[test-referenced — no behavioural assertion found]` (text), `🟡 test-referenced, no behavioural assertion found` (markdown), and carries `"referenced-no-behavioural-assertion"` in the new `entryPointTestReferences` JSON/MCP map. The grade is per file and certainty-gated: a file counts as assertion-weak only when every assert-ish call in it is a provable smoke form (`assertOk`, `assertSuccessful`, `assertStatus(200)`, `assertTrue(true)`) or it has none — any behavioural or unrecognised assertion, or a status check that carries meaning (`assertStatus(403)`, `assertForbidden`, an authorization test's own claim), leaves it plain `[test-referenced]`. Uncertainty always collapses to the weaker claim, never to the sub-tag: a false "proves nothing" would wrongly discredit a real test. It is advisory annotation only — never an input to `risk`, a `--fail-on` gate, or `richter:affected-tests` selection.
- **`entryPointTestReferences` in `--json` and MCP structured content.** Per reached entry point, `"referenced"` / `"referenced-no-behavioural-assertion"` / `"unreferenced"`; an entry point whose reference state cannot be determined is omitted from the map.
- **`richter:detect-changes --profile`.** Forces a fresh build and prints a phase-by-phase timing split (Brain analysis, canonicalisation, the consolidated tracer pass, entry-point tracing, Blade tracers, rewrites) to stderr, so `--json` and `--markdown` stdout stay a single clean document. It answers where a build's wall-clock actually goes on a given codebase.

### Internal

- Suite grows from 562 to 580 tests: per-file assertion grading (smoke-form vs behavioural, authorization-status and Pest `expect` edge cases), the profile phase-event sequence, and the `--profile` output-contract coexistence with `--json`.
- Build phase timings ride the existing `onProgress` callback (`richter:phase` events), zero-cost when no listener is attached.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.8.0...v0.9.0

## v0.8.0 - 2026-07-19

<!-- verified-sha: 64e0c766dbe6c7249f9e7b3ce15fb0eade1e3f01 -->
Precision and honesty hardening across the frontend bridge, sourced from real-world adoption feedback, plus a version boundary for the MCP integration and a set of correctness fixes in the diff and seed pipeline.

### Added

- **`laravel/mcp` version boundary.** The supported range is `^0.8||^0.9` (0.9.0 validated against the full suite); `composer.json` now carries a matching `conflict` entry, so an unvalidated future release fails at Composer resolution time instead of fataling at framework boot. The README's MCP section names the range, and CI covers the mcp-absent install so the CLI-only consumer path can't regress silently.
- **Generated-file exclusion for the frontend bridge.** `frontend.generated_paths` entries now match a directory, an exact file, or a `*`-glob (crossing `/`) — a generated file directly under a root was inexpressible before. Ziggy's generated route map (`ziggy.js`) joins the default exclusions next to Wayfinder's trees, and `.d.ts` declaration files are never scanned: they carry types only, and a route-name string-literal-union type is pure false-positive surface.
- **Same-module constant resolution for dynamic `route()` arguments.** A `route(ROUTES.player)` or `route(RouteName.Player)` whose referent is a same-module `const`/`enum` string constant now resolves to that name instead of tainting the file UNRESOLVED. Resolution never guesses: `const`-only (never `let`/`var`), exactly one declaration, flat object/enum bodies only — anything uncertain keeps the file-level fail-safe, and a resolved reference beside an unresolvable one still taints.
- **String-named Livewire components in test selection.** `Livewire::test('admin.dashboard')` and the `livewire('show-posts')` helper now map onto their conventional classes (`App\Livewire\Admin\Dashboard`, `App\Livewire\ShowPosts`) in the test-reference index, so `richter:affected-tests` selects those tests when the component class changes. Convention-based, registry-free; custom component namespaces don't match.
- **Quoted-pathname handling in the diff parser.** Paths git C-quotes under `core.quotePath` (accented or non-Latin filenames, embedded quotes/backslashes) are now decoded, and the diff runs with `core.quotepath=off` — a changed Blade view or frontend file with a non-ASCII name previously dropped out of classification entirely and read as "no impact".

### Changed

- **Literal endpoint strings only count in call-argument position.** A `/`-leading string literal or backtick template now becomes a route candidate only directly inside a call's `(` or after a `,` — previously any such literal anywhere in a scanned file matched, so a constants file, nav-link map, or generated data file whose strings coincide with real route templates flooded the touched-endpoint list and, through `richter:affected-tests`, false-selected unrelated backend tests. Two recall losses are accepted and documented: a literal assigned to a variable and fetched later, and a `{url: '/x'}` options-object property.
- **Blade-view seeds resolve by exact node membership.** A changed view seeds exactly its own node — previously `components.card` also seeded every nested sibling (`components.card.header`, …) through boundary-substring matching, inflating `impacted` and `risk` and potentially tripping a `--fail-on` gate on views that didn't change.

### Fixed

- An unreadable frontend head source (an I/O failure on a file the diff proves exists) reads UNRESOLVED instead of a determined "no references" — the same honesty guard the PHP path already had.
- A concatenated Ziggy name (`route('videos.' + action)`) is recognized as a dynamic argument and flags the file, instead of silently dropping a partial name.
- Optional-parameter route templates match a bare `/` (root `/{locale?}` routes) and trailing-slash literals (`/videos/` against `/videos/{video?}`).
- Extension-suffixed Wayfinder module specifiers (`…/VideoController.ts`, `@/routes/videos.ts`) resolve instead of passing unseen.
- The markdown changed-files table escapes `|` and backticks in file paths — the code-span fence now outruns the longest backtick run in the path, so a legal filename can no longer break the table that lands in a PR description.

### Internal

- Suite grows from 516 to 562 tests (1213 assertions): end-to-end coverage of the frontend/Blade-inline seam against the fixture project, a formatter contract test rendering one rich fixture through all three output surfaces, and characterization of the `benchmark:add` stanza escaping.
- `EntryPointRow` now owns the entry-point facts and ordering both formatters previously duplicated; decoration stays per-format. Both formatters sort on the plain label.
- `riskInputs()` graph walks are memoized per run, so a broad diff no longer repeats identical caller/reach walks per changed entry-class or job file.
- The shared line-range locality rule of the per-source checkers lives in one trait.
- CI: the run-tests matrix caches Composer downloads, and a dedicated job runs the suite without `laravel/mcp` installed (pinned to the Laravel 12 floor) to exercise the optional-dependency guard.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.7.0...v0.8.0

## v0.7.0 - 2026-07-19

<!-- verified-sha: 3fff0c5627094e4e0c6eb1834bb8cf10e602020d -->
The report crosses the stack boundary: changed frontend files report the backend endpoints they touch, and changed backend code reports the Inertia pages it renders.

### Added

- **Frontend endpoint references** (opt-in via `frontend.roots`). Changed `.ts`/`.tsx`/`.js`/`.jsx`/`.vue` files are scanned for the backend endpoints they reference, all mapped through the app's router onto route entry points: [Wayfinder](https://github.com/laravel/wayfinder) action imports (the controller FQCN lives in the import path — deterministic, method-precise, aliasing and `import type` included), Wayfinder route imports and Ziggy `route('name')` calls (name index), and endpoint strings matched against the route templates — plain literals (`axios.post('/videos')`) and backtick templates whose `${…}` interpolations wildcard one segment (`fetch(`/videos/${id}`)` matches `/videos/{video}`). A verb-named call pins the HTTP method; anything unrecognisable stays method-agnostic and never narrows the match. Optional route parameters (`{user?}`) match with and without their segment. The touched routes are listed as entry points with their existing location, exposure and feature-gate annotations — and **never move `risk` or `impacted`**: a frontend edit does not change backend behaviour, and the report says so explicitly on frontend-heavy diffs.
- **Fail-safe semantics carry over.** A dynamic `route(…)` argument or an unmatched Wayfinder action import marks the file UNRESOLVED and makes `richter:affected-tests` exit `2`; an unmatched route name or URI literal simply isn't a reference (`routes/` modules and `route()` helpers collide with frontend-router idioms — unmatched names never guess). Wayfinder's generated trees (`actions/`, `routes/`, `wayfinder/`) are excluded as regeneration churn.
- **Blade inline scripts.** Endpoint literals inside `<script>` blocks of changed Blade views seed touched routes the same way — script slices only, since markup hrefs and form actions are navigation, not endpoint calls.
- **Inertia reverse direction** (no configuration needed). A changed backend member rendering an Inertia page (`Inertia::render('Videos/Show')`, the `inertia()` helper, aliased facades included) is noted under Findings with the page file resolved and existence-checked under `frontend.pages_path` — a miss reads "no page file found", which usually means a renamed or deleted page. Scoped to the changed members, like every source checker.
- **Advisory frontend test selection.** Frontend spec files (`*.test.*`, `*.spec.*`, `*.cy.*` under the frontend roots, or `frontend.test_paths`) referencing a touched route surface in `richter:affected-tests` as a `frontendTests` list — in `--json` and text output for the JS runner, never in `--plain` (which feeds the PHP runner), and never an input to determinability.

New config keys: `frontend.roots` (default `[]`, bridge off), `frontend.generated_paths`, `frontend.pages_path`, `frontend.test_paths`.

### Internal

- Suite grows from 447 to 516 tests (1043 assertions), pinning the scanner idioms (aliased/default/invokable Wayfinder imports, verb pinning, template-literal wildcarding, optional parameters), the annotation-lane risk isolation, the Blade script-slice boundary, and the frontend spec index end-to-end.
- `CodeGraph::hasNode()` provides exact node-id membership for route seeds, where substring matching would let a shorter route id match inside a longer one.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.6.0...v0.7.0

## v0.6.0 - 2026-07-18

<!-- verified-sha: 368b2015fda48b80a8efc4df271fe914d4d11e0c -->
The impact report becomes a review companion: it now says where each entry point lives, how exposed it is, which feature flags gate it — and which tests are worth running for the diff.

### Added

- **`richter:affected-tests`** selects the test files affected by the current diff, uniting two axes: tests referencing any reached entry point (route URI or name, artisan command, schedule entry resolved through its command) and tests importing any changed or reached `App\` class. The contract is fail-safe by design: exit `0` means a determined selection, exit `2` means "cannot determine — run the full suite", and any UNRESOLVED file, low-confidence walk, unresolved dispatch, or uncheckable entry point trips it. `--plain` prints nothing when undetermined, so `php artisan test $(php artisan richter:affected-tests --plain)` degrades to the full suite instead of silently running too little; `--json` carries `determinable`, `reasons`, `tests`, and `unreferencedEntryPoints`. Only runnable `*Test.php` files are ever selected — an entry point referenced solely from non-test support files blocks determination rather than shrinking the set silently.
- **Node locations.** Entry points and `--explain` path hops now carry their defining `file:line` (project-relative): inline in text output, in the markdown review checklist, and as `entryPointLocations` in the JSON/MCP contract. Tracer-only nodes derive their file from the `App\` path convention, existence-checked — never guessed.
- **Security annotation.** Reached routes inherit Laravel Brain's per-route security surface as advisory annotation: exposure renders inline (`[public]`, `[guest]`, `[authed]`, `[admin]`), statically detected issues render as sub-lines, markdown gets badges, and JSON/MCP gain `entryPointSecurity`. Annotation only — it informs the reader and is never an input to `risk` or the CI gate.
- **Pennant feature-flag annotation.** Routes gated by `EnsureFeaturesAreActive` — via middleware alias or FQCN-string form, with aliases read from both a legacy HTTP Kernel and `bootstrap/app.php` — render their flags inline (`[gated: ai-coach]`, a 🚩 badge in markdown, `entryPointGates` in JSON/MCP). When changed code itself checks flags (`Feature::active/inactive/when/unless/…`, the fluent `Feature::for($scope)->…` form, array arguments, backed-enum flags resolved to their value, `@feature` in changed Blade views), the report notes it under Findings. Honest limit: the `EnsureFeaturesAreActive::using(...)` runtime form is invisible to static route parsing and is not detected.
- **Filament and Livewire entry surfaces.** An upstream `App\Filament\` or `App\Livewire\` caller now counts as a class-level entry surface — a Blade-mounted component or Filament resource/page/widget is a user-facing surface even without a `route::` node — and contributes explain chains through its shallowest reached member. `\Filament\` joined the risk-floor namespaces and `Filament` the default `entry_point_roots`. Apps with a *published* config file add `'Filament'` to `entry_point_roots` themselves to get the tracing half. Coverage is class-level: individual table/bulk actions are not modelled as separate entry points.

### Fixed

- `bootstrap/app.php` is now part of the graph-cache fingerprint. It feeds middleware-alias resolution, so editing it invalidates the cache like any other build input; previously a cached graph could survive such an edit.

### Internal

- Graph-cache format version is now 3: the cached graph carries a sparse per-node metadata side-map (locations, security, gates), revalidated shape-by-shape on read so a tampered or drifted entry degrades to the same conservative shapes a fresh build produces.
- A Rector pass modernised the source (docblock FQCNs to imports, locally-called static helpers to instance methods, split guard conditions); no behavioural change.
- Suite grows from 357 to 447 tests (925 assertions), pinning the affected-tests exit-code contract, the metadata cache round-trip, gate detection in alias/FQCN/bootstrap forms, member-scoped flag findings, and the Filament/Livewire entry recognition end-to-end.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.5.0...v0.6.0

## v0.5.0 - 2026-07-18

<!-- verified-sha: 084038831c09c1cfc1dac965f043cdbba9c4b64c -->
### Added

- **Structured MCP output.** Both MCP tools (`impact`, `detect-changes`) now return MCP structured content alongside the prose text block, in exactly the shape of the CLI `--json` contract — one machine contract, two surfaces. Both tools also advertise an `outputSchema`, so agents can branch on fields (`risk`, `entryPoints`, `entryPointPaths`, …) instead of parsing prose. Error paths are unchanged. Note for strict schema validators: the map-shaped fields (`changed`, `coverage`, `entryPointPaths`) serialize as `[]` when empty, exactly as the `--json` contract always has.
- **`richter:benchmark:add <fix-commit>`** scaffolds a `richter.benchmark_cases` fixture from a historical fix commit: it validates the commit, dry-runs it through the exact replay `richter:benchmark` uses, reports what the case would score today, and prints a ready-to-paste config stanza. `--control` derives the `max_risk` cap from the replayed risk; `--key` overrides the derived case key (ticket id found in the commit subject, else the short SHA). Read-only by design — it never edits the config file — and the exit code is honest: non-zero when the scaffolded case would fail `richter:benchmark` today.

### Internal

- `CodeGraph::nodesContaining()` now narrows candidates through a lazily-built token index before running the boundary regex, cutting each seed lookup from a full-graph regex scan to just the nodes sharing an identifier token with the needle. Matching semantics are preserved exactly — the regex remains the final filter — and a wide diff against a large host graph no longer pays O(changed-members × total-nodes) regex executions on top of the cached build.
- Suite grows from 343 to 357 tests: the token-index boundary semantics pinned directly, the structured MCP responses and advertised schemas covered end-to-end, and the scaffolder's guard, replay, derivation and refusal paths all exercised.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.4.0...v0.5.0

## v0.4.0 - 2026-07-18

<!-- verified-sha: 0c11c5ee64fe7f95f8b9f95a9678f60d3107e560 -->
### Fixed

- **Pure renames are now visible.** Moving a class file without editing it produces a 100%-similarity rename in the diff — a section with `rename from`/`rename to` metadata and no hunks. The parser previously ignored those sections entirely, so `richter:detect-changes` reported **no impact** for a change that breaks every caller of the old FQCN. The parser now registers hunk-less rename sections, and the analysis treats them as what they are: a class-level change that seeds **both** sides — the vanished old FQCN directly (its callers, which still reference it, are exactly the blast radius) and the new FQCN as a coarse class-level estimate. A rename whose old name matches nothing in the graph reads UNRESOLVED, never cosmetic. Renames that also edit content were already handled and are unchanged, as are pure *copies* (nothing existing breaks, so they stay additive-by-design).

### Internal

- Six new tests pin the behavior end to end: hunk-less rename registration on both parser flush paths, no double registration for content-carrying renames, pure copies ignored, the resolver's both-FQCN seeding, and an analyzer-level test proving a renamed class's old callers surface as the reported entry points. Suite now at 343 tests.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.3.0...v0.4.0

## v0.3.0 - 2026-07-18

<!-- verified-sha: b139916b8c33e1717efb4909ccf8b48f1a7c6a77 -->
### Added

- **Graph cache.** The code graph is now served from an on-disk cache keyed by a content fingerprint of everything the build reads — `app/`, `routes/`, `resources/views`, the relevant config, and package versions — so repeated runs and MCP sessions stop paying a full rebuild. Staleness is designed out rather than expired out: any changed input changes the fingerprint. Configurable via `richter.cache.enabled` / `richter.cache.directory`; `--no-cache` on all three commands bypasses it for one run.
- **`--markdown` on `richter:impact` and `richter:detect-changes`.** GitHub-flavoured markdown for pull-request descriptions and comments: risk badge up front, changed files as a table, entry points as a review checklist with test tags, and long lists collapsed into `<details>` instead of truncated.
- **`--explain` on `richter:detect-changes`.** Each reached entry point carries the shortest call chain down to the changed code, each hop labelled with its edge type. JSON output always includes the chains as `entryPointPaths`, keyed by entry point — a self-listed entry class deliberately carries no chain, so consumers can tell "reached from the change" apart from "is itself the entry surface".

### Fixed

- **Diff hunk lines starting with `++ ` or `-- ` were misread as file headers.** A removed SQL comment in a heredoc (`-- …`) or an added `++ $i;` statement made the parser drop the change and report a falsely-empty "no impact" — the exact failure the tool exists to prevent. The parser now tracks hunk state, so headers are only recognised in the file preamble.
- **Container-binding edges were silently absent for strict-typed providers.** Service providers opening with `declare(strict_types=1);` produced zero binding edges. Provider scanning is now done natively (and scans every class in a provider file, not only the first), so `bind()`/`singleton()`/`scoped()` calls and `$bindings`/`$singletons` properties resolve regardless of the declare.
- **`--explain` chains are now deterministic across cache and fresh builds.** Edges sort canonically before the graph is built, so a warm cache and `--no-cache` pick the same (equal-length) chain for the same commit.
- **The MCP `detect-changes` tool returns a clean error for an option-shaped base ref** (e.g. `--upload-pack=…`) instead of leaking an uncaught exception, matching the Artisan command's behavior.
- **The eager-load relation checker no longer caches model methods for the process lifetime.** In long-lived processes (MCP server, queue worker), a relation added mid-session could trigger a false "not a method on any model" finding; the scan is now fresh per run while still running at most once per invocation.
- **Graph builds no longer leave `laravel-brain.*` config overridden** in the host application after the build — the four path keys are restored once the analysis completes.
- **The README's safety claim was corrected**: analysis never executes routes, jobs, or commands, but it does autoload classes from the analyzed checkout — with guidance for running against untrusted pull-request branches in CI.

### Internal

- The consolidated per-file AST pass now collects node buckets in a single traversal (previously five full descents per file across the tracers) and retains the entry-point subset of ASTs so the entry-point tracer no longer re-parses those files.
- Name resolution is consolidated onto shared helpers; the previous five private copies are gone.
- The test suite grew from 267 to 337 tests: end-to-end benchmark pass/control scoring, interface-implementation and container-binding edge coverage, MCP success paths, diff-parser edge cases (CRLF, binary, mode-only), and cache round-trip determinism.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.2.0...v0.3.0

## v0.2.0 - 2026-07-16

<!-- verified-sha: 5cec649c4a780e626b583c6c8abdbdab022bedd1 -->
Machine-readable output and an opt-in CI gate for `richter:detect-changes`, plus stricter config validation. Advisory-by-default is unchanged: no flags still means human-readable text and exit 0.

### Added

- **`--json` on `richter:detect-changes` and `richter:impact`.** JSON mode emits a single parseable document on stdout — the full, uncapped report — for scripting and CI. Any failure is expressed as `{"error": "…"}` on stdout rather than a leaked stack trace, so the output is always valid JSON.
- **Opt-in CI gating on `richter:detect-changes`.** `--fail-on=<low|medium|high>` exits non-zero when the reported risk is at least the given level; `--fail-on-unresolved` exits non-zero when any changed file is UNRESOLVED, independent of the risk threshold. Both fail closed: a missing or invalid threshold (`--fail-on`, `--fail-on=`, `--fail-on=bogus`) is a usage error, and an un-assessable diff (a broken or invalid base ref) fails under a gate rather than passing as "no impact". With `--json`, the report carries a `gate` object recording the verdict.
- **README "Gating in CI" section** with a copy-paste GitHub Actions recipe. No Action ships with the package — `detect-changes` is a plain Artisan command.

### Changed

- **Config is validated on read.** A mis-shaped `richter.*` value now throws instead of being silently dropped, and a base ref shaped like an option (leading `-`) is rejected before it can reach a `git` argument. A misconfiguration surfaces loudly rather than degrading into a falsely-empty report.
- **MCP tool names pinned** (`impact`, `detect-changes`) so agent integrations stay stable across releases.

### Notes

Richter remains dev/CI tooling and advisory by default; a low or empty result is a signal, not a guarantee of no impact. Gating is strictly opt-in.

**Full Changelog**: https://github.com/SanderMuller/richter/compare/v0.1.0...v0.2.0

## [Unreleased]
