# Documentation

Measure the magnitude of impact of code changes in a Laravel codebase. For a quick overview and installation, see the [main README](https://github.com/SanderMuller/richter/blob/main/README.md).

## Getting started

- [Why Richter?](01-why-richter.md): what a report tells you, what it refuses to guess at, and how the analysis runs
- [Installation](02-installation.md): requirements, the `laravel/mcp` constraint, publishing the config
- [Getting started](03-getting-started.md): one command on a branch, and the line in the report worth acting on
- [Set up your project](04-project-setup.md): the setup skill, or two prompts you can paste to any agent

## Change impact

- [Detecting change impact](05-detect-changes.md): the main command, which diff is analysed, reading the report, `--explain`
- [Report annotations](06-report-annotations.md): security exposure, Pennant gates, middleware group membership
- [Output formats](07-output-formats.md): `--markdown`, `--html`, and the `--json` contract
- [Risk levels](08-risk-levels.md): the hazard tiers, the reach matrix, and the steps that decide the level
- [Guard and rate-limit hazards](30-guard-hazards.md): removed and moved authorization checks, and raised rate limits
- [Migration, validation and model hazards](31-data-hazards.md): destructive migrations, dropped rules, and columns that a model exposes
- [Parity checks](32-parity-checks.md): the resource, request or frontend file that had to change too
- [Gating in CI](09-ci-gating.md): `--fail-on`, `--fail-on-unresolved`, and a pull-request workflow

## Commands

- [Blast radius of a symbol](10-impact.md): `richter:impact`: callers, dependencies, entry surfaces
- [Shortest path between symbols](11-trace.md): `richter:trace`: call chains and depth
- [Task slice](20-task-slice.md): `richter:task-slice`: one document for work in progress — the surfaces this task owns, and what to run
- [Where a symbol or file is](21-locate.md): `richter:locate`: the exact node id `impact` and `trace` need, without a walk
- [Warm the graph cache](15-graph-cache.md#baking-an-entry-at-deploy-time): `richter:warm`: bake an entry at deploy time, and check it is being used

## Affected tests

- [Affected-test selection](12-affected-tests.md): `richter:affected-tests`: the exit-code contract, the CI recipe, the `--json` keys
- [When the full suite runs](23-full-suite-runs.md): every reason behind exit 2, with its cause and its fix
- [Which tests are selected](24-selection-rules.md): imports, method names, and what is missed
- [Tests that name an entry point](33-entry-point-tests.md): route names, URIs, commands, Livewire components and MCP servers
- [Models in tests](25-models-in-tests.md): factories, relations, model events and saves
- [Changes outside `app/`](26-changes-outside-app.md): config files, factories, seeders, fixtures and test helpers
- [Dispatches richter cannot follow](27-unfollowable-dispatches.md): what to rewrite, and the shapes that work
- [Why a test is selected](28-explain-selection.md): `--explain` for one test file
- [Limit and tune the selection](29-tune-selection.md): `--diff-path` and the five `tests.*` config keys

## Digging deeper

- [Frontend changes](13-frontend.md): the routes that a changed Vue or React file calls
- [MCP server](14-mcp-server.md): the read-only tools and resources an agent can call
- [Graph cache](15-graph-cache.md): the stored graph, deploys, profiling
- [Coverage beyond Laravel Brain](16-coverage.md): the links that richter follows, and the ones it misses

## Reference

- [Configuration reference](17-configuration.md): every key in `config/richter.php`
- [Using richter from your own code](22-programmatic-use.md): the supported programmatic entry points, and what `@internal` means
- [Benchmarking](18-benchmark.md): scoring accuracy against replayable history
- [Troubleshooting](19-troubleshooting.md): a symptom index: empty reports, UNRESOLVED files, `medium` everywhere, exit 2
