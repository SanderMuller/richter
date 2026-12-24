<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A changed config file reaches what names a key whose value changed. A base test case that a
 * directory binding applies to every test, and that sets other keys of the same file, reads none of
 * them, so it no longer withdraws the selection.
 */
final class ConfigKeySelectionTest extends TestCase
{
    use FakesGit;

    private const string CONFIG = 'config/shop.php';

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->write(self::CONFIG, $this->config(301));
        $this->write('tests/TestCase.php', "<?php\nnamespace Tests;\nabstract class TestCase\n{\n    protected function setUp(): void\n    {\n        config(['shop.ledger.disk' => 'fake']);\n    }\n}\n");
        $this->write('tests/Pest.php', "<?php\npest()->extend(Tests\\TestCase::class)->in('Feature');\n");
        $this->write('tests/Feature/HeartbeatTest.php', "<?php\nit('warns', function () {\n    config(['shop.ops.max_seconds' => 5]);\n});\n");
        $this->write('tests/Feature/LedgerTest.php', "<?php\nit('stores', fn () => expect(config('shop.ledger.disk'))->toBe('fake'));\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            File::delete(base_path($file));
        }

        parent::tearDown();
    }

    private function write(string $file, string $source): void
    {
        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = $file;
    }

    private function config(int $maxSeconds, string $comment = ''): string
    {
        return "<?php\n{$comment}return [\n    'ops' => [\n        'max_seconds' => env('SHOP_MAX_SECONDS', {$maxSeconds}),\n    ],\n    'ledger' => [\n        'disk' => 'local',\n    ],\n];\n";
    }

    /** The `--explain` answer for `$test`, as text, or as JSON with `--json`. */
    private function explainOutput(string $base, string $test, bool $json): string
    {
        $file = self::CONFIG;

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result($base),
            '*status*' => Process::result(''),
            '*diff*' => Process::result("diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -4,1 +4,1 @@\n-old\n+new\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--explain' => $test] + ($json ? ['--json' => true] : []));

        return Artisan::output();
    }

    /** @return array<string, mixed> */
    private function explain(string $base, string $test): array
    {
        $output = $this->explainOutput($base, $test, json: true);
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);

        /** @var array<string, mixed> $document */
        return $document;
    }

    /**
     * @param  string|null  $base  the config file at the base, or null when git cannot show it
     * @return array{exit: int, determinable: bool, tests: list<string>, unreadFiles: list<string>}
     */
    private function select(?string $base): array
    {
        $file = self::CONFIG;

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => $base === null ? Process::result(errorOutput: 'bad object', exitCode: 128) : Process::result($base),
            '*status*' => Process::result(''),
            '*diff*' => Process::result("diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -4,1 +4,1 @@\n-old\n+new\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true]);
        $output = Artisan::output();
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);
        $this->assertIsBool($document['determinable'] ?? null);
        $this->assertIsArray($document['tests'] ?? null);
        $this->assertIsArray($document['unreadFiles'] ?? null);

        return [
            'exit' => $exit,
            'determinable' => $document['determinable'],
            'tests' => array_values(array_filter($document['tests'], is_string(...))),
            'unreadFiles' => array_values(array_filter($document['unreadFiles'], is_string(...))),
        ];
    }

    #[Test]
    public function a_changed_key_selects_what_names_it_past_a_base_case_that_sets_another_key(): void
    {
        $result = $this->select($this->config(300));

        $this->assertSame(0, $result['exit']);
        $this->assertTrue($result['determinable']);
        $this->assertSame(['tests/Feature/HeartbeatTest.php'], $result['tests']);
    }

    #[Test]
    public function a_base_case_that_sets_the_changed_key_still_withdraws_the_selection(): void
    {
        $this->write('tests/TestCase.php', "<?php\nnamespace Tests;\nabstract class TestCase\n{\n    protected function setUp(): void\n    {\n        config(['shop.ops.max_seconds' => 1]);\n    }\n}\n");

        $result = $this->select($this->config(300));

        $this->assertFalse($result['determinable']);
        $this->assertSame([self::CONFIG], $result['unreadFiles']);
    }

    #[Test]
    public function a_changed_key_nothing_names_withdraws_the_selection(): void
    {
        $this->write('tests/Feature/HeartbeatTest.php', "<?php\nit('warns', fn () => expect(true)->toBeTrue());\n");

        $result = $this->select($this->config(300));

        $this->assertFalse($result['determinable']);
        $this->assertSame([self::CONFIG], $result['unreadFiles']);
    }

    #[Test]
    public function an_array_variable_named_config_does_not_name_a_config_file(): void
    {
        $this->write('tests/Feature/HeartbeatTest.php', "<?php\nit('parses', function () {\n    \$config = ['shop' => 1];\n    expect(\$config['shop'])->toBe(1);\n});\n");

        $this->assertSame([self::CONFIG], $this->select($this->config(300))['unreadFiles']);
    }

    #[Test]
    public function a_changed_key_that_only_comments_name_withdraws_the_selection(): void
    {
        $this->write('tests/Feature/HeartbeatTest.php', "<?php\n// Reads config('shop.ops.max_seconds').\nit('warns', fn () => expect(true)->toBeTrue());\n");
        $this->write('app/Support/OpsLimits.php', "<?php\nnamespace App\\Support;\n\nfinal class OpsLimits\n{\n    public function seconds(string \$group): mixed\n    {\n        // config('shop.ops.max_seconds')\n        return config(\$group . '.max_seconds');\n    }\n}\n");

        $this->assertSame([self::CONFIG], $this->select($this->config(300))['unreadFiles']);
        // Without a readable base the changed keys are not known, so a mention of any key counts.
        $this->write('tests/Feature/LedgerTest.php', "<?php\nit('stores', fn () => expect(true)->toBeTrue());\n");
        $this->write('tests/TestCase.php', "<?php\nnamespace Tests;\nabstract class TestCase\n{\n}\n");
        $this->assertSame([self::CONFIG], $this->select(null)['unreadFiles']);
    }

    #[Test]
    public function a_file_that_names_the_changed_key_only_in_a_comment_stays_in_the_selection(): void
    {
        // Each reads the key through a computed one, which nothing sees.
        $this->write('tests/Unit/ComputedTest.php', "<?php\n// Reads config('shop.ops.max_seconds').\nit('warns', fn () => config(implode('.', ['shop', 'ops', 'max_seconds'])));\n");
        $this->write('app/Support/OpsLimits.php', "<?php\nnamespace App\\Support;\n\nfinal class OpsLimits\n{\n    public function seconds(): mixed\n    {\n        // config('shop.ops.max_seconds')\n        return config(implode('.', ['shop', 'ops', 'max_seconds']));\n    }\n}\n");
        $this->write('tests/Unit/OpsLimitsTest.php', "<?php\nuse App\\Support\\OpsLimits;\n\nit('limits', fn () => new OpsLimits()->seconds());\n");

        $result = $this->select($this->config(300));

        $this->assertSame(0, $result['exit']);
        $this->assertEqualsCanonicalizing(['tests/Feature/HeartbeatTest.php', 'tests/Unit/ComputedTest.php', 'tests/Unit/OpsLimitsTest.php'], $result['tests']);
    }

    #[Test]
    public function a_diff_that_changes_no_value_selects_nothing(): void
    {
        $this->write(self::CONFIG, $this->config(300, "// The ops limits.\n"));

        $result = $this->select($this->config(300));

        $this->assertSame(0, $result['exit']);
        $this->assertTrue($result['determinable']);
        $this->assertSame([], $result['tests']);
    }

    #[Test]
    public function a_base_git_cannot_show_reads_the_whole_file_as_changed(): void
    {
        $result = $this->select(null);

        $this->assertFalse($result['determinable']);
        $this->assertSame([self::CONFIG], $result['unreadFiles']);
    }

    #[Test]
    public function a_statement_beside_the_return_reads_the_whole_file_as_changed(): void
    {
        $this->write(self::CONFIG, "<?php\n\$limit = 301;\n" . substr($this->config(300), 6));

        $result = $this->select("<?php\n\$limit = 300;\n" . substr($this->config(300), 6));

        $this->assertFalse($result['determinable']);
        $this->assertSame([self::CONFIG], $result['unreadFiles']);
    }

    #[Test]
    public function a_changed_key_nothing_names_explains_the_tests_the_other_keys_select(): void
    {
        // The head adds `ops.min_seconds`, which nothing names, beside the changed `ops.max_seconds`.
        $this->write(self::CONFIG, str_replace("'max_seconds' => env('SHOP_MAX_SECONDS', 301),", "'max_seconds' => env('SHOP_MAX_SECONDS', 301),\n        'min_seconds' => 5,", $this->config(301)));

        $this->assertFalse($this->select($this->config(300))['determinable']);

        $explanation = $this->explain($this->config(300), 'tests/Feature/HeartbeatTest.php');

        $this->assertSame('withheld', $explanation['notSelected'] ?? null);
        $this->assertSame([[
            'file' => self::CONFIG,
            'via' => 'config',
            'blockers' => [['file' => 'shop.ops.min_seconds', 'cause' => 'key']],
        ]], $explanation['withheld'] ?? null);
        $this->assertStringContainsString(
            'nothing names the changed key shop.ops.min_seconds, so its readers cannot be listed',
            $this->explainOutput($this->config(300), 'tests/Feature/HeartbeatTest.php', json: false),
        );
    }
}
