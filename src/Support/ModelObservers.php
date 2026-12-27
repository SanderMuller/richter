<?php declare(strict_types=1);

namespace SanderMuller\Richter\Support;

/**
 * The observers of each model, from the `model-to-observer` edges of the merged graph. A parent's
 * observer counts too: `#[ObservedBy]` and an `observe()` call in a parent's `booted()` both apply to
 * the subclass.
 *
 * @internal
 */
final readonly class ModelObservers
{
    /** @var array<string, list<string>> model => its own observers */
    private array $byModel;

    /**
     * @param  list<array{source: string, target: string, type: string}>  $edges  the merged graph edges
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     */
    public function __construct(array $edges, private array $inheritance)
    {
        $byModel = [];

        foreach ($edges as $edge) {
            if ($edge['type'] === 'model-to-observer') {
                $byModel[$edge['source']][] = $edge['target'];
            }
        }

        $this->byModel = $byModel;
    }

    /** @return list<string> */
    public function of(string $model): array
    {
        $observers = [];

        foreach (self::lineage($model, $this->inheritance) as $class) {
            array_push($observers, ...$this->byModel[$class] ?? []);
        }

        return $observers;
    }

    /**
     * The observer methods that these events run, each named on the class or trait that declares it.
     *
     * @param  list<string>  $events
     * @return list<string>
     */
    public function handlersOf(string $model, array $events): array
    {
        $handlers = [];

        foreach ($this->of($model) as $observer) {
            foreach ($events as $event) {
                foreach (self::lineage($observer, $this->inheritance) as $class) {
                    $given = $this->inheritance[$class]['given'][strtolower($event)] ?? null;
                    $handler = in_array($event, $this->inheritance[$class]['declared'] ?? [], true) ? "{$class}::{$event}" : $given;

                    if ($handler !== null) {
                        $handlers[] = $handler;

                        break;
                    }
                }
            }
        }

        return $handlers;
    }

    /**
     * The class and its parents, nearest first.
     *
     * @param  array<string, array{parent: string|null, declared: list<string>, given?: array<string, string>, abstract?: array<string, list<string>>}>  $inheritance
     * @return list<string>
     */
    public static function lineage(string $class, array $inheritance): array
    {
        $lineage = [];

        for ($current = $class; $current !== null && ! in_array($current, $lineage, true); $current = $inheritance[$current]['parent'] ?? null) {
            $lineage[] = $current;
        }

        return $lineage;
    }
}
