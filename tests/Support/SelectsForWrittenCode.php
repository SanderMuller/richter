<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Support;

use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Writes source files into the project under test, changes some of them, and runs
 * `richter:affected-tests` on that change. Every file and directory it makes is removed again.
 *
 * @internal
 */
trait SelectsForWrittenCode
{
    use FakesGit;

    /** @var list<string> */
    private array $written = [];

    /** @var list<string> */
    private array $createdDirectories = [];

    /** @var list<Closure(string): void> */
    private array $autoloaders = [];

    protected function tearDown(): void
    {
        array_map(spl_autoload_unregister(...), $this->autoloaders);
        File::delete(array_map(base_path(...), $this->written));
        array_map(File::deleteDirectory(...), $this->createdDirectories);

        parent::tearDown();
    }

    private function write(string $file, string $source): void
    {
        for ($directory = dirname(base_path($file)); ! is_dir($directory); $directory = dirname($directory)) {
            $this->createdDirectories[] = $directory;
        }

        File::ensureDirectoryExists(dirname(base_path($file)));
        File::put(base_path($file), $source);
        $this->written[] = $file;
    }

    /** The written classes sit outside every autoload root, and richter loads some classes to read them. */
    private function autoload(string $namespace, string $directory): void
    {
        $autoloader = static function (string $class) use ($namespace, $directory): void {
            $file = base_path($directory . str_replace('\\', '/', substr($class, strlen($namespace))) . '.php');

            if (str_starts_with($class, $namespace) && is_file($file)) {
                require_once $file;
            }
        };

        spl_autoload_register($autoloader);
        $this->autoloaders[] = $autoloader;
    }

    /** @param  array<string, array{0: string, 1: string}>  $changes  file => [base, head]; each pair differs in one line */
    private function change(array $changes): void
    {
        $diff = '';

        foreach ($changes as $file => [$base, $head]) {
            $this->write($file, $head);
            $baseLines = explode("\n", $base);
            $headLines = explode("\n", $head);
            $line = 0;

            while ($baseLines[$line] === $headLines[$line]) {
                ++$line;
            }

            $number = $line + 1;
            $diff .= "diff --git a/{$file} b/{$file}\n--- a/{$file}\n+++ b/{$file}\n@@ -{$number},1 +{$number},1 @@\n-{$baseLines[$line]}\n+{$headLines[$line]}\n";
        }

        $bases = array_map(static fn (array $pair): string => $pair[0], $changes);

        $this->fakeGit([
            '*merge-base*' => Process::result("abc123\n"),
            '*show-prefix*' => Process::result(),
            '*show*' => static function (PendingProcess $process) use ($bases): ProcessResult {
                $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

                foreach ($bases as $file => $base) {
                    if (str_contains($command, $file)) {
                        return Process::result($base);
                    }
                }

                return Process::result(errorOutput: 'bad object', exitCode: 128);
            },
            '*status*' => Process::result(''),
            '*diff*' => Process::result($diff),
        ]);
    }

    /** @return array{exit: int, tests: list<string>, reasons: list<string>} */
    private function select(): array
    {
        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--json' => true, '--no-cache' => true]);
        $output = Artisan::output();
        $document = json_decode(substr($output, (int) strpos($output, '{')), associative: true);
        $this->assertIsArray($document);
        $this->assertIsArray($document['tests'] ?? null);
        $this->assertIsArray($document['reasons'] ?? null);

        return [
            'exit' => $exit,
            'tests' => array_values(array_filter($document['tests'], is_string(...))),
            'reasons' => array_values(array_filter($document['reasons'], is_string(...))),
        ];
    }

    /** @param  array<string, true>  $options */
    private function explain(string $test, array $options = []): string
    {
        $this->withoutMockingConsoleOutput();
        Artisan::call('richter:affected-tests', ['--base' => 'some-base', '--no-cache' => true, '--explain' => $test, ...$options]);

        return Artisan::output();
    }
}
