# Graph cache

Every command needs the code graph, and building it takes most of the run. So richter stores the graph on disk and uses it again while your code stays the same.

You do not have to clear it. Richter compares the content of every file that the build reads, your config and the package versions, and builds a new graph when one differs.

| You want to | Use |
|---|---|
| Skip the cache for one run | `--no-cache` |
| Turn it off | `cache.enabled` set to `false` |
| Store it in another place | `cache.directory`. The default is `storage/framework/cache/richter` |

## Baking an entry at deploy time

A server that uses richter, for example through [your own code](22-programmatic-use.md), should not build the graph during a request. Build it in the deploy:

```bash
php artisan richter:warm          # build the graph and store it
php artisan richter:warm --check  # is the stored graph still valid here?
```

```text
Built the code graph in 8.8s.
  fingerprint  6edb07f18e3d6fac36cc12a9671ab797
  nodes        94,318
  entry        /app/storage/framework/cache/richter/graph.json (10.4 MB)
```

Both exit non-zero on failure, and both take `--json`.

- **Set `cache.directory` to a path inside the deployed code.** Many hosts give each container an empty `storage/`.
- You can build the graph on one machine and copy the file to another.
- Run one `richter:warm` per deploy, not two at the same time.

### A stored graph that is never used

**The PHP version is part of the comparison, with its patch number.** When you build on PHP 8.5.8 and run on 8.5.9, every request builds the graph again, and no log says so. A difference in config does the same. Run `--check` on the server to see it:

```text
The cached entry does NOT match this tree — every run rebuilds.
  reason       inputs-changed
  differing non-file inputs: php (8.5.8 → 8.5.9)
```

`UNUSABLE` means that the file is damaged. Delete it.

### What a baked cache buys, and what it does not

A stored graph saves the build. Each call still reads and compares all input files, and loads the graph. That time grows with the size of your project. To measure it on your server:

```bash
time php artisan richter:warm --check
```

Do not put `--check` in a health check, because it does that work each time.

## Profiling a build

`richter:detect-changes --profile` prints how long each part of the build takes. It needs something to build, so add `--no-cache` when nothing changed.

## Scoped rebuilds

When you change controllers under `app/` and nothing else, and you add or delete no file, richter analyses only those controllers again and keeps the rest of the stored graph. The result is the same as a full build. In every other case it builds the whole graph.

`--profile` prints `no scoped rebuild: <reason>` when it did a full build. `no-change` means that the stored graph already matches your files.
