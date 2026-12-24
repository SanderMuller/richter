<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\FakesGit;
use SanderMuller\Richter\Tests\Support\SplitConsoleOutput;
use SanderMuller\Richter\Tests\TestCase;

/**
 * `richter:affected-tests` on a diff that holds no file an analysis lane reads. That path returns
 * before the graph is built, and it is where a config-only or support-only diff used to come back
 * as a determined selection of nothing.
 */
final class UnreadFileSelectionTest extends TestCase
{
    use FakesGit;

    /** @var list<string> */
    private array $written = [];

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

    /**
     * @param  list<string>  $files  changed paths
     * @param  list<string>  $deleted  deleted paths
     */
    private function fakeDiffOf(array $files, array $deleted = []): void
    {
        $diff = '';

        foreach ($files as $file) {
            $diff .= "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -1,1 +1,1 @@\n-old\n+new\n";
        }

        foreach ($deleted as $file) {
            $diff .= "diff --git a/{$file} b/{$file}\ndeleted file mode 100644\n--- a/{$file}\n+++ /dev/null\n@@ -1,1 +0,0 @@\n-gone\n";
        }

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128),
            '*diff*' => Process::result($diff),
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{exit: int, document: array{determinable: bool, reasons: list<string>, tests: list<string>, testsExcluded: int, unreadFiles: list<string>}}
     */
    private function select(array $options = []): array
    {
        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true] + $options);
        $output = Artisan::output();
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);
        $this->assertIsBool($document['determinable'] ?? null);
        $this->assertIsInt($document['testsExcluded'] ?? null);

        return ['exit' => $exit, 'document' => [
            'determinable' => $document['determinable'],
            'reasons' => $this->strings($document['reasons'] ?? null),
            'tests' => $this->strings($document['tests'] ?? null),
            'testsExcluded' => $document['testsExcluded'],
            'unreadFiles' => $this->strings($document['unreadFiles'] ?? null),
        ]];
    }

    /** @return list<string> */
    private function strings(mixed $value): array
    {
        $this->assertIsArray($value);

        return array_values(array_filter($value, is_string(...)));
    }

    #[Test]
    public function a_change_to_only_richters_own_config_file_is_a_determined_empty_selection(): void
    {
        $this->write('config/richter.php', "<?php\nreturn ['tests' => ['subprocess_scripts' => ['tests/Support/child.php']]];\n");
        $this->fakeDiffOf(['config/richter.php']);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertTrue($result['document']['determinable']);
        $this->assertSame([], $result['document']['tests']);
        $this->assertSame([], $result['document']['unreadFiles']);
    }

    #[Test]
    public function a_diff_of_only_inert_files_is_a_determined_empty_selection(): void
    {
        $this->fakeDiffOf(['README.md', '.github/workflows/tests.yml', 'phpstan-baseline.neon']);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertTrue($result['document']['determinable']);
        $this->assertSame([], $result['document']['tests']);
    }

    #[Test]
    public function a_diff_of_only_a_config_file_is_not_determinable_and_names_the_file(): void
    {
        $this->fakeDiffOf(['config/services.php']);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertFalse($result['document']['determinable']);
        $this->assertSame(['changed file(s) no analysis reads can change test results: config/services.php'], $result['document']['reasons']);
        $this->assertSame(['config/services.php'], $result['document']['unreadFiles']);
    }

    /**
     * Helpers move out of a test file that another test loaded into a new support file. Both tests
     * lose an include, so the selection is withdrawn, and the reason says what each one lost.
     */
    #[Test]
    public function a_test_that_lost_an_include_names_the_include_in_the_reason(): void
    {
        $helper = "function orderTotal(): int { return 3; }\n";
        $sources = [
            // file => [base, head]; a null base is a new file
            'tests/Feature/OrderTest.php' => ["<?php\nrequire_once __DIR__ . '/../Support/MoneySupport.php';\n{$helper}it('totals', fn () => expect(orderTotal())->toBe(3));\n", "<?php\nrequire_once __DIR__ . '/../Support/OrderSupport.php';\nit('totals', fn () => expect(orderTotal())->toBe(3));\n"],
            'tests/Feature/InvoiceTest.php' => ["<?php\nrequire_once __DIR__ . '/OrderTest.php';\nit('bills', fn () => expect(orderTotal())->toBe(3));\n", "<?php\nrequire_once __DIR__ . '/../Support/OrderSupport.php';\nit('bills', fn () => expect(orderTotal())->toBe(3));\n"],
            'tests/Support/OrderSupport.php' => [null, "<?php\nrequire_once __DIR__ . '/MoneySupport.php';\n{$helper}"],
        ];
        $this->write('tests/Support/MoneySupport.php', "<?php\nfunction money(int \$cents): string { return (string) \$cents; }\n");
        $diff = '';
        $fakes = ['*merge-base*' => Process::result("abc123\n"), '*rev-parse*' => Process::result("head-ref\n")];

        foreach ($sources as $file => [$base, $head]) {
            $this->write($file, $head);
            $diff .= $base === null
                ? "diff --git a/{$file} b/{$file}\nnew file mode 100644\n--- /dev/null\n+++ b/{$file}\n@@ -0,0 +1,1 @@\n+new\n"
                : "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -1,1 +1,1 @@\n-old\n+new\n";
            $fakes["*show*abc123:{$file}*"] = $base === null ? Process::result(errorOutput: 'fatal: path does not exist', exitCode: 128) : Process::result($base);
            $fakes["*show*head-ref:{$file}*"] = Process::result($head);
        }

        $this->fakeGit([...$fakes, '*show*' => Process::result(errorOutput: 'bad object', exitCode: 128), '*diff*' => Process::result($diff)]);

        $result = $this->select(['--head' => 'head-ref']);

        $this->assertSame(2, $result['exit']);
        $this->assertSame(["changed file(s) under tests/ lost an include, so a test that used what it loaded is found only in the base revision: tests/Feature/InvoiceTest.php (drops `require_once __DIR__ . '/OrderTest.php'`), tests/Feature/OrderTest.php (drops `require_once __DIR__ . '/../Support/MoneySupport.php'`)"], $result['document']['reasons']);
        $this->assertSame(['tests/Feature/InvoiceTest.php', 'tests/Feature/OrderTest.php'], $result['document']['unreadFiles']);
    }

    #[Test]
    public function the_plain_output_stays_empty_when_an_unread_file_withdraws_the_selection(): void
    {
        $this->write('tests/Feature/TouchedTest.php', "<?php\n");
        $this->fakeDiffOf(['tests/Feature/TouchedTest.php', 'composer.lock']);

        $this->withoutMockingConsoleOutput();
        $output = new SplitConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--plain' => true], $output);

        $this->assertSame(2, $exit);
        $this->assertSame('', $output->fetch());
        $this->assertSame('! changed file(s) no analysis reads can change test results: composer.lock' . PHP_EOL, $output->fetchError());
    }

    #[Test]
    public function a_deleted_unread_file_withdraws_the_selection_like_a_changed_one(): void
    {
        $this->fakeDiffOf([], deleted: ['config/legacy.php']);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('config/legacy.php', $result['document']['reasons'][0]);
    }

    #[Test]
    public function a_changed_test_stays_named_as_the_floor_beside_a_withdrawing_file(): void
    {
        $this->write('tests/Feature/TouchedTest.php', "<?php\n");
        $this->fakeDiffOf(['tests/Feature/TouchedTest.php', 'config/services.php']);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertSame(['tests/Feature/TouchedTest.php'], $result['document']['tests']);
    }

    #[Test]
    public function a_changed_support_trait_selects_its_users_and_explains_why(): void
    {
        $this->write('tests/Support/BuildsPosts.php', "<?php\nnamespace Tests\\Support;\ntrait BuildsPosts {}\n");
        $this->write('tests/Feature/UsesTraitTest.php', "<?php\nnamespace Tests\\Feature;\nfinal class UsesTraitTest\n{\n    use \\Tests\\Support\\BuildsPosts;\n}\n");
        $this->write('tests/Feature/IgnoresTraitTest.php', "<?php\nnamespace Tests\\Feature;\nfinal class IgnoresTraitTest {}\n");
        $this->fakeDiffOf(['tests/Support/BuildsPosts.php']);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertSame(['tests/Feature/UsesTraitTest.php'], $result['document']['tests']);

        $this->fakeDiffOf(['tests/Support/BuildsPosts.php']);
        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--explain' => 'tests/Feature/UsesTraitTest.php']);

        $this->assertStringContainsString('it uses the changed support file tests/Support/BuildsPosts.php', Artisan::output());
    }

    #[Test]
    public function a_changed_abstract_test_selects_the_tests_that_extend_it(): void
    {
        $this->write('tests/Feature/BaseApiTest.php', "<?php\nnamespace Tests\\Feature;\nabstract class BaseApiTest {}\n");
        $this->write('tests/Feature/OrderApiTest.php', "<?php\nnamespace Tests\\Feature;\nfinal class OrderApiTest extends BaseApiTest {}\n");
        $this->write('tests/Feature/PlainTest.php', "<?php\nnamespace Tests\\Feature;\nfinal class PlainTest {}\n");
        $this->fakeDiffOf(['tests/Feature/BaseApiTest.php']);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertSame(['tests/Feature/BaseApiTest.php', 'tests/Feature/OrderApiTest.php'], $result['document']['tests']);
    }

    #[Test]
    #[Group('windows')]
    #[RequiresOperatingSystemFamily('Windows')]
    public function on_windows_the_selection_is_never_determinable(): void
    {
        // The case that selected only the base test on Windows and missed the test that extends it.
        $this->write('tests/Feature/BaseApiTest.php', "<?php\nnamespace Tests\\Feature;\nabstract class BaseApiTest {}\n");
        $this->write('tests/Feature/OrderApiTest.php', "<?php\nnamespace Tests\\Feature;\nfinal class OrderApiTest extends BaseApiTest {}\n");
        $this->fakeDiffOf(['tests/Feature/BaseApiTest.php']);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertFalse($result['document']['determinable']);
        $this->assertStringContainsString('richter does not support Windows', implode("\n", $result['document']['reasons']));
    }

    #[Test]
    public function a_directory_bound_base_test_case_withdraws_the_selection(): void
    {
        // The measured failure: a base case that `pest()->extend()->in()` applies to a directory
        // mapped to the few tests that extend it by name, and the rest were dropped silently.
        $this->write('tests/TestCase.php', "<?php\nnamespace Tests;\nabstract class TestCase {}\n");
        $this->write('tests/Pest.php', "<?php\npest()->extend(Tests\\TestCase::class)->in('Feature');\n");
        $this->write('tests/Unit/ExplicitTest.php', "<?php\nnamespace Tests\\Unit;\nfinal class ExplicitTest extends \\Tests\\TestCase {}\n");
        $this->fakeDiffOf(['tests/TestCase.php']);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertStringContainsString('tests/TestCase.php', $result['document']['reasons'][0]);
    }

    #[Test]
    public function a_mapped_test_the_runner_cannot_execute_is_excluded_like_any_other(): void
    {
        config()->set('richter.tests.unrunnable_paths', ['tests/Browser/*']);
        $this->write('tests/Support/BuildsPosts.php', "<?php\nnamespace Tests\\Support;\ntrait BuildsPosts {}\n");
        $this->write('tests/Browser/PostBrowserTest.php', "<?php\nnamespace Tests\\Browser;\nfinal class PostBrowserTest\n{\n    use \\Tests\\Support\\BuildsPosts;\n}\n");
        $this->write('tests/Feature/PostTest.php', "<?php\nnamespace Tests\\Feature;\nfinal class PostTest\n{\n    use \\Tests\\Support\\BuildsPosts;\n}\n");
        $this->fakeDiffOf(['tests/Support/BuildsPosts.php']);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertSame(['tests/Feature/PostTest.php'], $result['document']['tests']);
        $this->assertSame(1, $result['document']['testsExcluded']);
    }

    #[Test]
    public function a_configured_inert_path_stops_withdrawing_the_selection(): void
    {
        $this->fakeDiffOf(['lang/vendor/backup/en/notifications.php']);
        $this->assertSame(2, $this->select()['exit']);

        config()->set('richter.tests.inert_paths', ['lang/vendor/*']);
        $this->fakeDiffOf(['lang/vendor/backup/en/notifications.php']);

        $this->assertSame(0, $this->select()['exit']);
    }

    #[Test]
    public function a_file_outside_the_application_that_no_code_names_is_inert(): void
    {
        // The other services of a monorepo, a Dockerfile, a script: no PHP test reads them.
        $this->fakeDiffOf(['services/worker/main.go', 'runtimes/node/Dockerfile', '.env.example', 'tools/sync-orders.mjs']);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertSame([], $result['document']['reasons']);
    }

    #[Test]
    public function a_file_outside_the_application_selects_the_test_that_reads_it(): void
    {
        $this->write('tests/Feature/StarterKitTest.php', "<?php\n\$kit = file_get_contents(base_path('starter-kits/basic/manifest.json'));\n");
        $this->write('tests/Feature/OtherTest.php', "<?php\n\$this->get('/');\n");
        $this->fakeDiffOf(['starter-kits/basic/manifest.json', 'services/worker/main.go']);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertSame(['tests/Feature/StarterKitTest.php'], $result['document']['tests']);
    }

    /** @return Iterator<string, array{0: string, 1: string}> */
    public static function filesReadOnlyForHazards(): Iterator
    {
        yield 'a route file' => ['routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/clock', fn () => 'ok');\n"];
        yield 'the middleware bootstrap' => ['bootstrap/app.php', "<?php\n\nreturn Illuminate\\Foundation\\Application::configure(basePath: dirname(__DIR__))->create();\n"];
        yield 'a migration' => ['database/migrations/2026_01_01_000000_add_rank_to_posts.php', "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::table('posts', function (Blueprint \$table): void {\n            \$table->string('rank');\n        });\n    }\n};\n"];
    }

    #[Test]
    #[DataProvider('filesReadOnlyForHazards')]
    public function a_file_read_only_for_hazards_withdraws_the_selection(string $file, string $source): void
    {
        $diff = "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -1,1 +1,1 @@\n-old\n+new\n";
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result($source),
            '*diff*' => Process::result($diff),
        ]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertFalse($result['document']['determinable']);
        $this->assertSame(["changed file(s) whose effect on tests is not traced: {$file}"], $result['document']['reasons']);
    }

    #[Test]
    public function a_bump_of_dev_tooling_no_test_loads_keeps_the_selection_determinable(): void
    {
        config()->set('richter.tests.tooling_packages', ['acme/rector-preset']);
        $package = static fn (string $version): array => ['name' => 'acme/rector-preset', 'type' => 'rector-extension', 'version' => $version, 'autoload' => ['psr-4' => ['Acme\\RectorPreset\\' => 'src/']]];
        $lock = static fn (string $version): string => (string) json_encode(['content-hash' => $version, 'packages' => [], 'packages-dev' => [$package($version)]]);
        $manifest = static fn (string $version): string => (string) json_encode(['require' => ['php' => '^8.4'], 'require-dev' => ['acme/rector-preset' => "^{$version}"]]);
        $diff = '';

        foreach (['composer.json', 'composer.lock'] as $file) {
            $diff .= "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -1,1 +1,1 @@\n-old\n+new\n";
        }

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*^{commit}*' => Process::result("def456\n"),
            '*show*abc123:composer.lock*' => Process::result($lock('1.0.0')),
            '*show*abc123:composer.json*' => Process::result($manifest('1.0')),
            '*show*:composer.lock*' => Process::result($lock('1.1.0')),
            '*show*:composer.json*' => Process::result($manifest('1.1')),
            '*diff*' => Process::result($diff),
        ]);

        $result = $this->select(['--head' => 'some-head']);

        $this->assertSame(0, $result['exit']);
        $this->assertTrue($result['document']['determinable']);
        $this->assertSame([], $result['document']['unreadFiles']);
    }

    #[Test]
    public function the_explain_text_says_why_the_selection_is_not_determinable(): void
    {
        $this->write('tests/Feature/PostTest.php', "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n");
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result("<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/clock', fn () => 'ok');\n"),
            '*diff*' => Process::result("diff --git a/routes/web.php b/routes/web.php\n--- a/routes/web.php\n+++ b/routes/web.php\n@@ -1,1 +1,1 @@\n-old\n+new\n"),
        ]);

        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--explain' => 'tests/Feature/PostTest.php']);
        $output = Artisan::output();

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('  - changed file(s) whose effect on tests is not traced: routes/web.php', $output);
    }

    #[Test]
    public function a_route_file_renamed_out_of_routes_withdraws_the_selection_like_a_deleted_one(): void
    {
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result("<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/admin', fn () => 'ok');\n"),
            '*diff*' => Process::result("diff --git a/routes/admin.php b/legacy/admin.php\nsimilarity index 100%\nrename from routes/admin.php\nrename to legacy/admin.php\n"),
        ]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertFalse($result['document']['determinable']);
        $this->assertContains('changed file(s) whose effect on tests is not traced: routes/admin.php', $result['document']['reasons']);
    }

    #[Test]
    public function a_route_file_copied_elsewhere_is_not_read_as_deleted(): void
    {
        // With `diff.renames = copies`, git reports a copy with the source as its old path. The
        // source still exists, so only its own edit is a change to it.
        $this->assertFileDoesNotExist(base_path('routes/web.php'));
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/clock', fn () => 'ok');\n");
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result("<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/clock', fn () => 'ok');\n"),
            '*diff*' => Process::result("diff --git a/routes/web.php b/routes/web.php\n--- a/routes/web.php\n+++ b/routes/web.php\n@@ -1,1 +1,1 @@\n-old\n+new\ndiff --git a/routes/web.php b/legacy/web.php\nsimilarity index 90%\ncopy from routes/web.php\ncopy to legacy/web.php\n--- a/routes/web.php\n+++ b/legacy/web.php\n@@ -1,1 +1,1 @@\n-old\n+new\n"),
        ]);

        $result = $this->select();

        $this->assertContains('changed file(s) whose effect on tests is not traced: routes/web.php', $result['document']['reasons']);
    }

    #[Test]
    public function a_migration_renamed_into_app_withdraws_the_selection_like_a_deleted_one(): void
    {
        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show*' => Process::result("<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\n\nreturn new class extends Migration\n{\n    public function up(): void {}\n};\n"),
            '*diff*' => Process::result("diff --git a/database/migrations/2026_01_01_000000_add_rank_to_posts.php b/app/Legacy/AddRankToPosts.php\nsimilarity index 100%\nrename from database/migrations/2026_01_01_000000_add_rank_to_posts.php\nrename to app/Legacy/AddRankToPosts.php\n"),
        ]);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertContains('changed file(s) whose effect on tests is not traced: database/migrations/2026_01_01_000000_add_rank_to_posts.php', $result['document']['reasons']);
    }

    #[Test]
    public function a_fixture_that_only_a_comment_names_withdraws_the_selection(): void
    {
        $this->write('tests/Fixtures/orders/one.json', "1\n");
        $this->write('tests/Feature/OrderTest.php', "<?php\n// Reads 'tests/Fixtures/orders/one.json'.\nit('orders', fn () => expect(true)->toBeTrue());\n");
        $this->fakeDiffOf(['tests/Fixtures/orders/one.json']);

        $result = $this->select();

        $this->assertSame(2, $result['exit']);
        $this->assertSame([], $result['document']['tests']);
    }
}
