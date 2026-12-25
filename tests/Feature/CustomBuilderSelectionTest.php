<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Every query of a model builds its custom query builder, but runs only the methods that Eloquent
 * calls and the ones the code names. So a changed method that the builder adds selects the tests of
 * the code that calls it, and the tests that import the model and use its name.
 *
 * A class loads once per process and the tests run in random order, so no test here writes a second
 * shape of a class that another test loads.
 */
final class CustomBuilderSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    private const string MODEL_TEST = 'tests/Feature/TrackTest.php';

    private const string PAGE_TEST = 'tests/Feature/ReleasedPageTest.php';

    private const string ALBUM_TEST = 'tests/Feature/AlbumPageTest.php';

    private const string QUERY_TEST = 'tests/Feature/TrackQueryTest.php';

    private const string LIVE_TEST = 'tests/Feature/LiveTrackTest.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('app/Models/Track.php', "<?php\nnamespace App\\Models;\n\nuse App\\Builders\\TrackBuilder;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass Track extends Model\n{\n    protected static string \$builder = TrackBuilder::class;\n}\n");
        $this->write('app/Models/LiveTrack.php', "<?php\nnamespace App\\Models;\n\nfinal class LiveTrack extends Track {}\n");
        $this->write('app/Models/Album.php', "<?php\nnamespace App\\Models;\n\nuse App\\Builders\\AlbumBuilder;\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Illuminate\\Database\\Eloquent\\Relations\\HasMany;\n\nfinal class Album extends Model\n{\n    protected static string \$builder = AlbumBuilder::class;\n\n    public function tracks(): HasMany\n    {\n        return \$this->hasMany(Track::class);\n    }\n}\n");
        // A second method of the name, so a test cannot be matched to the change by the name alone.
        $this->write('app/Builders/AlbumBuilder.php', "<?php\nnamespace App\\Builders;\n\nuse Illuminate\\Database\\Eloquent\\Builder;\n\nfinal class AlbumBuilder extends Builder\n{\n    public function released(): static\n    {\n        return \$this->whereNotNull('released_at');\n    }\n}\n");
        $this->write('app/Builders/TrackBuilder.php', $this->builder());
        $this->write('app/Builders/BaseBuilder.php', $this->baseBuilder('base'));
        $this->write('app/Builders/ReadsRows.php', $this->rowReader('row'));
        $this->write('app/Http/Controllers/ReleasedController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Album;\nuse App\\Models\\Track;\n\nfinal class ReleasedController\n{\n    public function index(): int\n    {\n        return Track::query()->released()->count() + Album::query()->released()->count();\n    }\n}\n");
        $this->write('app/Http/Controllers/AlbumController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Album;\n\nfinal class AlbumController\n{\n    public function show(Album \$album): int\n    {\n        return \$album->tracks->count();\n    }\n}\n");
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/released', [\\App\\Http\\Controllers\\ReleasedController::class, 'index'])->name('tracks.released');\nRoute::get('/albums/{album}', [\\App\\Http\\Controllers\\AlbumController::class, 'show'])->name('albums.show');\n");
        Route::get('/released', static fn (): string => '')->name('tracks.released');
        Route::get('/albums/{album}', static fn (): string => '')->name('albums.show');
        $this->write(self::MODEL_TEST, "<?php\nuse App\\Models\\Track;\nit('builds a track', fn () => expect(new Track())->toBeInstanceOf(Track::class));\n");
        $this->write(self::QUERY_TEST, "<?php\nuse App\\Models\\Track;\nit('finds a track', fn () => expect(Track::query()->released()->count())->toBe(0));\n");
        $this->write(self::LIVE_TEST, "<?php\nuse App\\Models\\LiveTrack;\nit('finds a live track', fn () => expect(LiveTrack::query()->released()->count())->toBe(0));\n");
        $this->write(self::PAGE_TEST, "<?php\nit('counts the released tracks', fn () => \$this->get(route('tracks.released'))->assertOk());\n");
        $this->write(self::ALBUM_TEST, "<?php\nit('shows an album', fn () => \$this->get(route('albums.show', 1))->assertOk());\n");
        $this->write('tests/Feature/OtherTest.php', "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n");
        $this->autoload('App\\Models\\', 'app/Models/');
        $this->autoload('App\\Builders\\', 'app/Builders/');
    }

    private function builder(string $column = 'released_at', string $table = 'tracks', string $limit = '10'): string
    {
        return "<?php\nnamespace App\\Builders;\n\nclass TrackBuilder extends BaseBuilder\n{\n    use ReadsRows;\n\n    protected int \$limit = {$limit};\n\n    public function released(): static\n    {\n        return \$this->whereNotNull('{$column}');\n    }\n\n    public function get(\$columns = ['*'])\n    {\n        return parent::get(\$columns)->each(fn () => '{$table}');\n    }\n}\n";
    }

    private function baseBuilder(string $value): string
    {
        return "<?php\nnamespace App\\Builders;\n\nuse Illuminate\\Database\\Eloquent\\Builder;\n\nabstract class BaseBuilder extends Builder\n{\n    public function find(\$id, \$columns = ['*'])\n    {\n        return parent::find('{$value}', \$columns);\n    }\n}\n";
    }

    private function rowReader(string $value): string
    {
        return "<?php\nnamespace App\\Builders;\n\ntrait ReadsRows\n{\n    public function first(\$columns = ['*'])\n    {\n        return parent::first(['{$value}']);\n    }\n}\n";
    }

    #[Test]
    public function a_changed_builder_method_leaves_out_the_tests_that_do_not_use_it(): void
    {
        $this->change(['app/Builders/TrackBuilder.php' => [$this->builder('published_at'), $this->builder()]]);

        $result = $this->select();

        $this->assertSame([], $result['reasons']);
        $this->assertSame(0, $result['exit']);
        $this->assertEqualsCanonicalizing([self::PAGE_TEST, self::QUERY_TEST, self::LIVE_TEST], $result['tests']);
    }

    #[Test]
    public function a_changed_builder_method_that_a_view_uses_counts_for_every_test_of_the_model(): void
    {
        $this->write('resources/views/tracks/index.blade.php', "{{ \$tracks->released()->count() }}\n");
        $this->change(['app/Builders/TrackBuilder.php' => [$this->builder('published_at'), $this->builder()]]);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertContains(self::MODEL_TEST, $result['tests']);
    }

    /** @return Iterator<string, array{string, string, string}> */
    public static function codeThatEveryQueryRuns(): Iterator
    {
        yield 'a package method that the builder replaces' => ['app/Builders/TrackBuilder.php', "'tracks'", "'songs'"];
        yield 'a property of the builder' => ['app/Builders/TrackBuilder.php', '$limit = 10', '$limit = 20'];
        yield 'a package method that a trait of the builder replaces' => ['app/Builders/ReadsRows.php', "'row'", "'old'"];
        yield 'a package method that the parent of the builder replaces' => ['app/Builders/BaseBuilder.php', "'base'", "'old'"];
    }

    #[Test]
    #[DataProvider('codeThatEveryQueryRuns')]
    public function a_change_that_every_query_runs_selects_the_tests_of_the_model_and_its_relations(string $file, string $head, string $base): void
    {
        $source = (string) file_get_contents(base_path($file));
        $this->change([$file => [str_replace($head, $base, $source), $source]]);

        $tests = $this->select()['tests'];

        $this->assertContains(self::MODEL_TEST, $tests);
        $this->assertContains(self::ALBUM_TEST, $tests);
        $this->assertNotContains('tests/Feature/OtherTest.php', $tests);
    }

    /** @return Iterator<string, array{string, string, string}> */
    public static function codeBehindTheListPage(): Iterator
    {
        yield 'a package method that the builder replaces, some calls away' => ['Song', "    public function get(\$columns = ['*'])\n    {\n        return parent::get(\$columns)->each(fn () => \\App\\Support\\Reads::outer());\n    }\n", 'app/Support/Reads.php'];
        yield 'a trait method that replaces a package method under an alias' => ['Cover', "    use ReadsNames { firstName as first; }\n", 'app/Builders/ReadsNames.php'];
        yield 'an added method of a trait that no typed code calls' => ['Remix', "    use ReadsNames;\n", 'app/Builders/ReadsNames.php'];
        yield 'an added method that only the builder itself calls' => ['Demo', "    public function recent(): static\n    {\n        return \$this->named();\n    }\n\n    public function named(): static\n    {\n        return \$this->where('name', 'new name');\n    }\n", 'app/Builders/DemoBuilder.php'];
    }

    #[Test]
    #[DataProvider('codeBehindTheListPage')]
    public function a_page_that_loads_the_relation_is_selected_where_no_typed_call_names_the_method(string $model, string $builder, string $changed): void
    {
        $this->write('app/Support/Reads.php', "<?php\nnamespace App\\Support;\n\nfinal class Reads\n{\n    public static function outer(): string\n    {\n        return self::middle();\n    }\n\n    public static function middle(): string\n    {\n        return self::inner();\n    }\n\n    public static function inner(): string\n    {\n        return 'new name';\n    }\n}\n");
        $this->write('app/Builders/ReadsNames.php', "<?php\nnamespace App\\Builders;\n\ntrait ReadsNames\n{\n    public function firstName(\$columns = ['*'])\n    {\n        return parent::first(['new name']);\n    }\n}\n");
        $this->autoload('App\\Support\\', 'app/Support/');
        $this->modelInAList($model, $builder);
        $source = (string) file_get_contents(base_path($changed));
        $this->change([$changed => [str_replace('new name', 'old name', $source), $source]]);

        $result = $this->select();

        $this->assertContains("tests/Feature/{$model}ListPageTest.php", $result['tests'], implode("\n", $result['reasons']));
    }

    #[Test]
    public function a_reached_builder_method_that_the_model_calls_on_an_untyped_query_counts_for_every_test_of_the_model(): void
    {
        $this->write('app/Support/Cutoff.php', "<?php\nnamespace App\\Support;\n\nfinal class Cutoff\n{\n    public static function column(): string\n    {\n        return 'released_at';\n    }\n}\n");
        $this->autoload('App\\Support\\', 'app/Support/');
        $this->modelInAList('Tune', "    public function released(): static\n    {\n        return \$this->whereNotNull(\\App\\Support\\Cutoff::column());\n    }\n", "    public function scopeFresh(\$query)\n    {\n        return \$query->released()->latest();\n    }\n");
        $this->write('tests/Feature/TuneTest.php', "<?php\nuse App\\Models\\Tune;\nit('finds a fresh tune', fn () => expect(Tune::query()->fresh()->count())->toBe(0));\n");
        $source = (string) file_get_contents(base_path('app/Support/Cutoff.php'));
        $this->change(['app/Support/Cutoff.php' => [str_replace('released_at', 'published_at', $source), $source]]);

        $this->assertContains('tests/Feature/TuneTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_test_that_calls_the_changed_method_on_a_relation_names_only_the_model_that_has_the_relation(): void
    {
        $this->write('tests/Feature/AlbumTracksTest.php', "<?php\nuse App\\Models\\Album;\nit('counts the released tracks', fn () => expect((new Album())->tracks()->released()->count())->toBe(0));\n");
        $this->write('tests/Feature/AlbumTest.php', "<?php\nuse App\\Models\\Album;\nit('builds an album', fn () => expect(new Album())->toBeInstanceOf(Album::class));\n");
        $this->change(['app/Builders/TrackBuilder.php' => [$this->builder('published_at'), $this->builder()]]);

        $tests = $this->select()['tests'];

        $this->assertContains('tests/Feature/AlbumTracksTest.php', $tests);
        $this->assertNotContains('tests/Feature/AlbumTest.php', $tests);
    }

    /** A model with its own query builder, and a page that reads the model through a relation. */
    private function modelInAList(string $model, string $builder, string $members = ''): void
    {
        $this->write("app/Builders/{$model}Builder.php", "<?php\nnamespace App\\Builders;\n\nuse Illuminate\\Database\\Eloquent\\Builder;\n\nfinal class {$model}Builder extends Builder\n{\n{$builder}}\n");
        $this->write("app/Models/{$model}.php", "<?php\nnamespace App\\Models;\n\nuse App\\Builders\\{$model}Builder;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class {$model} extends Model\n{\n    protected static string \$builder = {$model}Builder::class;\n\n{$members}}\n");
        $this->write("app/Models/{$model}List.php", "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Illuminate\\Database\\Eloquent\\Relations\\HasMany;\n\nfinal class {$model}List extends Model\n{\n    public function items(): HasMany\n    {\n        return \$this->hasMany({$model}::class);\n    }\n}\n");
        $this->write("app/Http/Controllers/{$model}ListController.php", "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\{$model}List;\n\nfinal class {$model}ListController\n{\n    public function show({$model}List \$list): int\n    {\n        return tap(\$list->items(), fn (\$query) => \$query->recent())->count();\n    }\n}\n");
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/lists/{list}', [\\App\\Http\\Controllers\\{$model}ListController::class, 'show'])->name('lists.show');\n");
        Route::get('/lists/{list}', static fn (): string => '')->name('lists.show');
        $this->write("tests/Feature/{$model}ListPageTest.php", "<?php\nit('shows a list', fn () => \$this->get(route('lists.show', 1))->assertOk());\n");
    }
}
