# Installation

```bash
composer require --dev sandermuller/richter
```

Requires PHP 8.4+ and Laravel 12 or 13, on macOS or Linux. richter does not support Windows. There, every test selection (`richter:affected-tests`, `richter:task-slice` and their MCP tools) reports not determinable, so you run the full suite. The other reports can be incomplete on Windows.

## An already-pinned `laramint/laravel-brain`

Richter depends on Laravel Brain and raises its floor from time to time. A project whose lock already
pins an older Brain cannot resolve a plain `composer require`, because Composer will not upgrade a
package the requested one does not force. Take Brain along in the same command:

```bash
composer require --dev sandermuller/richter -W
```

## The `laravel/mcp` constraint

`laravel/mcp` is optional. It lights up the [MCP server](14-mcp-server.md), but when present it must fall in the supported `^0.8||^0.9||^1.0` range; Richter declares a conflict with anything outside it.

`laravel/boost` only pulls a compatible `laravel/mcp` from v2, and Composer will not upgrade a package Richter does not depend on. An existing `laravel/boost` v1 install therefore has to take that major in the same command, or the install fails on the `laravel/mcp` conflict:

```bash
composer require --dev sandermuller/richter laravel/boost:* -W
```

Boost v2.9 is the first release that allows `laravel/mcp` 1.0. An older v2 install stays on `^0.9`, which Richter also supports.

## Publish the config

Optional, and only needed once you want to tune something:

```bash
php artisan vendor:publish --tag=richter-config
```

Every key is documented in the [configuration reference](17-configuration.md). Richter runs on its defaults without a published config file, but it is accurate only once it knows your app's shape. See [Set up your project](04-project-setup.md).

## The commands

```bash
php artisan list richter
```

| Command | Page |
|---|---|
| `richter:detect-changes` | [Detecting change impact](05-detect-changes.md) |
| `richter:impact` | [Blast radius of a symbol](10-impact.md) |
| `richter:trace` | [Shortest path between symbols](11-trace.md) |
| `richter:affected-tests` | [Affected-test selection](12-affected-tests.md) |
| `richter:benchmark`, `richter:benchmark:add` | [Benchmarking](18-benchmark.md) |

Each one runs through `php artisan`, so it boots your application to build the code graph. That means it needs whatever booting normally requires, typically an `.env` file and an `APP_KEY`, which matters most [in CI](09-ci-gating.md).
