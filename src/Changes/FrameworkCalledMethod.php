<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

use Illuminate\Bus\Queueable as BusQueueable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\InteractsWithQueue;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use SanderMuller\Richter\Support\AppFiles;
use Throwable;

/**
 * Recognises the method addition that PHP, Laravel or Livewire runs without a call in the app: it looks
 * for the name with `method_exists()`, and no parent, interface or trait declares it. An observer that
 * gains `saved()` runs on each save that the old code already does, and an exception that gains
 * `render()` answers each request that already failed. So such a method has callers at base, and the
 * addition classifies as a modification of it. {@see InheritedMethodOverride} has the methods that a
 * type does declare.
 *
 * A name counts only on a class that builds on the type for which the framework looks for it, because
 * `failed()` and `render()` are ordinary names elsewhere. A trait counts on the name alone: the types of
 * its users are in other files. An accessor counts when it can replace a value that the model already
 * has ({@see ReplacingAccessor}).
 *
 * @internal
 */
final class FrameworkCalledMethod
{
    /** Names with this meaning on any class: magic methods, observer handlers, and what a notifiable or a broadcast event answers. */
    private const string ON_ANY_CLASS = '/^(?:__\w+'
        . '|creating|created|updating|updated|saving|saved|deleting|deleted|trashed|forceDeleting|forceDeleted|restoring|restored|replicating|retrieved'
        . '|routeNotificationFor\w*|receivesBroadcastNotificationsOn|getAuthIdentifierForBroadcasting|broadcast[A-Z]\w*|dontBroadcastToCurrentUser|shouldBroadcastNow)$/';

    private const string ON_QUEUED = '/^(?:handle|middleware|failed|backoff|tries|retryUntil|displayName|tags|queue|should(?:Queue|FailOnTimeout)|unique(?:Id|For|Via)'
        . '|debounce(?:Id|Via)|deduplicat(?:ionId|or)|messageGroup|via(?:Queue|Connection)s?|with(?:Delay|Deduplicators|MessageGroups))$/';

    private const string ON_LIVEWIRE = '/^(?:boot|booted|initialize|mount|hydrate|dehydrate|updating|updated|rendering|rendered|exception|queryString|(?:before|after)(?=[A-Z]))\w*$'
        . '|^(?:render|placeholder|rules|messages|validationAttributes|validationCustomValues|pagination(?:Simple)?View)$/';

    /** @var list<array{types: list<string>, names: string}> */
    private const array ON_TYPES = [
        ['types' => [Throwable::class], 'names' => '/^(?:render|report|context)$/'],
        ['types' => [ShouldQueue::class, Dispatchable::class, BusQueueable::class, InteractsWithQueue::class, ShouldBroadcast::class], 'names' => self::ON_QUEUED],
        ['types' => [Mailable::class], 'names' => '/^(?:build|envelope|content|attachments|headers)$/'],
        ['types' => [Notification::class], 'names' => '/^(?:via|to[A-Z]\w*|shouldSend|afterSending|databaseType|initialDatabaseReadAtValue)$/'],
        ['types' => [FormRequest::class], 'names' => '/^(?:rules|authorize|after|validator|withValidator)$/'],
        ['types' => [Command::class], 'names' => '/^(?:handle|isolatableId|isolationLockExpiresAt)$/'],
        ['types' => [JsonResource::class], 'names' => '/^paginationInformation$/'],
        ['types' => [CastsAttributes::class, CastsInboundAttributes::class], 'names' => '/^(?:serialize|compare|increment|decrement)$/'],
        ['types' => [Scope::class], 'names' => '/^extend$/'],
        ['types' => [ContextualAttribute::class], 'names' => '/^(?:resolve|after)$/'],
        ['types' => ['Livewire\\Component', 'Livewire\\Form'], 'names' => self::ON_LIVEWIRE],
    ];

    /** Attributes that make a framework run the method, whatever its name is. */
    private const array ATTRIBUTES = [
        'Illuminate\\Database\\Eloquent\\Attributes\\Boot',
        'Illuminate\\Database\\Eloquent\\Attributes\\Initialize',
        'Livewire\\Attributes\\On',
    ];

    /** Whether a method that did not exist at base, declared at `$line`, already has the framework as its caller. A new file has no base, so nothing ran it. */
    public static function isCalled(string $name, string $kind, int $line, string $headSrc, ?string $baseSrc): bool
    {
        if ($baseSrc === null || $kind !== MemberChange::KIND_METHOD) {
            return false;
        }

        $owner = DeclaringClass::at(AppFiles::parseResolved($headSrc) ?? [], $name, $line);

        if (! $owner instanceof ClassLike || $owner instanceof Interface_) {
            return false;
        }

        return preg_match(self::ON_ANY_CLASS, $name) === 1
            || self::isNamedForItsType($name, $owner)
            || self::hasRunningAttribute($name, $owner)
            || ReplacingAccessor::isOne($name, $owner, $baseSrc);
    }

    private static function isNamedForItsType(string $name, ClassLike $owner): bool
    {
        // A trait's `bootSoftThings()` runs when a model that uses the trait boots.
        if ($owner instanceof Trait_ && preg_match('/^(?:boot|initialize)[A-Z]/', $name) === 1) {
            return true;
        }

        // A policy and a middleware build on no type of the framework.
        if ($name === 'before' || $name === 'terminate') {
            return $owner instanceof Trait_ || ($name === 'before' ? str_ends_with((string) $owner->name, 'Policy') : $owner->getMethod('handle') !== null);
        }

        // Laravel registers each `handle*()` it finds in the directory of the listeners.
        if (str_starts_with($name, 'handle') && str_contains((string) $owner->namespacedName, '\\Listeners\\')) {
            return true;
        }

        return array_any(self::ON_TYPES, static fn (array $row): bool => preg_match($row['names'], $name) === 1 && ($owner instanceof Trait_ || DeclaringClass::buildsOn($owner, $row['types'])));
    }

    private static function hasRunningAttribute(string $name, ClassLike $owner): bool
    {
        foreach ($owner->getMethod($name)->attrGroups ?? [] as $group) {
            foreach ($group->attrs as $attribute) {
                if (in_array(AppFiles::resolveName($attribute->name), self::ATTRIBUTES, strict: true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
