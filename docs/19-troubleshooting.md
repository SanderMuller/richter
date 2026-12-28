# Troubleshooting

Find the symptom, and follow the link for the details.

## The report

### The report is empty, and the change was not

Check what the diff changed. A comment, a new order of the `use` lines or a new method that nothing calls yet reaches nothing, so [an empty report is correct](05-detect-changes.md#when-a-report-of-nothing-is-correct).

Richter reads PHP under `app/`, Blade views and the frontend directories that you configure. It names [the other changed files](05-detect-changes.md#changed-files-no-lane-analyses) on stderr.

### A changed file reads UNRESOLVED

Richter could not place the file. **This does not mean that the change has no impact.** The report prints the class name that it derived from the path, such as `app/Services/Inspector.php → App\Services\Inspector`:

- **The class name is wrong.** Set `root_namespace` in [the config](17-configuration.md).
- **The class name is right.** Nothing that richter follows leads to the class. Add its directory to `entry_point_roots`, as narrow as possible.
- **The diff deletes the class.** It is placed when the diff removes a PHP line that names it and no PHP file names it now. A listener or a policy stays UNRESOLVED. A package that scans a directory goes unseen.
- **It still reads UNRESOLVED.** Check the [known limits](16-coverage.md#known-limits).

### An `app/` directory holds classes but none reach the graph

Richter prints this note when it finds no link to any class in a directory. Your application probably picks those classes at runtime. Add the directory to `entry_point_roots`.

### A `self::dispatch()` still resolves to nothing

Richter cannot tell which class `self` is inside a trait or in a file with more than one class. The same holds for `parent::dispatch()`. Name the job class in the call.

### A route reads `[public]` when it is authenticated

Laravel Brain does not know the middleware that guards the route. Add your middleware to `laravel-brain.security.auth_middleware`. See [Security annotations](06-report-annotations.md#security-annotations).

A route or component without a tag was not classified.

## Risk levels

### Every change reports `medium`

Read the reason next to the level:

| Reason | What to do |
|---|---|
| `no test referencing them` | Add a test for the surfaces that the report names |
| `could not place what this change reaches` | See [A changed file reads UNRESOLVED](#a-changed-file-reads-unresolved) |
| `test references were not checked` | Run without `--head` |

To stop only the changes that break something, gate on [`--fail-on-hazard`](09-ci-gating.md) and not on the level.

### The risk level does not match the `Impact` counts beside it

`Impact` gives the size of the change. The level says how much attention it needs. A removed authorization check on one route is `high`, and a large refactor with a test for every surface is `low`. See [Risk levels](08-risk-levels.md).

### The level changed after upgrading, with no code change

The new version follows more of your code. See [What drifts](08-risk-levels.md#what-drifts-and-in-which-direction).

## Affected tests

### `affected-tests` always exits 2

Exit 2 means that you must run the full suite. [When the full suite runs](23-full-suite-runs.md) lists each printed reason with its fix. The most common one is a [dispatch that richter cannot follow](27-unfollowable-dispatches.md).

### An added interface asks for the full suite

A class that gains an app interface needs no full suite when only tests can see the interface. Richter then selects the tests that reach the class and the tests that name the interface. All of these must be true:

- nothing else in the class declaration changed;
- the interface only declares methods, extends no other interface and has no attribute;
- outside `tests/`, code names it only in `implements`, imports and comments;
- outside `tests/`, no code lists all interfaces of another class, as `class_implements($class)` does. A lookup of one name is fine: `in_array(Billable::class, class_implements($class))`.

With `--head`, a changed class declaration always asks for the full suite.

### A brand-new file is ignored

Run `git add` on it. Until then it is in no diff. See [Untracked files](23-full-suite-runs.md#untracked-files).

## Running it

### The command fails before analysing anything

Richter starts your application to build the graph. In CI, that usually needs an `.env` and an `APP_KEY`. See [Gating in CI](09-ci-gating.md).

### A command exits 139 with no output

The PHP process crashed. One known cause is the pcov extension together with opcache, seen on PHP 8.5 with pcov 1.0.12. Richter does not need pcov:

```bash
php -d pcov.enabled=0 artisan richter:affected-tests
```

### The base ref cannot be resolved in CI

The checkout has no history. Use `fetch-depth: 0`.

### Results look stale after changing config

Run once with `--no-cache`. When the result then differs, please report it, because the [cache](15-graph-cache.md) should see the change itself.

### `--profile` refuses to run

Nothing changed, so there is no build to time. Add `--no-cache`.

### Composer refuses to install alongside `laravel/boost`

Richter needs `laravel/mcp` `^0.8||^0.9||^1.0`, and only Boost v2 or later allows that. Upgrade Boost in the same command. See [Installation](02-installation.md).

## Still stuck?

Open an issue at [github.com/SanderMuller/richter/issues](https://github.com/SanderMuller/richter/issues), with the command and the report that it printed.
