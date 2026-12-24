<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/** Git reports a renamed file under its new path only. What still names the old path lost its file. */
final class RenamedFileSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string TEST = 'tests/Feature/OrderTest.php';

    /** @return Iterator<string, array{string, string, string, string, list<string>}> [old path, new path, source, line of the test, vetoed files] */
    public static function renames(): Iterator
    {
        $config = "<?php\nreturn [\n    'limit' => 10,\n];\n";
        $seeder = "<?php\nnamespace Database\\Seeders;\n\nclass PostSeeder\n{\n}\n";
        $helper = "<?php\n\nfunction order(): int\n{\n    return 1;\n}\n";

        yield 'a file outside the app' => ['stubs/order.txt', 'templates/order.txt', "1\n", "file_get_contents(base_path('stubs/order.txt'));", []];
        yield 'a config file that leaves its directory' => ['config/shop.php', 'docs/shop.php', $config, "config('shop.limit');", []];
        yield 'a config file that stays in its directory' => ['config/shop.php', 'config/store.php', $config, "config('store.limit');", []];
        yield 'a seeder' => ['database/seeders/PostSeeder.php', 'database/seeders/ItemSeeder.php', $seeder, '$this->seed(PostSeeder::class);', []];
        yield 'a factory that stays in its directory' => ['database/factories/OldFactory.php', 'database/factories/PostFactory.php', "<?php\nnamespace Database\\Factories;\n\nfinal class PostFactory extends \\Illuminate\\Database\\Eloquent\\Factories\\Factory\n{\n    protected \$model = \\App\\Models\\Post::class;\n}\n", '\\App\\Models\\Post::factory();', []];
        yield 'a config file that Laravel no longer loads' => ['config/shop.php', 'config/shop.php.bak', $config, "config('shop.limit');", ['config/shop.php.bak']];
        yield 'a support file that leaves the tests' => ['tests/Support/orders.php', 'docs/orders.php', $helper, 'order();', ['tests/Support/orders.php']];
        yield 'the configuration of the test runner' => ['phpunit.xml', 'docs/phpunit.xml', "<phpunit/>\n", '1;', ['phpunit.xml']];
    }

    /** @param  list<string>  $vetoed */
    #[Test]
    #[DataProvider('renames')]
    public function a_test_that_names_the_old_path_is_selected(string $old, string $new, string $source, string $line, array $vetoed): void
    {
        $this->write(self::TEST, "<?php\nit('orders', function () {\n    {$line}\n});\n");
        $this->write($new, $source);
        $this->fakeDiff([$old => $source], "diff --git a/{$old} b/{$new}\nsimilarity index 100%\nrename from {$old}\nrename to {$new}\n");

        $this->assertSame($vetoed === []
            ? ['exit' => 0, 'tests' => [self::TEST], 'reasons' => []]
            : ['exit' => 2, 'tests' => str_starts_with($old, 'config/') ? [self::TEST] : [], 'reasons' => ['changed file(s) no analysis reads can change test results: ' . implode(', ', $vetoed)]], $this->select());
    }

    #[Test]
    public function a_copied_file_is_not_a_deleted_one(): void
    {
        $this->write('phpunit.xml', "<phpunit/>\n");
        $this->write('docs/phpunit.xml', "<phpunit />\n");
        $this->fakeDiff(['phpunit.xml' => "<phpunit/>\n"], "diff --git a/phpunit.xml b/docs/phpunit.xml\nsimilarity index 90%\ncopy from phpunit.xml\ncopy to docs/phpunit.xml\n--- a/phpunit.xml\n+++ b/docs/phpunit.xml\n@@ -1,1 +1,1 @@\n-<phpunit/>\n+<phpunit />\n");

        $this->assertSame(['exit' => 0, 'tests' => [], 'reasons' => []], $this->select());
    }
}
