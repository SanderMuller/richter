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

    /** @return Iterator<string, array{0: string, 1?: string}> */
    public static function objects(): Iterator
    {
        yield 'an object the view keeps' => ['@php($cast = new App\Casts\Markdown)'];
        yield 'a call on a new object' => ["{{ e(new \App\Casts\Markdown(')'))->get()->label() }}"];
        yield 'a class from the container' => ["{{ app(App\Casts\Markdown::class, ['a' => []])->get() }}", 'names-class'];
        yield 'a class from the container facade' => ['{{ App::make(\App\Casts\Markdown::class)->get() }}', 'names-class'];
        yield 'a class from the container object' => ['{{ app()->make(\App\Casts\Markdown::class)->get() }}', 'names-class'];
        yield 'an injected class' => ["@inject('cast', 'App\Casts\Markdown')"];
        yield 'an injected class with escaped backslashes' => ["@inject('cast', 'App\\\\Casts\\\\Markdown')"];
    }

    /** `$named` is the type of the edge that `::class` gives. */
    #[Test]
    #[DataProvider('objects')]
    public function an_object_that_a_view_uses_links_its_class(string $content, ?string $named = null): void
    {
        $types = ['view-uses-class', ...$named === null ? [] : [$named]];

        $this->assertSame(array_map(static fn (string $type): array => ['target' => 'App\Casts\Markdown', 'type' => $type], $types), new BladeClassReferenceTracer()->referencesIn($content));
    }

    #[Test]
    public function an_object_links_the_methods_it_has_from_the_app(): void
    {
        $references = new BladeClassReferenceTracer()->referencesIn('{{ new App\Jobs\Exports\CsvExportJob([]) }}');

        $this->assertSame([
            ['target' => 'App\Jobs\Exports\CsvExportJob', 'type' => 'view-uses-class'],
            ['target' => 'App\Jobs\Exports\CsvExportJob::__construct', 'type' => 'view-uses-class'],
        ], $references);
    }

    /** @return Iterator<string, array{string, string}> */
    public static function enumCalls(): Iterator
    {
        yield 'a method' => ['{{ App\Enums\ExportFormat::Csv?->job([(1)]) }}', 'App\Enums\ExportFormat::job'];
        yield 'a method inside the call of another object' => ['{{ $a->b(App\Enums\ExportFormat::Csv->job([]))->c() }}', 'App\Enums\ExportFormat::job'];
        yield 'a call on what the method returns' => ['{{ App\Enums\ExportFormat::Csv->job([])->handle() }}', 'App\Enums\ExportFormat'];
        yield 'arguments too deep to read' => ['{{ App\Enums\ExportFormat::Csv->job(a(b(c()))) }}', 'App\Enums\ExportFormat'];
        yield 'a method the enum does not have' => ['{{ App\Enums\ExportFormat::Csv->missing() }}', 'App\Enums\ExportFormat'];
    }

    #[Test]
    #[DataProvider('enumCalls')]
    public function a_call_on_an_enum_case_links_the_method_or_else_the_enum(string $content, string $target): void
    {
        $this->assertSame([
            ['target' => 'App\Enums\ExportFormat::Csv', 'type' => 'references-constant'],
            ['target' => $target, 'type' => 'view-uses-class'],
        ], new BladeClassReferenceTracer()->referencesIn($content));
    }

    #[Test]
    public function the_arguments_of_a_call_on_an_enum_case_are_read_too(): void
    {
        $references = new BladeClassReferenceTracer()->referencesIn('{{ App\Enums\ExportFormat::Csv->job(App\Jobs\Exports\CsvExportJob::forRows([])) }}');

        $this->assertContains(['target' => 'App\Jobs\Exports\CsvExportJob::forRows', 'type' => 'static-call'], $references);
    }

    #[Test]
    public function a_static_make_of_the_app_is_not_the_container(): void
    {
        $this->assertEqualsCanonicalizing([
            ['target' => 'App\Jobs\Exports\CsvExportJob::forRows', 'type' => 'static-call'],
            ['target' => 'App\Models\Post', 'type' => 'references'],
            ['target' => 'App\Enums\SettingsTab', 'type' => 'names-class'],
        ], new BladeClassReferenceTracer()->referencesIn('{{ App\Models\Post::make(App\Enums\SettingsTab::class)->a() }} {{ App\Jobs\Exports\CsvExportJob::forRows([]) }}'));
    }

    /** @return Iterator<string, array{string}> */
    public static function namesThatLinkNothing(): Iterator
    {
        yield 'a model named for a policy check' => ["@can('create', App\Models\Post::class) a @endcan"];
        yield 'a controller named for a URL' => ["{{ action([App\Http\Controllers\Post\PostController::class, 'index']) }}"];
        yield 'a vendor object' => ["{{ new Illuminate\\Support\\HtmlString('a') }}"];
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
