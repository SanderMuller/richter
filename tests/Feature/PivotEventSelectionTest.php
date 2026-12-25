<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * A many-to-many relation with `->using(Membership::class)` saves and deletes a `Membership` when it
 * attaches, updates or detaches a row. That runs the event handlers and observers of `Membership`,
 * and neither the code nor the test names the class. A change to what they call selects the tests that
 * write through the relation.
 */
final class PivotEventSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    /** Test name => [its code, whether it writes the pivot]. */
    private const array TESTS = [
        'Attach' => ['$club->members()->attach($member)', true],
        'Detach' => ['$member->clubs()->detach($club)', true],
        'Sync' => ['$club->members()->sync([$member->id])', true],
        'SyncKeep' => ['$club->members()->syncWithoutDetaching([$member->id])', true],
        'SyncValues' => ['$club->members()->syncWithPivotValues([$member->id], [])', true],
        'Toggle' => ['$club->members()->toggle($member)', true],
        'UpdateRow' => ['$club->members()->updateExistingPivot($member->id, [])', true],
        'AttachOrFail' => ['$club->members()->attachOrFail($member)', true],
        'SaveRelated' => ['$club->members()->save($member)', true],
        'CreateRelated' => ['$club->members()->create()', true],
        'CreateRelatedOnNewLine' => ["\$club->members()\n    ->create()", true],
        'FactoryAttached' => ['Club::factory()->hasAttached(Member::factory())->create()', true],
        'FactoryHas' => ['Club::factory()->has(Member::factory())->create()', true],
        'FactoryHasOnNewLine' => ["Club::factory()\n    ->has(\n        Member::factory()->count(3)\n    )", true],
        'FactoryHasQualified' => ['Club::factory()->has(\App\Models\Clubs\Member::factory())', true],
        'FactoryHasNamed' => ['Club::factory()->has(factory: Member::factory())', true],
        'FactoryHasVariable' => ['$members = Member::factory(); Club::factory()->has($members)', true],
        'FactoryHasOther' => ["\$response->has('name')", false],
        'UpdatePivot' => ["\$club->members->first()->pivot->update(['role' => 'a'])", true],
        'ForceCreate' => ['$club->members()->forceCreate([])', true],
        'FactoryMagicHas' => ['Club::factory()->hasMembers(2)->create()', true],
        'FactoryState' => ['Club::factory()->withOwner()->create()', true],
        'FactoryStateThroughState' => ['Club::factory()->founded()->create()', true],
        'FactoryOtherState' => ['Club::factory()->closed()->create()', false],
        'CreateOnly' => ['Club::query()->create()', false],
        'ReadOnly' => ['$club->members()->count()', false],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->write('app/Models/Clubs/Membership.php', <<<'PHP'
            <?php
            namespace App\Models\Clubs;

            use Illuminate\Database\Eloquent\Relations\Pivot;

            final class Membership extends Pivot
            {
            }
            PHP);

        foreach (['Club' => ['Member', 'members'], 'Member' => ['Club', 'clubs']] as $model => [$related, $relation]) {
            $this->write("app/Models/Clubs/{$model}.php", <<<PHP
                <?php
                namespace App\Models\Clubs;

                use Illuminate\Database\Eloquent\Factories\HasFactory;
                use Illuminate\Database\Eloquent\Model;
                use Illuminate\Database\Eloquent\Relations\BelongsToMany;

                class {$model} extends Model
                {
                    use HasFactory;

                    public function {$relation}(): BelongsToMany
                    {
                        return \$this->belongsToMany({$related}::class)
                            ->withPivot('role')
                            ->using(Membership::class);
                    }
                }
                PHP);
        }

        $this->write('app/Models/Clubs/Badge.php', <<<'PHP'
            <?php
            namespace App\Models\Clubs;

            use Illuminate\Database\Eloquent\Model;

            final class Badge extends Model
            {
            }
            PHP);
        $this->write('app/Providers/ClubServiceProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;

            use App\Models\Clubs\Membership;
            use App\Models\Clubs\MembershipCache;
            use Illuminate\Support\ServiceProvider;

            final class ClubServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    Membership::created(MembershipCache::forget(...));
                    Membership::deleted(MembershipCache::forget(...));
                }
            }
            PHP);
        $this->write('database/factories/Clubs/ClubFactory.php', <<<'PHP'
            <?php
            namespace Database\Factories\Clubs;

            use App\Models\Clubs\Member;
            use Illuminate\Database\Eloquent\Factories\Factory;

            final class ClubFactory extends Factory
            {
                public function definition(): array
                {
                    return ['name' => 'a'];
                }

                public function closed(): static
                {
                    return $this->state(['closed' => true]);
                }

                public function withOwner(): static
                {
                    return $this->hasAttached(Member::factory(), ['role' => 'owner']);
                }

                public function founded(): static
                {
                    return $this->withOwner()->state(['founded' => true]);
                }
            }
            PHP);
        $this->autoload('App\\Models\\Clubs\\', 'app/Models/Clubs/');
        $this->autoload('Database\\Factories\\Clubs\\', 'database/factories/Clubs/');
    }

    #[Test]
    public function a_change_a_pivot_event_handler_calls_selects_the_tests_that_write_through_the_relation(): void
    {
        foreach (self::TESTS as $name => [$code]) {
            $this->write("tests/Feature/Clubs/{$name}Test.php", "<?php\nuse App\\Models\\Clubs\\{Club, Member};\nit('runs', function (Club \$club, Member \$member) {\n    {$code};\n});\n");
        }

        $this->write('tests/Feature/Clubs/PivotTest.php', "<?php\nuse App\\Models\\Clubs\\Membership;\nit('saves the pivot', fn () => new Membership()->save());\n");
        $this->write('tests/Feature/Clubs/BadgeTest.php', "<?php\nuse App\\Models\\Clubs\\Badge;\nit('attaches', fn (Badge \$badge) => \$badge->files()->attach(1));\n");
        $this->changeForget();

        $writing = array_keys(array_filter(self::TESTS, static fn (array $test): bool => $test[1]));
        $expected = array_map(static fn (string $name): string => "tests/Feature/Clubs/{$name}Test.php", [...$writing, 'Pivot']);
        sort($expected);

        $this->assertSame(['exit' => 0, 'tests' => $expected, 'reasons' => []], $this->select());
    }

    #[Test]
    public function explain_shortens_the_list_of_calls_that_write_the_pivot(): void
    {
        $this->write('tests/Feature/Clubs/ReadTest.php', "<?php\nuse App\\Models\\Clubs\\Club;\nit('reads', fn (Club \$club) => \$club->members()->count());\n");
        $this->changeForget();

        Artisan::call('richter:affected-tests', ['--explain' => 'tests/Feature/Clubs/ReadTest.php']);

        $this->assertMatchesRegularExpression('/Club \(it has a relation with a pivot class the change involves\), but uses no member that writes the pivot: (?:[^,\n]+, ){15}…/', Artisan::output());
    }

    #[Test]
    public function a_factory_that_always_attaches_selects_each_test_that_builds_its_model(): void
    {
        $this->write('database/factories/Clubs/MemberFactory.php', <<<'PHP'
            <?php
            namespace Database\Factories\Clubs;

            use App\Models\Clubs\Club;
            use App\Models\Clubs\Member;
            use Illuminate\Database\Eloquent\Factories\Factory;

            final class MemberFactory extends Factory
            {
                protected $model = Member::class;

                public function definition(): array
                {
                    return ['name' => 'a'];
                }

                public function configure(): static
                {
                    return $this->afterCreating(fn (Member $member) => $member->clubs()->attach(Club::query()->first()));
                }
            }
            PHP);
        $this->write('tests/Feature/Clubs/MemberTest.php', "<?php\nuse App\\Models\\Clubs\\Member;\nit('builds', fn () => Member::factory()->create());\n");
        $this->write('tests/Feature/Clubs/ClubTest.php', "<?php\nuse App\\Models\\Clubs\\Club;\nit('builds', fn () => Club::factory()->create());\n");
        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/Clubs/MemberTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_test_that_only_runs_an_action_that_attaches_is_selected(): void
    {
        $this->writeActions();
        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/Clubs/JoinClubTest.php', 'tests/Feature/Clubs/LeaveClubTest.php', 'tests/Feature/Clubs/RegisterMemberTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_pivot_class_in_place_of_the_table_counts_as_one_after_using(): void
    {
        foreach (['Club', 'Member'] as $model) {
            $source = (string) file_get_contents(base_path("app/Models/Clubs/{$model}.php"));
            $this->write("app/Models/Clubs/{$model}.php", str_replace(['->using(Membership::class)', '::class)'], ['', '::class, Membership::class)'], $source));
        }

        $this->writeActions();
        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/Clubs/JoinClubTest.php', 'tests/Feature/Clubs/LeaveClubTest.php', 'tests/Feature/Clubs/RegisterMemberTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function an_observer_method_selects_the_actions_whose_write_fires_its_event(): void
    {
        $this->writeActions();
        $observer = <<<'PHP'
            <?php
            namespace App\Models\Clubs;

            final class MembershipObserver
            {
                public function deleted(Membership $membership): void
                {
                    logger('left');
                }
            }
            PHP;
        $this->write('app/Models/Clubs/Membership.php', <<<'PHP'
            <?php
            namespace App\Models\Clubs;

            use Illuminate\Database\Eloquent\Attributes\ObservedBy;
            use Illuminate\Database\Eloquent\Relations\Pivot;

            #[ObservedBy(MembershipObserver::class)]
            final class Membership extends Pivot
            {
            }
            PHP);
        $this->change(['app/Models/Clubs/MembershipObserver.php' => [str_replace("'left'", "'gone'", $observer), $observer]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/Clubs/LeaveClubTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_change_that_a_replaced_eloquent_method_of_a_pivot_calls_selects_the_actions_that_write_it(): void
    {
        $this->writeActions();
        $this->write('app/Models/Clubs/Membership.php', <<<'PHP'
            <?php
            namespace App\Models\Clubs;

            use Illuminate\Database\Eloquent\Relations\Pivot;

            final class Membership extends Pivot
            {
                public function save(array $options = []): bool
                {
                    MembershipCache::forget($this);

                    return parent::save($options);
                }
            }
            PHP);
        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/Clubs/JoinClubTest.php', 'tests/Feature/Clubs/LeaveClubTest.php', 'tests/Feature/Clubs/RegisterMemberTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_changed_pivot_method_is_not_determinable_because_a_loaded_pivot_can_run_it_unseen(): void
    {
        $this->writeActions();
        $this->write('app/Models/Clubs/PromoteMember.php', "<?php\nnamespace App\\Models\\Clubs;\n\nfinal class PromoteMember\n{\n    public function execute(Club \$club): void\n    {\n        \$club->members->first()->pivot->update(['role' => 'owner']);\n    }\n}\n");
        $this->changeSave();

        $this->assertSame(2, $this->select()['exit']);
    }

    private function changeSave(): void
    {
        $pivot = <<<'PHP'
            <?php
            namespace App\Models\Clubs;

            use Illuminate\Database\Eloquent\Relations\Pivot;

            final class Membership extends Pivot
            {
                public function save(array $options = []): bool
                {
                    logger('saved');

                    return parent::save($options);
                }
            }
            PHP;

        $this->change(['app/Models/Clubs/Membership.php' => [str_replace("'saved'", "'stored'", $pivot), $pivot]]);
    }

    private function writeActions(): void
    {
        foreach (['JoinClub' => '$club->members()->attach($member)', 'LeaveClub' => '$club->members()->wherePivot(\'role\', \'guest\')->detach($member)', 'RegisterMember' => '$club->members()->create()', 'CountMembers' => '$club->members()->count()'] as $action => $code) {
            $this->write("app/Models/Clubs/{$action}.php", <<<PHP
                <?php
                namespace App\Models\Clubs;

                final class {$action}
                {
                    public function execute(Club \$club, ?Member \$member = null): void
                    {
                        {$code};
                    }
                }
                PHP);
            $this->write("tests/Feature/Clubs/{$action}Test.php", "<?php\nuse App\\Models\\Clubs\\{$action};\nit('runs', fn () => app()->call([new {$action}(), 'execute']));\n");
        }
    }

    private function changeForget(): void
    {
        $cache = <<<'PHP'
            <?php
            namespace App\Models\Clubs;

            final class MembershipCache
            {
                public static function forget(Membership $membership): void
                {
                    cache()->forget('members');
                }
            }
            PHP;

        $this->change(['app/Models/Clubs/MembershipCache.php' => [str_replace("'members'", "'clubs'", $cache), $cache]]);
    }
}
