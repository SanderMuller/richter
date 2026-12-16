<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\JobSenders;
use SanderMuller\Richter\Tests\TestCase;
use SanderMuller\Richter\Tracers\DispatchEdgeTracer;

final class JobSendersTest extends TestCase
{
    private const string CLASS_FQCN = 'App\Services\PostPublisher';

    /**
     * @param  string  $members  the members of the class
     * @return array{edges: list<string>, sites: int}
     */
    private function traced(string $members): array
    {
        $source = <<<PHP
            <?php
            namespace App\Services;

            use App\Jobs\ImportJob;
            use Illuminate\Contracts\Bus\Dispatcher;
            use Illuminate\Contracts\Events\Dispatcher as Events;
            use Illuminate\Contracts\Queue\Factory;
            use Illuminate\Contracts\Queue\Queue as QueueContract;
            use Illuminate\Queue\QueueManager;
            use Illuminate\Queue\RedisQueue;
            use Illuminate\Support\Collection;
            use Illuminate\Support\Facades\Bus;
            use Illuminate\Support\Facades\Queue;

            class PostPublisher
            {
                {$members}
            }
            PHP;

        $traced = new DispatchEdgeTracer()->edgesForSource($source, self::CLASS_FQCN);

        return ['edges' => array_column($traced['edges'], 'target'), 'sites' => count($traced['unresolvedSites'])];
    }

    /** @return Iterator<string, array{string}> */
    public static function hiddenJobs(): Iterator
    {
        yield 'a typed parameter' => ['public function run(Dispatcher $bus, $job) { $bus->dispatch($job); }'];
        yield 'a nullable parameter' => ['public function run(?Dispatcher $bus, $job) { $bus?->dispatch($job); }'];
        yield 'a promoted property' => ['public function __construct(private Dispatcher $bus) {} public function run($job) { $this->bus->dispatch($job); }'];
        yield 'a declared property' => ['protected Dispatcher $bus; public function run($job) { $this->bus->dispatchSync($job); }'];
        yield 'a class from the container' => ['public function run($job) { app(Dispatcher::class)->dispatch($job); }'];
        yield 'a local that holds one' => ['public function run($job) { $bus = resolve(Dispatcher::class); $bus->dispatchToQueue($job); }'];
        yield 'a capture in a closure' => ['public function run(Dispatcher $bus, $jobs) { $jobs->each(function ($job) use ($bus) { $bus->dispatch($job); }); }'];
        yield 'a batch on the bus' => ['public function run(Dispatcher $bus, $jobs) { $bus->batch($jobs)->dispatch(); }'];
        yield 'the Bus facade after the response' => ['public function run($job) { Bus::dispatchAfterResponse($job); }'];
        yield 'the Queue facade' => ['public function run($job) { Queue::push($job); }'];
        yield 'the root alias of the Queue facade' => ['public function run($job) { \Queue::push($job); }'];
        yield 'the Queue facade on a connection' => ["public function run(\$job) { Queue::connection('redis')->push(\$job); }"];
        yield 'the Queue facade with a delay' => ['public function run($job) { Queue::later(60, $job); }'];
        yield 'the Queue facade on a named queue' => ["public function run(\$job) { Queue::pushOn('low', \$job); }"];
        yield 'the Queue facade on a named queue with a delay' => ["public function run(\$job) { Queue::laterOn('low', 60, \$job); }"];
        yield 'a list for the Queue facade' => ['public function run($jobs) { Queue::bulk($jobs); }'];
        yield 'a job class by name' => ["public function run() { Queue::push('App\Jobs\ImportJob'); }"];
        yield 'a typed queue' => ['public function run(QueueContract $queue, $job) { $queue->push($job); }'];
        yield 'a concrete queue' => ['public function run(RedisQueue $queue, $job) { $queue->push($job); }'];
        yield 'a queue from the manager' => ['public function run(QueueManager $queues, $job) { $queues->connection()->push($job); }'];
        yield 'a queue from the factory contract' => ['public function run(Factory $queues, $job) { $queue = $queues->connection(); $queue->push($job); }'];
        yield 'a static property' => ['private static Dispatcher $bus; public function run($job) { self::$bus->dispatch($job); }'];
        yield 'a method of the class that returns the bus' => ['private function bus(): Dispatcher { return app(Dispatcher::class); } public function run($job) { $this->bus()->dispatch($job); }'];
        yield 'a fallback queue' => ['public function run($queue, $job) { ($queue ?? Queue::connection())->push($job); }'];
        yield 'a fallback that is assigned' => ['public function run($queue, $job) { $queue ??= Queue::connection(); $queue->push($job); }'];
        yield 'one of two queues' => ["public function run(\$slow, \$job) { \$queue = \$slow ? Queue::connection('slow') : Queue::connection(); \$queue->push(\$job); }"];
        yield 'an assignment in the call' => ['public function run($job) { ($queue = Queue::connection())->push($job); }'];
        yield 'a chain the Bus facade dispatches' => ['public function run($jobs) { Bus::dispatchChain($jobs); }'];
        yield 'a chain with one job that is hidden' => ['public function run($job) { Bus::dispatchChain(function () {}, $job); }'];
        yield 'a decorator that sends another job' => ['public function __construct(private Dispatcher $bus) {} public function dispatch($command) { $command = $this->wrap($command); $this->bus->dispatch($command); }'];
        yield 'the synchronous form of the trait' => ['public function run($job) { $this->dispatchSync($job); }'];
    }

    #[Test]
    #[DataProvider('hiddenJobs')]
    public function it_records_a_job_it_cannot_see(string $members): void
    {
        $this->assertSame(['edges' => [], 'sites' => 1], $this->traced($members));
    }

