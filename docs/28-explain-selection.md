# Why a test is selected

`--explain=<test path>` says why one test file is in the selection, or why it is not:

```text
$ php artisan richter:affected-tests --explain=tests/Feature/PostTest.php
tests/Feature/PostTest.php IS in the selection.
  - the diff changed this file
  - it references entry point route::PATCH::/api/posts/{post}
  - it imports App\Services\PostPublisher (a caller of the change)
```

It prints every reason, so you can judge the weakest one. The note after a class says whether the class changed, calls the change, extends a class that does, queries through a builder or collection that does, or has a relation with a pivot class that does.

The exit code stays that of the selection. When the selection is not determinable, the answer says that the list is a floor, and repeats the reasons.

## A test that is not selected

| The line says | Meaning |
|---|---|
| `a configured tests.unrunnable_paths glob excludes it` | Your config says that [the runner cannot execute it](29-tune-selection.md#tests-the-runner-cannot-execute) |
| `only conventionally-named *Test.php files …` | The file is a helper or a fixture, not a test |
| `the changed file … would select it, but withdraws the selection` | A changed file leads to the test, and to something richter cannot follow. The next lines name it: a file, a service provider that every test runs, or a config key that nothing reads |
| `it imports or builds … but uses no member that reaches the change` | The test imports the class and [uses no member that matters](24-selection-rules.md#tests-that-import-a-class). The line names those members |
| `no axis matched it` | Richter sees no link. The line counts the entry points, classes and methods it looked at |

There is no other answer, because richter does not guess. A path that does not exist gets one of these answers too.

For example, a config file names the same fixture as the test:

```text
tests/Feature/PriceTest.php is NOT in the selection.
  - the changed file tests/Fixtures/prices/basic.json would select it, but withdraws the selection:
    config/pricing.php names it, and the analysis cannot place that file
```

## As JSON

Add `--json` for the same answer as one document. A key that does not apply is absent, never null.

| Key | Value |
|---|---|
| `test`, `selected`, `determinable` | The path, whether it is selected, and whether the selection is determinable |
| `reasons` | Why it is selected, as `{axis, node?, class?, origin?, file?, via?}` |
| `notSelected` | The answer, in the order of the table above: `excluded`, `not-a-test-file`, `withheld`, `import-not-used` or `no-axis-matched` |
| `excludedBy`, `withheld`, `unusedImports` | The detail: the glob, the files that withdraw the selection, or the classes with the members the test does not use |
| `entryPointsConsidered`, `classesConsidered`, `methodsConsidered` | The counts behind `no axis matched it` |

`--explain` does not combine with `--plain`, because that output goes straight to the test runner.
