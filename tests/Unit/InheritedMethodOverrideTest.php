<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\ChangedSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Tests\TestCase;

final class InheritedMethodOverrideTest extends TestCase
{
    private const string ROUTE_KEY = "    public function getRouteKeyName(): string\n    {\n        return 'slug';\n    }\n";

    private ?string $workingTree = null;

    protected function tearDown(): void
    {
        if ($this->workingTree !== null) {
            File::deleteDirectory($this->workingTree);
        }

        parent::tearDown();
    }

    #[Test]
    public function an_added_method_the_framework_parent_already_gives_is_a_modification(): void
    {
        $result = $this->addTo(' extends \\Illuminate\\Database\\Eloquent\\Model', '', self::ROUTE_KEY);

        $this->assertFalse($result->hasOnlyAdditiveOrCosmeticChanges());
        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function an_added_static_hook_the_framework_parent_already_gives_is_a_modification(): void
    {
        $booted = "    protected static function booted(): void\n    {\n    }\n";

        $result = $this->addTo(' extends \\Illuminate\\Database\\Eloquent\\Model', '', $booted);

        $this->assertSame([['booted', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function an_added_method_a_package_trait_already_gives_is_a_modification(): void
    {
        $when = "    public function when(\$value = null, ?callable \$callback = null, ?callable \$default = null): static\n    {\n        return \$this;\n    }\n";

        $result = $this->addTo('', "    use \\Illuminate\\Support\\Traits\\Conditionable;\n\n", $when);

        $this->assertSame([['when', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function an_added_method_with_a_new_name_stays_additive(): void
    {
        $label = "    public function label(): string\n    {\n        return 'a';\n    }\n";

        $result = $this->addTo(' extends \\Illuminate\\Database\\Eloquent\\Model', '', $label);

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function an_app_parent_that_does_not_load_answers_from_its_source(): void
    {
        $this->writeApp('Support/BaseRecord.php', "<?php\n\nnamespace App\\Support;\n\nclass BaseRecord extends Base\n{\n}\n");
        $this->writeApp('Support/Base.php', "<?php\n\nnamespace App\\Support;\n\nclass Base\n{\n    public function getRouteKeyName(): string\n    {\n        return 'id';\n    }\n}\n");

        $result = $this->addTo(' extends \\App\\Support\\BaseRecord', '', self::ROUTE_KEY);

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result), 'the grandparent declares it');
    }

    #[Test]
    public function a_private_method_of_the_same_name_in_the_parent_is_not_overridden(): void
    {
        $this->writeApp('Support/Base.php', "<?php\n\nnamespace App\\Support;\n\nclass Base\n{\n    private function getRouteKeyName(): string\n    {\n        return 'id';\n    }\n}\n");

        $result = $this->addTo(' extends \\App\\Support\\Base', '', self::ROUTE_KEY);

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function an_app_parent_the_source_does_not_declare_it_in_stays_additive(): void
    {
        $this->writeApp('Support/Base.php', "<?php\n\nnamespace App\\Support;\n\nclass Base\n{\n}\n");

        $result = $this->addTo(' extends \\App\\Support\\Base', '', self::ROUTE_KEY);

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function a_parent_that_neither_loads_nor_reads_counts_as_giving_the_method(): void
    {
        $this->useWorkingTree();

        $result = $this->addTo(' extends \\App\\Support\\Missing', '', self::ROUTE_KEY);

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_method_added_to_a_trait_with_no_user_in_the_app_is_a_modification(): void
    {
        // Its users can live outside the app directory, so nothing says the addition is safe.
        $this->useWorkingTree();

        $result = $this->classify($this->trait(''), $this->trait(self::ROUTE_KEY), 'app/Models/Concerns/HasSlug.php');

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_method_added_to_a_trait_whose_user_inherits_it_is_a_modification(): void
    {
        $this->writeApp('Models/Post.php', "<?php\n\nnamespace App\\Models;\n\nuse App\\Models\\Concerns\\HasSlug;\n\nclass Post extends \\Illuminate\\Database\\Eloquent\\Model\n{\n    use HasSlug;\n}\n");

        $result = $this->classify($this->trait(''), $this->trait(self::ROUTE_KEY), 'app/Models/Concerns/HasSlug.php');

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_method_added_to_a_trait_whose_users_do_not_inherit_it_stays_additive(): void
    {
        $this->writeApp('Models/Post.php', "<?php\n\nnamespace App\\Models;\n\nuse App\\Models\\Concerns\\HasSlug;\n\nclass Post extends \\Illuminate\\Database\\Eloquent\\Model\n{\n    use HasSlug;\n}\n");
        $label = "    public function slugLabel(): string\n    {\n        return 'a';\n    }\n";

        $result = $this->classify($this->trait(''), $this->trait($label), 'app/Models/Concerns/HasSlug.php');

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function a_method_added_to_a_trait_that_a_trait_it_uses_already_gives_is_a_modification(): void
    {
        // The trait's own method wins over the one of the package trait, in each class that uses it.
        $this->writeApp('Models/Post.php', "<?php\n\nnamespace App\\Models;\n\nclass Post\n{\n    use Concerns\\HasSlug;\n}\n");
        $nested = "    use \\Illuminate\\Support\\Traits\\Conditionable;\n\n";
        $when = "    public function when(\$value = null, ?callable \$callback = null, ?callable \$default = null): static\n    {\n        return \$this;\n    }\n";

        $result = $this->classify($this->trait($nested), $this->trait($nested . $when), 'app/Models/Concerns/HasSlug.php');

        $this->assertSame([['when', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_method_with_a_new_name_added_to_a_trait_that_uses_a_trait_stays_additive(): void
    {
        $this->writeApp('Models/Post.php', "<?php\n\nnamespace App\\Models;\n\nclass Post\n{\n    use Concerns\\HasSlug;\n}\n");
        $nested = "    use \\Illuminate\\Support\\Traits\\Conditionable;\n\n";

        $result = $this->classify($this->trait($nested), $this->trait($nested . self::ROUTE_KEY), 'app/Models/Concerns/HasSlug.php');

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function a_method_added_to_a_trait_another_trait_uses_is_a_modification(): void
    {
        // The outer trait's users are one step further away, so the addition cannot be ruled out.
        $this->writeApp('Models/Concerns/HasRoutes.php', "<?php\n\nnamespace App\\Models\\Concerns;\n\ntrait HasRoutes\n{\n    use HasSlug;\n}\n");

        $result = $this->classify($this->trait(''), $this->trait(self::ROUTE_KEY), 'app/Models/Concerns/HasSlug.php');

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_user_file_that_does_not_parse_counts_as_inheriting(): void
    {
        $this->writeApp('Models/Post.php', "<?php\n\nnamespace App\\Models;\n\nclass Post extends \\Illuminate\\Database\\Eloquent\\Model\n{\n    use Concerns\\HasSlug;\n\n    public function broken(\n}\n");
        $this->writeApp('Models/Note.php', "<?php\n\nnamespace App\\Models;\n\nclass Note\n{\n    use Concerns\\HasSlug;\n}\n");

        $result = $this->classify($this->trait(''), $this->trait(self::ROUTE_KEY), 'app/Models/Concerns/HasSlug.php');

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_user_that_spells_the_trait_in_another_case_is_found(): void
    {
        $this->writeApp('Models/Post.php', "<?php\n\nnamespace App\\Models;\n\nclass Post extends \\Illuminate\\Database\\Eloquent\\Model\n{\n    use \\App\\Models\\Concerns\\hasslug;\n}\n");
        $this->writeApp('Models/Note.php', "<?php\n\nnamespace App\\Models;\n\nclass Note\n{\n    use Concerns\\HasSlug;\n}\n");

        $result = $this->classify($this->trait(''), $this->trait(self::ROUTE_KEY), 'app/Models/Concerns/HasSlug.php');

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_private_method_of_a_loaded_own_trait_is_replaced(): void
    {
        $method = "    private function slugSource(): string\n    {\n        return 'name';\n    }\n";

        $result = $this->addTo('', "    use \\SanderMuller\\Richter\\Tests\\Support\\HasPrivateSlugSource;\n\n", $method);

        $this->assertSame([['slugSource', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_private_trait_method_of_a_parent_read_from_source_stays_additive(): void
    {
        // A parent's private method is not inherited, also when the parent got it from a trait.
        $this->writeApp('Support/HasSource.php', "<?php\n\nnamespace App\\Support;\n\ntrait HasSource\n{\n    private function getRouteKeyName(): string\n    {\n        return 'id';\n    }\n}\n");
        $this->writeApp('Support/Base.php', "<?php\n\nnamespace App\\Support;\n\nclass Base\n{\n    use HasSource;\n}\n");

        $result = $this->addTo(' extends \\App\\Support\\Base', '', self::ROUTE_KEY);

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    private function trait(string $method): string
    {
        return "<?php\n\nnamespace App\\Models\\Concerns;\n\ntrait HasSlug\n{\n{$method}}\n";
    }

    #[Test]
    public function a_second_class_in_the_file_answers_for_its_own_methods(): void
    {
        $file = static fn (string $method): string => "<?php\n\nnamespace App\\Models;\n\nclass Article\n{\n}\n\nclass Draft extends \\Illuminate\\Database\\Eloquent\\Model\n{\n{$method}}\n";

        $result = $this->classify($file(''), $file(self::ROUTE_KEY));

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function an_anonymous_class_answers_for_its_own_methods(): void
    {
        // `save()` lands in the anonymous class, which has no parent, not in the model around it.
        $file = static fn (string $method): string => "<?php\n\nnamespace App\\Models;\n\nclass Article extends \\Illuminate\\Database\\Eloquent\\Model\n{\n    public function cast(): object\n    {\n        return new class {\n{$method}        };\n    }\n}\n";
        $save = "            public function save(): bool\n            {\n                return true;\n            }\n";

        $result = $this->classify($file(''), $file($save));

        $this->assertContains(['save', MemberChange::CHANGE_ADDED], $this->changes($result));
    }

    #[Test]
    public function a_one_line_method_that_builds_an_anonymous_class_answers_for_the_class_around_it(): void
    {
        // The anonymous class starts on the method's line, but the method belongs to the model.
        $result = $this->addTo(' extends \\Illuminate\\Database\\Eloquent\\Model', '', "    public function getRouteKeyName(): string { return (new class {})::class; }\n");

        $this->assertSame([['getRouteKeyName', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_private_method_of_an_own_trait_is_replaced(): void
    {
        // A trait's members are copied into the class, so the trait's own callers run the new body.
        $this->writeApp('Support/HasSlug.php', "<?php\n\nnamespace App\\Support;\n\ntrait HasSlug\n{\n    private function slugSource(): string\n    {\n        return 'title';\n    }\n}\n");
        $method = "    private function slugSource(): string\n    {\n        return 'name';\n    }\n";

        $result = $this->addTo('', "    use \\App\\Support\\HasSlug;\n\n", $method);

        $this->assertSame([['slugSource', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_method_added_under_a_trait_alias_is_a_modification(): void
    {
        $alias = "    public function whenever(): static\n    {\n        return \$this;\n    }\n";

        $result = $this->addTo('', "    use \\Illuminate\\Support\\Traits\\Conditionable { when as whenever; }\n\n", $alias);

        $this->assertSame([['whenever', MemberChange::CHANGE_MODIFIED]], $this->changes($result));
    }

    #[Test]
    public function a_parent_that_extends_itself_ends_the_walk(): void
    {
        $this->writeApp('Support/Base.php', "<?php\n\nnamespace App\\Support;\n\nclass Base extends Base\n{\n}\n");

        $result = $this->addTo(' extends \\App\\Support\\Base', '', self::ROUTE_KEY);

        $this->assertTrue($result->hasOnlyAdditiveOrCosmeticChanges());
    }

    #[Test]
    public function a_method_in_a_new_file_is_never_an_override(): void
    {
        $head = $this->source(' extends \\Illuminate\\Database\\Eloquent\\Model', '', self::ROUTE_KEY);

        $result = ChangedSymbols::classifyFile('app/Models/Article.php', $head, null, ['added' => $this->lines($head), 'removed' => []], isNew: true);

        $this->assertNotContains(['getRouteKeyName', MemberChange::CHANGE_MODIFIED], $this->changes($result));
    }

    private function addTo(string $extends, string $prefix, string $method): ChangedFileSymbols
    {
        return $this->classify($this->source($extends, $prefix, ''), $this->source($extends, $prefix, $method));
    }

    /** Classifies the change from `$base` to `$head`, whose differing lines form one added block. */
    private function classify(string $base, string $head, string $file = 'app/Models/Article.php'): ChangedFileSymbols
    {
        $baseLines = explode("\n", $base);
        $headLines = explode("\n", $head);
        $prefix = 0;

        while ($baseLines[$prefix] === $headLines[$prefix]) {
            ++$prefix;
        }

        $added = array_slice($this->lines($head), $prefix, count($headLines) - count($baseLines));

        return ChangedSymbols::classifyFile($file, $head, $base, ['added' => $added, 'removed' => []]);
    }

    private function source(string $extends, string $prefix, string $method): string
    {
        return "<?php\n\nnamespace App\\Models;\n\nclass Article{$extends}\n{\n{$prefix}{$method}}\n";
    }

    /** @return list<array{line: int, text: string}> */
    private function lines(string $source): array
    {
        $lines = [];

        foreach (explode("\n", $source) as $index => $text) {
            $lines[] = ['line' => $index + 1, 'text' => $text];
        }

        return $lines;
    }

    /** @return list<array{string, string}> */
    private function changes(ChangedFileSymbols $result): array
    {
        return array_map(static fn (MemberChange $member): array => [$member->name, $member->change], $result->members);
    }

    private function writeApp(string $relative, string $source): void
    {
        $path = $this->useWorkingTree() . '/app/' . $relative;
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $source);
    }

    private function useWorkingTree(): string
    {
        if ($this->workingTree === null) {
            $this->workingTree = sys_get_temp_dir() . '/richter-override-' . bin2hex(random_bytes(8));
            mkdir($this->workingTree . '/app', recursive: true);

            $app = $this->app;
            $this->assertInstanceOf(Application::class, $app);
            $app->setBasePath($this->workingTree);
        }

        return $this->workingTree;
    }
}
