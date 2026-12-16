# Guard and rate-limit hazards

A diff that removes an authorization check looks small, and no test has to fail. Richter reports it as a tier 3 [hazard](08-risk-levels.md#hazards), so the level is always `high`.

## What counts as a guard

| Where | What richter reads |
|---|---|
| A method | `Gate::authorize()`, `Gate::denies()`, `$this->authorize()`, and `can()` or `cannot()` on a user |
| A policy or form request | The policy method, or `authorize()` |
| A route | Its middleware, and the middleware of the route groups around it |
| A controller | `$this->middleware()` in the constructor, the static `middleware()` method of `HasMiddleware`, and the `#[Middleware]` and `#[Authorize]` attributes |
| `bootstrap/app.php` or `app/Http/Kernel.php` | The middleware of each group, such as `web` |

Richter knows this middleware, by alias or by class:

- Laravel: `auth`, `verified`, `signed`, `password.confirm`, `can` and `throttle`;
- spatie/laravel-permission: `role`, `permission` and `role_or_permission`;
- Passport and Sanctum: `client`, `scope`, `scopes`, `ability` and `abilities`.

Your own guard class counts when you register it under one of these aliases, as in `'auth' => Authenticate::class`. **Any other middleware raises nothing when you remove it.**

## What raises a hazard

- The check, the middleware or the whole policy is gone.
- The check stays, but its ability changed: `can:update,post` became `can:view,post`.
- The check stays, but nothing uses its answer.
- The middleware stays, but `only` or `except` now leaves out an action that it ran for.
- A policy method or `authorize()` now only returns `true`.

A rewrite that asks for the same ability raises nothing, for example `Gate::denies('publish')` to `$user->cannot('publish')`. The same holds for `auth` to `auth:sanctum`, and for a route that you delete.

## A check that moved

Moving a check from a controller to a form request is a normal refactor. When the same check appears elsewhere in the diff, richter follows the controller actions that ran the old one:

| Result | Report |
|---|---|
| Every action also leads to the new place | A finding that names both places |
| An action does not lead there | The tier 3 hazard stays, and names that action |
| Richter cannot compare the places, as with a check that moved to a middleware | A finding that says so |

**A finding does not prove that the new check runs each time, or that it checks the same object.** Read both places.

In a new file, only the `authorize()` of a form request can replace the old check. With another new file the hazard stays, and names the file.

A middleware or a policy method that moved to another existing file raises nothing, and **richter does not compare its old and new place**.

## Rate limits

| Change | Report |
|---|---|
| `throttle` removed | Tier 3 hazard |
| Limit raised, from `throttle:60,1` to `throttle:120,1` | Tier 2 hazard with both values |
| Limit lowered | Nothing |

Richter compares two limits only when both are numbers over the same period. **A named limiter such as `throttle:api` is not compared**, because its rate is in a `RateLimiter::for()` closure.

## What richter cannot read

- **A static `middleware()` method must return a plain list.** When the new version holds a spread, a constant or a helper call that the old one did not, richter reports nothing for that controller.
- Richter does not read the middleware of a parent controller, the `#[WithoutMiddleware]` attribute, or the `only()` and `except()` calls in a constructor.
- A route file where richter can read the middleware of no route gives a finding. When it can read at least one route, it does not mention the others.
- Middleware groups are read from the `$middlewareGroups` array and the `withMiddleware()` calls. Another form gives a finding.
- A form request that extends your own base request gets a tier 2 hazard when you delete its `authorize()`, because richter does not read the base class.
