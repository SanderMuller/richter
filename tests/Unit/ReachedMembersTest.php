<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Illuminate\Support\Facades\File;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\ReachedMembers;
use SanderMuller\Richter\Analysis\UntracedUses;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Graph\CodeGraph;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Which members of a class a test has to name. The classes are written to a file and loaded, because
 * visibility, parents and attributes are read by reflection.
 */
final class ReachedMembersTest extends TestCase
{
    private const string KIOSK = <<<'PHP'
        <?php
        namespace App\Kiosks;

        use Illuminate\Database\Eloquent\Casts\Attribute;
        use Illuminate\Database\Eloquent\Model;
        use Illuminate\Database\Eloquent\Relations\HasMany;

        #[\Attribute]
        final class Hook {}

        trait Prints
        {
            public function print(): void {}
            public function scan(): void {}
            public function fax(): void {}
        }

        abstract class Desk
        {
            public function open(): void {}
        }

        final class Counter extends Desk
        {
            use Prints { scan as scanTicket; fax as private sendFax; }

            public const string NAME = 'counter';

            public function sell(): void {}
            public function refund(): void {}
            public function handle(): void {}
            public function created(): void {}
            #[Hook]
            public function hooked(): void {}
            #[\Override]
            public function open(): void {}
            protected function settle(): void {}
            private function total(): void {}
        }

        final class Export implements \JsonSerializable
        {
            public function rows(): array { return []; }
            public function jsonSerialize(): mixed { return []; }
        }

        final class CounterController
        {
            public function store(): void {}
        }

        enum Size: string
        {
            case Small = 's';

            public function label(): string { return ''; }
        }

        class Ticket extends Model
        {
            public function void(): void {}
            public function scopeOpen($query): void {}
            public function toArray(): array { return []; }
            public function getTitleAttribute(): string { return ''; }
            public function code(): Attribute { return Attribute::make(); }
            public function lines() { return $this->hasMany(self::class); }
            public function typedLines(): HasMany { return $this->hasMany(self::class); }
            public static function booted(): void {}
            public function broadcastWith(): array { return []; }
            public function getAuthIdentifierForBroadcasting(): string { return ''; }
        }

        class Label
        {
            public function __invoke(): void {}
            public function compose($view): void {}
            public function subscribe($events): void {}
            public function terminate(): void {}
            public function before(): void {}
            public function register(): void {}
            public function updated(): void {}
            public function deleting(): void {}
            public function restored(): void {}
        }

        trait PrintsTwice
        {
            use Prints { print as printTwice; }
        }

        class Kiosk
        {
            use PrintsTwice;
        }

        class SeasonTicket extends Ticket
        {
            public function setTitleAttribute($value): void {}
            public function routeNotificationForMail(): string { return ''; }
            public function receivesBroadcastNotificationsOn(): string { return ''; }
            public function initializeAudits(): void {}
            public function renew(): void {}
        }
        PHP;

    protected function setUp(): void
    {
        parent::setUp();

        if (class_exists('App\Kiosks\Counter')) {
            return;
        }

        $file = sys_get_temp_dir() . '/richter-kiosks-' . bin2hex(random_bytes(8)) . '.php';
        File::put($file, self::KIOSK);

        try {
            require_once $file;
        } finally {
            File::delete($file);
        }
    }

    /** @return Iterator<string, array{string, list<string>, list<string>}> */
    public static function namedMembers(): Iterator
    {
        yield 'a public method' => ['Counter', ['Counter::sell'], ['sell']];
        yield 'two public methods' => ['Counter', ['Counter::sell', 'Counter::refund'], ['refund', 'sell']];
        yield 'a method of a trait' => ['Counter', ['Prints::print'], ['print']];
        yield 'a method of a trait that another trait gives a second name' => ['Kiosk', ['Prints::print'], ['print', 'printTwice']];
        yield 'a method of a trait that the class gives a second name' => ['Counter', ['Prints::scan'], ['scan', 'scanTicket']];
        yield 'a method of a parent, which an override replaces' => ['Counter', ['Desk::open'], ['open']];
        yield 'a scope, which runs without its prefix' => ['Ticket', ['Ticket::scopeOpen'], ['open', 'scopeOpen']];
        yield 'a method of a model that Eloquent does not have' => ['Ticket', ['Ticket::void'], ['void']];
        yield 'a method of an enum' => ['Size', ['Size::label'], ['label']];
    }

