<?php declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** A job whose queue settings come from the framework's `Queueable`, so each of them returns the job. */
final class QueuedExport implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}
