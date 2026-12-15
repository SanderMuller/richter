<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\ChangedMethodNames;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Which changed methods a test is matched to by name. The classes are the fixture project's, because
 * the family and framework checks load them.
 */
final class ChangedMethodNamesTest extends TestCase
{
    private function changed(string $fqcn, string $method, string $change = MemberChange::CHANGE_MODIFIED): ChangedFileSymbols
    {
        return new ChangedFileSymbols('app/' . str_replace('\\', '/', substr($fqcn, 4)) . '.php', $fqcn, [
            new MemberChange($method, MemberChange::KIND_METHOD, $change, resolvable: true),
        ], cosmeticOnly: false);
    }

    /** @param  list<string>  $members  member nodes the graph holds */
    private function graph(array $members): CodeGraph
    {
        return new CodeGraph(array_map(static fn (string $member): array => [
            'source' => explode('::', $member, 2)[0],
            'target' => $member,
            'type' => 'declares',
        ], $members), hasUnparseableFiles: false);
    }

    #[Test]
    public function a_method_only_its_class_declares_is_matched(): void
    {
        $names = ChangedMethodNames::distinct(
            [$this->changed('App\Models\Post', 'editUrl')],
            $this->graph(['App\Models\Post::editUrl', 'App\Models\Post::comments']),
        );

        $this->assertSame(['editUrl' => 'App\Models\Post::editUrl'], $names);
    }

    #[Test]
    public function a_name_an_unrelated_class_also_has_is_not_matched(): void
    {
        $names = ChangedMethodNames::distinct(
            [$this->changed('App\Models\Post', 'editUrl')],
            $this->graph(['App\Models\Post::editUrl', 'App\Models\Comment::editUrl']),
        );

        $this->assertSame([], $names);
    }

    #[Test]
    public function a_name_its_subclasses_have_is_matched_but_a_sibling_name_is_not(): void
    {
        // A test that calls `handle()` on either export runs the parent's change, if the parent has
        // one. A sibling's `handle()` runs the other class's code, not the changed one.
        $graph = $this->graph(['App\Jobs\Exports\CsvExportJob::handle', 'App\Jobs\Exports\PdfExportJob::handle']);

        $this->assertSame(
            ['handle' => 'App\Jobs\Exports\ExportJob::handle'],
            ChangedMethodNames::distinct([$this->changed('App\Jobs\Exports\ExportJob', 'handle')], $graph),
        );
        $this->assertSame([], ChangedMethodNames::distinct([$this->changed('App\Jobs\Exports\CsvExportJob', 'handle')], $graph));
    }

    #[Test]
    public function a_trait_method_a_using_class_has_is_matched(): void
    {
        $names = ChangedMethodNames::distinct(
            [$this->changed('App\Models\Concerns\WithAudits', 'auditName')],
            $this->graph(['App\Models\Review::auditName']),
        );

        $this->assertSame(['auditName' => 'App\Models\Concerns\WithAudits::auditName'], $names);
    }

    #[Test]
    public function a_method_that_overrides_a_framework_method_is_not_matched(): void
    {
        // Every test that builds a model calls `casts()` through the framework, and a test that
        // calls one by name may hold any model.
        $names = ChangedMethodNames::distinct(
            [$this->changed('App\Models\Post', 'casts')],
            $this->graph(['App\Models\Post::casts']),
        );

        $this->assertSame([], $names);
    }

    #[Test]
    public function a_removed_method_is_matched_and_an_added_one_is_not(): void
    {
        $graph = $this->graph(['App\Models\Post::comments']);

        $this->assertSame(
            ['archive' => 'App\Models\Post::archive'],
            ChangedMethodNames::distinct([$this->changed('App\Models\Post', 'archive', MemberChange::CHANGE_REMOVED)], $graph),
        );
        $this->assertSame([], ChangedMethodNames::distinct([$this->changed('App\Models\Post', 'archive', MemberChange::CHANGE_ADDED)], $graph));
    }

    #[Test]
    public function a_method_that_replaces_one_of_a_trait_is_distinct(): void
    {
        $this->assertSame(['auditName' => 'App\Models\Review::auditName'], ChangedMethodNames::distinct(
            [$this->changed('App\Models\Review', 'auditName')],
            $this->graph(['App\Models\Review::auditName', 'App\Models\Concerns\WithAudits::auditName']),
        ));
    }

    #[Test]
    public function a_method_that_overrides_one_of_the_parent_is_distinct(): void
    {
        $this->assertSame(['rows' => 'App\Jobs\Exports\CsvExportJob::rows'], ChangedMethodNames::distinct(
            [$this->changed('App\Jobs\Exports\CsvExportJob', 'rows')],
            $this->graph(['App\Jobs\Exports\CsvExportJob::rows', 'App\Jobs\Exports\ExportJob::rows']),
        ));
    }

    #[Test]
    public function a_name_that_two_changed_classes_of_one_family_have_is_distinct(): void
    {
        $this->assertSame(['handle' => 'App\Jobs\Exports\ExportJob::handle'], ChangedMethodNames::distinct(
            [$this->changed('App\Jobs\Exports\CsvExportJob', 'handle'), $this->changed('App\Jobs\Exports\ExportJob', 'handle')],
            $this->graph(['App\Jobs\Exports\CsvExportJob::handle', 'App\Jobs\Exports\PdfExportJob::handle', 'App\Jobs\Exports\ExportJob::handle']),
        ));
    }

    #[Test]
    public function a_class_that_does_not_load_is_not_matched(): void
    {
        $names = ChangedMethodNames::distinct(
            [$this->changed('App\Services\Nowhere', 'run')],
            $this->graph(['App\Services\Nowhere::run']),
        );

        $this->assertSame([], $names);
    }

    #[Test]
    public function an_entry_point_node_with_the_same_last_segment_is_no_declarer(): void
    {
        $names = ChangedMethodNames::distinct(
            [$this->changed('App\Models\Post', 'editUrl')],
            $this->graph(['App\Models\Post::editUrl', 'command::editUrl']),
        );

        $this->assertSame(['editUrl' => 'App\Models\Post::editUrl'], $names);
    }
}