    /**
     * @param  list<string>  $reached
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('namedMembers')]
    public function a_public_method_has_to_be_named(string $class, array $reached, array $expected): void
    {
        $this->assertEqualsCanonicalizing($expected, $this->namesFor($class, $reached) ?? []);
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function unnamedMembers(): Iterator
    {
        yield 'a private method' => ['Counter', ['Counter::sell', 'Counter::total']];
        yield 'a method of a trait that the class gives a private name' => ['Counter', ['Prints::fax']];
        yield 'a protected method' => ['Counter', ['Counter::settle']];
        yield 'a handler' => ['Counter', ['Counter::handle']];
        yield 'a model event name' => ['Counter', ['Counter::created']];
        yield 'a method with an attribute' => ['Counter', ['Counter::hooked']];
        yield 'a constant' => ['Counter', ['Counter::NAME']];
        yield 'a method that is gone' => ['Counter', ['Counter::removed']];
        yield 'a class built on a package type' => ['Export', ['Export::rows']];
        yield 'a controller' => ['CounterController', ['CounterController::store']];
        yield 'an enum case' => ['Size', ['Size::Small']];
        yield 'a method Eloquent has' => ['Ticket', ['Ticket::toArray']];
        yield 'a boot method' => ['Ticket', ['Ticket::booted']];
        yield 'a method that a broadcast of the model calls' => ['Ticket', ['Ticket::broadcastWith']];
        yield 'a method that a broadcaster calls on a user' => ['Ticket', ['Ticket::getAuthIdentifierForBroadcasting']];
        yield 'an accessor' => ['Ticket', ['Ticket::getTitleAttribute']];
        yield 'an attribute accessor' => ['Ticket', ['Ticket::code']];
        yield 'a relation' => ['Ticket', ['Ticket::lines']];
        yield 'a relation the graph does not know' => ['Ticket', ['Ticket::typedLines']];
        yield 'a class with no reached member' => ['Counter', ['Ticket::void']];
        yield 'a class that does not load' => ['Missing', ['Missing::run']];
        yield 'a magic method' => ['Label', ['Label::__invoke']];
        yield 'the method of a view composer' => ['Label', ['Label::compose']];
        yield 'the method of an event subscriber' => ['Label', ['Label::subscribe']];
        yield 'the method of a terminable middleware' => ['Label', ['Label::terminate']];
        yield 'the method that a policy runs first' => ['Label', ['Label::before']];
        yield 'the method of a service provider' => ['Label', ['Label::register']];
        yield 'an observer method for an update' => ['Label', ['Label::updated']];
        yield 'an observer method before a delete' => ['Label', ['Label::deleting']];
        yield 'an observer method for a restore' => ['Label', ['Label::restored']];
        yield 'a mutator' => ['SeasonTicket', ['SeasonTicket::setTitleAttribute']];
        yield 'the route of a notification channel' => ['SeasonTicket', ['SeasonTicket::routeNotificationForMail']];
        yield 'the broadcast channel of a notification' => ['SeasonTicket', ['SeasonTicket::receivesBroadcastNotificationsOn']];
        yield 'an initializer of a trait' => ['SeasonTicket', ['SeasonTicket::initializeAudits']];
    }

    /** @param  list<string>  $reached */
    #[Test]
    #[DataProvider('unnamedMembers')]
    public function a_member_that_runs_without_its_name_makes_every_import_count(string $class, array $reached): void
    {
        $this->assertNull($this->namesFor($class, $reached));
    }

    #[Test]
    public function a_method_of_the_class_that_calls_a_reached_one_counts_past_the_depth_limit(): void
    {
        $edges = [
            ['source' => 'App\Kiosks\Counter::refund', 'target' => 'App\Kiosks\Counter::sell', 'type' => 'instance-call'],
            ['source' => 'App\Kiosks\Ticket::void', 'target' => 'App\Kiosks\Counter::refund', 'type' => 'instance-call'],
        ];

        $this->assertEqualsCanonicalizing(['sell', 'refund'], $this->namesFor('Counter', ['Counter::sell'], $edges) ?? []);
    }

    #[Test]
    public function a_class_that_is_linked_to_the_change_itself_makes_every_import_count(): void
    {
        $edge = static fn (string $type): array => [['source' => 'App\Kiosks\Ticket', 'target' => 'App\Kiosks\Counter::sell', 'type' => $type]];

        $this->assertNull($this->namesFor('Ticket', ['Ticket::void', 'Counter::sell'], $edge('model-event')));
        $this->assertSame(['void'], $this->namesFor('Ticket', ['Ticket::void', 'Counter::sell'], $edge('model-relationship')));
    }

    #[Test]
    public function without_a_graph_every_import_counts(): void
    {
        $this->assertNull(new ReachedMembers(['App\Kiosks\Counter::sell'], null, [], new UntracedUses(null, base_path()))->namesFor('App\Kiosks\Counter'));
    }

