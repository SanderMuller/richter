<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Eloquent runs a model's boot hooks and casts when it builds the model, and no call site names
 * them. A static query such as `Journal::find()` builds the model, and so does a factory.
 */
final class ModelLoadSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    /**
     * A model that a test loaded first keeps that shape for the process, so the case that needs a
     * member has a model of its own.
     *
     * @return Iterator<string, array{0: string, 1?: string, 2?: string}>
     */
    public static function queries(): Iterator
    {
        yield 'a method the model passes on' => ['Journal::find(1)?->headline'];
        yield 'a static method of the base model' => ['Journal::query()->count()'];
        yield 'a scope the model hides' => ['Digest::listed()->count()', 'Digest', "#[\\Illuminate\\Database\\Eloquent\\Attributes\\Scope]\n    protected function listed(\\Illuminate\\Database\\Eloquent\\Builder \$query): void\n    {\n        \$query->whereNotNull('listed_at');\n    }"];
    }

    #[Test]
    #[DataProvider('queries')]
    public function a_changed_cast_class_selects_the_tests_of_the_code_that_queries_the_model(string $query, string $model = 'Journal', string $members = ''): void
    {
        $this->journal($query, $members, $model);
        $this->change(['app/Casts/Headline.php' => [$this->cast('strtoupper'), $this->cast('strtolower')]]);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertEqualsCanonicalizing(['tests/Feature/JournalPageTest.php', 'tests/Feature/JournalTest.php'], $result['tests']);
    }

    #[Test]
    public function a_changed_boot_hook_selects_the_tests_of_the_code_that_queries_the_model(): void
    {
        $booted = static fn (string $column): string => "protected static function booted(): void\n    {\n        static::addGlobalScope('listed', fn (\$query) => \$query->whereNotNull('{$column}'));\n    }";
        $this->journal('Journal::query()->count()', $booted('listed_at'));
        $this->change(['app/Models/Journal.php' => [$this->model($booted('listed_at')), $this->model($booted('published_at'))]]);

        $this->assertContains('tests/Feature/JournalPageTest.php', $this->select()['tests']);
    }

    #[Test]
    public function a_static_call_that_builds_no_model_selects_nothing_for_it(): void
    {
        $this->journal('Journal::preventsLazyLoading()', '');
        $this->change(['app/Casts/Headline.php' => [$this->cast('strtoupper'), $this->cast('strtolower')]]);

        $result = $this->select();

        $this->assertSame(0, $result['exit']);
        $this->assertSame(['tests/Feature/JournalTest.php'], $result['tests']);
    }

    #[Test]
    public function a_factory_runs_the_query_hook_that_a_create_reads_the_connection_from(): void
    {
        $hook = static fn (string $column): string => "use HasFactory;\n\n    public function newQueryWithoutScopes()\n    {\n        return parent::newQueryWithoutScopes()->whereNotNull('{$column}');\n    }";
        $this->write('app/Models/Stand.php', "<?php\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Stand extends Model\n{\n    use HasFactory;\n}\n");
        $this->write('app/Models/Pamphlet.php', $this->model($hook('listed_at'), 'Pamphlet'));
        $this->write('database/factories/PamphletFactory.php', $this->factory('Pamphlet', '[]'));
        $this->write('database/factories/StandFactory.php', $this->factory('Stand', "['pamphlet_id' => \\App\\Models\\Pamphlet::factory()]"));
        $this->write('tests/Feature/StandTest.php', "<?php\nuse App\\Models\\Stand;\nit('stores a stand', fn () => expect(Stand::factory()->create())->not->toBeNull());\n");
        $this->autoload('App\\Models\\', 'app/Models/');
        $this->autoload('Database\\Factories\\', 'database/factories/');
        $this->change(['app/Models/Pamphlet.php' => [$this->model($hook('listed_at'), 'Pamphlet'), $this->model($hook('published_at'), 'Pamphlet')]]);

        $this->assertContains('tests/Feature/StandTest.php', $this->select()['tests']);
    }

    /** A journal that casts its headline, a controller that runs the query, and a test for each. */
    private function journal(string $query, string $members, string $model = 'Journal'): void
    {
        $this->write("app/Models/{$model}.php", $this->model($members, $model));
        $this->write('app/Casts/Headline.php', $this->cast('strtoupper'));
        $this->write('app/Http/Controllers/JournalController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\{$model};\n\nfinal class JournalController\n{\n    public function index(): mixed\n    {\n        return {$query};\n    }\n}\n");
        $this->write('routes/web.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/journals', [\\App\\Http\\Controllers\\JournalController::class, 'index'])->name('journals.index');\n");
        Route::get('/journals', static fn (): string => '')->name('journals.index');
        $this->write('tests/Feature/JournalPageTest.php', "<?php\nit('lists journals', fn () => \$this->get(route('journals.index'))->assertOk());\n");
        $this->write('tests/Feature/JournalTest.php', "<?php\nuse App\\Models\\{$model};\nit('builds a journal', fn () => expect(new {$model}())->toBeInstanceOf({$model}::class));\n");
        $this->write('tests/Feature/OtherTest.php', "<?php\nit('runs', fn () => expect(true)->toBeTrue());\n");
        $this->autoload('App\\Models\\', 'app/Models/');
        $this->autoload('App\\Casts\\', 'app/Casts/');
    }

    private function model(string $members, string $name = 'Journal'): string
    {
        return "<?php\nnamespace App\\Models;\n\nuse App\\Casts\\Headline;\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class {$name} extends Model\n{\n    {$members}\n\n    protected function casts(): array\n    {\n        return ['headline' => Headline::class];\n    }\n}\n";
    }

    private function cast(string $function): string
    {
        return "<?php\nnamespace App\\Casts;\n\nuse Illuminate\\Contracts\\Database\\Eloquent\\CastsAttributes;\n\nfinal class Headline implements CastsAttributes\n{\n    public function get(\$model, string \$key, mixed \$value, array \$attributes): string\n    {\n        return {$function}((string) \$value);\n    }\n\n    public function set(\$model, string \$key, mixed \$value, array \$attributes): mixed\n    {\n        return \$value;\n    }\n}\n";
    }

    private function factory(string $model, string $definition): string
    {
        return "<?php\nnamespace Database\\Factories;\n\nuse App\\Models\\{$model};\nuse Illuminate\\Database\\Eloquent\\Factories\\Factory;\n\nfinal class {$model}Factory extends Factory\n{\n    protected \$model = {$model}::class;\n\n    public function definition(): array\n    {\n        return {$definition};\n    }\n}\n";
    }
}
