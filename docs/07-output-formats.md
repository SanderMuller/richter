# Output formats

The default report is text for a terminal. Pick another format when a pull request, a browser or a script has to read it:

| Option | Use it for |
|---|---|
| `--markdown` | A pull-request comment |
| `--html=<path>` | A visual report that you open or share as one file |
| `--json` | A script, a CI step or an agent |

**Do not parse the text, markdown or HTML output.** Their wording can change in any release. Only `--json` follows semantic versioning.

## `--markdown` and `--html` output

```bash
php artisan richter:detect-changes --markdown > impact.md
php artisan richter:detect-changes --html=impact.html --open
```

**Post the markdown without changes.** GitHub shows a collapsed section as plain text when the blank line after `</summary>` is gone, so do not filter empty lines in your CI step.

The HTML report holds all its styles and scripts, so it opens offline. It shows the reached entry points, a graph of what the change reaches, the path to each entry point, and the findings. A graph of more than 300 nodes is cut, and the report says so.

Each file reference in the HTML report opens your editor, through [`editor`](17-configuration.md). Such a link holds a path on your machine, so set `editor` to `null` for a report that you share.

`--html` does not combine with `--json` or `--markdown`. You can combine each format with the [CI gates](09-ci-gating.md).

## `--json` output

Stdout is one JSON document with the full report, or `{"error": "…"}` when richter cannot read the diff.

For most scripts, these keys are enough: `risk` and `riskCause`, `hazards`, `entryPoints`, `entryPointTestReferences` and `unresolved`.

**The verdict**

| Key | Type | Meaning |
|---|---|---|
| `risk` | string | `low`, `medium` or `high`. See [Risk levels](08-risk-levels.md) |
| `riskCause` | string | The reason for the level, in one line |
| `hazards` | object[] | `{lane, tier, cwe, member, reach, evidence}`, worst tier first. See [Reach](08-risk-levels.md#reach-and-the-matrix) |
| `verification` | object | Each surface that the level graded: `true` has a test reference, `false` has none, `null` was not checked |
| `findings` | string[] | Probable mistakes in the changed code |
| `unresolved` | bool | Richter could not place at least one changed file |
| `lowConfidence` | bool | A changed member could not be found exactly, so richter used its whole class |
| `gate` | object | The result of the `--fail-on*` options. Present only with one of them |

**The diff**

| Key | Type | Meaning |
|---|---|---|
| `base` | string | The ref that richter compared with |
| `changed` | object | `{file: number of graph nodes}` |
| `coverage` | object | `{file: "analyzed"}` or `{file: "unresolved"}` |
| `impacted` | int | The number of nodes that the change reaches |

**The entry points**

Each object below has the entry point as its key. An entry point without a value is not in the object.

| Key | Type | Meaning |
|---|---|---|
| `entryPoints` | string[] | What runs the changed code, in the order of the printed report |
| `entryPointPaths` | object | The shortest path to the changed code, as `{node, via, file?, line?}` steps |
| `entryPointLocations` | object | `{file, line?}` |
| `entryPointTestReferences` | object | `referenced`, `referenced-no-behavioural-assertion` or `unreferenced` |
| `entryPointSecurity` | object | `{exposure, riskLevel, issues[]}`, for routes only. A missing entry means "not classified", not "public" |
| `entryPointRuntimeGuards` | object | The guards that the booted application has on a route that looks public, as `{middleware, group}` |
| `entryPointGates` | object | The feature flags in front of a route |
| `entryPointAttribution` | object | `{via, ownReach}`: the changed file that explains the entry point best, and how many entry points that file reaches |
| `entryPointKeepSet` | object | `{kept, droppedHub}`: what is left after the [hub files](05-detect-changes.md#which-rows-are-this-task-s) fold |

**Context, which does not count for the risk level**

| Key | Type | Meaning |
|---|---|---|
| `associationEntryPoints` | string[] | Entry points behind only a model relation, a policy link, a class registry or an [ability check on an unknown model](16-coverage.md#ability-checks-without-a-known-model) |
| `associationEntryPointsVia` | object | The kind of link for each of those |
| `relatedModels` | string[] | Models behind only a relation |
| `traitAndOverrideReach` | string[] | Classes that use a changed trait, and other versions of a changed method in the same class hierarchy |
| `traitAndOverrideReachVia` | object | `uses-trait` or `override` for each of those |
