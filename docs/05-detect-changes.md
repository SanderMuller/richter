# Detecting change impact

A diff shows which lines changed, but not what runs them. `richter:detect-changes` follows the changed methods through your application, and lists the routes, commands, jobs and screens that reach them.

```bash
php artisan richter:detect-changes                        # diffs against richter.default_base
php artisan richter:detect-changes --base=origin/develop
php artisan richter:detect-changes --explain              # how each entry point reaches the change
php artisan richter:detect-changes --head=HEAD            # the last commit, without uncommitted work
```

For `--json`, `--markdown` and `--html`, see [Output formats](07-output-formats.md).

## Which diff is analysed

Richter compares your working tree with the merge-base of `--base`. Staged and unstaged edits count, so you can run it before you commit.

**A new file that you did not `git add` is not in the diff.** Richter names such files on stderr. Only a new migration is read without `git add`.

`--head=<ref>` reads the diff of that commit instead, for example to look at an old change. The code graph and your config still come from the working tree. Richter then does not check test references, so a change without a hazard reads `medium`.

## What the report contains

```text
Changed files:
  app/Models/Post.php (4 graph nodes)
  app/Services/CategoryImporter.php (0 graph nodes)  (UNRESOLVED: reach for this file could not be fully determined)

Entry points reached: 2 (some changed files could not be fully placed — see UNRESOLVED above)
  - command::categories:sync  (app/Console/Commands/SyncCategories.php)  [test-referenced]
  - route::PATCH::/api/posts/{post}  (routes/api.php:41)  [⚠ no test references this]  [authed]

Findings (in the changed source itself):
  ! app/Models/Post.php: eager-load string 'ownerprofile': segment 'ownerprofile' is not a method on any model — check the relation name (a broken constant concatenation reads exactly like this)

Risk:   MEDIUM (advisory) — no hazard; 2 of 3 reached surfaces have no test referencing them
Impact: 2 entry point(s) · 7 impacted node(s)
```

| Part | Meaning |
|---|---|
| Entry points | What runs the changed code: routes, commands, jobs, listeners, middleware, and Livewire, Filament and Nova classes |
| [Hazards](08-risk-levels.md#hazards) | What the diff can break, such as a removed guard |
| Findings | A probable mistake in the changed code, such as a relation name that no model has |
| [Risk](08-risk-levels.md) | `low`, `medium` or `high`, with the reason |
| `UNRESOLVED` | Richter could not place the file. **This does not mean that the change has no impact.** See [A changed file reads UNRESOLVED](19-troubleshooting.md#a-changed-file-reads-unresolved) |
| [Tags](06-report-annotations.md) | Who can reach a route, and its feature flag |

## When a report of nothing is correct

Richter follows class members. An empty report is correct when the diff changes none that existing code uses:

- a comment, or a new order of the `use` lines;
- a new method that nothing calls yet;
- a new class that nothing uses yet.

A new method does count when it replaces one that the class had from its parent or a trait, such as `getRouteKeyName()` on a model. It also counts when Laravel calls it by its name, such as `saved()` on an observer, `render()` on an exception or `failed()` on a job. An added `$fillable` column reaches nothing, but is a [hazard](31-data-hazards.md#models).

## `--explain`

`--explain` shows the shortest path from each entry point to the changed code:

```text
Entry points reached: 1
  - route::PATCH::/api/posts/{post}  [⚠ no test references this]
      ↳ route::PATCH::/api/posts/{post} →(route-to-controller) App\Http\Controllers\PostController::update →(action-to-service) App\Services\PostPublisher::publish
```

## Test-reference tags

| Tag | Meaning |
|---|---|
| `[test-referenced]` | A test names the entry point or the class that handles it |
| `[test-referenced — no behavioural assertion found]` | A test names it, but richter found no assertion on what it does |
| `[⚠ no test references this]` | No test names it. Add one when you changed its behaviour |

A reference does not prove that the test covers your change.

## Changed files no lane analyses

Richter reads PHP under `app/`, Blade views, and the [frontend files](13-frontend.md) that you configure. Of a route file and `bootstrap/app.php` it reads only the [guard middleware](30-guard-hazards.md), and of a migration only its [hazards](31-data-hazards.md#migrations).

Other files, such as a stylesheet, a `config/` file or a lock file, do not affect this report. Richter names them on stderr:

```text
Note: 2 changed file(s) are outside the analysed scope (not PHP under app/, a Blade view, or a configured frontend root) and were not analysed: resources/sass/app.scss, vapor.yml
```

Some of them do count for the [affected tests](26-changes-outside-app.md).

## Which rows come first

A change to a class that the whole application uses reaches most of it. The report shows the first fifteen entry points and counts the rest.

The first rows are the ones that your diff explains best. A changed controller that reaches nine routes explains its own route better than a changed model that reaches ninety. `--json` lists all of them in the same order.

## Which rows are this task's

On a change to a shared class, most rows do not belong to your task. Richter cannot know which classes are shared in your project, so you name them:

```php
'task_slice' => [
    'hub_paths' => ['app/Providers/AppServiceProvider.php'],
    'hub_path_prefixes' => ['app/Admin/'],
],
```

The report then shows one line for all the entry points that the change reaches only through such a file. An entry point whose own file is in the diff stays in the list, and so does one that richter cannot attribute to a file. The total does not change.

With both lists empty, nothing folds. [`richter:task-slice`](20-task-slice.md) gives the same split as one document.

## Entry surfaces reached only by association

Some links do not show that one class runs another: a model relation, a policy link, a class registry, or an [ability check on an unknown model](16-coverage.md#ability-checks-without-a-known-model). The report counts entry points behind only such links in a separate section, as context. They do not count for the risk level.

The section "Related by inheritance" does the same for classes that use a changed trait, and for other versions of a changed method in the same class hierarchy.
