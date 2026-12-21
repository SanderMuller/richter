# Limit and tune the selection

`--diff-path` limits the selection to a part of your diff. The `tests.*` keys in `config/richter.php` state facts about your tests that richter cannot read.

**Add an entry only when you are sure of it.** A wrong one drops tests that your change can break, and nothing says so.

## Limiting the diff to some paths

`--diff-path=<path>` selects from the changed files under that path alone. It is for a caller that acts on a part of the tree, such as mutation testing of `app/`:

```bash
php artisan richter:affected-tests --json --diff-path=app
php artisan richter:affected-tests --diff-path=app --diff-path=database/migrations
```

- A path is relative to the project root and covers everything under it. `app` covers `app/Models/Post.php`, not `apple/Post.php`. It is not a glob.
- A path must exist, in the same case, also with `--head`. `./app`, `/app` and `../app` are refused. A wrong path gives exit 2, because a typo would otherwise select too little.
- A renamed file counts when its old or its new path is covered.
- Other changed files are ignored, tests and untracked files included.
- Richter still reads the whole project. When a change under the paths reaches the analysis, a file under `app/` that does not parse still gives exit 2.

`determinable` then speaks for those paths only. Do not use the option to decide whether a change is safe to merge. The MCP tool does not have it.

## Tests the runner cannot execute

Richter does not read `phpunit.xml`. It reads all of `tests/`, so it can select a Dusk test, and `php artisan test` then fails on that file. Name such paths:

```php
'tests' => [
    'unrunnable_paths' => ['tests/Browser/*'],
],
```

A glob is relative to the project root, and its `*` covers subdirectories.

Do not copy the `<exclude>` entries of `phpunit.xml`. One test suite can exclude a directory that another suite runs, and those tests do run. List a path only when `php artisan test <path>` cannot run it at all.

The tests only leave the selection, also when the diff changed them. They still count as a [test reference in the report](05-detect-changes.md) and for the [risk level](08-risk-levels.md).

## Files that change no test

A change to prose, CI, code style, editor or frontend config selects no tests. `inert_paths` adds paths to that built-in list:

```php
'tests' => [
    'inert_paths' => ['lang/vendor/*', 'stubs/*'],
],
```

A glob without a `/` covers the project root only: `*.md` does not cover `resources/skills/orders/SKILL.md`.

Never list a file that a test can read or load. Most files need no entry, because a file [outside the directories Laravel loads](26-changes-outside-app.md) is ignored when no code names it.

## Support files with top-level code

A file under `tests/` that runs code when it loads can reach any test, so a change to it needs the full suite. Two keys say where that code runs:

```php
'tests' => [
    'subprocess_scripts' => ['tests/Support/*-worker.php'],
    'harmless_top_level_paths' => ['tests/Support/DatabaseSupport.php'],
],
```

**`subprocess_scripts`** lists scripts that a test starts as a separate PHP process. The files that name the script count as its users, so list it only when every starter names it. List a script that you run by hand by its full path, because a wildcard entry that no file names still needs the full suite.

**`harmless_top_level_paths`** lists files whose top-level code, such as a `define()`, reaches only the tests that load the file or use what it declares. Never list a file that changes global state other tests see. The key does not apply to files that Pest loads for every test, such as `tests/Pest.php`, `tests/Helpers.php` and `Datasets/`.

## Attributes that only a tool reads

A changed attribute on a class makes the selection not determinable, because richter cannot see who reads it. When only a tool reads it, such as a TypeScript or an API docs generator, list it with the tests that run the tool:

```php
'tests' => [
    'tooling_attributes' => [
        'Spatie\TypeScriptTransformer\Attributes\TypeScript' => ['tests/Feature/TypeScriptExportTest.php'],
    ],
],
```

A key is an attribute class, or a namespace that ends in `\`. A change to a listed attribute selects those tests. The class or member it sits on reads as unchanged, unless the same `#[...]` also holds an attribute that is not listed. When the globs of a changed attribute match no test that the runner can execute, the selection is not determinable. Never list an attribute that your app, Laravel or a package reads at runtime, such as `#[ObservedBy]`.

## Dev tools in the lock file

A change to `composer.lock` needs the full suite. When your tests never load a dev package, such as a PHPStan or Rector extension, list it:

```php
'tests' => [
    'tooling_packages' => ['larastan/larastan'],
],
```

The selection is then determinable when every changed package is a listed dev package that no test loads. Richter counts a listed package as loaded when:

- Laravel discovers its service provider or alias, or Composer loads its files or a classmap;
- it is a Pest or Composer plugin, or a loaded package requires it;
- your code, config or tests name its namespace, its package name or one of its binaries. A PHP comment does not count;
- it is a PHPStan or Rector extension, and your code or tests name that tool, or run a Composer script that does.

**The check cannot see every way a test runs a tool.** GrumPHP, CaptainHook, `make`, a shell script and an `.env` value all hide it. List a package only when you know that no test runs it. Never list Faker or a mail or queue driver.

Run `composer install` first, because richter reads the installed version in `vendor/`.

You can list `sandermuller/richter` itself, unless a test names its commands or config, lists every Artisan command or prints the whole config. An update that also changes a package richter requires still needs the full suite.

A change to `composer.json` is ignored only when nothing but `require-dev` changed, and `composer.lock` is committed both before and after the change.