    #[Test]
    public function a_parent_that_is_linked_to_the_change_makes_every_import_count(): void
    {
        $edges = [['source' => 'App\Kiosks\Ticket', 'target' => 'App\Kiosks\Counter::sell', 'type' => 'model-to-observer']];
        $this->assertNull($this->namesFor('SeasonTicket', ['SeasonTicket::renew', 'Counter::sell'], $edges));
    }

    #[Test]
    public function a_model_event_handler_of_a_parent_is_no_link_of_the_child(): void
    {
        // Eloquent names an event after the class of the model, so a `Ticket::saved(...)` handler does not run for a `SeasonTicket`.
        $edges = [['source' => 'App\Kiosks\Ticket', 'target' => 'App\Kiosks\Counter::sell', 'type' => 'model-event']];
        $this->assertSame(['renew'], $this->namesFor('SeasonTicket', ['SeasonTicket::renew', 'Counter::sell'], $edges));
    }

    #[Test]
    public function one_changed_method_that_the_graph_does_not_see_used_is_enough(): void
    {
        $changed = $this->changed([['sell', MemberChange::KIND_METHOD, MemberChange::CHANGE_MODIFIED], ['refund', MemberChange::KIND_METHOD, MemberChange::CHANGE_MODIFIED]]);
        $view = base_path('resources/views/kiosk-refund.blade.php');
        File::ensureDirectoryExists(dirname($view));
        File::put($view, '<p>{{ $counter->refund() }}</p>');

        try {
            $this->assertNull($this->namesFor('Counter', ['Counter::sell', 'Counter::refund'], changed: $changed));
        } finally {
            File::delete($view);
        }
    }

    #[Test]
    public function each_member_that_calls_a_reached_one_is_asked_for_at_any_distance(): void
    {
        $edge = static fn (string $a, string $b): array => ['source' => "App\\Kiosks\\Counter::{$a}", 'target' => "App\\Kiosks\\Counter::{$b}", 'type' => 'instance-call'];
        $this->assertEqualsCanonicalizing(['sell', 'refund', 'open'], $this->namesFor('Counter', ['Counter::sell'], [$edge('refund', 'sell'), $edge('open', 'refund')]) ?? []);
        $this->assertNull($this->namesFor('Counter', ['Counter::sell'], [$edge('refund', 'sell'), $edge('open', 'refund'), $edge('settle', 'open')]));
    }

    #[Test]
    public function a_changed_class_asks_for_its_changed_and_its_added_methods(): void
    {
        $changed = $this->changed([['sell', MemberChange::KIND_METHOD, MemberChange::CHANGE_MODIFIED], ['refund', MemberChange::KIND_METHOD, MemberChange::CHANGE_ADDED]]);

        $this->assertSame(['sell', 'refund'], $this->namesFor('Counter', ['Counter::sell'], changed: $changed));
    }

    #[Test]
    public function a_changed_class_asks_for_a_method_that_calls_the_changed_one_too(): void
    {
        $edges = [['source' => 'App\Kiosks\Counter::refund', 'target' => 'App\Kiosks\Counter::sell', 'type' => 'instance-call']];
        $changed = $this->changed([['sell', MemberChange::KIND_METHOD, MemberChange::CHANGE_MODIFIED]]);

        $this->assertEqualsCanonicalizing(['sell', 'refund'], $this->namesFor('Counter', ['Counter::sell'], $edges, $changed) ?? []);
    }

    /** @return Iterator<string, array{0: list<array{string, string, string}>, 1?: list<string>, 2?: bool}> */
    public static function changesOfTheWholeClass(): Iterator
    {
        $sell = ['sell', MemberChange::KIND_METHOD, MemberChange::CHANGE_MODIFIED];

        yield 'a constant' => [[$sell, ['NAME', MemberChange::KIND_CONSTANT, MemberChange::CHANGE_MODIFIED]]];
        yield 'an added constant' => [[$sell, ['NAME', MemberChange::KIND_CONSTANT, MemberChange::CHANGE_ADDED]]];
        yield 'a property' => [[$sell, ['rows', MemberChange::KIND_PROPERTY, MemberChange::CHANGE_MODIFIED]]];
        yield 'the declaration' => [[$sell, ['', MemberChange::KIND_CLASS, MemberChange::CHANGE_MODIFIED]]];
        yield 'no member' => [[]];
        yield 'another seed' => [[$sell], ['App\Kiosks\Counter']];
        yield 'a property with the name of a method' => [[['sell', MemberChange::KIND_PROPERTY, MemberChange::CHANGE_MODIFIED]]];
        yield 'another seed that is a member' => [[$sell], ['App\Kiosks\Counter::refund']];
        yield 'a new file' => [[['sell', MemberChange::KIND_METHOD, MemberChange::CHANGE_ADDED]], [], true];
        yield 'a removed method' => [[['close', MemberChange::KIND_METHOD, MemberChange::CHANGE_REMOVED]]];
        yield 'a removed override, which a method of the parent called' => [[['open', MemberChange::KIND_METHOD, MemberChange::CHANGE_REMOVED]]];
    }

