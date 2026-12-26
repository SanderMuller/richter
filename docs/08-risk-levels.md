# Risk levels

The risk level tells a reviewer how much attention a change needs. It is `low`, `medium` or `high`, and the report always prints the reason next to it.

A [hazard](#hazards) decides the level: something in the diff that can break behaviour, such as a removed authorization check. Without a hazard, richter asks whether a test would catch a regression in what the change reaches.

The size of a change does not count. The report shows it on the `Impact` line.

## How the level is decided

Richter takes the first row that applies:

| Step | Situation | Level |
|---|---|---|
| 0 | Nothing to assess: no change, a cosmetic one, an added member, or a new class that nothing calls | `low` |
| 1 | The diff carries a hazard | [The matrix](#reach-and-the-matrix) |
| 2 | Existing code changed, and richter found nothing that it reaches and no class to grade | `medium` |
| 3 | [A reached surface](#verification-when-there-is-no-hazard) has no test reference, or richter could not check it | `medium` |
| 4 | Every reached surface has a test reference | `low` |

Read step 2 as "not checked", not as "safe".

These additions do not count as step 0, because existing code behaves differently after them:

- a method that the class inherited until now, such as `booted()` or `getRouteKeyName()` on a model;
- a method that Laravel calls by its name, such as `saved()` on an observer or `render()` on an exception;
- the first declaration of a property that Eloquent reads, such as `$table`, `$perPage` or `$fillable`.

## Hazards

A hazard says that the change can break something. Richter reports one only when it can read both versions of the code, and it does not guess. So **an empty list does not prove that there is no hazard**.

| Tier | Hazard | Lane |
|---|---|---|
| 3 | An [authorization check or guard middleware](30-guard-hazards.md) removed from a method, a route or a middleware group | `auth` |
| 3 | A column no longer in `$hidden` | `model` |
| 2 | A [rate limit raised](30-guard-hazards.md#rate-limits) | `auth` |
| 2 | More columns open to mass assignment through `$fillable` or `$guarded` | `model` |
| 2 | The cast of a column changed | `model` |
| 2 | A [validation constraint dropped](31-data-hazards.md#validation) | `boundary` |
| 2 | The constructor of a queued job changed | `boundary` |
| 2 | A public or protected member, or a whole class, removed | `contract` |
| 2 | A [payload key removed or never added](32-parity-checks.md#payload-parity) while something reads it | `parity` |
| 2 | A [migration](31-data-hazards.md#migrations) drops or renames a column, drops a table, or changes existing rows | `migration` |
| 1 | The signature of a member changed | `contract` |

The tiers are fixed. Where a CWE fits, the hazard carries its number.

To silence a hazard, add it to `hazards.ignore` by its member, its table or column, or its middleware group:

```php
'hazards' => [
    'ignore' => ['App\Models\Post::$fillable', 'posts.subtitle', 'middleware-group:web'],
],
```

`--no-hazards` skips every lane except `parity`, which has its own `--no-payload-parity`. With both, the level depends on test references alone.

## Reach and the matrix

Each hazard has its own reach, separate from the entry points of the diff:

| Reach | Meaning |
|---|---|
| `public-write` | A public write route with no visible guard reaches the hazard |
| `gated` | Every entry point that reaches it shows a guard |
| `no-guard-found` | At least one entry point that reaches it shows no guard |
| `no-known-path` | Richter found no entry point that reaches it |

|  | `public-write` | `gated` | `no-guard-found` | `no-known-path` |
|---|---|---|---|---|
| **Tier 3** | `high` | `high` | `high` | `high` |
| **Tier 2** | `high` | `medium` | `medium` | `medium` |
| **Tier 1** | `medium` | `medium` | `medium` | `low` |

The last two states say what richter could not see. `no-guard-found` does not prove that the route is open, and `no-known-path` does not prove that nothing calls the code.

### A hazard can have a reach while the report lists no entry points

```text
Entry points reached: 0

Hazards (1):
  ! [tier 2 model CWE-915] App\Models\Order::$fillable — $fillable gained `status`
      reach: no-guard-found (via its class)
```

An added `$fillable` column changes no existing call, so the diff itself reaches nothing. The reach of the hazard then comes from every caller of the class, and the report marks that with `(via its class)`.

## Verification, when there is no hazard

Richter looks for a test reference to each of these:

- every entry point that the change reaches;
- every changed class that reaches no entry point. A test must then import that class.

The routes of a changed frontend file do not count, because the backend behind them did not change. Only a runnable test (`*Test.php`) counts as a reference. Without a `tests/` directory the level is therefore `medium`.

`verification` in the [JSON report](07-output-formats.md#json-output) names each surface with its result.

## What drifts, and in which direction

The tier of a hazard stays the same when you update richter. The level can go up, because a new version can follow more code and find a public route or an untested surface that it missed before. When a level changes right after an update, look there first. Pin the version when a [CI gate](09-ci-gating.md) must give the same answer over time.