    /** @return Iterator<string, array{string}> */
    public static function namedJobs(): Iterator
    {
        yield 'a new job on the bus' => ['public function run(Dispatcher $bus) { $bus->dispatch(new ImportJob()); }'];
        yield 'a local on the bus' => ['public function run(Dispatcher $bus) { $job = new ImportJob(); $bus->dispatch($job); }'];
        yield 'a local on the queue' => ['public function run() { $job = new ImportJob(); Queue::later(60, $job); }'];
        yield 'arguments in another order' => ['public function run($delay) { $job = new ImportJob(); Queue::later(job: $job, delay: $delay); }'];
        yield 'a filled list' => ['public function run() { $jobs = []; $jobs[] = new ImportJob(); Queue::bulk($jobs); }'];
        yield 'a chain of separate arguments' => ['public function run() { Bus::dispatchChain(new ImportJob(), function () {}); }'];
        yield 'a chain of one job' => ['public function run() { Bus::dispatchChain(new ImportJob()); }'];
        yield 'a literal list on the bus' => ['public function run(Dispatcher $bus) { $bus->chain([new ImportJob()])->dispatch(); }'];
    }

    #[Test]
    #[DataProvider('namedJobs')]
    public function it_links_a_job_that_the_method_names(string $members): void
    {
        $this->assertSame(['edges' => ['App\Jobs\ImportJob::handle'], 'sites' => 0], $this->traced($members));
    }

    /** @return Iterator<string, array{string}> */
    public static function otherReceivers(): Iterator
    {
        yield 'an event dispatcher' => ['public function run(Events $events, $event) { $events->dispatch($event); }'];
        yield 'an untyped receiver' => ['public function run($emitter, $event) { $emitter->dispatch($event); }'];
        yield 'a collection' => ['public function run(Collection $posts, $post) { $posts->push($post); }'];
        yield 'a queue that is asked for its size' => ['public function run(QueueContract $queue, $name) { $queue->size($name); }'];
        yield 'a closure over the call' => ['public function run(Dispatcher $bus) { return $bus->dispatch(...); }'];
        yield 'a variable bound to itself' => ['public function run($queue, $post) { $queue = $queue; $queue->push($post); }'];
        yield 'a property of another object' => ['private Dispatcher $bus; public function run($component, $event) { $component->bus->dispatch($event); }'];
        yield 'a method of the class with the same name' => ['public function run($post) { $this->dispatchSync($post); } private function dispatchSync($post) { $post->save(); }'];
        yield 'an inline closure on the queue' => ['public function run() { Queue::push(function () {}); }'];
    }

    #[Test]
    #[DataProvider('otherReceivers')]
    public function it_leaves_every_other_call_alone(string $members): void
    {
        $this->assertSame(['edges' => [], 'sites' => 0], $this->traced($members));
    }

    #[Test]
    public function it_reads_the_callers_of_a_method_that_passes_the_job_on(): void
    {
        $members = 'public function __construct(private Dispatcher $bus) {} private function send($job) { $this->bus->dispatch($job); }';
        $source = "<?php\nnamespace App\Services;\nuse Illuminate\Contracts\Bus\Dispatcher;\nclass PostPublisher { {$members} }";

        $traced = new DispatchEdgeTracer()->edgesForSource($source, self::CLASS_FQCN);

        $this->assertSame([], $traced['unresolvedSites']);
        $this->assertSame(['single'], array_column($traced['parameterDispatches'], 'mode'));
    }

    /** @return Iterator<string, array{string, int}> */
    public static function decorators(): Iterator
    {
        yield 'a bus that forwards its command' => ['implements Dispatcher { public function __construct(private Dispatcher $inner) {} public function dispatch($command) { return $this->inner->dispatch($command); } }', 0];
        yield 'a queue that forwards its job' => ['extends RedisQueue { public function __construct(private QueueContract $inner) {} public function later($delay, $job, $data = "", $queue = null) { return $this->inner->later($delay, $job); } }', 0];
        yield 'a bus that swaps the command' => ['implements Dispatcher { public function __construct(private Dispatcher $inner) {} public function dispatch($command) { $command = $this->wrap($command); return $this->inner->dispatch($command); } }', 1];
        yield 'a bus that sends a job of its own' => ['implements Dispatcher { public function __construct(private Dispatcher $inner, private $audit) {} public function dispatch($command) { return $this->inner->dispatch($this->audit); } }', 1];
        yield 'a method outside the contract' => ['implements Dispatcher { public function __construct(private Dispatcher $inner) {} public function send($command) { return $this->inner->dispatch($command); } }', 1];
    }

    #[Test]
    #[DataProvider('decorators')]
    public function it_leaves_a_job_that_a_decorator_forwards_to_its_callers(string $class, int $sites): void
    {
        $source = "<?php\nnamespace App\Services;\nuse Illuminate\Contracts\Bus\Dispatcher;\nuse Illuminate\Contracts\Queue\Queue as QueueContract;\nuse Illuminate\Queue\RedisQueue;\nclass PostPublisher {$class}";

        $this->assertCount($sites, new DispatchEdgeTracer()->edgesForSource($source, self::CLASS_FQCN)['unresolvedSites']);
    }

    #[Test]
    public function the_cheap_check_passes_a_file_that_only_pushes_to_a_queue(): void
    {
        $this->assertTrue(new DispatchEdgeTracer()->mayMatch('<?php class A { function run($job) { Queue::push($job); } }'));
        $this->assertTrue(JobSenders::mayMatch('$this->queue->later(60, $job);'));
        $this->assertTrue(JobSenders::mayMatch("Bus::\n    // the first one\n    chain(\$jobs);"));
        $this->assertFalse(JobSenders::mayMatch('$post->save();'));
    }
}
