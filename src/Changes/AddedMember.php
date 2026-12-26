<?php declare(strict_types=1);

namespace SanderMuller\Richter\Changes;

/** @internal */
final class AddedMember
{
    /**
     * How a member that did not exist at base classifies. It is ADDED, unless it changes what
     * untouched callers get: a method that overrides one the class inherits
     * ({@see InheritedMethodOverride}), a method that the framework runs without a call
     * ({@see FrameworkCalledMethod}), or a model's first declaration of a property Eloquent reads
     * ({@see ModelBehaviourProperty}). Each is MODIFIED.
     */
    public static function changeType(string $name, string $kind, int $line, string $headSrc, ?string $baseSrc, string $fqcn): string
    {
        if (InheritedMethodOverride::isOverride($name, $kind, $line, $headSrc, $baseSrc) || FrameworkCalledMethod::isCalled($name, $kind, $line, $headSrc, $baseSrc)) {
            return MemberChange::CHANGE_MODIFIED;
        }

        return ModelBehaviourProperty::additionChangeType($name, $kind, $headSrc, $baseSrc, $fqcn);
    }
}