    /**
     * @param  list<array{string, string, string}>  $members
     * @param  list<string>  $directSeeds
     */
    #[Test]
    #[DataProvider('changesOfTheWholeClass')]
    public function a_change_that_is_not_only_to_methods_makes_every_import_count(array $members, array $directSeeds = [], bool $isNewFile = false): void
    {
        $this->assertNull($this->namesFor('Counter', ['Counter::sell'], changed: $this->changed($members, $directSeeds, $isNewFile)));
    }

    #[Test]
    public function a_changed_method_that_the_app_uses_out_of_sight_of_the_graph_makes_every_import_count(): void
    {
        $changed = $this->changed([['sell', MemberChange::KIND_METHOD, MemberChange::CHANGE_MODIFIED]]);
        $view = base_path('resources/views/kiosk-counter.blade.php');
        File::ensureDirectoryExists(dirname($view));
        File::put($view, '<p>{{ $counter->sell() }}</p>');

        try {
            $this->assertNull($this->namesFor('Counter', ['Counter::sell'], changed: $changed));
            $this->assertNull($this->namesFor('Counter', ['Counter::sell']), 'A class that only calls the change counts too.');
            $this->assertSame(['sell'], $this->namesFor('Counter', ['Counter::sell', 'Ticket::sell']), 'A name that two classes have is not checked for a class that only calls the change.');
        } finally {
            File::delete($view);
        }

        $this->assertSame(['sell'], $this->namesFor('Counter', ['Counter::sell'], changed: $changed));
    }

    /** @return Iterator<string, array{string, string}> */
    public static function typesThatGiveMembers(): Iterator
    {
        yield 'a trait' => ['Prints', 'print'];
        yield 'a parent' => ['Desk', 'open'];
    }

    #[Test]
    #[DataProvider('typesThatGiveMembers')]
    public function a_class_is_read_as_changed_when_a_type_it_takes_members_from_is(string $type, string $method): void
    {
        $modified = [$method, MemberChange::KIND_METHOD, MemberChange::CHANGE_MODIFIED];
        $onlyTheMethod = $this->changed([$modified], class: $type);
        $alsoAProperty = $this->changed([$modified, ['rows', MemberChange::KIND_PROPERTY, MemberChange::CHANGE_ADDED]], class: $type);

        $this->assertSame([$method], $this->namesFor('Counter', ["{$type}::{$method}"], changed: $onlyTheMethod));
        $this->assertNull($this->namesFor('Counter', ["{$type}::{$method}"], changed: $alsoAProperty));

        $view = base_path('resources/views/kiosk-desk.blade.php');
        File::ensureDirectoryExists(dirname($view));
        File::put($view, "<p>{{ \$counter->{$method}() }}</p>");

        try {
            $this->assertNull($this->namesFor('Counter', ["{$type}::{$method}"], changed: $onlyTheMethod));
        } finally {
            File::delete($view);
        }
    }

    /**
     * @param  list<array{string, string, string}>  $members  name, kind, change
     * @param  list<string>  $directSeeds
     * @return list<ChangedFileSymbols>
     */
    private function changed(array $members, array $directSeeds = [], bool $isNewFile = false, string $class = 'Counter'): array
    {
        return [new ChangedFileSymbols(
            "app/Kiosks/{$class}.php",
            "App\\Kiosks\\{$class}",
            array_map(static fn (array $member): MemberChange => new MemberChange(...[...$member, true]), $members),
            cosmeticOnly: false,
            directSeeds: $directSeeds,
            isNewFile: $isNewFile,
        )];
    }

    /**
     * @param  list<string>  $reached
     * @param  list<array{source: string, target: string, type: string}>  $edges
     * @param  list<ChangedFileSymbols>  $changed
     * @return list<string>|null
     */
    private function namesFor(string $class, array $reached, array $edges = [], array $changed = []): ?array
    {
        $edges[] = ['source' => 'App\Kiosks\Ticket::lines', 'target' => 'App\Kiosks\Ticket', 'type' => 'relation-to-model'];
        $nodes = array_map(static fn (string $node): string => "App\\Kiosks\\{$node}", $reached);

        $graph = new CodeGraph($edges, hasUnparseableFiles: false);

        return new ReachedMembers($nodes, $graph, $changed, new UntracedUses($graph, base_path()))->namesFor("App\\Kiosks\\{$class}");
    }
}
