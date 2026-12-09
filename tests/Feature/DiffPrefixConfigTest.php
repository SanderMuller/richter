<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\ChangedSymbols;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A user's git config can change the `a/` and `b/` prefixes of a diff. The changed paths must come out
 * the same either way, or an `app/` file reads as a file outside every lane.
 */
final class DiffPrefixConfigTest extends TestCase
{
    protected bool $runsRealProcesses = true;

    private string $repo = '';

    protected function tearDown(): void
    {
        if ($this->repo !== '') {
            File::deleteDirectory($this->repo);
        }

        parent::tearDown();
    }

    /** @return Iterator<string, array{string}> */
    public static function prefixConfigs(): Iterator
    {
        yield 'mnemonic prefixes' => ['diff.mnemonicPrefix'];
        yield 'no prefixes' => ['diff.noprefix'];
    }

    #[Test]
    #[DataProvider('prefixConfigs')]
    public function a_changed_app_file_keeps_its_path_under_a_prefix_config(string $config): void
    {
        $this->repo = sys_get_temp_dir() . '/richter-prefix-' . bin2hex(random_bytes(8));
        File::ensureDirectoryExists("{$this->repo}/app");
        File::put("{$this->repo}/app/Example.php", "<?php\n\nnamespace App;\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 1;\n    }\n}\n");

        $this->git(['init', '-q']);
        $this->git(['config', 'user.email', 'prefix@example.test']);
        $this->git(['config', 'user.name', 'Richter Prefix']);
        $this->git(['config', 'commit.gpgsign', 'false']);
        $this->git(['add', '-A']);
        $this->git(['commit', '-q', '-m', 'Add an example class']);
        $this->git(['config', $config, 'true']);
        File::put("{$this->repo}/app/Example.php", str_replace('return 1;', 'return 2;', (string) file_get_contents("{$this->repo}/app/Example.php")));

        app()->setBasePath($this->repo);
        $resolved = ChangedSymbols::resolveWithScope('HEAD');

        $this->assertSame(['app/Example.php'], array_map(static fn (ChangedFileSymbols $change): string => $change->file, $resolved['changed']));
        $this->assertSame([], $resolved['outOfScope']);
    }

    /** @param  list<string>  $args */
    private function git(array $args): void
    {
        $result = Process::path($this->repo)->run(['git', ...$args]);

        $this->assertTrue($result->successful(), 'git ' . implode(' ', $args) . ' failed: ' . $result->errorOutput());
    }
}
