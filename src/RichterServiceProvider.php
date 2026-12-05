<?php declare(strict_types=1);

namespace SanderMuller\Richter;

use Illuminate\Console\Command;
use Laravel\Mcp\Facades\Mcp;
use Override;
use SanderMuller\Richter\Console\AffectedTestsCommand;
use SanderMuller\Richter\Console\BenchmarkAddCommand;
use SanderMuller\Richter\Console\BenchmarkCommand;
use SanderMuller\Richter\Console\DetectChangesCommand;
use SanderMuller\Richter\Console\ImpactCommand;
use SanderMuller\Richter\Console\InternalTracerBranchCommand;
use SanderMuller\Richter\Console\LocateCommand;
use SanderMuller\Richter\Console\TaskSliceCommand;
use SanderMuller\Richter\Console\TraceCommand;
use SanderMuller\Richter\Console\WarmCommand;
use SanderMuller\Richter\Graph\GraphCache;
use SanderMuller\Richter\Mcp\RichterServer;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class RichterServiceProvider extends PackageServiceProvider
{
    /**
     * @internal
     *
     * @var list<class-string<Command>>
     */
    public const array COMMANDS = [LocateCommand::class, ImpactCommand::class, TraceCommand::class, DetectChangesCommand::class, AffectedTestsCommand::class, TaskSliceCommand::class, BenchmarkCommand::class, BenchmarkAddCommand::class, WarmCommand::class, InternalTracerBranchCommand::class];

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name('richter')
            ->hasConfigFile()
            ->hasCommands(...self::COMMANDS);
    }

    #[Override]
    public function packageRegistered(): void
    {
        // A singleton so one MCP session reuses the parsed graph in memory across tool calls.
        $this->app->singleton(GraphCache::class);
    }

    #[Override]
    public function packageBooted(): void
    {
        // laravel/mcp is a suggested dependency — the MCP surface lights up only when it is installed.
        if (class_exists(Mcp::class)) {
            Mcp::local('richter', RichterServer::class);
        }
    }
}
