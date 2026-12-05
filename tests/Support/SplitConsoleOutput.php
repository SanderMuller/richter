<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Support;

use LogicException;
use Override;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A console output that keeps stdout and stderr apart, so a test can assert on each stream.
 *
 * @internal
 */
final class SplitConsoleOutput extends BufferedOutput implements ConsoleOutputInterface
{
    private OutputInterface $error;

    public function __construct()
    {
        parent::__construct();

        $this->error = new BufferedOutput();
    }

    #[Override]
    public function getErrorOutput(): OutputInterface
    {
        return $this->error;
    }

    #[Override]
    public function setErrorOutput(OutputInterface $error): void
    {
        $this->error = $error;
    }

    #[Override]
    public function section(): ConsoleSectionOutput
    {
        throw new LogicException('Sections are not supported.');
    }

    public function fetchError(): string
    {
        return $this->error instanceof BufferedOutput ? $this->error->fetch() : '';
    }
}
