<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\FrameworkCalledMethod;
use SanderMuller\Richter\Changes\MemberChange;
use SanderMuller\Richter\Tests\TestCase;

final class FrameworkCalledMethodTest extends TestCase
{
    private const string MODEL = 'class Book extends \Illuminate\Database\Eloquent\Model';

    private const string REQUEST = 'class StoreBook extends \Illuminate\Foundation\Http\FormRequest';

    private const string JOB = 'class PrintBook implements \Illuminate\Contracts\Queue\ShouldQueue';

    private const string COMPONENT = 'class BookList extends \Livewire\Component';

    private const string ATTRIBUTE = '\Illuminate\Database\Eloquent\Casts\Attribute';

    /** @return Iterator<string, array{0: string, 1: string, 2?: string}> the declaration of the class, the new method, and another member */
    public static function calledMethods(): Iterator
    {
        yield 'a constructor' => ['class Book', 'public function __construct() {}'];
        yield 'a magic method of an enum' => ['enum Size', 'public static function __callStatic($name, $arguments) {}'];
        yield 'an observer handler' => ['class BookObserver', 'public function forceDeleted() {}'];
        yield 'the broadcast condition of an event' => ['class BookAdded', 'public function broadcastWhen() {}'];
        yield 'the notification address of a trait' => ['trait IsReachable', 'public function routeNotificationForSms() {}'];
        yield 'the report() of an exception' => ['class BookIsGone extends \DomainException', 'public function report() {}'];
        yield 'the before() of a policy' => ['class BookPolicy', 'public function before() {}'];
        yield 'the terminate() of a middleware' => ['class LogBooks', 'public function terminate() {}', 'public function handle($request, $next) {}'];
        yield 'the retryUntil() of a job' => [self::JOB, 'public function retryUntil() {}'];
        yield 'the middleware() of a job that only dispatches' => ['class PrintBook', 'public function middleware() {}', 'use \Illuminate\Foundation\Bus\Dispatchable;'];
        yield 'the shouldQueue() of a listener' => ['class SendBook implements \Illuminate\Contracts\Queue\ShouldQueue', 'public function shouldQueue() {}'];
        yield 'the envelope() of a mailable' => ['class BookMail extends \Illuminate\Mail\Mailable', 'public function envelope() {}'];
        yield 'a channel of a notification' => ['class BookIsDue extends \Illuminate\Notifications\Notification', 'public function toMail() {}'];
        yield 'the after() of a form request' => [self::REQUEST, 'public function after() {}'];
        yield 'the withValidator() of a form request' => [self::REQUEST, 'public function withValidator($validator) {}'];
        yield 'the lock of a command' => ['class PrintBooks extends \Illuminate\Console\Command', 'public function isolatableId() {}'];
        yield 'a Livewire hook' => [self::COMPONENT, 'public function updatedTitle() {}'];
        yield 'the mount() of a Livewire component' => [self::COMPONENT, 'public function mount() {}'];
        yield 'a Livewire listener' => [self::COMPONENT, "#[\\Livewire\\Attributes\\On('book-added')] public function refreshList() {}"];
        yield 'a boot method by attribute' => ['trait Sorts', '#[\Illuminate\Database\Eloquent\Attributes\Boot] public static function addSorting() {}'];
        yield 'the boot method of a trait' => ['trait Sorts', 'public static function bootSorts() {}'];
        yield 'the rules() in a trait' => ['trait HasBookRules', 'public function rules() {}'];
        yield 'an accessor that uses the stored value' => [self::MODEL, 'protected function title(): ' . self::ATTRIBUTE . ' { return ' . self::ATTRIBUTE . '::get(fn ($value) => ucfirst($value)); }'];
        yield 'an accessor that sets a value' => [self::MODEL, 'protected function title(): ' . self::ATTRIBUTE . ' { return new ' . self::ATTRIBUTE . '(set: fn () => 1); }'];
        yield 'an accessor with a function from another place' => [self::MODEL, 'protected function title(): ' . self::ATTRIBUTE . ' { return ' . self::ATTRIBUTE . '::make($this->titled(...)); }'];
        yield 'an accessor of an attribute that the model names' => [self::MODEL, 'protected function subTitle(): ' . self::ATTRIBUTE . ' { return ' . self::ATTRIBUTE . '::get(fn () => 1); }', "protected \$fillable = ['sub_title'];"];
        yield 'an accessor that keeps the factory of the attribute' => [self::MODEL, 'protected function title(): ' . self::ATTRIBUTE . ' { $make = ' . self::ATTRIBUTE . '::get(...); return $make(ucfirst(...)); }'];
        yield 'an accessor with a nullable type' => [self::MODEL, 'protected function title(): ?' . self::ATTRIBUTE . ' { return ' . self::ATTRIBUTE . '::get(fn ($value) => ucfirst($value)); }'];
        yield 'an accessor of a timestamp' => [self::MODEL, 'protected function createdAt(): ' . self::ATTRIBUTE . ' { return ' . self::ATTRIBUTE . '::get(fn () => 1); }'];
        yield 'an accessor that reads its own attribute by name' => [self::MODEL, "public function getSubTitleAttribute() { return \$this->attributes['sub_title']; }"];
        yield 'the serialize() of a cast' => ['class Isbn implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes', 'public function serialize($model, $key, $value, $attributes) {}'];
        yield 'the extend() of a scope' => ['class Printed implements \Illuminate\Database\Eloquent\Scope', 'public function extend($builder) {}'];
        yield 'an older accessor that uses the stored value' => [self::MODEL, 'public function getTitleAttribute($value) { return ucfirst($value); }'];
        yield 'a mutator' => [self::MODEL, 'public function setTitleAttribute($value) {}'];
    }

