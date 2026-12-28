<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\BaseTreeFiles;
use SanderMuller\Richter\Changes\ChangedSymbols;
use SanderMuller\Richter\Changes\SiblingReadIndex;
use SanderMuller\Richter\Tests\TestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;

final class BaseTreeFilesTest extends TestCase
{
    /** Real git, because its answer format is what the class parses. */
    protected bool $runsRealProcesses = true;

    private string $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = sys_get_temp_dir() . '/richter-base-tree-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->repository . '/nested/app');
        $this->app?->setBasePath($this->repository . '/nested');
    }

    protected function tearDown(): void
    {
        SiblingReadIndex::forget();
        File::deleteDirectory($this->repository);
        parent::tearDown();
    }

    #[Test]
    public function it_gives_each_file_of_the_commit_its_own_content(): void
    {
        $files = [
            'app/Post.php' => "<?php\n\nclass Post {}\n",
            'app/Empty.php' => '',
            // A line that looks like an answer of git, a multibyte character, and no line break at the end.
            'app/Order Line.php' => "<?php // é\n" . str_repeat('a', 40) . ' blob 3',
        ];

        foreach ($files as $path => $source) {
            File::put($this->repository . '/nested/' . $path, $source);
        }

        $this->commitAll();
        File::put($this->repository . '/nested/app/Post.php', 'changed since the commit');

        $read = BaseTreeFiles::read('HEAD', ['app/Post.php', 'app/Missing.php', 'app/Empty.php', 'app/Order Line.php'], 'nested/');

        $this->assertSame($files, $read);
    }

    /** @return iterable<string, array{string, int}> */
    public static function unusableAnswers(): iterable
    {
        yield 'a git that fails' => [str_repeat(str_repeat('a', 40) . " blob 5\n<?php\n", 2), 128];
        yield 'an answer that stops early' => [str_repeat('a', 40) . " blob 20\n<?php\n", 0];
        yield 'an answer for one of the two files' => [str_repeat('a', 40) . " blob 5\n<?php\n", 0];
        yield 'an answer with text after the last file' => [str_repeat(str_repeat('a', 40) . " blob 5\n<?php\n", 3), 0];
        yield 'a file longer than its stated size' => [str_repeat(str_repeat('a', 40) . " blob 4\n<?php\n", 2), 0];
        yield 'an answer in another format' => ["HEAD:app/Post.php ambiguous\n", 0];
    }

    #[Test]
    #[DataProvider('unusableAnswers')]
    public function it_gives_no_answer_when_git_did_not_answer_for_each_file(string $output, int $exitCode): void
    {
        Process::fake(['*cat-file*' => Process::result($output, '', $exitCode)]);

        $this->assertNull(BaseTreeFiles::read('HEAD', ['app/Post.php', 'app/Order.php'], ''));
    }

    #[Test]
    public function it_gives_no_answer_when_git_takes_too_long(): void
    {
        Process::fake(['*cat-file*' => static function (): never {
            $process = new SymfonyProcess(['git']);

            throw new ProcessTimedOutException(new SymfonyTimeout($process, SymfonyTimeout::TYPE_GENERAL), new ProcessResult($process));
        }]);

        $this->assertNull(BaseTreeFiles::read('HEAD', ['app/Post.php'], ''));
    }

    #[Test]
    public function the_reads_of_an_unchanged_model_count_as_evidence_in_a_nested_app(): void
    {
        $action = "<?php\n\nnamespace App\\Actions;\n\nuse App\\Models\\Order;\n\nfinal class SendOrder\n{\n    public function handle(Order \$order): string\n    {\n        return 'old';\n    }\n}\n";
        File::ensureDirectoryExists($this->repository . '/nested/app/Actions');
        File::ensureDirectoryExists($this->repository . '/nested/app/Models');
        File::put($this->repository . '/nested/app/Actions/SendOrder.php', $action);
        File::put($this->repository . '/nested/app/Models/Order.php', "<?php\n\nnamespace App\\Models;\n\nclass Order\n{\n    public function label(): string\n    {\n        return \$this->reference ?? '';\n    }\n}\n");
        $this->commitAll();
        File::put($this->repository . '/nested/app/Actions/SendOrder.php', str_replace("'old'", '$order->reference', $action));

        ChangedSymbols::resolveWithScope('HEAD');

        $this->assertSame(
            ['App\Models\Order->reference' => ['fallback' => ['App\Models\Order::label']]],
            SiblingReadIndex::forRun()->evidence,
        );
    }

    private function commitAll(): void
    {
        $this->git('init', '--quiet');
        $this->git('add', '.');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', 'commit', '--quiet', '-m', 'Add files');
    }

    private function git(string ...$arguments): void
    {
        Process::path($this->repository)->run(['git', ...$arguments])->throw();
    }
}
