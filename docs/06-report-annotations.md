# Report annotations

`richter:detect-changes` renders four lanes beside the reach it reports: security exposure per route, Pennant feature gates, payload-parity breaks, and middleware group membership.

Two of them are annotation only. Pennant gates and middleware group membership feed neither the [risk level](08-risk-levels.md) nor a gate. Group membership does feed the [affected-test selection](12-affected-tests.md): a test of any route in the group runs the middleware.

Membership is not the same thing as the group's guards. Which routes a group runs on is the annotation, and it feeds only test selection. A guard the group itself lost is a [tier-3 hazard](08-risk-levels.md#hazards) read from `bootstrap/app.php` or a legacy Kernel, and that does decide the level.

The other two do reach the level, each through one narrow door:

- Payload-parity results are tier-2 [hazards](08-risk-levels.md#hazards). A payload key a consumer still reads is a thing that breaks, so it is graded like any other hazard. It prints under `Hazards`, not `Findings`.
- Security exposure decides a hazard's reach class. A `PUBLIC_WRITE` route with no guard richter can point at, reaching a hazardous member, makes that hazard `public-write`. The annotation itself is still inherited from Brain and still seeds nothing.

## Security annotations

Reached routes inherit [Laravel Brain](https://github.com/laramint/laravel-brain)'s security surface as advisory annotation: the exposure level renders inline (`[public]`, `[guest]`, `[authed]`, `[admin]`) and any statically detected issues render under the route:

```text
  - route::POST::/webhooks/payments  (routes/api.php:12)  [⚠ no test references this]  [public]
      ⚠ PUBLIC_WRITE (medium): POST route with no auth middleware
```

It exists for routes only (Brain classifies nothing else), and false positives are suppressed where Brain's own config says so (`laravel-brain.security.trusted_route_names` / `trusted_route_uris`). A Livewire, Filament, Nova or queue entry point never carries one of these tags at all; that absence means the surface was not classified, never "public" or "unauthenticated", and its real exposure comes from mount-time `authorize()` calls, middleware, or route placement the graph doesn't model.

Brain classifies exposure from the route's static middleware surface, so it can flag a `PUBLIC_WRITE` on a route that is in fact gated by a policy-constant check (`Gate::authorize(PostPolicy::UPDATE, …)`) it cannot see. Richter cross-checks such a finding against its own `authorizes` edges: when the route's reach authorizes a policy, it adds a note pointing at that policy. The note is evidence for you to verify rather than a suppression, and Brain's finding stays shown.

A third cross-check reads the **booted router** — the one surface that proves guards against the registered application itself: it sees runtime-registered groups and aliases, controller `HasMiddleware`, and `withoutMiddleware()` exclusions no static parse carries, and it corroborates everything the static side already classifies.

When the analysis runs against the booted working tree (never under a named `--head`, never on a foreign checkout), richter resolves each `[public]`-classified route's fully expanded middleware stack and, where a recognized auth middleware survives it, notes the guard and the group it arrived through beside the finding (`the booted router shows Authenticate (via middleware group 'web') on this route`).

Like the other two cross-checks it is evidence, never a suppression — Brain's finding stays shown — and it feeds a hazard's reach class through the same door. Recognition is fail-closed: every registered route sharing the node id must carry the guard, an excluded (`withoutMiddleware`) guard never counts, and any router failure is silence. A class that extends an auth middleware but that richter cannot show refuses a guest, such as an optional login whose `handle()` swallows the refusal, is no guard. The `--json` and MCP documents carry it as `entryPointRuntimeGuards`.

The booted router also corrects one answer of Brain's. Brain takes any class that extends Laravel's `Authenticate` for a guard, an optional login included. Where such a middleware provably lets every guest through and the route has no other guard, richter reports the route as `public` instead of `authed`, with a `PUBLIC_WRITE` that names the middleware if the route writes.

Every doubt keeps Brain's answer: a `handle()` that calls anything but the request or the auth manager, a second guard, another registered route on the same node that has a guard, or a run that does not read the booted router. A route listed in `trusted_route_names` or `trusted_route_uris` gets no `PUBLIC_WRITE`.

Brain reads auth middleware by name (the aliases `auth`, `auth.basic`, `sanctum`, `jwt` and the like, plus basenames), by walking a class's `extends` chain to all four framework auth bases, and — since Brain 2.6, below richter's floor — by expanding named middleware groups, so the classic group-applied and renamed-descendant shapes are recognised statically.

Richter still walks the ancestry of all four bases itself and notes the applied auth middleware beside a finding as evidence rather than a suppression — corroboration on the shapes Brain covers, and the answer where an upstream regression reopens one. Middleware that authenticates without extending a framework class and without matching a name pattern is invisible to the static side; list it under `laravel-brain.security.auth_middleware` to teach Brain the name. A `MISSING_THROTTLE` is left to stand.

## Feature-flag (Pennant) annotations

Pennant feature gating is annotated the same way. A route guarded by `EnsureFeaturesAreActive` renders its flags inline (`[gated: ai-coach]`, a 🚩 badge in markdown, `entryPointGates` in JSON), and a changed member or Blade view that itself checks a flag (`Feature::active(...)`, `@feature`) notes it under Findings; a flag-gated change has a smaller live blast radius than the raw graph suggests, and the reviewer should know.

Route detection reads statically visible middleware (a string alias like `'features:ai-coach'` or an FQCN-string form); the runtime-built `EnsureFeaturesAreActive::using(...)` expression is invisible to static route parsing. Only the `Feature` facade, `@feature`, and any `feature_gate_methods`-configured wrapper method are recognised; a project convention like `FeatureToggle::BETA_DASHBOARD->isActive()` needs an allowlist entry (see [Configuration](17-configuration.md)) before it is noted.

## Payload parity

A model field added to `$fillable`/`$casts`/`casts()` but never added to a resource that otherwise mirrors the model's other fields is reported as a tier-2 hazard (`AppResource.php mirrors App\Models\X but does not expose <field> added to App\Models\X`), the exact shape behind a payload field silently going missing after an otherwise-correct edit.

The lane makes no guesses: the default `mirror_threshold` requires an exact match against the candidate's pre-existing fields before it counts as a mirror, candidate resources are matched by graph wiring first and only by name when nothing is wired, and anything the checker can't statically enumerate (a dynamic `toArray()` key, a spread, an unparseable resource) is silently skipped rather than guessed at. On by default; disable it for one run with `--no-payload-parity` or globally via `payload_parity.enabled` (see [Configuration](17-configuration.md)).

The same lane runs in the consumer direction: a `toArray()` key the diff removes from a resource is flagged when a frontend file that consumes one of the routes the resource reaches still reads it.

```text
  ! resources/js/Pages/Posts/Show.vue references GET /posts/{post} and reads 'published_at', which this diff removes from App\Http\Resources\PostResource (renamed to 'publishedAt'?)
```

The rename hint appears only when exactly one key was removed and one added, never from a similarity guess. Consumers are the configured `frontend.roots` JS/TS files plus every Blade view's inline `<script>` blocks; server-side Blade PHP never counts as a read. Matching is access-shaped only (`.key`, `['key']`, destructuring), so a translation key or an unrelated variable can't trigger it, though an object-literal write (`{ published_at: date }` in a request body) can, since the destructuring pattern cannot tell the two apart.

Suppress a known false positive per key with an `ignore` entry (`App\Http\Resources\PostResource::published_at`). The key diff itself is stricter than the model→resource side: a conditional (`mergeWhen`) or constant-keyed entry makes the whole side unenumerable, and the lane stays silent rather than guess at a removal. The scan only runs on a diff that actually removed a key, and it shares the `payload_parity.enabled` switch and `--no-payload-parity` flag.

A third lane covers the request side. A field removed from a form request's `rules()` stops being validated and stops appearing in `validated()`, so a frontend that still sends it now sends it into nothing, and nothing anywhere reports an error:

```text
  ! resources/js/Pages/Posts/Create.vue sends 'subtitle' to POST /posts, which this diff removes from App\Http\Requests\StorePostRequest::rules() (renamed to 'sub_title'?)
```

Matching here is send-shaped rather than access-shaped: an object-literal key, a `FormData` `append`/`set` with a literal name, or an assignment onto a payload by dot or bracket. The route's own verb is printed rather than assumed, because a sent field is not always a POST body: a query parameter on a `GET` route is matched the same way. The false positive mirrors the response lane's: a file that both posts to and reads from the endpoint can match on a field it only reads, and the same per-field `ignore` entry (`App\Http\Requests\StorePostRequest::subtitle`) suppresses it.

Validation written inline is covered by the same lane. A form request is the documented convention,
not the only place validation lives: an action that validates a handful of fields commonly does it
in the controller, and those fields are just as removable.

Both `$request->validate([...])` and the `ValidatesRequests` form `$this->validate($request,
[...])` are read, the latter only where the class pulls that trait in itself, since `validate` is
an ordinary method name and a class with its own would otherwise have its argument read as request
rules. The finding is anchored on the method that holds the call rather than the file, so a
controller's other actions are not implicated in a field one of them dropped. The per-field
`ignore` entry takes the same shape against that member
(`App\Http\Controllers\PostController::store`).

The `rules()` parse is as strict as the resource one: a method that builds its array up (`$rules = […]; if (…) …; return $rules;`), a spread, or a constant key makes the side unenumerable and the lane stays silent. Inline rules are
held to the same bar: a method that passes rules it cannot read (a variable, a merge) is skipped
entirely rather than reported as having removed every field. A dotted rule key (`items.*.name`) matches nothing: its segments appear separately in a payload, and matching the last one would fire on every unrelated `name` in the file.

The request side also runs the other way. A frontend diff can stop sending a field that the route's
validation still requires. The request then fails validation for every user, and the diff that
caused it touched no PHP:

```text
  ! resources/js/Pages/Posts/Create.vue: no longer sends 'subtitle' to POST /posts, which App\Http\Requests\StorePostRequest::rules() still requires
```

**A finding, never a hazard.** A frontend edit does not move `risk`, so this lane does not either. It
runs on a changed `.ts`, `.tsx`, `.js`, `.jsx` or `.vue` file, not on a Blade view. It compares the
fields the file sends at base and at head, with the same send-shaped matching as above. It reads only
the routes the file still calls at head: a call the diff deleted sends nothing. The booted router names each route's own action. The action's form
request, through the type hint, and its own inline validation are the sites read.

A field counts as required when a missing value fails it: `required`, `present`, `accepted` or
`declined`, and no `sometimes`. A conditional rule (`required_if`, `present_with` and so on), an
`exclude`, `missing` or `prohibited` rule, and a rule object cannot be read that way,
and the lane stays silent on the field.

A `laravel-fluent-validation` chain is read as the rules it
compiles to, from a `rules()` or a `schema(FluentSchema $rules)` method, in the forms the boundary lane
reads ([Risk levels](08-risk-levels.md)). A field both methods declare stays silent. A chain that holds `accepted` or `declined` without `required()` or `present()` stays
silent, whatever else it holds: a missing field fails it when the request compiles its rules through
`HasFluentRules` and can pass it when the builder runs as a rule object.

It is also silent on a file whose head spreads into an
object literal (`{ ...form }`) or builds `new FormData(el)`,
and on a request that declares `prepareForValidation()` or `validationData()`. Each of those can supply
the field some other way. An inline `$request->merge([...])` before `validate()` can too, and the lane
does not see it.

The comparison is per file, not per call, and that has a cost in both directions:

- A field moved to another file in the same diff reports. So does a field dropped from the call to
  one route when another route the file calls requires it.
- The object-literal pattern also matches an argument list, an import list, a TS type literal and a
  Vue `{{ title }}` interpolation. Such a match at base can read as a dropped field; it reports only
  when a site requires that exact name. The same match at head can hide a real drop.
- A field that a `rules()` spread overrides is not seen, and two branch-specific `validate()` calls
  merge, so a field one branch does not require can report.
- The lane is silent where Laravel Brain draws no request edge: a form request in the controller's
  namespace with no `use` statement, a request whose `rules()` is inherited, a legacy string action,
  and a route the router has but the route files do not declare. A removal-only hunk whose head cannot
  be read reads as a deleted file and is silent too.

The `ignore` entries are the request lane's, so one entry silences both directions for that field:
`App\Http\Requests\StorePostRequest::subtitle`, `App\Http\Controllers\PostController::store::subtitle`
for inline validation, or a whole request or action member. Inline validation is keyed on the class
that declares the method, so an inherited action takes its parent's member. `--no-payload-parity` turns this lane off
with the rest of the family. Under a named `--head` the frontend side is read at that commit and the
validation side from today's code, the same split the graph already has.

## Sibling-read parity

A changed method that reads a nullable column raw, where the code that was already beside it resolves
the same value through a fallback:

```
app/Actions/CreateTask.php: App\Actions\CreateTask::handle reads Order->external_id (bare);
App\Models\Order::resolvedExternalId reads it (fallback). Nullable per its docblock. Check whether this read
needs the same handling.
```

This is the defect nothing else here can see. The value is simply absent at runtime: nothing throws,
no test fails, and the diff is internally consistent, so reach says nothing and no guard was removed.

**A finding, never a hazard.** It never reaches `risk`, `--fail-on` or `affected-tests`. The finding
names BOTH reads and claims nothing more. The sibling may be the one that is wrong, and a
`=== null` in the changed code is reported as a null-test rather than as "no fallback", because those
are different observations. One soft sibling is enough to report: the finding names one comparison,
never a convention.

What it compares:

- **the changed side**: every read in a method the diff touched, in the head tree, where the
  receiver has a declared application class type. An untyped receiver, a union, a chained call and a
  vendor type record nothing. A write, an `unset()` and a by-reference argument are not reads.
- **the evidence side**: the same property read in a way that supplies or TOLERATES an absent value,
  in the BASE tree. One rule decides which reads count: does the code treat an absent value the same
  as an empty one, or detect `null` specifically while an empty string walks past? `??`, `?:`, `??=`,
  `filled()`, `blank()`, `empty()`, `== null`, and any truthiness test (`! $x`, an `if`, a loop
  condition, `&&`, a `(bool)` cast) tolerate, and count. `=== null`, `is_null()`, `isset()` and a
  nullsafe `?->` detect, and do not — an empty string passes all four, which is the mismatch this lane
  reports. The sources are: the receiver's own declaring class, plus files in
  directories the diff touched. A fallback the same change introduces is not evidence about the code
  that was already there.

Only a nullable SCALAR property is compared, proved from the head version of the declaring class: a `?string` declaration,
or an `@property string|null` line. It is not restricted to Eloquent models.

In practice the two sources split by where the property lives: a model's columns are described by a generated docblock,
while a data object's promoted properties carry real declared types. That restriction was measured: read literally, a
generated docblock marks relations, cast objects, primary keys and timestamps nullable too, and those were two thirds of the
findings and none of the defect class. `id`, `created_at`, `updated_at` and `deleted_at` are never reported.

The finding names which source proved nullability, and the two are not equal evidence. A `?string`
declaration is an author saying the value can be absent. A generated `@property string|null` describes
the column loosely and can be WIDER than the column itself: a `NOT NULL` column documented `|null` is
common, and a finding resting on one is about a value the database will not let be absent. Read the
source it names before acting on it.

Silence is the common case, and it is not a claim of correctness. Where either side cannot be read in
full, the lane says nothing rather than guessing.

Disable it with `richter.sibling_read_parity.enabled`, or silence one pair with
`'App\Models\Order::external_id'` (or a whole type, `'App\Models\Order'`) in
`richter.sibling_read_parity.ignore`.

## Middleware group membership

Route middleware is resolved by alias and never by group. `->middleware('auth')` reaches the graph as `middleware::auth` and Richter rewrites that onto the FQCN, so an aliased middleware is connected to the routes it guards. `->middleware('api')` reaches it as a bare `middleware::api` node, and the classes inside that group are connected to nothing.

The group is not expanded into edges: mapping a global group onto every route would make each of its members report every route in the app as an entry point. But the middleware still self-lists as an entry point (it lives under `\Http\Middleware\`), so without help the report reads "one entry point: the middleware itself" for a change that runs on every route in the group. The entry point is right and the size is not, so this note supplies the size:

```text
  ! App\Http\Middleware\EnsureTenant runs in middleware group 'api', which guards 142 routes; group membership is not drawn as edges, so those routes are not in the reach above
```

The count comes from the application's registered route table, because the graph cannot answer it: a `route:: → middleware::<group>` edge exists only where a route file applies the group in its own `->middleware('web')` call, and a provider that loops over route files and groups them there, the shape Laravel's own `RouteServiceProvider` ships, draws no such edge for any of them. The graph's subset can be an order of magnitude short of the real figure.

Routes are what is counted, so a controller-level attachment of the same group does not inflate it, and a run pointed at a checkout other than the running application falls back to the graph's subset, which under-counts for exactly that reason. Membership comes from the same group reader the [group hazard](08-risk-levels.md#hazards) uses. A `bootstrap/app.php` that calls `withMiddleware` is read alone, because Laravel 11+ then ignores the app's own Kernel. Otherwise the `$middlewareGroups` of a legacy `app/Http/Kernel.php` is read.

In `bootstrap/app.php` the reader takes `group('name', [...])`, `web(...)` and `api(...)`, and `appendToGroup`, `prependToGroup`, `removeFromGroup` and `replaceInGroup`, and applies them in the order Laravel applies them, not the order the file writes them. A member written as an alias resolves through the same alias map, and parameters are cut first (`tenant:strict` is one alias with an argument).

Nesting is followed: a group may list another group by name and Laravel expands it, so a member of the inner group is also attributed to every group that includes it, and its routes count too. A name that is both a group and an alias is skipped rather than resolved one way (the wrong choice would point the note at the wrong routes), and cycles terminate on a seen-set.

The note is left out whenever the size cannot be vouched for: a group no route references, a middleware in no group, or a Kernel or `bootstrap/app.php` that does not parse.

Letting a group's routes count toward reach would raise the risk level of every middleware edit in every app at once, which needs its own evidence rather than arriving as a side effect of an annotation. A guard removed from the group is a different question, answered separately and by comparison rather than by counting: see [route files and middleware groups](08-risk-levels.md#hazards).