    #[DataProvider('calledMethods')]
    #[Test]
    public function a_method_that_the_framework_looks_for_is_called(string $class, string $method, string $member = ''): void
    {
        $this->assertTrue($this->isCalled($class, $method, $member));
    }

    /** @return Iterator<string, array{0: string, 1: string, 2?: string}> the declaration of the class, the new method, and another member */
    public static function otherMethods(): Iterator
    {
        yield 'a method with its own name' => ['class Book', 'public function print() {}'];
        yield 'a serialize() outside a cast' => ['class Book', 'public function serialize() {}'];
        yield 'a render() outside an exception' => ['class Book', 'public function render() {}'];
        yield 'a failed() outside a job' => ['class Book', 'public function failed() {}'];
        yield 'a rules() outside a request' => ['class Book', 'public function rules() {}'];
        yield 'a before() outside a policy' => ['class Book', 'public function before() {}'];
        yield 'a terminate() of a class that handles nothing' => ['class Book', 'public function terminate() {}'];
        yield 'a new ability of a policy' => ['class BookPolicy', 'public function print() {}'];
        yield 'a new relation' => [self::MODEL, 'public function pages(): \Illuminate\Database\Eloquent\Relations\HasMany {}'];
        yield 'an accessor over other attributes' => [self::MODEL, 'protected function fullTitle(): ' . self::ATTRIBUTE . ' { return ' . self::ATTRIBUTE . "::get(fn (\$value, array \$attributes) => \$attributes['title']); }", "protected \$fillable = ['title'];"];
        yield 'a computed accessor with a name that starts as a mutator' => [self::MODEL, 'protected function settingsLabel(): ' . self::ATTRIBUTE . ' { return ' . self::ATTRIBUTE . '::get(fn () => 1); }'];
        yield 'a handler outside the listeners' => ['class Book', 'public function handleBookAdded($event) {}'];
        yield 'an older accessor over other attributes' => [self::MODEL, 'public function getFullTitleAttribute() { return $this->title; }'];
        yield 'an accessor outside a model' => ['class Book', 'public function getTitleAttribute($value) { return $value; }'];
        yield 'a method with an attribute of another package' => [self::COMPONENT, '#[\Livewire\Attributes\Computed] public function books() {}'];
        yield 'a method of an interface' => ['interface Observes', 'public function saved();'];
    }

    #[DataProvider('otherMethods')]
    #[Test]
    public function a_method_that_only_app_code_can_call_is_not(string $class, string $method, string $member = ''): void
    {
        $this->assertFalse($this->isCalled($class, $method, $member));
    }

    #[Test]
    public function a_new_handler_of_a_listener_is_called(): void
    {
        $source = static fn (string $method): string => "<?php\nnamespace App\\Listeners\\Books;\nclass SendBook {\n{$method}\n}";

        $this->assertTrue(FrameworkCalledMethod::isCalled('handleBookAdded', MemberChange::KIND_METHOD, 4, $source('public function handleBookAdded($event) {}'), $source('')));
    }

    #[Test]
    public function a_method_of_a_new_file_and_another_member_are_not_called(): void
    {
        $source = "<?php\nclass Book {\npublic function __construct() {}\n}";

        $this->assertFalse(FrameworkCalledMethod::isCalled('__construct', MemberChange::KIND_METHOD, 3, $source, null));
        $this->assertFalse(FrameworkCalledMethod::isCalled('saved', MemberChange::KIND_PROPERTY, 3, $source, $source));
    }

    private function isCalled(string $class, string $method, string $member): bool
    {
        $this->assertSame(1, preg_match('/function (\w+)/', $method, $name));
        $head = "<?php\nnamespace App\\Books;\n{$class} {\n";

        return FrameworkCalledMethod::isCalled($name[1], MemberChange::KIND_METHOD, 5, "{$head}{$member}\n{$method}\n}", "{$head}{$member}\n}");
    }
}
