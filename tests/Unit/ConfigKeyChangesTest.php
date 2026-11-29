<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SanderMuller\Richter\Analysis\ConfigKeyChanges;

final class ConfigKeyChangesTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function mentions(): iterable
    {
        yield 'the key' => ["config('shop.ops.max_seconds')", true];
        yield 'the key through a typed getter' => ["config()->integer('shop.ops.max_seconds')", true];
        yield 'the key set by a test' => ["config(['shop.ops.max_seconds' => 5])", true];
        yield 'a key above it' => ["config('shop.ops')", true];
        yield 'a key under it' => ["config('shop.ops.max_seconds.soft')", true];
        yield 'a concatenation after a key above it' => ["config('shop.ops.' . \$name)", true];
        yield 'an interpolation after a key above it' => ['config("shop.ops.{$name}")', true];
        yield 'a format string' => ["config(sprintf('shop.%s', \$name))", true];
        yield 'a concatenation inside the key name' => ["config('shop.ops.max_' . \$unit)", true];
        yield 'an interpolation inside the key name' => ['config("shop.ops.max_{$unit}")', true];
        yield 'a concatenation after a bracket' => ["config(('shop.ops.max') . '_seconds')", true];
        yield 'a concatenation after a comment' => ["config('shop.ops.max' /* unit */ . '_seconds')", true];
        yield 'the key after a long run of comments' => ["\$x = foo('shop.'" . str_repeat(' /* a */', 24) . ");\nreturn config('shop.ops.max_seconds');", true];
        yield 'a start that ends a statement' => ["\$key = 'shop.ops.max';", true];
        yield 'a prefix kept in a variable' => ["\$prefix = 'shop.ops.';", true];
        yield 'a start kept in a variable' => ["\$prefix = 'shop.ops.max_';", true];
        yield 'the whole file through a call' => ["config('shop')", true];
        yield 'the whole file through the repository' => ["config()->array('shop')", true];
        yield 'another key of the file' => ["config(['shop.ledger.disk' => 'fake'])", false];
        yield 'a sibling key' => ["config('shop.ops.min_seconds')", false];
        yield 'a sibling that shares the start of the name' => ["config('shop.ops.max_rows')", false];
        yield 'a whole key that is only the start of the name' => ["config('shop.ops.max')", false];
        yield 'a whole key that extends the name' => ["config('shop.ops.max_seconds_old')", false];
        yield 'the file name as an array key' => ["['shop' => true]", false];
    }

    #[Test]
    #[DataProvider('mentions')]
    public function the_pattern_finds_what_can_read_the_changed_key(string $source, bool $reads): void
    {
        $this->assertSame($reads, preg_match(ConfigKeyChanges::pattern('shop', 'ops.max_seconds'), $source) === 1);
    }

    #[Test]
    public function a_changed_value_names_its_dotted_key(): void
    {
        $this->assertSame(['ops.max_seconds'], ConfigKeyChanges::between(
            "<?php\nreturn ['ops' => ['max_seconds' => env('X', 300), 'hosts' => ['a', 'b']], 'name' => 'x'];",
            "<?php\nreturn ['ops' => ['max_seconds' => env('X', 301), 'hosts' => ['a', 'b']], 'name' => 'x'];",
        ));
    }

    #[Test]
    public function the_own_variables_of_a_closure_or_arrow_function_keep_the_keys(): void
    {
        $this->assertSame(['a'], ConfigKeyChanges::between(
            "<?php\nreturn ['a' => 2, 'c' => array_map(fn (\$x) => \$x->id, []), 'd' => function (\$m) { return \$m->name(); }];",
            "<?php\nreturn ['a' => 3, 'c' => array_map(fn (\$x) => \$x->id, []), 'd' => function (\$m) { return \$m->name(); }];",
        ));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function plainVariables(): iterable
    {
        $flag = "\$isLive = env('APP_ENV') === 'production';\n";

        yield 'a flag passed to env' => ["{$flag}return ['a' => 1, 'b' => env('B', \$isLive ? 'x' : 'y')];", "{$flag}return ['a' => 2, 'b' => env('B', \$isLive ? 'x' : 'y')];", ['a']];
        yield 'a flag read in a value' => ["{$flag}return ['a' => 1, 'b' => \$isLive ? 'x' : 'y'];", "{$flag}return ['a' => 1, 'b' => \$isLive ? 'x' : 'z'];", ['b']];
        yield 'a list built in a condition' => [
            "\$channels = ['daily'];\nif (env('ALERTS')) {\n    \$channels[] = 'alerts';\n}\nreturn ['a' => 1, 'stack' => ['channels' => \$channels]];",
            "\$channels = ['daily'];\nif (env('ALERTS')) {\n    \$channels[] = 'alerts';\n}\nreturn ['a' => 2, 'stack' => ['channels' => \$channels]];",
            ['a'],
        ];
        yield 'a string built from other values' => [
            "\$host = env('APP_HOST', 'example.test');\n\$login = \"https://{\$host}/login\";\nreturn ['a' => 1, 'login' => \$login];",
            "\$host = env('APP_HOST', 'example.test');\n\$login = \"https://{\$host}/login\";\nreturn ['a' => 2, 'login' => \$login];",
            ['a'],
        ];
        yield 'a value assigned in a condition' => [
            "if (! \$url = env('API_URL')) {\n    \$url = match (env('APP_ENV')) { 'production' => 'https://a.test', default => 'https://b.test' };\n}\nreturn ['a' => 1, 'url' => \$url];",
            "if (! \$url = env('API_URL')) {\n    \$url = match (env('APP_ENV')) { 'production' => 'https://a.test', default => 'https://b.test' };\n}\nreturn ['a' => 2, 'url' => \$url];",
            ['a'],
        ];
        yield 'a constant of PHP' => [
            "\$eol = PHP_EOL;\nreturn ['a' => 1, 'b' => \$eol];",
            "\$eol = PHP_EOL;\nreturn ['a' => 2, 'b' => \$eol];",
            ['a'],
        ];
        yield 'an internal function with a plain result' => [
            "\$live = in_array(env('APP_ENV'), ['production', 'staging'], true);\nreturn ['a' => 1, 'b' => \$live];",
            "\$live = in_array(env('APP_ENV'), ['production', 'staging'], true);\nreturn ['a' => 2, 'b' => \$live];",
            ['a'],
        ];
    }

    /** @param  list<string>  $changed */
    #[Test]
    #[DataProvider('plainVariables')]
    public function a_variable_that_holds_a_plain_value_keeps_the_keys(string $base, string $head, array $changed): void
    {
        $this->assertSame($changed, ConfigKeyChanges::between("<?php\n{$base}", "<?php\n{$head}"));
    }

    #[Test]
    public function a_list_is_one_value(): void
    {
        $this->assertSame(['ops.hosts'], ConfigKeyChanges::between(
            "<?php\nreturn ['ops' => ['hosts' => ['a', 'b']]];",
            "<?php\nreturn ['ops' => ['hosts' => ['a', 'c']]];",
        ));
    }

    #[Test]
    public function an_added_or_removed_key_is_changed(): void
    {
        $this->assertSame(['old', 'ops.new.b'], ConfigKeyChanges::between(
            "<?php\nreturn ['ops' => ['a' => 1], 'old' => 2];",
            "<?php\nreturn ['ops' => ['a' => 1, 'new' => ['b' => 3]]];",
        ));
    }

    #[Test]
    public function an_array_with_a_dotted_key_is_one_value(): void
    {
        // `config('shop.labels.a')` walks `labels` then `a`, so it never reaches `'a.b'`.
        $this->assertSame(['labels'], ConfigKeyChanges::between(
            "<?php\nreturn ['labels' => ['a.b' => 'x', 'c' => 'y'], 'ops' => ['max' => 1]];",
            "<?php\nreturn ['labels' => ['a.b' => 'z', 'c' => 'y'], 'ops' => ['max' => 1]];",
        ));
    }

    #[Test]
    public function an_array_keyed_by_whole_numbers_is_one_value(): void
    {
        $this->assertSame(['codes'], ConfigKeyChanges::between(
            "<?php\nreturn ['codes' => ['200' => 'ok', '404' => 'missing']];",
            "<?php\nreturn ['codes' => ['200' => 'ok', '404' => 'gone']];",
        ));
    }

    #[Test]
    public function comments_and_layout_change_no_key(): void
    {
        $this->assertSame([], ConfigKeyChanges::between(
            "<?php\nreturn ['a' => 1];",
            "<?php\n\n// The limit.\nreturn [\n    'a' => 1,\n];\n",
        ));
    }

    #[Test]
    public function a_comment_inside_a_list_or_after_the_return_changes_no_key(): void
    {
        $this->assertSame([], ConfigKeyChanges::between(
            "<?php\nreturn ['hosts' => ['a', 'b']];",
            "<?php\nreturn ['hosts' => [\n    // the primary\n    'a',\n    'b',\n]];\n// end\n",
        ));
    }

    #[Test]
    public function keys_in_another_order_change_the_array_that_holds_them(): void
    {
        $this->assertSame(['ops'], ConfigKeyChanges::between(
            "<?php\nreturn ['ops' => ['a' => 1, 'b' => 2]];",
            "<?php\nreturn ['ops' => ['b' => 2, 'a' => 1]];",
        ));
    }

    /** @return iterable<string, array{string|null, string|null}> */
    public static function unknown(): iterable
    {
        yield 'no base' => [null, "<?php\nreturn ['a' => 1];"];
        yield 'no head' => ["<?php\nreturn ['a' => 1];", null];
        yield 'a source that does not parse' => ["<?php\nreturn ['a' => 1];", "<?php\nreturn ['a' => ;"];
        yield 'a changed statement beside the return' => ["<?php\n\$v = 1;\nreturn ['a' => \$v];", "<?php\n\$v = 2;\nreturn ['a' => \$v];"];
        yield 'a changed import' => ["<?php\nuse A\\Driver;\nreturn ['a' => Driver::class];", "<?php\nuse B\\Driver;\nreturn ['a' => Driver::class];"];
        yield 'a return that is not an array' => ["<?php\nreturn array_merge(['a' => 1]);", "<?php\nreturn array_merge(['a' => 2]);"];
        yield 'a dotted key of the file itself' => ["<?php\nreturn ['a.b' => 1];", "<?php\nreturn ['a.b' => 2];"];
        yield 'a repeated key' => ["<?php\nreturn ['a' => 1, 'a' => 2];", "<?php\nreturn ['a' => 1, 'a' => 3];"];
        yield 'a spread beside string keys' => ["<?php\nreturn ['a' => 1, ...\$more];", "<?php\nreturn ['a' => 2, ...\$more];"];
        yield 'an assignment inside the array' => ["<?php\nreturn ['seed' => (\$limit = 10), 'limit' => \$limit];", "<?php\nreturn ['seed' => (\$limit = 20), 'limit' => \$limit];"];
        yield 'a statement after the return' => ["<?php\nreturn ['limit' => \$limit];\n\$limit = 10;", "<?php\n\$limit = 10;\nreturn ['limit' => \$limit];"];
        yield 'a whole number as a key of the file' => ["<?php\nreturn ['200' => 1];", "<?php\nreturn ['200' => 2];"];
        yield 'too long a key' => ["<?php\nreturn ['" . str_repeat('a', 61) . "' => 1];", "<?php\nreturn ['" . str_repeat('a', 61) . "' => 2];"];
        yield 'an increment inside the array' => ["<?php\n\$n = 0;\nreturn ['a' => 1, 'b' => \$n];", "<?php\n\$n = 0;\nreturn ['a' => ++\$n, 'b' => \$n];"];
        yield 'a line number before the return' => ["<?php\n\$line = __LINE__;\nreturn ['line' => \$line];", "<?php\n\n\$line = __LINE__;\nreturn ['line' => \$line];"];
        yield 'a variable passed to a call' => ["<?php\nreturn ['a' => preg_match('/x(.)/', 'xy', \$m), 'b' => \$m[1] ?? null];", "<?php\nreturn ['a' => preg_match('/x(.)./', 'xyz', \$m), 'b' => \$m[1] ?? null];"];
        yield 'a variable inside an array passed to a call' => ["<?php\n\$l = ['i' => [1, 2, 3]];\nreturn ['a' => array_pop(\$l['i']), 'b' => \$l['i']];", "<?php\n\$l = ['i' => [1, 2, 3]];\nreturn ['a' => array_shift(\$l['i']), 'b' => \$l['i']];"];
        yield 'a method call on a variable' => ["<?php\n\$c = new ArrayObject();\nreturn ['a' => \$c->append(1), 'b' => \$c->count()];", "<?php\n\$c = new ArrayObject();\nreturn ['a' => \$c->append(2) ?? \$c->append(3), 'b' => \$c->count()];"];
        yield 'a closure that captures a variable' => ["<?php\nreturn ['a' => (function () use (&\$n) { foreach ([1] as \$n) {} return 1; })(), 'b' => \$n];", "<?php\nreturn ['a' => (function () use (&\$n) { foreach ([5] as \$n) {} return 1; })(), 'b' => \$n];"];
        yield 'a variable spread twice' => ["<?php\n\$it = new NoRewindIterator(new ArrayIterator([1, 2]));\nreturn ['a' => [...\$it], 'b' => [...\$it]];", "<?php\n\$it = new NoRewindIterator(new ArrayIterator([1, 2]));\nreturn ['a' => [], 'b' => [...\$it]];"];
        yield 'a variable read as a string' => ["<?php\n\$o = new App\\Counter();\nreturn ['a' => \"{\$o}\", 'b' => \"{\$o}\"];", "<?php\n\$o = new App\\Counter();\nreturn ['a' => 'x', 'b' => \"{\$o}\"];"];
        yield 'a constant defined inside the array' => ["<?php\nreturn ['a' => define('LIMIT', 1), 'b' => LIMIT];", "<?php\nreturn ['a' => define('LIMIT', 2), 'b' => LIMIT];"];
        yield 'the file read by its own path' => ["<?php\nreturn ['a' => 1, 'hash' => md5_file(__FILE__)];", "<?php\nreturn ['a' => 2, 'hash' => md5_file(__FILE__)];"];
        yield 'a variable the file never assigns' => ["<?php\nreturn ['a' => 1, 'b' => \$app->name];", "<?php\nreturn ['a' => 2, 'b' => \$app->name];"];
        yield 'a variable that holds an object a function returns' => ["<?php\n\$d = date_create('2020-01-01');\nreturn ['a' => date_modify(\$d, '+1 day'), 'b' => \$d];", "<?php\n\$d = date_create('2020-01-01');\nreturn ['a' => date_modify(\$d, '+2 days'), 'b' => \$d];"];
        yield 'an array a function returns, which can hold objects' => ["<?php\n\$d = array_map('date_create', ['2020-01-01']);\nreturn ['a' => date_modify(\$d[0], '+1 day'), 'b' => date_format(\$d[0], 'Y-m-d')];", "<?php\n\$d = array_map('date_create', ['2020-01-01']);\nreturn ['a' => date_modify(\$d[0], '+2 days'), 'b' => date_format(\$d[0], 'Y-m-d')];"];
        yield 'a constant the file defines' => ["<?php\ndefine('IT', new NoRewindIterator(new ArrayIterator([1, 2])));\n\$it = IT;\nreturn ['a' => iterator_to_array(\$it), 'b' => iterator_to_array(\$it)];", "<?php\ndefine('IT', new NoRewindIterator(new ArrayIterator([1, 2])));\n\$it = IT;\nreturn ['a' => 0, 'b' => iterator_to_array(\$it)];"];
        yield 'a variable copied from one the file never assigns' => ["<?php\n\$x = \$app;\nreturn ['a' => 1, 'b' => \$x];", "<?php\n\$x = \$app;\nreturn ['a' => 2, 'b' => \$x];"];
        yield 'a variable from a function of the application' => ["<?php\n\$s = app_settings();\nreturn ['a' => 1, 'b' => \$s];", "<?php\n\$s = app_settings();\nreturn ['a' => 2, 'b' => \$s];"];
        yield 'a variable written by a loop' => ["<?php\nforeach (['x'] as \$k) {\n    \$m[] = \$k;\n}\nreturn ['a' => 1, 'b' => \$m];", "<?php\nforeach (['x'] as \$k) {\n    \$m[] = \$k;\n}\nreturn ['a' => 2, 'b' => \$m];"];
        yield 'a plain variable passed by reference' => ["<?php\n\$l = [1, 2, 3];\nreturn ['a' => array_pop(\$l), 'b' => \$l];", "<?php\n\$l = [1, 2, 3];\nreturn ['a' => array_shift(\$l), 'b' => \$l];"];
        yield 'a line number' => ["<?php\nreturn ['line' => __LINE__];", "<?php\n\nreturn ['line' => __LINE__];"];
        yield 'top-level keys in another order' => ["<?php\nreturn ['a' => 1, 'b' => 2];", "<?php\nreturn ['b' => 2, 'a' => 1];"];
    }

    #[Test]
    #[DataProvider('unknown')]
    public function what_cannot_be_compared_is_not_known(?string $base, ?string $head): void
    {
        $this->assertNull(ConfigKeyChanges::between($base, $head));
    }
}
