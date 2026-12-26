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

        $this->assertMatchesRegularExpression('/Club \(a test can write a pivot class the change involves through it\), but uses no member that writes the pivot: (?:[^,\n]+, ){15}…/', Artisan::output());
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
    public function a_relation_that_narrows_another_one_writes_the_same_pivot(): void
    {
        $narrowed = "public function admins(): BelongsToMany\n    {\n        return \$this->members()->wherePivot('role', 'admin');\n    }\n\n    public function members(";
        $club = (string) file_get_contents(base_path('app/Models/Clubs/Club.php'));
        $this->write('app/Models/Clubs/Club.php', str_replace('public function members(', $narrowed, $club));
        $this->write('app/Models/Clubs/AddAdmin.php', "<?php\nnamespace App\\Models\\Clubs;\n\nfinal class AddAdmin\n{\n    public function execute(Club \$club, Member \$member): void\n    {\n        \$club->admins()->attach(\$member);\n    }\n}\n");
        $this->write('tests/Feature/Clubs/AddAdminTest.php', "<?php\nuse App\\Models\\Clubs\\AddAdmin;\nit('runs', fn () => app()->call([new AddAdmin(), 'execute']));\n");
        $this->write('tests/Feature/Clubs/AdminTest.php', "<?php\nuse App\\Models\\Clubs\\Club;\nit('creates', fn (Club \$club) => \$club->admins()->create());\n");
        $this->write('tests/Feature/Clubs/ReadTest.php', "<?php\nuse App\\Models\\Clubs\\Club;\nit('reads', fn (Club \$club) => \$club->admins()->count());\n");
        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/Clubs/AddAdminTest.php', 'tests/Feature/Clubs/AdminTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_relation_of_a_model_to_itself_writes_its_pivot(): void
    {
        $member = (string) file_get_contents(base_path('app/Models/Clubs/Member.php'));
        $this->write('app/Models/Clubs/HasFriends.php', "<?php\nnamespace App\\Models\\Clubs;\n\nuse Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany;\n\ntrait HasFriends\n{\n    public function friends(): BelongsToMany\n    {\n        return \$this->belongsToMany(self::class)->using(Membership::class);\n    }\n}\n");
        $this->write('app/Models/Clubs/Member.php', str_replace(['use HasFactory;', 'Club::class'], ["use HasFactory;\n    use HasFriends;", 'static::class'], $member));
        $this->write('app/Models/Clubs/Club.php', str_replace('->using(Membership::class)', '', (string) file_get_contents(base_path('app/Models/Clubs/Club.php'))));

        foreach (['Befriend' => 'friends', 'Invite' => 'clubs'] as $action => $relation) {
            $this->write("app/Models/Clubs/{$action}.php", "<?php\nnamespace App\\Models\\Clubs;\n\nfinal class {$action}\n{\n    public function execute(Member \$member): void\n    {\n        \$member->{$relation}()->attach(1);\n    }\n}\n");
            $this->write("tests/Feature/Clubs/{$action}Test.php", "<?php\nuse App\\Models\\Clubs\\{$action};\nit('runs', fn () => app()->call([new {$action}(), 'execute']));\n");
        }

        $this->write('tests/Feature/Clubs/FriendTest.php', "<?php\nuse App\\Models\\Clubs\\Member;\nit('attaches', fn (Member \$member) => \$member->friends()->create());\n");
        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/Clubs/BefriendTest.php', 'tests/Feature/Clubs/FriendTest.php', 'tests/Feature/Clubs/InviteTest.php'], 'reasons' => []], $this->select());
    }

    #[Test]
    public function a_factory_of_another_model_that_writes_the_pivot_selects_the_tests_that_build_that_model(): void
    {
        $factory = static fn (string $model, string $definition, string $state = ''): string => "<?php\nnamespace Database\\Factories\\Clubs;\n\nuse App\\Models\\Clubs\\{Club, Event, Ticket, Venue};\nuse Illuminate\\Database\\Eloquent\\Factories\\Factory;\n\nfinal class {$model}Factory extends Factory\n{\n    protected \$model = {$model}::class;\n\n    public function definition(): array\n    {\n        return [{$definition}];\n    }\n{$state}}\n";
        $this->write('database/factories/Clubs/EventFactory.php', $factory('Event', "'club_id' => Club::factory()->withOwner()"));
        $this->write('database/factories/Clubs/TicketFactory.php', $factory('Ticket', "'event_id' => self::event()", "\n    private static function event(): Factory\n    {\n        return Event::factory();\n    }\n"));
        $this->write('database/factories/Clubs/VenueFactory.php', $factory('Venue', "'name' => 'a'", "\n    public function booked(): static\n    {\n        return \$this->for(Club::factory()->founded());\n    }\n"));

        // These attach to another relation, which writes no `Membership`.
        $attaches = "\n    public function configure(): static\n    {\n        return \$this->afterCreating(fn (\$model) => \$model->files()->attach(1));\n    }\n";
        $this->write('database/factories/Clubs/BadgeFactory.php', str_replace('Club, Event', 'Badge, Club, Event', $factory('Badge', "'name' => 'a'", $attaches)));
        $this->write('database/factories/Clubs/AttachesFiles.php', "<?php\nnamespace Database\\Factories\\Clubs;\n\ntrait AttachesFiles\n{{$attaches}}\n");

        foreach (['Event', 'Ticket', 'Venue'] as $model) {
            $this->write("app/Models/Clubs/{$model}.php", "<?php\nnamespace App\\Models\\Clubs;\n\nuse Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class {$model} extends Model\n{\n    use HasFactory;\n}\n");
        }

        foreach (['Event' => 'Event::factory()->create()', 'Ticket' => 'Ticket::factory()->create()', 'Venue' => 'Venue::factory()->create()', 'VenueBooked' => 'Venue::factory()->booked()->create()', 'EventAttach' => '$files->attach(new Event())', 'Badge' => 'Badge::factory()->create()'] as $name => $code) {
            $this->write("tests/Feature/Clubs/{$name}Test.php", "<?php\nuse App\\Models\\Clubs\\{Badge, Event, Ticket, Venue};\nit('runs', fn (\$files) => {$code});\n");
        }

        $this->changeForget();

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/Clubs/EventTest.php', 'tests/Feature/Clubs/TicketTest.php', 'tests/Feature/Clubs/VenueBookedTest.php'], 'reasons' => []], $this->select());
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
