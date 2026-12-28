# Affected-test selection

`richter:affected-tests` lists the tests that can run the code your diff changes, so a small change does not need the whole suite.

```bash
php artisan richter:affected-tests                               # a list to read
php artisan test $(php artisan richter:affected-tests --plain)   # run the selection
```

It reads the same diff as [`detect-changes`](05-detect-changes.md#which-diff-is-analysed), staged and unstaged edits included. A selected test names the change, or code that reaches it. That does not prove that the test covers the change.

| Option | Effect |
|---|---|
| `--base=origin/develop` | Diffs against this ref instead of the configured base |
| `--head=HEAD` | Selects against the committed tree of a ref, not the working tree |
| `--plain` | Prints one test path per line and nothing else |
| `--json` | Prints [one JSON document](#the-json-document) |
| `--explain=<test>` | Says [why one test is in or out](28-explain-selection.md) |
| `--diff-path=<path>` | Selects from [the changes under one path](29-tune-selection.md#limiting-the-diff-to-some-paths) |
| `--no-cache` | Builds the code graph again |

## The exit-code contract

| Exit | Meaning | What to do |
|---|---|---|
| `0` | The selection is determined. It can be empty. | Run the listed tests |
| `2` | **Not determinable.** Richter cannot show that the list is complete. | **Run the full suite** |
| `1` | A usage error or an unexpected error | Read the error. A script runs the full suite |

On exit 2 the command says why: in the text, in `reasons` with `--json`, and on stderr as one `! <reason>` line each with `--plain`. [When the full suite runs](23-full-suite-runs.md) lists every reason and its fix.

The text and the JSON document then still list the tests the run could name. That list is a floor, not the selection.

## Use it in CI

The one-line form above can only run too much. `--plain` prints nothing when the selection is not determinable or empty, and `php artisan test` without arguments runs everything.

To skip the run when the selection is determined and empty, branch on the exit code:

```bash
tests=$(php artisan richter:affected-tests --plain); status=$?
if [ "$status" -eq 0 ] && [ -z "$tests" ]; then echo "No affected tests."
elif [ "$status" -eq 0 ]; then php artisan test $tests
else php artisan test; fi   # exit 2: not determinable, run the full suite
```

## How tests are selected

One match is enough. Only files named `*Test.php` under `tests/` are selected.

| A test is selected when it | Example |
|---|---|
| was changed by the diff | you edited `tests/Feature/PostTest.php` |
| [names an entry point](33-entry-point-tests.md) the change reaches | `route('posts.update')`, a literal URI, an Artisan command, `Livewire::test('admin.dashboard')` |
| renders a view by name, when the view uses the change | `$this->view('posts.show')`, `Livewire::test('post.edit-form')` for a single-file component |
| [imports a class](24-selection-rules.md#tests-that-import-a-class) that changed or calls the change, and uses the change | a unit test of `Digest`, when `Digest::build()` calls the changed method |
| [calls a changed method](24-selection-rules.md#tests-that-call-a-changed-method) by a name that only this method has | `$post->publish()` on a model from a factory |
| uses a [changed file outside `app/`](26-changes-outside-app.md) | a test trait, a model factory, a config key |

[Models in tests](25-models-in-tests.md) describes the links through factories, relations and model events.

## A class counts for the tests that use the change

A test that imports a changed class, or a class that calls the change, is selected only when it also uses a member that changed or reaches the change. Most tests that import a large class never run the one method you edited.

```php
// Post::summary() changed, and only Digest::build() calls it.
new Post()->summary();   // selected
new Post()->slug();      // not selected by this import
new Digest()->build();   // selected
new Digest()->title();   // not selected by this import
```

Some members run without their name in the test, such as a boot hook or a relation. [Then every import counts](24-selection-rules.md#when-every-import-counts).

## The JSON document

| Key | Value |
|---|---|
| `base` | The ref the diff was taken against |
| `determinable` | `false` means run the full suite |
| `reasons` | Why the selection is not determinable |
| `tests` | The selected test files |
| `testsTotal` | How many runnable test files the suite has, without [the paths the runner cannot execute](29-tune-selection.md#tests-the-runner-cannot-execute) |
| `testsShare` | `tests` divided by `testsTotal`, in two decimals. `1.0` arrives as `1`, because JSON has one number type |
| `testsExcluded` | How many files this run left out because the runner cannot execute them |
| `frontendTests` | The [frontend specs](#frontend-tests) for your JS runner |
| `unreferencedEntryPoints` | How many reached entry points no test names |
| `unresolvedDispatchSites` | Every [dispatch](27-unfollowable-dispatches.md) that blocked this selection, as `{file, line, dispatcher}` |
| `unreadFiles` | Every [changed file that no analysis reads](26-changes-outside-app.md) and that blocked this selection. Route files, migrations, service providers and attributes whose globs match no runnable test are only in `reasons` |

A reason names at most 15 files or dispatches. The last two keys name them all.

## How large is the selection?

A selection can cover most of the suite and still be determinable. The text output prints the share under the count, and `testsShare` holds it in the JSON document.

Richter sets no limit and never withdraws a selection because it is large. Whether a partial run is worth it depends on how long your suite takes, so compare `testsShare` with your own number.

## Frontend tests

`frontendTests` lists the frontend specs that name a reached route, and the specs the diff changed. It never prints with `--plain`, which feeds the PHP runner, and it never affects `determinable`. See [Frontend changes](13-frontend.md).

A spec for a pure function names no route, so it is listed only when the diff changes the spec itself.
