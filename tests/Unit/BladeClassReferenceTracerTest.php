<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\TestCase;
use SanderMuller\Richter\Tracers\BladeClassReferenceTracer;

final class BladeClassReferenceTracerTest extends TestCase
{
    #[Test]
    public function it_links_the_members_a_view_names_through_its_imports(): void
    {
        $content = <<<'BLADE'
        @php
            use App\Enums\SettingsTab;
            use App\Jobs\Exports\CsvExportJob as Export;
        @endphp
        @use('App\Enums\ExportFormat')
        {{ SettingsTab::STATUS->value }}
        {{ Export::forRows([]) }}
        {{ ExportFormat::DEFAULT->value }}
        {{ \App\Models\Review::auditChannel() }}
        BLADE;

        $this->assertEqualsCanonicalizing([
            ['target' => 'App\Enums\SettingsTab::STATUS', 'type' => 'references-constant'],
            ['target' => 'App\Jobs\Exports\CsvExportJob::forRows', 'type' => 'static-call'],
            ['target' => 'App\Enums\ExportFormat::DEFAULT', 'type' => 'references-constant'],
            // A trait method runs as a method of the class that uses it.
            ['target' => 'App\Models\Review::auditChannel', 'type' => 'static-call'],
        ], new BladeClassReferenceTracer()->referencesIn($content));
    }

    #[Test]
    public function it_reads_grouped_imports_and_several_names_in_one_statement(): void
    {
        $content = <<<'BLADE'
        @php
            use App\Enums\{SettingsTab, ExportFormat as Format};
            use App\Models\Post, App\Models\Review as Rated;
        @endphp
        @use('App\Jobs\Exports\{CsvExportJob}')
        {{ SettingsTab::STATUS->value }}
        {{ Format::DEFAULT->value }}
        {{ Post::query()->count() }}
        {{ Rated::auditChannel() }}
        {{ CsvExportJob::forRows([]) }}
        BLADE;

        $this->assertEqualsCanonicalizing([
            ['target' => 'App\Enums\SettingsTab::STATUS', 'type' => 'references-constant'],
            ['target' => 'App\Enums\ExportFormat::DEFAULT', 'type' => 'references-constant'],
            ['target' => 'App\Models\Post', 'type' => 'references'],
            ['target' => 'App\Models\Review::auditChannel', 'type' => 'static-call'],
            ['target' => 'App\Jobs\Exports\CsvExportJob::forRows', 'type' => 'static-call'],
        ], new BladeClassReferenceTracer()->referencesIn($content));
    }

    #[Test]
    public function it_reads_a_group_import_over_several_lines(): void
    {
        $content = <<<'BLADE'
        @php
            use App\Enums\{
                SettingsTab,
                ExportFormat,
            };
        @endphp
        {{ SettingsTab::STATUS->value }}
        {{ ExportFormat::DEFAULT->value }}
        BLADE;

        $this->assertEqualsCanonicalizing([
            ['target' => 'App\Enums\SettingsTab::STATUS', 'type' => 'references-constant'],
            ['target' => 'App\Enums\ExportFormat::DEFAULT', 'type' => 'references-constant'],
        ], new BladeClassReferenceTracer()->referencesIn($content));
    }

    #[Test]
    public function a_call_to_a_method_the_app_does_not_declare_links_the_class(): void
    {
        // The view then works with values of the class, and calls their members untyped.
        $content = <<<'BLADE'
        @use('App\Models\Post')
        @foreach (App\Enums\SettingsTab::cases() as $tab)
            {{ $tab->title() }}
        @endforeach
        {{ Post::query()->count() }}
        {{ Post::firstWhere('title', 'x') }}
        BLADE;

        $this->assertEqualsCanonicalizing([
            ['target' => 'App\Enums\SettingsTab', 'type' => 'references'],
            ['target' => 'App\Models\Post', 'type' => 'references'],
        ], new BladeClassReferenceTracer()->referencesIn($content));
    }

    /** @return Iterator<string, array{string}> */
    public static function namesThatLinkNothing(): Iterator
    {
        yield 'a class name only' => ['{{ App\Enums\SettingsTab::class }}'];
        yield 'a value as the receiver' => ['{{ $tab::cases() }}'];
        yield 'a short name that is not imported' => ['{{ SettingsTab::cases() }}'];
        yield 'a vendor class' => ["{{ Illuminate\\Support\\Str::slug('a') }}"];
        yield 'an app class that does not load' => ['{{ App\Enums\MissingTab::cases() }}'];
        yield 'a constant a vendor class declares' => ['{{ App\Models\Post::CREATED_AT }}'];
        yield 'a constant nothing declares' => ['{{ App\Enums\SettingsTab::MISSING }}'];
        yield 'a Blade comment' => ['{{-- App\Enums\SettingsTab::cases() --}}'];
        yield 'a function import' => ["@php\n    use function App\\Enums\\SettingsTab;\n@endphp\n{{ SettingsTab::cases() }}"];
    }

    #[Test]
    #[DataProvider('namesThatLinkNothing')]
    public function a_name_that_is_no_app_member_links_nothing(string $content): void
    {
        $this->assertSame([], new BladeClassReferenceTracer()->referencesIn($content));
    }

    #[Test]
    public function it_draws_the_edges_from_the_view_node(): void
    {
        $edges = new BladeClassReferenceTracer()->trace(self::fixtureProjectPath());

        $this->assertContains(['source' => 'view::blade__settings.index', 'target' => 'App\Enums\SettingsTab', 'type' => 'references'], $edges);
    }
}
