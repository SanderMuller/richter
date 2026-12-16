# Report annotations

A list of reached routes does not tell you which of them matter most. `richter:detect-changes` adds what it knows about each one: who can reach it, which feature flag is in front of it, and how many routes a middleware runs on.

Annotations do not change the risk level, with one exception: the security exposure of a route sets the [reach of a hazard](08-risk-levels.md#reach-and-the-matrix).

## Security annotations

Each reached route shows its exposure: `[public]`, `[guest]`, `[authed]` or `[admin]`. Known problems are on the line below it:

```text
  - route::POST::/webhooks/payments  (routes/api.php:12)  [⚠ no test references this]  [public]
      ⚠ PUBLIC_WRITE (medium): POST route with no auth middleware
```

The exposure comes from [Laravel Brain](https://github.com/laramint/laravel-brain), which reads the middleware of the route. **Only routes get one.** A Livewire component, a Filament page or a job without a tag was not classified. The missing tag does not mean that it is public, or that it is safe.

Brain can call a route public that has a guard. Richter then adds what it found next to the problem, and leaves the problem in the report:

- a policy that the route authorizes;
- an auth middleware that Brain did not recognise;
- an auth middleware on the route in the booted application, for example through a middleware group. Richter checks this only for the working tree, not with `--head`.

Read the note and decide. Richter also corrects the opposite mistake: when the only guard on a route is an optional login that lets every guest through, the route shows as `[public]`.

To teach Brain about your application, use its own config:

| Key | Use it for |
|---|---|
| `laravel-brain.security.auth_middleware` | An auth middleware of your own that does not extend Laravel's |
| `laravel-brain.security.trusted_route_names`, `trusted_route_uris` | Routes that are public on purpose, such as webhooks |

## Feature-flag (Pennant) annotations

A change behind a flag that is off reaches fewer users than the report suggests. Richter shows the flag in two places:

- on a route with the `features:` middleware, as `[gated: ai-coach]`;
- under `Findings`, when a changed method or Blade view checks a flag with `Feature::active()` or `@feature`.

The runtime form `EnsureFeaturesAreActive::using(...)` is not seen. When your project wraps Pennant, for example as `FeatureToggle::BETA_DASHBOARD->isActive()`, add the method to [`feature_gate_methods`](17-configuration.md).

## Payload parity

A payload field that one side still needs is a tier 2 hazard, not an annotation. See [Parity checks](32-parity-checks.md#payload-parity).

## Sibling-read parity

A nullable value read without a fallback is a finding. See [Parity checks](32-parity-checks.md#sibling-read-parity).

## Middleware group membership

A middleware in the `web` or `api` group runs on almost every route. Listing all of them would hide the rest of the report, so richter gives the number:

```text
  ! App\Http\Middleware\EnsureTenant runs in middleware group 'api', which guards 142 routes; group membership is not drawn as edges, so those routes are not in the reach above
```

The routes do count for the [affected tests](12-affected-tests.md), because each of them runs the middleware. The note is missing when richter cannot read the groups or finds no route that uses them.

A guard that you remove from a group is a [tier 3 hazard](30-guard-hazards.md).
