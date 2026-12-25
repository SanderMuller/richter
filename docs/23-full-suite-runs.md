# When the full suite runs

Exit 2 means that richter cannot show that its test list is complete. A missed test costs more than a slow run, so the command then asks for the full suite.

Find the printed reason below. No option turns a reason off, because a wrong "harmless" drops tests and nothing says so. The [`tests.*` config keys](29-tune-selection.md) let you state facts that richter cannot read.

## Reasons about the diff

| The reason says | Cause | What you can do |
|---|---|---|
| `untracked file(s) can't be analysed` | `git diff` does not show a file you never added | `git add` it. See [Untracked files](#untracked-files) |
| `Cannot limit the diff to "…"` | `--diff-path` names no file or directory, or spells it in another case | Correct [the path](29-tune-selection.md#limiting-the-diff-to-some-paths) |
| `Git ref "…"` or `git diff against '…' failed` | The base or the head is misspelled, or this clone does not have it | Correct or fetch the ref. In CI, [fetch the history](09-ci-gating.md) too |
| `config value must be a list of strings` | A key in `config/richter.php` holds another type | Correct [the key](17-configuration.md) |

## Reasons about a changed file

| The reason says | Cause | What you can do |
|---|---|---|
| `no analysis reads can change test results` | Richter cannot list the tests of a config file, a fixture, `composer.lock` or another file outside `app/`. | See [Changes outside `app/`](26-changes-outside-app.md) |
| `whose globs match no runnable test` | A listed attribute changed, and its globs match no test that the runner can execute | The reason names each file with the entries whose globs match no test. Correct the globs of those entries in [`tests.tooling_attributes`](29-tune-selection.md#attributes-that-only-a-tool-reads) |
| `whose effect on tests is not traced` | A route file, `bootstrap/app.php`, a migration or a [service provider](#service-providers) changed | Nothing. A route decides what a request test gets, and `RefreshDatabase` runs every migration |
| `lost an include` | The diff removes or rewrites an `include` in a file under `tests/` | Nothing. [The next diff](26-changes-outside-app.md#includes) that keeps the includes is determinable |
| `the diff deletes file(s) whose class code or a package can still use` | Richter cannot show that nothing reaches the class any more | See [The diff deletes the class](19-troubleshooting.md#a-changed-file-reads-unresolved) |
| `could not be placed in the graph (UNRESOLVED)` | Nothing that richter follows leads to the changed file | The reason names at most 15 files, and `richter:detect-changes` marks each one. See [A changed file reads UNRESOLVED](19-troubleshooting.md#a-changed-file-reads-unresolved) |
| `could not be pinned to a graph node (low confidence)` | A `property`, a trait `constant` or a `class declaration` changed. None has a place in the graph. Not counted: a Livewire component that no class extends, a default that keeps its value, a model default for a new field | The reason names each one as `file (property title, class declaration)`. For an attribute that only a tool reads, see [`tooling_attributes`](29-tune-selection.md#attributes-that-only-a-tool-reads) |
| `can build a changed class that reaches no entry point and no test` | Laravel or a package can run the class where richter cannot look | Add a test of the class. See [Classes the framework builds](#classes-the-framework-builds) |

## Reasons about the rest of the code

| The reason says | Cause | What you can do |
|---|---|---|
| `app files could not be parsed` | A PHP file under `app/` does not parse, so any call in it is hidden | Fix the file |
| `job dispatches that could not be followed` | A job comes from a variable or a call, and a job can lead to the change | See [Dispatches richter cannot follow](27-unfollowable-dispatches.md) |
| `could not be checked against the test suite` | The change reaches a scheduled closure, or a command whose name richter cannot read | Schedule a command instead of the closure |
| `live only in non-test support files` | Only a trait, a base class or a helper names the entry point, and richter cannot list its tests | The reason ends with what stopped it. See [Support files](26-changes-outside-app.md#support-files-under-tests) |
| `an MCP server whose URL could not be read` | The URL is computed, so a test that posts to it cannot be matched | Write the URL as a literal in `routes/ai.php` |
| `tools, resources or prompts of an MCP server could not be read` | The server builds a list in code, and the change can be behind one of its tools | List each class as `FindOrderTool::class`. See [Known limits](16-coverage.md#known-limits) |
| `does not support Windows` | Paths there do not match the paths git reports | Run it on Linux or macOS |
| `the keep set folded hub-reached surfaces away` | Only [`richter:task-slice`](20-task-slice.md) gives this reason, because it reports a part of the diff | Run `richter:affected-tests` for the whole diff |

## Untracked files

A file you never added is in no form of `git diff`, so a selection without it can miss tests. `git add` is enough; you do not have to commit.

Richter checks `app/`, `routes/`, `resources/views/`, `database/migrations/`, `bootstrap/app.php` and the frontend roots. **It does not see an untracked file anywhere else**, such as a new test, factory or config file. `git add` those before you select.

With `--head` the check is off, because a committed tree cannot hold the file.

## Service providers

Every test that boots the app runs your service providers, and most do not name them. So a changed provider under `app/` always asks for the full suite. A change to only comments, formatting or [attributes that only a tool reads](29-tune-selection.md#attributes-that-only-a-tool-reads) does not.

So does a [changed file outside `app/`](26-changes-outside-app.md), such as a config file, that a provider or the code it calls names.

## Classes the framework builds

Laravel and packages run some app code that no app code calls. A query on a parent model returns child models. `Fortify::createUsersUsing(CreateNewUser::class)` hands a class to a package by name. Richter sees no call there, so it cannot list the tests that run the class.

A changed class gives this reason when all three are true:

- the class, or an app class it extends, has a parent, an interface or a trait from outside the app;
- the change reaches no entry point, and no test imports a class on the way and uses a member that reaches the change;
- no other app code builds the class, with `new` or with a static method the class declares.

A test that imports the class and calls the changed method clears the reason. A test that only names its factory does not. A changed service provider gives [its own reason](#service-providers) instead.

A `new PostResource()` in app code does not clear the reason for a parent class when another child, such as `CommentResource`, has no `new`. A write such as `$club->members()->attach()` does not clear it for a [pivot class](25-models-in-tests.md#pivot-classes).

Two cases stay unseen. When a test, an entry point or a `new` in app code already reaches a child model, richter does not give this reason. A test that loads the child through its parent is then missed. And a class with nothing from outside the app, such as a plain service, is not checked: richter takes code that nothing reaches as unused.
