<?php declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** A job that declares `delay()` itself and returns another object, not the job. */
final class ThrottledExport implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}

    public function delay(mixed $delay): object
    {
        return new QueuedExport();
    }
}
