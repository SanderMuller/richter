# Changes outside `app/`

Richter analyses PHP under `app/`, route files, migrations, Blade views and the configured frontend roots. Other files can change a test's result too, such as a test trait, a model factory or a config file. For those, richter looks for what uses the file. When it cannot list the users, the full suite runs.

| The changed file is | Result |
|---|---|
| a trait, a base class or a helper under `tests/` | The tests that [use it](#support-files-under-tests) are selected |
| a model factory | The tests that name the model or the factory are selected. So are those of each model whose factory builds it, and the tests that run a seeder that uses it |
| another file under `tests/`, such as a fixture | The tests that name its file name or its directory are selected. When none does, the full suite runs |
| a [config file](#config-files) that only your app has | The tests that name a changed key are selected, and the code that names one is analysed as changed |
| a seeder | The same, for what names the seeder. When `DatabaseSeeder` runs it, the tests that seed by default are selected too |
| outside the directories Laravel loads, such as `stubs/` | The same, for what names its directory as a path. Nothing is selected when nothing names it |
| prose, CI, code style, editor or frontend config | Nothing is selected. [`tests.inert_paths`](29-tune-selection.md#files-that-change-no-test) adds more paths |
| anything else | **The full suite runs** |

"Analysed as changed" means that the entry points this code reaches select their tests, and so do the tests that import it. The report does not show it as a changed file.

Richter finds a path only as a literal, such as `base_path('stubs/report.stub')`. It misses a path that code builds at runtime.

A renamed file also counts as deleted under its old path. A config file, a view, a factory or a file under `tests/` does not, when it stays one: richter then misses code that still uses the old name.

A mapping holds only when richter can list everything it covers. The full suite still runs when:

- a support file names the changed file, and [its users cannot be listed](#support-files-under-tests);
- a file that richter cannot analyse names it, such as another config file or a file of functions under `app/`. A mention in a `//` or `/* */` comment there does not count;
- a [service provider](23-full-suite-runs.md#service-providers) under `app/` names it, or a trait or class that the provider runs does. A name in a `//` or `/* */` comment does not count here either;
- richter cannot tell which model a factory builds, or code under `app/` builds models through that factory.

Richter misses a class that a provider only hands to Laravel to run, as in `$this->app->call([Limits::class, 'apply'])`.

## Files that always need the full suite

- `composer.json` and `composer.lock`, unless [only dev tools changed](29-tune-selection.md#dev-tools-in-the-lock-file).
- The PHPUnit config, an `.env` file, language files, `bootstrap/` and the Vite manifest under `public/build`.
- Route files and migrations. A route decides what a request test gets, and `RefreshDatabase` runs every migration.
- A changed [service provider](23-full-suite-runs.md#service-providers), although it is under `app/`.
- PHP outside `app/` that Composer loads, such as a package in a path repository.
- A config file that Laravel or a package also ships, such as `config/app.php`. Code in `vendor/` reads it, and richter does not scan that code.

`config/richter.php` is an exception: only the tests that name a richter key or run a `richter:` command are selected.

## Config files

Code reads `config/plans.php` through `config('plans.basic')`, so richter looks for strings that start with `plans.`.

When the file is one `return` of an array with string keys, only the values that changed count. Say `plans.basic.limit` changed. Then these read it:

- the key itself, a key above it such as `'plans.basic'`, and a key under it;
- a string that the code goes on to build, such as `'plans.basic.' . $name`;
- a call that asks for the whole file, such as `config('plans')`.

A test that only sets `plans.pro.limit` is not selected, and a change to a comment or the layout selects nothing.

Richter takes every key as changed when it cannot compare the values one by one:

- the file is new, renamed or deleted, or it is not one such array;
- a statement beside the `return` changed, such as a `use` or a variable;
- a value can change what another value reads, for example through `define()`, `putenv()` or a variable that can hold an object;
- the order of the top-level keys changed, or more than 20 keys did.

One case is not detected: two values that share static state, such as two calls to one counter class.

The full suite runs when nothing names one of the changed keys, or when only a `//` or `/* */` comment does.

## Support files under `tests/`

A test uses a support file when it `use`s its trait, extends, imports or names its class, calls its function, reads its constant or includes the file. A name counts anywhere in the code, as in `new`, `::` or a type declaration, also without an import when the test is in the class's namespace. The link can go through another support file.

Richter cannot list the users, and the full suite runs, when:

- the file or a file it includes runs code when it loads. [Two config keys](29-tune-selection.md#support-files-with-top-level-code) can state where that code runs;
- no test is seen to use it;
- a Pest call binds it to a directory, as in `pest()->extend(TestCase::class)->in('Feature')`, or it is `tests/Pest.php`;
- a file that is no test and declares nothing uses it, such as a Pest dataset.

### Includes

Pest loads every test file into one process. A test can then call a helper that another test file included, and never include it itself. So a changed include can reach tests that do not name the file:

- **A removed or rewritten include** needs the full suite, and the reason names it. The next diff that keeps the includes is determinable again.
- **An added include** also counts for the tests that use what the included file declares. It needs the full suite when that file runs code on load, or when a new file includes a name that another file declares too.
- **A path richter can follow** is `__DIR__ . '/Other.php'`, or `base_path('…')` to a file that only returns an anonymous class, such as a migration. Any other path needs the full suite when the includes of the file change.

## Classes only the frontend uses

A changed class with `#[TypeScript]` that no app code names is in no graph. The tests that name it, use a support file that names it, or run `typescript:transform` are selected. A mention anywhere else outside `tests/`, even in a comment, makes the class UNRESOLVED, and so does app code that runs `typescript:transform`.
