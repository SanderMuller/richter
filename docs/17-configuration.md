# Configuration reference

Richter works without a config file. Publish one when a report misses a part of your application, or shows something that you want to silence:

```bash
php artisan vendor:publish --tag=richter-config
```

Most projects set only these:

```php
'default_base' => 'origin/develop',
'entry_point_roots' => [/* the defaults */ 'Jobs', 'Listeners', /* … */ 'Services/Importers'],
'frontend' => ['roots' => ['resources/js']],
'tests' => ['unrunnable_paths' => ['tests/Browser/*']],
```

The comments in `config/richter.php` explain each key in full.

## Your application

| Key | Default | Purpose |
|---|---|---|
| `default_base` | `origin/main` | The ref to compare with when you give no `--base` |
| `root_namespace` | `null` | The namespace of `app/`. Richter reads it from `composer.json`. Set it when two or more PSR-4 roots map to `app/` |
| `entry_point_roots` | `Jobs`, `Listeners`, `Livewire` and others | Directories under `app/` that richter reads in full. Add one when [its files read UNRESOLVED](19-troubleshooting.md#a-changed-file-reads-unresolved) |
| `dispatch_helpers` | `[]` | Your own global functions that dispatch a job, with the job as the first argument |
| `feature_gate_methods` | `[]` | Your own wrappers around Pennant, such as `App\Enums\FeatureToggle::isActive` |
| `second_hop` | `true` | Read the methods that a static call names. `'class'` reads the whole class and is slower. `false` is faster and misses more |

`entry_point_roots` does not turn a class into an entry point. It only lets richter follow what the class calls.

Richter expects the usual Laravel directories: `app/Models`, `app/Policies`, `resources/views` and `tests/`.

## The report

| Key | Default | Purpose |
|---|---|---|
| `hazards` | `{enabled: true, ignore: []}` | The [hazards](08-risk-levels.md#hazards), and the ones to silence |
| `payload_parity` | `{enabled: true, mirror_threshold: 1.0, ignore: []}` | The [payload check](32-parity-checks.md#payload-parity). With a lower `mirror_threshold`, a resource that exposes only a part of the model counts too |
| `sibling_read_parity` | `{enabled: true, ignore: []}` | The [sibling-read check](32-parity-checks.md#sibling-read-parity) |
| `task_slice` | `{hub_paths: [], hub_path_prefixes: []}` | The [shared files](05-detect-changes.md#which-rows-are-this-task-s) whose entry points the report folds |
| `editor` | `phpstorm` | The editor that the links in the HTML report open, such as `vscode` or `sublime`. `null` gives plain text |
| `risk_thresholds` | `[]` | Deprecated. Richter does not read it, so remove it |

## Frontend

See [Frontend changes](13-frontend.md).

| Key | Default | Purpose |
|---|---|---|
| `frontend.roots` | `[]` | The directories with your frontend source. Empty means off |
| `frontend.generated_paths` | `actions`, `routes`, `wayfinder`, `ziggy.js` | Generated files to skip |
| `frontend.pages_path` | `resources/js/Pages` | The directory of the Inertia pages |
| `frontend.test_paths` | `[]` | The directories with frontend tests. Empty means the frontend roots |
| `frontend.http_callees` | `[]` | Your own HTTP functions, such as `myHttpClient` |

## Tests

**A wrong entry here drops tests, and nothing says so.** Read [Limit and tune the selection](29-tune-selection.md) before you add one.

| Key | Default | Purpose |
|---|---|---|
| `tests.unrunnable_paths` | `[]` | Tests that `php artisan test` cannot run, such as Dusk tests |
| `tests.inert_paths` | `[]` | More files that cannot change the result of a test |
| `tests.subprocess_scripts` | `[]` | Scripts under `tests/` that a test starts as a separate process |
| `tests.harmless_top_level_paths` | `[]` | Support files whose top-level code reaches only the tests that use them |
| `tests.tooling_packages` | `[]` | Dev packages that no test loads |
| `tests.tooling_attributes` | `[]` | Attributes that only a tool reads, each with the tests that run the tool |

## Speed and accuracy

| Key | Default | Purpose |
|---|---|---|
| `cache.enabled` | `true` | The [graph cache](15-graph-cache.md) |
| `cache.directory` | `null` | Its location. `null` means `storage/framework/cache/richter` |
| `parallel` | `true` | Build the graph in two processes |
| `benchmark_cases` | `[]` | The cases for [`richter:benchmark`](18-benchmark.md) |
