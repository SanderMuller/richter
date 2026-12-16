# Frontend changes

A changed Vue or React file calls routes, but nothing in PHP says which. Richter can read those calls, so the report lists the routes that the file uses, and [`richter:affected-tests`](12-affected-tests.md) selects their tests.

It is off by default. Name your frontend directories in `config/richter.php`:

```php
'frontend' => [
    'roots' => ['resources/js'],
],
```

A frontend change does not raise the risk level, because the backend stays the same.

## What counts as a call to a route

| In a changed `.ts`, `.tsx`, `.js`, `.jsx` or `.vue` file | Example |
|---|---|
| A [Wayfinder](https://github.com/laravel/wayfinder) import | `import { show } from '@/actions/App/Http/Controllers/PostController'` |
| A [Ziggy](https://github.com/tighten/ziggy) call | `route('posts.show')` |
| A URL in an HTTP call | `axios.post('/posts')`, `` fetch(`/posts/${id}`) `` |

The URL must be the first argument of a known function: `fetch`, `axios`, `useFetch`, `$http`, `$` from jQuery, and `page` or `cy` in browser tests. Add your own HTTP client to `frontend.http_callees`:

```php
'frontend' => [
    'roots' => ['resources/js'],
    'http_callees' => ['myHttpClient'],
],
```

Inline scripts in a changed Blade view are read too, also without `roots`.

## What richter misses

- A URL that is first put in a variable: `const URL = '/posts'; fetch(URL)`.
- A URL in an options object: `axios({ url: '/posts' })`.
- A URL as the second argument: `request('GET', '/posts')`.
- A `route()` name that does not exist in your application.

When a file uses `route()` with a name that richter cannot read, or a Wayfinder import that matches no controller, the file reads `UNRESOLVED`. `richter:affected-tests` then asks for the full suite.

Generated Wayfinder and Ziggy files and `.d.ts` files are skipped. [Configuration](17-configuration.md#frontend) has the keys.

## Frontend tests

Richter also lists the frontend tests (`*.test.*`, `*.spec.*` and `*.cy.*`) that name a reached route, in `frontendTests` of the JSON output. Your JavaScript runner has to run them.

## Inertia pages

When a changed PHP method renders an Inertia page, the report names the page file under `Findings`. This works without `roots`. "No page file found" usually means that the page was renamed or deleted.
