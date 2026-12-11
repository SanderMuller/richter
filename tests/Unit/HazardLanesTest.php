<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\Hazard;
use SanderMuller\Richter\Analysis\HazardFindings;
use SanderMuller\Richter\Analysis\Hazards\GuardCalls;
use SanderMuller\Richter\Analysis\Hazards\HazardLanes;
use SanderMuller\Richter\Analysis\Hazards\MiddlewareGroupHazards;
use SanderMuller\Richter\Analysis\ValidationRules;
use SanderMuller\Richter\Changes\ChangedFileSymbols;
use SanderMuller\Richter\Tests\TestCase;

final class HazardLanesTest extends TestCase
{
    /** @return list<Hazard> */
    private function lanes(string $file, string $head, string $base): array
    {
        return HazardLanes::for($file, isNew: false, headSrc: $head, baseSrc: $base)[0];
    }

    /** @return list<string> */
    private function addedTokens(string $file, string $head, string $base): array
    {
        return HazardLanes::for($file, isNew: false, headSrc: $head, baseSrc: $base)[1];
    }

    private function controller(string $body, string $constructor = ''): string
    {
        return "<?php\nnamespace App\\Http\\Controllers;\nuse Illuminate\\Support\\Facades\\Gate;\nclass PostController\n{\n{$constructor}\n    public function update(\$post)\n    {\n{$body}\n    }\n}\n";
    }

    // ---------------------------------------------------------------- auth

    #[Test]
    public function an_authorize_call_dropped_from_a_surviving_method_is_tier_three(): void
    {
        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller('        return $post;'),
            $this->controller("        \$this->authorize('update', \$post);\n        return \$post;"),
        );

        $this->assertCount(1, $hazards);
        $this->assertSame('auth', $hazards[0]->lane);
        $this->assertSame(3, $hazards[0]->tier);
        $this->assertSame('CWE-862', $hazards[0]->cwe);
        $this->assertSame('App\Http\Controllers\PostController::update', $hazards[0]->member);
    }

    #[Test]
    public function a_gate_facade_check_dropped_is_tier_three(): void
    {
        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller('        return $post;'),
            $this->controller("        abort_if(Gate::denies('publish', \$post), 403);\n        return \$post;"),
        );

        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertStringContainsString('ability:publish', $hazards[0]->evidence);
    }

    #[Test]
    public function rewriting_a_guard_without_losing_the_ability_draws_nothing(): void
    {
        // `Gate::denies('publish')` becomes `$user->cannot('publish')`. The ability is the same, so
        // comparing CALL SHAPES rather than abilities would report a removal that never happened.
        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller("        abort_if(\$post->user()->cannot('publish', \$post), 403);\n        return \$post;"),
            $this->controller("        abort_if(Gate::denies('publish', \$post), 403);\n        return \$post;"),
        );

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function auth_middleware_gone_from_a_controller_constructor_is_tier_three(): void
    {
        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller('        return $post;', "    public function __construct()\n    {\n    }\n"),
            $this->controller('        return $post;', "    public function __construct()\n    {\n        \$this->middleware('auth');\n    }\n"),
        );

        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertSame('CWE-306', $hazards[0]->cwe);
        $this->assertStringContainsString('middleware:auth', $hazards[0]->evidence);
    }

    #[Test]
    public function a_middleware_richter_does_not_recognise_as_a_guard_draws_nothing(): void
    {
        // Naming an application's own middleware a guard would be a guess, and a guess here is the
        // one thing this family never does.
        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller('        return $post;', "    public function __construct()\n    {\n    }\n"),
            $this->controller('        return $post;', "    public function __construct()\n    {\n        \$this->middleware('track-visits');\n    }\n"),
        );

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_form_request_authorize_reduced_to_return_true_is_tier_three(): void
    {
        $head = "<?php\nnamespace App\\Http\\Requests;\nuse Illuminate\\Foundation\\Http\\FormRequest;\nclass StorePostRequest extends FormRequest\n{\n    public function authorize(): bool { return true; }\n}\n";
        $base = "<?php\nnamespace App\\Http\\Requests;\nuse Illuminate\\Foundation\\Http\\FormRequest;\nclass StorePostRequest extends FormRequest\n{\n    public function authorize(): bool { return \$this->user()->can('create'); }\n}\n";

        $hazards = $this->lanes('app/Http/Requests/StorePostRequest.php', $head, $base);

        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertStringContainsString('return true;', $hazards[0]->evidence);
        // Nothing was NAMED, so nothing elsewhere in the diff can be this same guard arriving — an
        // empty token is what stops the whole-diff guard from silencing it.
        $this->assertSame([], $hazards[0]->removedTokens);
    }

    #[Test]
    public function an_authorize_that_already_returned_true_draws_nothing(): void
    {
        $source = "<?php\nnamespace App\\Http\\Requests;\nuse Illuminate\\Foundation\\Http\\FormRequest;\nclass StorePostRequest extends FormRequest\n{\n    public function authorize(): bool { return true; }\n    public function rules(): array { return ['title' => 'required']; }\n}\n";

        $this->assertSame([], $this->lanes('app/Http/Requests/StorePostRequest.php', $source, $source));
    }

    #[Test]
    public function a_deleted_policy_class_reports_once_not_once_per_method(): void
    {
        $base = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public function view(\$user, \$post): bool { return true; }\n    public function update(\$user, \$post): bool { return false; }\n    public function delete(\$user, \$post): bool { return false; }\n}\n";

        $hazards = $this->lanes('app/Policies/PostPolicy.php', '', $base);

        $this->assertCount(1, $hazards);
        $this->assertSame('App\Policies\PostPolicy', $hazards[0]->member);
        $this->assertSame('the policy class is gone', $hazards[0]->evidence);
    }

    #[Test]
    public function a_removed_policy_method_is_the_auth_lanes_not_the_contract_lanes(): void
    {
        // It is a guard, so it belongs at tier 3. Reporting the same deletion twice, at two tiers,
        // would read as two problems.
        $head = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public function view(\$user, \$post): bool { return true; }\n}\n";
        $base = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public function view(\$user, \$post): bool { return true; }\n    public function update(\$user, \$post): bool { return false; }\n}\n";

        $hazards = $this->lanes('app/Policies/PostPolicy.php', $head, $base);

        $this->assertSame(['auth'], array_column($hazards, 'lane'));
        $this->assertSame([3], array_column($hazards, 'tier'));
    }

    #[Test]
    public function a_guard_that_moved_between_two_methods_in_one_file_is_not_a_removal(): void
    {
        // The token is present in both file-wide sets, so a file-level difference would announce
        // nothing and the source method would report a removal. Counting additions per member is what
        // makes the destination visible to the whole-diff guard.
        $head = "<?php\nnamespace App\\Http\\Controllers;\nclass PostController\n{\n    public function update(\$post) { \$this->assertMayUpdate(\$post); return \$post; }\n    private function assertMayUpdate(\$post) { \$this->authorize('update', \$post); }\n}\n";
        $base = "<?php\nnamespace App\\Http\\Controllers;\nclass PostController\n{\n    public function update(\$post) { \$this->authorize('update', \$post); return \$post; }\n    private function assertMayUpdate(\$post) { }\n}\n";

        [$hazards, $tokens] = HazardLanes::for('app/Http/Controllers/PostController.php', isNew: false, headSrc: $head, baseSrc: $base);

        $this->assertContains('ability:update', $tokens);
        $this->assertSame(['auth'], array_column($hazards, 'lane'));
        $this->assertSame([], HazardFindings::for(
            [new ChangedFileSymbols('app/Http/Controllers/PostController.php', 'App\Http\Controllers\PostController', [], cosmeticOnly: false, hazards: $hazards, addedHazardTokens: $tokens)],
            enabledOverride: true,
        ));
    }

    #[Test]
    public function an_untouched_duplicate_guard_is_not_offered_as_an_added_token(): void
    {
        // Two methods check the same ability; the diff drops it from one. The token still exists in
        // the head, but the diff did not ADD it — offering it would let the untouched sibling suppress
        // the real removal, which is the whole-diff guard silencing exactly what it exists to pass.
        $body = static fn (string $update): string => "<?php\nnamespace App\\Http\\Controllers;\nclass PostController\n{\n    public function update(\$post) { {$update} return \$post; }\n    public function publish(\$post) { \$this->authorize('update', \$post); return \$post; }\n}\n";

        [$hazards, $tokens] = HazardLanes::for(
            'app/Http/Controllers/PostController.php',
            isNew: false,
            headSrc: $body(''),
            baseSrc: $body("\$this->authorize('update', \$post);"),
        );

        $this->assertNotContains('ability:update', $tokens);
        $this->assertSame(['App\Http\Controllers\PostController::update'], array_column($hazards, 'member'));
    }

    #[Test]
    public function a_removed_policy_method_is_named_by_its_constant_as_well_as_its_name(): void
    {
        // A caller may spell the ability either way. A project following the policy-constant
        // convention writes only `can(PostPolicy::DELETE)`, so a token holding the bare method name
        // alone could never match it, and moving the ability to a gate would read as a removed guard.
        // The constant is linked to the method by its literal VALUE, read from the policy's own
        // source — not by matching `DELETE` against `delete` by shape, which would be a guess.
        $head = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public const DELETE = 'delete';\n    public function view(\$user, \$post): bool { return true; }\n}\n";
        $base = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public const DELETE = 'delete';\n    public function view(\$user, \$post): bool { return true; }\n    public function delete(\$user, \$post): bool { return false; }\n}\n";

        $hazards = $this->lanes('app/Policies/PostPolicy.php', $head, $base);

        $this->assertSame(['ability:delete', 'ability:App\Policies\PostPolicy::DELETE'], $hazards[0]->removedTokens);
    }

    #[Test]
    public function a_policy_ability_moved_to_a_gate_in_the_same_diff_is_not_a_removal(): void
    {
        // End to end through the whole-diff guard: the policy method goes, and the controller starts
        // checking the same constant. That is a move, not a removal.
        $policyHead = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public const DELETE = 'delete';\n}\n";
        $policyBase = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public const DELETE = 'delete';\n    public function delete(\$user, \$post): bool { return false; }\n}\n";
        $controller = static fn (string $check): string => "<?php\nnamespace App\\Http\\Controllers;\nuse App\\Policies\\PostPolicy;\nclass PostController\n{\n    public function destroy(\$post) { {$check} return \$post; }\n}\n";

        [$policyHazards, $policyTokens] = HazardLanes::for('app/Policies/PostPolicy.php', isNew: false, headSrc: $policyHead, baseSrc: $policyBase);
        [$controllerHazards, $controllerTokens] = HazardLanes::for(
            'app/Http/Controllers/PostController.php',
            isNew: false,
            headSrc: $controller('abort_unless($this->user()->can(PostPolicy::DELETE, $post), 403);'),
            baseSrc: $controller(''),
        );

        $surviving = HazardFindings::for([
            new ChangedFileSymbols('app/Policies/PostPolicy.php', 'App\Policies\PostPolicy', [], cosmeticOnly: false, hazards: $policyHazards, addedHazardTokens: $policyTokens),
            new ChangedFileSymbols('app/Http/Controllers/PostController.php', 'App\Http\Controllers\PostController', [], cosmeticOnly: false, hazards: $controllerHazards, addedHazardTokens: $controllerTokens),
        ], enabledOverride: true);

        $this->assertSame([], $surviving);
    }

    #[Test]
    public function a_guard_the_head_side_still_holds_is_offered_as_an_added_token(): void
    {
        // The whole-diff guard needs this: the controller's removal is suppressed by whatever file
        // the ability arrived in, and this is how that file announces it.
        $tokens = $this->addedTokens(
            'app/Http/Requests/StorePostRequest.php',
            "<?php\nnamespace App\\Http\\Requests;\nclass StorePostRequest\n{\n    public function authorize(): bool { return \$this->user()->can('update'); }\n}\n",
            "<?php\nnamespace App\\Http\\Requests;\nclass StorePostRequest\n{\n    public function authorize(): bool { return true; }\n}\n",
        );

        $this->assertContains('ability:update', $tokens);
    }

    #[Test]
    public function a_policy_constant_ability_survives_a_rewrite_between_call_shapes(): void
    {
        // `cannot(Policy::DELETE)` becomes `can(Policy::DELETE)` — the same ability, the same policy,
        // inside the same callback. Keying the token on string literals alone made a class constant
        // fall back to the CALL's name, so `call:cannot` and `call:can` could never match and every
        // such rewrite read as a removed guard at tier 3. A codebase following Laravel's own
        // policy-constant convention has no string abilities at all, so the defence was off for all
        // of them.
        $body = static fn (string $check): string => "<?php\nnamespace App\\Http\\Controllers;\nuse App\\Policies\\PostPolicy;\nclass PostController\n{\n    public function destroy(\$post) { {$check} return \$post; }\n}\n";

        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $body('$this->user()->can(PostPolicy::DELETE, $post);'),
            $body('$this->user()->cannot(PostPolicy::DELETE, $post);'),
        );

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_check_moved_onto_a_helper_call_receiver_still_survives(): void
    {
        // The lane cannot prove `viewer()` returns a user. The ability written on both sides is what
        // shows the check survived.
        $body = static fn (string $check): string => "<?php\nnamespace App\\Livewire;\nuse App\\Policies\\PostPolicy;\nclass PostIndex\n{\n    public function destroy(\$post) { abort_unless({$check}, 403); return \$post; }\n}\n";

        foreach (['can', 'cannot', 'cant', 'canAny'] as $method) {
            $hazards = $this->lanes(
                'app/Livewire/PostIndex.php',
                $body("\$this->viewer()->{$method}(PostPolicy::UPDATE, \$post)"),
                $body("auth()->user()->{$method}(PostPolicy::UPDATE, \$post)"),
            );

            $this->assertSame([], $hazards, $method);
        }

        $hazards = $this->lanes(
            'app/Livewire/PostIndex.php',
            $body('$this->viewer()->can(PostPolicy::VIEW, $post)'),
            $body('auth()->user()->can(PostPolicy::UPDATE, $post)'),
        );

        $this->assertSame(['ability:App\\Policies\\PostPolicy::UPDATE'], array_merge(...array_column($hazards, 'removedTokens')));
    }

    #[Test]
    public function a_written_check_on_any_receiver_whose_answer_goes_unused_is_a_hazard(): void
    {
        $body = static fn (string $check): string => "<?php\nnamespace App\\Livewire;\nuse App\\Policies\\PostPolicy;\nclass PostIndex\n{\n    public function destroy(\$post) { {$check} return \$post; }\n}\n";

        $hazards = $this->lanes(
            'app/Livewire/PostIndex.php',
            $body('$this->viewer()->can(PostPolicy::UPDATE, $post);'),
            $body('abort_unless($this->viewer()->can(PostPolicy::UPDATE, $post), 403);'),
        );

        $this->assertSame(['nothing uses the answer of the authorization check `ability:App\\Policies\\PostPolicy::UPDATE` any more'], array_column($hazards, 'evidence'));
    }

    #[Test]
    public function a_removed_cant_check_is_a_removal(): void
    {
        $body = static fn (string $check): string => "<?php\nnamespace App\\Livewire;\nclass PostIndex\n{\n    public function destroy(\$post) { {$check} return \$post; }\n}\n";

        $hazards = $this->lanes('app/Livewire/PostIndex.php', $body(''), $body("abort_if(auth()->user()->cant('publish', \$post), 403);"));

        $this->assertSame([['ability:publish']], array_column($hazards, 'removedTokens'));
    }

    #[Test]
    public function an_ability_inside_a_closure_that_becomes_an_arrow_function_still_matches(): void
    {
        // The reported shape: the check lives inside an `->authorize(function () { … })` callback that
        // the diff rewrites as an arrow function, inverting `cannot … return false` to `can`. Both
        // forms have to be traversed, or the base token is found and the head one is not — which reads
        // as a removal just as surely as the constant fallback did.
        $base = "<?php\nnamespace App\\Livewire;\nuse App\\Policies\\PostPolicy;\nclass PostIndex\n{\n    public function actions()\n    {\n        return \$this->action()->authorize(function (\$post): bool {\n            if (auth()->user()->cannot(PostPolicy::DELETE, \$post)) {\n                return false;\n            }\n\n            return \$this->stillEditable(\$post);\n        });\n    }\n}\n";
        $head = "<?php\nnamespace App\\Livewire;\nuse App\\Policies\\PostPolicy;\nclass PostIndex\n{\n    public function actions()\n    {\n        return \$this->action()->authorize(fn (\$post): bool => auth()->user()->can(PostPolicy::DELETE, \$post));\n    }\n}\n";

        $this->assertSame([], $this->lanes('app/Livewire/PostIndex.php', $head, $base));
    }

    #[Test]
    public function swapping_one_constant_ability_for_another_is_a_removal(): void
    {
        // The under-fire with the same root as the false positive: two DIFFERENT abilities on the same
        // call shape both fell back to `call:can`, so exchanging one for the other cancelled out and
        // reported nothing. Distinct tokens make the swap visible.
        $body = static fn (string $ability): string => "<?php\nnamespace App\\Http\\Controllers;\nuse App\\Policies\\PostPolicy;\nclass PostController\n{\n    public function destroy(\$post) { \$this->user()->can(PostPolicy::{$ability}, \$post); return \$post; }\n}\n";

        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $body('VIEW'),
            $body('DELETE'),
        );

        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertStringContainsString('PostPolicy::DELETE', $hazards[0]->evidence);
    }

    #[Test]
    public function a_policy_constant_ability_genuinely_removed_still_fires(): void
    {
        // The inverse must keep working: the check going away entirely is a real removal.
        $body = static fn (string $check): string => "<?php\nnamespace App\\Http\\Controllers;\nuse App\\Policies\\PostPolicy;\nclass PostController\n{\n    public function destroy(\$post) { {$check} return \$post; }\n}\n";

        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $body(''),
            $body('$this->user()->cannot(PostPolicy::DELETE, $post);'),
        );

        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertStringContainsString('ability:App\Policies\PostPolicy::DELETE', $hazards[0]->evidence);
    }

    #[Test]
    public function a_policy_constant_ability_is_tokenised_on_its_resolved_class(): void
    {
        // Two files referencing the same constant must produce the same token, or a guard moving
        // between them cannot be recognised. The class is resolved, so an import and a fully
        // qualified reference agree.
        $imported = "<?php\nnamespace App\\Http\\Requests;\nuse App\\Policies\\PostPolicy;\nclass DeletePostRequest\n{\n    public function authorize(): bool { return \$this->user()->can(PostPolicy::DELETE); }\n}\n";
        $qualified = "<?php\nnamespace App\\Http\\Requests;\nclass DeletePostRequest\n{\n    public function authorize(): bool { return \$this->user()->can(\\App\\Policies\\PostPolicy::DELETE); }\n}\n";
        $without = "<?php\nnamespace App\\Http\\Requests;\nclass DeletePostRequest\n{\n    public function authorize(): bool { return true; }\n}\n";

        $fromImported = HazardLanes::for('app/Http/Requests/DeletePostRequest.php', isNew: false, headSrc: $imported, baseSrc: $without)[1];
        $fromQualified = HazardLanes::for('app/Http/Requests/DeletePostRequest.php', isNew: false, headSrc: $qualified, baseSrc: $without)[1];

        $this->assertSame(['ability:App\Policies\PostPolicy::DELETE'], $fromImported);
        $this->assertSame($fromImported, $fromQualified);
    }

    #[Test]
    public function a_can_call_with_a_computed_argument_on_something_that_is_not_a_user_is_not_a_guard(): void
    {
        // `$encoder->can($format)` is a capability question about an encoder. With no ability written
        // out, only the receiver could say it is authorization, and this one cannot.
        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller('        return $post;'),
            $this->controller("        \$encoder->can(\$format);\n        return \$post;"),
        );

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_removed_check_with_a_written_ability_on_any_receiver_is_a_removal(): void
    {
        $body = static fn (string $check): string => "<?php\nnamespace App\\Livewire;\nuse App\\Policies\\PostPolicy;\nclass PostIndex\n{\n    public function destroy(\$post) { {$check} return \$post; }\n}\n";

        foreach (['abort_unless($this->viewer()->can(PostPolicy::UPDATE, $post), 403);', 'abort_unless($this->post->author->can(PostPolicy::UPDATE), 403);'] as $check) {
            $hazards = $this->lanes('app/Livewire/PostIndex.php', $body(''), $body($check));

            $this->assertSame([['ability:App\\Policies\\PostPolicy::UPDATE']], array_column($hazards, 'removedTokens'), $check);
        }
    }

    #[Test]
    public function a_can_call_on_a_user_receiver_is_a_guard(): void
    {
        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller('        return $post;'),
            $this->controller("        \$request->user()->cannot('publish', \$post);\n        return \$post;"),
        );

        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertStringContainsString('ability:publish', $hazards[0]->evidence);
    }

    #[Test]
    public function a_policy_method_moved_to_a_gate_call_is_not_a_removal(): void
    {
        // The policy method's token has to be shaped like the ability every other lane emits, or the
        // whole-diff guard can never match it and a genuine move reports as a removal for ever.
        $policyHead = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public function view(\$user, \$post): bool { return true; }\n}\n";
        $policyBase = "<?php\nnamespace App\\Policies;\nclass PostPolicy\n{\n    public function view(\$user, \$post): bool { return true; }\n    public function update(\$user, \$post): bool { return false; }\n}\n";

        [$policyHazards] = HazardLanes::for('app/Policies/PostPolicy.php', isNew: false, headSrc: $policyHead, baseSrc: $policyBase);
        [, $controllerTokens] = HazardLanes::for(
            'app/Http/Controllers/PostController.php',
            isNew: false,
            headSrc: $this->controller("        \$this->authorize('update', \$post);\n        return \$post;"),
            baseSrc: $this->controller('        return $post;'),
        );

        $this->assertSame([['ability:update']], array_column($policyHazards, 'removedTokens'));
        $this->assertContains('ability:update', $controllerTokens);
    }

    #[Test]
    public function a_deleted_class_with_no_members_still_reports(): void
    {
        // Derived from the member map, an empty class has no rows to derive a deletion from — and
        // every `new` on it still breaks.
        $base = "<?php\nnamespace App\\Support;\nclass EmptyMarker\n{\n}\n";

        $hazards = $this->lanes('app/Support/EmptyMarker.php', '', $base);

        $this->assertSame(['App\Support\EmptyMarker'], array_column($hazards, 'member'));
        $this->assertSame('the class is gone', $hazards[0]->evidence);
    }

    private function formRequest(string $members): string
    {
        return "<?php\nnamespace App\\Http\\Requests;\nuse Illuminate\\Auth\\Access\\Response;\nuse Illuminate\\Foundation\\Http\\FormRequest;\nuse Illuminate\\Support\\Facades\\Gate;\nclass StorePostRequest extends FormRequest\n{\n{$members}\n    public function rules(): array { return []; }\n}\n";
    }

    #[Test]
    public function a_form_request_authorize_deleted_is_a_removed_guard(): void
    {
        // Without the method Laravel authorizes the request, so the deletion is `return true;` by
        // another route and cannot rank below it.
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->formRequest(''),
            $this->formRequest("    public function authorize(): bool { return Gate::allows('create'); }"),
        );

        $this->assertSame(['auth'], array_column($hazards, 'lane'));
        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertSame('CWE-862', $hazards[0]->cwe);
        $this->assertSame('App\Http\Requests\StorePostRequest::authorize', $hazards[0]->member);
        $this->assertSame(['ability:create'], $hazards[0]->removedTokens);
    }

    #[Test]
    public function a_deleted_authorize_with_a_written_ability_on_an_unproven_receiver_names_it(): void
    {
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->formRequest(''),
            $this->formRequest("    public function authorize(): bool { return \$this->viewer()->can('create'); }"),
        );

        $this->assertSame([['ability:create']], array_column(array_filter($hazards, static fn (Hazard $hazard): bool => $hazard->lane === 'auth'), 'removedTokens'));
    }

    #[Test]
    public function a_computed_check_on_an_unproven_receiver_does_not_stand_in_for_a_removed_one(): void
    {
        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller('        $this->encoder()->can($format) ?: abort(500);'),
            $this->controller('        abort_unless($request->user()->can($ability), 403);'),
        );

        $this->assertSame(['the authorization check `call:can` is gone from the body'], array_column($hazards, 'evidence'));
    }

    #[Test]
    public function a_check_whose_answer_was_already_unused_reports_nothing(): void
    {
        foreach (['$this->viewer()->can(\'publish\', $post);', "Gate::inspect('publish');"] as $check) {
            $hazards = $this->lanes(
                'app/Http/Controllers/PostController.php',
                $this->controller("        {$check}\n        \$seen = 1;"),
                $this->controller("        {$check}"),
            );

            $this->assertSame([], $hazards, $check);
        }
    }

    #[Test]
    public function cant_on_this_is_a_check(): void
    {
        $removed = $this->lanes('app/Http/Controllers/PostController.php', $this->controller(''), $this->controller("        abort_if(\$this->cant('publish'), 403);"));
        $rewritten = $this->lanes('app/Http/Controllers/PostController.php', $this->controller("        abort_if(\$this->cant('publish'), 403);"), $this->controller("        abort_if(\$this->cannot('publish'), 403);"));

        $this->assertSame([['ability:publish']], array_column($removed, 'removedTokens'));
        $this->assertSame([], $rewritten);
    }

    #[Test]
    public function a_check_on_an_unproven_receiver_moved_to_another_class_is_still_a_removal(): void
    {
        // Elsewhere, the same word on an unproven receiver may ask something else, so it answers for
        // its own class only.
        $path = 'app/Livewire/PostIndex.php';
        $check = 'abort_unless($this->viewer()->can(\'publish\'), 403);';
        $source = static fn (string $index, string $edit): string => "<?php\nnamespace App\\Livewire;\nclass PostIndex\n{\n    public function destroy() { {$index} }\n}\nclass PostEdit\n{\n    public function destroy() { {$edit} }\n}\n";

        foreach (['$this->viewer()->can(\'publish\')' => 1, "auth()->user()->can('publish')" => 0] as $arrival => $expected) {
            [$hazards, $added] = HazardLanes::for($path, false, $source('', "abort_unless({$arrival}, 403);"), $source($check, ''));

            $this->assertCount($expected, HazardFindings::for([
                new ChangedFileSymbols($path, '', [], cosmeticOnly: false, hazards: $hazards, addedHazardTokens: $added, guardArrivals: GuardCalls::arrivals($path, $source('', "abort_unless({$arrival}, 403);"), $source($check, ''))),
            ], enabledOverride: true), $arrival);
        }
    }

    #[Test]
    public function a_deleted_authorize_that_names_no_ability_is_never_suppressed(): void
    {
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->formRequest(''),
            $this->formRequest('    public function authorize(): bool { return $this->user()->is_admin; }'),
        );

        $this->assertSame(['auth'], array_column($hazards, 'lane'));
        $this->assertSame([], $hazards[0]->removedTokens);
    }

    #[Test]
    public function a_deleted_authorize_whose_ability_arrives_elsewhere_moved(): void
    {
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->formRequest(''),
            $this->formRequest("    public function authorize(): bool { return Gate::allows('create'); }"),
        );

        // The guard arrived somewhere, and the member is still gone.
        $this->assertSame([['contract', 2, 'the public method is gone']], array_map(static fn (Hazard $hazard): array => [$hazard->lane, $hazard->tier, $hazard->evidence], HazardFindings::for([
            new ChangedFileSymbols('app/Http/Requests/StorePostRequest.php', 'App\Http\Requests\StorePostRequest', [], cosmeticOnly: false, hazards: $hazards),
            new ChangedFileSymbols('app/Http/Controllers/PostController.php', 'App\Http\Controllers\PostController', [], cosmeticOnly: false, addedHazardTokens: ['ability:create']),
        ], enabledOverride: true)));
    }

    #[Test]
    public function a_deleted_authorize_that_guarded_nothing_stays_a_contract_hazard(): void
    {
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->formRequest(''),
            $this->formRequest('    public function authorize(): bool { return true; }'),
        );

        $this->assertSame(['contract'], array_column($hazards, 'lane'));
    }

    #[Test]
    public function an_authorize_that_may_now_come_from_a_trait_stays_a_contract_hazard(): void
    {
        // The trait is in another file. The method may be in it, and this lane cannot say it is gone.
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->formRequest('    use AuthorizesEditors;'),
            $this->formRequest("    public function authorize(): bool { return Gate::allows('create'); }"),
        );

        $this->assertSame(['contract'], array_column($hazards, 'lane'));
    }

    #[Test]
    public function a_check_on_a_user_this_lane_cannot_prove_is_where_a_removed_one_moved_to(): void
    {
        $source = static fn (string $members): string => "<?php\nnamespace App\\Http\\Controllers;\nuse App\\Models\\User;\nclass PostController\n{\n{$members}\n}\n";
        $base = $source("public function update(User \$user) { abort_unless(\$user->can('publish'), 403); }");

        foreach ([
            'public function update(User $user) { $this->guard($user); } private function guard($user) { abort_unless($user->can(\'publish\'), 403); }',
            'public function update(User $user) { $this->user = $user; abort_unless($this->user->can(\'publish\'), 403); }',
            'public function update(User $user) { $this->guard(); } private function guard() { abort_unless($this->viewer()->can(\'publish\'), 403); }',
        ] as $members) {
            $path = 'app/Http/Controllers/PostController.php';
            [$hazards, $added] = HazardLanes::for($path, false, $source($members), $base);

            $this->assertSame([], HazardFindings::for([
                new ChangedFileSymbols($path, '', [], cosmeticOnly: false, hazards: $hazards, addedHazardTokens: $added, guardArrivals: GuardCalls::arrivals($path, $source($members), $base)),
            ], enabledOverride: true), $members);
        }
    }

    #[Test]
    public function an_authorize_replaced_by_the_hook_that_calls_it_stays_a_contract_hazard(): void
    {
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->formRequest("    protected function passesAuthorization(): bool { return Gate::allows('create'); }"),
            $this->formRequest("    public function authorize(): bool { return Gate::allows('create'); }"),
        );

        $this->assertSame(['contract'], array_column($hazards, 'lane'));
    }

    #[Test]
    public function an_authorize_hook_that_replaces_nothing_leaves_the_deletion_a_removed_guard(): void
    {
        $hook = "    protected function passesAuthorization(): bool { return Gate::allows('view'); }\n";
        $authorize = "    public function authorize(): bool { return Gate::allows('create'); }";
        $parent = "    protected function passesAuthorization(): bool { return parent::passesAuthorization(); }\n";

        foreach ([[$hook, $hook . $authorize], [$parent, $authorize]] as [$head, $base]) {
            $hazards = $this->lanes('app/Http/Requests/StorePostRequest.php', $this->formRequest($head), $this->formRequest($base));

            $this->assertSame([3], array_column($hazards, 'tier'), $head);
        }
    }

    #[Test]
    public function an_authorize_deleted_from_a_class_that_is_no_form_request_stays_a_contract_hazard(): void
    {
        $source = static fn (string $method): string => "<?php\nnamespace App\\Support;\nclass Publisher\n{\n{$method}\n}\n";

        $hazards = $this->lanes('app/Support/Publisher.php', $source(''), $source('    public function authorize(): bool { return $this->ready(); }'));

        $this->assertSame(['contract'], array_column($hazards, 'lane'));
    }

    private function policy(string $body, string $members = ''): string
    {
        return "<?php\nnamespace App\\Policies;\nuse Illuminate\\Auth\\Access\\HandlesAuthorization;\nuse Illuminate\\Auth\\Access\\Response;\nclass PostPolicy\n{\n    use HandlesAuthorization;\n{$members}\n    public function update(\$user, \$post) { {$body} }\n}\n";
    }

    #[Test]
    public function a_policy_method_that_always_allows_is_neutered_however_it_says_so(): void
    {
        foreach (['return true;', 'return $this->allow();', 'return Response::allow();', "return Response::allow('ok');", 'return \Illuminate\Auth\Access\Response::allow();'] as $body) {
            $hazards = $this->lanes('app/Policies/PostPolicy.php', $this->policy($body), $this->policy('return $post->user_id === $user->id;'));

            $this->assertSame([['auth', 3, "the body is now exactly `{$body}`, where it was not"]], array_map(
                static fn (Hazard $hazard): array => [$hazard->lane, $hazard->tier, $hazard->evidence],
                $hazards,
            ));
        }
    }

    #[Test]
    public function rewriting_one_unconditional_allow_as_another_draws_nothing(): void
    {
        $this->assertSame([], $this->lanes('app/Policies/PostPolicy.php', $this->policy('return true;'), $this->policy('return $this->allow();')));
        $this->assertSame([], $this->lanes('app/Policies/PostPolicy.php', $this->policy('return Response::allow();'), $this->policy('return true;')));
    }

    #[Test]
    public function a_conditional_allow_or_a_denial_is_not_neutered(): void
    {
        foreach (['return $post->draft ? $this->allow() : $this->deny();', 'return $this->deny();', 'return Response::deny();'] as $body) {
            $this->assertSame([], $this->lanes('app/Policies/PostPolicy.php', $this->policy($body), $this->policy('return $post->user_id === $user->id;')));
        }
    }

    #[Test]
    public function a_policys_own_allow_method_is_not_the_frameworks(): void
    {
        $own = '    private function allow(): bool { return $this->ready; }';

        $this->assertSame([], $this->lanes('app/Policies/PostPolicy.php', $this->policy('return $this->allow();', $own), $this->policy('return $post->user_id === $user->id;', $own)));
    }

    #[Test]
    public function a_form_request_authorize_that_returns_an_allow_response_is_neutered(): void
    {
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->formRequest('    public function authorize(): Response { return Response::allow(); }'),
            $this->formRequest("    public function authorize(): Response { return Gate::inspect('create'); }"),
        );

        $this->assertSame(['the body is now exactly `return Response::allow();`, where it was not'], array_column($hazards, 'evidence'));
    }

    #[Test]
    public function gate_checks_for_another_user_and_inspections_are_guards(): void
    {
        foreach (["Gate::forUser(\$author)->authorize('publish', \$post);", "Gate::inspect('publish', \$post)->authorize();", "Gate::forUser(\$author)->inspect('publish', \$post);", "abort_if(Gate::forUser(\$author)->denies('publish', \$post), 403);"] as $check) {
            $hazards = $this->lanes('app/Http/Controllers/PostController.php', $this->controller('        return $post;'), $this->controller("        {$check}\n        return \$post;"));

            $this->assertSame([['ability:publish']], array_column($hazards, 'removedTokens'), $check);
            $this->assertSame([3], array_column($hazards, 'tier'));
        }
    }

    #[Test]
    public function rewriting_between_gate_shapes_draws_nothing(): void
    {
        $this->assertSame([], $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller("        Gate::inspect('publish', \$post)->authorize();\n        return \$post;"),
            $this->controller("        Gate::forUser(\$author)->authorize('publish', \$post);\n        return \$post;"),
        ));
    }

    #[Test]
    public function an_enum_case_and_its_value_name_the_same_ability(): void
    {
        $policy = static fn (string $ability): string => "<?php\nnamespace App\\Policies;\nuse App\\Enums\\Ability;\nuse Illuminate\\Support\\Facades\\Gate;\nclass PostPolicy\n{\n    public const UPDATE = 'update';\n    public function create(\$user) { return Gate::forUser(\$user)->inspect({$ability}); }\n}\n";

        $this->assertSame([], $this->lanes('app/Policies/PostPolicy.php', $policy('Ability::MANAGE'), $policy('Ability::MANAGE->value')));
        $this->assertSame(
            [['ability:App\Enums\Ability::MANAGE']],
            array_column($this->lanes('app/Policies/PostPolicy.php', $policy('Ability::VIEW'), $policy('Ability::MANAGE->value')), 'removedTokens'),
        );
    }

    #[Test]
    public function a_policys_own_constant_is_the_same_ability_however_the_class_is_named(): void
    {
        $policy = static fn (string $ability): string => "<?php\nnamespace App\\Policies;\nuse Illuminate\\Support\\Facades\\Gate;\nclass PostPolicy\n{\n    public const UPDATE = 'update';\n    public function publish(\$user, \$post) { return Gate::forUser(\$user)->inspect({$ability}, \$post); }\n}\n";

        $this->assertSame([], $this->lanes('app/Policies/PostPolicy.php', $policy('PostPolicy::UPDATE'), $policy('self::UPDATE')));
        $this->assertSame([], $this->lanes('app/Policies/PostPolicy.php', $policy('self::UPDATE'), $policy('static::UPDATE')));
    }

    #[Test]
    public function a_check_whose_answer_is_thrown_away_is_not_a_check(): void
    {
        // `authorize()` throws. The others only answer, so a bare call enforces nothing.
        foreach ([
            ["Gate::authorize('publish', \$post);", "Gate::inspect('publish', \$post);"],
            ["Gate::authorize('publish', \$post);", "Gate::allows('publish', \$post);"],
            ["Gate::forUser(\$author)->authorize('publish', \$post);", "Gate::forUser(\$author)->inspect('publish', \$post);"],
            ["Gate::inspect('publish', \$post)->authorize();", "Gate::inspect('publish', \$post);"],
            ["abort_unless(\$request->user()->can('publish', \$post), 403);", "\$request->user()->can('publish', \$post);"],
            ["Gate::authorize('publish', \$post);", "Gate::inspect('publish', \$post)->allowed();"],
            ["Gate::authorize('publish', \$post);", "! Gate::allows('publish', \$post);"],
            ["\$this->authorize('publish', \$post);", "\$this->can('publish', \$post);"],
        ] as [$before, $after]) {
            $hazards = $this->lanes('app/Http/Controllers/PostController.php', $this->controller("        {$after}\n        return \$post;"), $this->controller("        {$before}\n        return \$post;"));

            $this->assertSame([['ability:publish']], array_column($hazards, 'removedTokens'), "{$before} -> {$after}");
        }
    }

    #[Test]
    public function a_check_whose_answer_is_used_is_still_a_check(): void
    {
        foreach ([
            "if (Gate::denies('publish', \$post)) { abort(403); }",
            "Gate::allows('publish', \$post) || abort(403);",
            "\$answer = Gate::inspect('publish', \$post);",
            "\$this->authorizeForUser(\$author, 'publish');",
        ] as $after) {
            $hazards = $this->lanes('app/Http/Controllers/PostController.php', $this->controller("        {$after}\n        return \$post;"), $this->controller("        {$after}\n        \$x = 1;\n        return \$post;"));

            $this->assertSame([], $hazards, $after);
        }

        $this->assertSame([], $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller("        Gate::allows('publish', \$post) || abort(403);"),
            $this->controller("        Gate::authorize('publish', \$post);"),
        ));
    }

    #[Test]
    public function a_discarded_check_is_not_where_a_removed_one_moved_to(): void
    {
        $tokens = fn (string $body): array => $this->addedTokens('app/Http/Controllers/PostController.php', $this->controller("        {$body}"), $this->controller(''));

        $this->assertSame([], $tokens("Gate::inspect('publish', \$post);"));
        $this->assertSame([], $tokens("Gate::inspect('publish', \$post)->allowed();"));
        $this->assertSame(['ability:publish'], $tokens("Gate::inspect('publish', \$post)->authorize();"));
        $this->assertSame(['ability:publish'], $tokens("Gate::authorize('publish', \$post);"));
        $this->assertSame(['ability:publish'], $tokens("return Gate::inspect('publish', \$post);"));
    }

    private function userMethod(string $params, string $body): string
    {
        return "<?php\nnamespace App\\Http\\Controllers;\nuse App\\Models\\User;\nuse App\\Support\\Encoder;\nclass PostController\n{\n    public function update({$params})\n    {\n        {$body}\n        return \$post;\n    }\n}\n";
    }

    /** @return list<string> */
    private function removedFromUserMethod(string $params, string $check, ?string $headParams = null, string $headBody = ''): array
    {
        return array_column(array_filter(
            $this->lanes('app/Http/Controllers/PostController.php', $this->userMethod($headParams ?? $params, $headBody), $this->userMethod($params, $check)),
            static fn (Hazard $hazard): bool => $hazard->lane === 'auth',
        ), 'evidence');
    }

    #[Test]
    public function a_can_call_on_a_variable_that_is_known_to_be_a_user_is_a_guard(): void
    {
        $evidence = ['the authorization check `ability:publish` is gone from the body'];

        $this->assertSame($evidence, $this->removedFromUserMethod('User $user, $post', "abort_unless(\$user->can('publish', \$post), 403);"));
        $this->assertSame($evidence, $this->removedFromUserMethod('?User $user, $post', "abort_if(\$user?->cannot('publish', \$post), 403);"));
        $this->assertSame($evidence, $this->removedFromUserMethod('User|null $user, $post', "abort_unless(\$user->can('publish', \$post), 403);"));
        $this->assertSame($evidence, $this->removedFromUserMethod('\Illuminate\Contracts\Auth\Access\Authorizable $actor, $post', "abort_unless(\$actor->can('publish', \$post), 403);"));
        $this->assertSame($evidence, $this->removedFromUserMethod('$request, $post', "\$actor = \$request->user(); abort_unless(\$actor->can('publish', \$post), 403);"));
        $this->assertSame($evidence, $this->removedFromUserMethod('$post', "\$allow = fn (User \$user): bool => \$user->can('publish', \$post);"));
    }

    #[Test]
    public function a_can_call_with_a_computed_ability_on_a_variable_not_proven_to_be_a_user_is_not_a_guard(): void
    {
        $check = 'abort_unless($user->can($ability, $post), 403);';

        $this->assertSame(['the authorization check `call:can` is gone from the body'], $this->removedFromUserMethod('User $user, $post', $check));
        $this->assertSame([], $this->removedFromUserMethod('$user, $post', $check));
        $this->assertSame([], $this->removedFromUserMethod('Encoder $user, $post', $check));
        $this->assertSame([], $this->removedFromUserMethod('User|Encoder $user, $post', $check));
        // One name bound twice is proven only when every binding is a user.
        $this->assertSame([], $this->removedFromUserMethod('User $user, $post', "\$user = new Encoder(); {$check}"));
        $this->assertSame([], $this->removedFromUserMethod('User $user, $post, $all', "foreach (\$all as \$user) { {$check} }"));
        $this->assertSame([], $this->removedFromUserMethod('User $user, $post', '$f = fn (Encoder $user): bool => $user->can($ability);'));
    }

    #[Test]
    public function a_surviving_check_whose_receiver_lost_its_type_is_not_a_removal(): void
    {
        // Proof of a user is needed to claim a removal. It is not needed to see that the check is
        // still there.
        $check = "abort_unless(\$user->can('publish', \$post), 403);";

        $this->assertSame([], $this->removedFromUserMethod('User $user, $post', $check, '$user, $post', $check));
    }

    // --------------------------------------------------------------- model

    private function model(string $members): string
    {
        return "<?php\nnamespace App\\Models;\nclass Post\n{\n{$members}\n}\n";
    }

    #[Test]
    public function fillable_gaining_an_entry_widens_mass_assignment_at_tier_two(): void
    {
        $hazards = $this->lanes(
            'app/Models/Post.php',
            $this->model("    protected \$fillable = ['title', 'status'];"),
            $this->model("    protected \$fillable = ['title'];"),
        );

        $this->assertSame(['model'], array_column($hazards, 'lane'));
        $this->assertSame([2], array_column($hazards, 'tier'));
        $this->assertSame('CWE-915', $hazards[0]->cwe);
        $this->assertStringContainsString('status', $hazards[0]->evidence);
    }

    #[Test]
    public function hidden_losing_an_entry_is_tier_three(): void
    {
        $hazards = $this->lanes(
            'app/Models/Post.php',
            $this->model("    protected \$hidden = ['secret'];"),
            $this->model("    protected \$hidden = ['secret', 'internal_note'];"),
        );

        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertSame('CWE-200', $hazards[0]->cwe);
        $this->assertStringContainsString('internal_note', $hazards[0]->evidence);
    }

    #[Test]
    public function hidden_losing_an_entry_is_seen_behind_another_property_in_one_declaration(): void
    {
        // `$guarded` comes first in the statement. Reading the first array for `$hidden` compared two
        // empty block-lists and missed the exposed column.
        $hazards = $this->lanes(
            'app/Models/Post.php',
            $this->model("    protected \$guarded = [], \$hidden = ['secret'];"),
            $this->model("    protected \$guarded = [], \$hidden = ['secret', 'internal_note'];"),
        );

        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertSame('CWE-200', $hazards[0]->cwe);
        $this->assertStringContainsString('internal_note', $hazards[0]->evidence);
    }

    #[Test]
    public function fillable_losing_an_entry_is_not_read_as_guarded_losing_one(): void
    {
        // Narrowing `$fillable` restricts mass assignment. Read through the first array of the
        // statement, `$guarded` appeared to lose `status` and raised a mass-assignment hazard.
        $hazards = $this->lanes(
            'app/Models/Post.php',
            $this->model("    protected \$fillable = ['title'], \$guarded = ['id'];"),
            $this->model("    protected \$fillable = ['title', 'status'], \$guarded = ['id'];"),
        );

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function guarded_emptied_is_the_widest_possible_write_surface(): void
    {
        $hazards = $this->lanes(
            'app/Models/Post.php',
            $this->model('    protected $guarded = [];'),
            $this->model("    protected \$guarded = ['*'];"),
        );

        $this->assertSame([2], array_column($hazards, 'tier'));
        $this->assertStringContainsString('*', $hazards[0]->evidence);
    }

    #[Test]
    public function a_cast_changed_on_a_surviving_key_is_tier_two(): void
    {
        $hazards = $this->lanes(
            'app/Models/Post.php',
            $this->model("    protected \$casts = ['published_at' => 'string'];"),
            $this->model("    protected \$casts = ['published_at' => 'datetime'];"),
        );

        $this->assertSame([2], array_column($hazards, 'tier'));
        $this->assertStringContainsString('published_at', $hazards[0]->evidence);
    }

    #[Test]
    public function a_cast_only_added_draws_nothing(): void
    {
        // An addition is the parity lane's business and already classifies additive.
        $this->assertSame([], $this->lanes(
            'app/Models/Post.php',
            $this->model("    protected \$casts = ['published_at' => 'datetime', 'archived' => 'bool'];"),
            $this->model("    protected \$casts = ['published_at' => 'datetime'];"),
        ));
    }

    #[Test]
    public function a_non_enumerable_declaration_yields_nothing(): void
    {
        // A spread cannot be compared key by key, and half a comparison is not a comparison.
        $this->assertSame([], $this->lanes(
            'app/Models/Post.php',
            $this->model("    protected \$fillable = [...self::BASE, 'status'];"),
            $this->model('    protected $fillable = [...self::BASE];'),
        ));
    }

    #[Test]
    public function hidden_deleted_whole_is_the_model_lanes_at_tier_three(): void
    {
        $hazards = $this->lanes('app/Models/Post.php', $this->model(''), $this->model("    protected \$hidden = ['secret', 'internal_note'];"));

        $this->assertSame(['model'], array_column($hazards, 'lane'));
        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertSame('CWE-200', $hazards[0]->cwe);
        $this->assertSame('App\Models\Post::$hidden', $hazards[0]->suppressionKey());
        $this->assertSame('$hidden is gone, and it hid internal_note, secret', $hazards[0]->evidence);
    }

    #[Test]
    public function hidden_deleted_from_a_second_class_in_the_file_is_reported_once(): void
    {
        $file = static fn (string $hidden): string => "<?php\nnamespace App\\Models;\nclass Post\n{\n}\nclass Comment\n{\n{$hidden}\n}\n";

        $hazards = $this->lanes('app/Models/Post.php', $file(''), $file("    protected \$hidden = ['secret'];"));

        $this->assertSame([['model', 'App\Models\Comment::$hidden']], array_map(static fn (Hazard $hazard): array => [$hazard->lane, $hazard->member], $hazards));
    }

    #[Test]
    public function a_deleted_hidden_that_may_be_declared_another_way_stays_a_contract_hazard(): void
    {
        $base = $this->model("    protected \$hidden = ['secret'];");

        // Each of these can still hide the column, and only the contract lane's claim is exact.
        foreach ([
            $this->model("    protected \$visible = ['title'];"),
            $this->model('    use HidesSecrets;'),
            $this->model("    protected function initializePost(): void { \$this->hidden = ['secret']; }"),
            $this->model("    public function getHidden(): array { return ['secret']; }"),
            $this->model("    public function __construct(array \$attributes = []) { parent::__construct(\$attributes); \$this->makeHidden(['secret']); }"),
            $this->model("    protected function initializePost(): void { \$this->setHidden(['secret']); }"),
            "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Attributes\\Hidden;\n#[Hidden(['secret'])]\nclass Post\n{\n}\n",
            "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Attributes\\Visible;\n#[Visible(['title'])]\nclass Post\n{\n}\n",
            "<?php\nnamespace App\\Models;\nclass Post extends SecretModel\n{\n}\n",
        ] as $head) {
            $this->assertSame(['contract'], array_column($this->lanes('app/Models/Post.php', $head, $base), 'lane'));
        }
    }

    #[Test]
    public function a_deleted_hidden_next_to_code_that_does_not_replace_it_is_tier_three(): void
    {
        $hidden = "    protected \$hidden = ['secret'];\n";
        $export = "    public function forExport(): array { return \$this->makeHidden('notes')->toArray(); }";
        $getter = '    public function getHidden(): array { return parent::getHidden(); }';

        foreach ([
            [$export, $hidden . $export],
            [$getter, $hidden],
            ['    private function reset(): void { $this->setHidden([]); }', $hidden],
        ] as [$head, $base]) {
            $hazards = $this->lanes('app/Models/Post.php', $this->model($head), $this->model($base));

            $this->assertContains(['model', 3], array_map(static fn (Hazard $hazard): array => [$hazard->lane, $hazard->tier], $hazards), $head);
        }
    }

    #[Test]
    public function a_deleted_hidden_that_hid_nothing_stays_a_contract_hazard(): void
    {
        $this->assertSame(['contract'], array_column($this->lanes('app/Models/Post.php', $this->model(''), $this->model('    protected $hidden = [];')), 'lane'));
    }

    #[Test]
    public function a_hidden_rewritten_into_a_shape_this_lane_cannot_read_is_not_a_deletion(): void
    {
        $this->assertSame([], $this->lanes('app/Models/Post.php', $this->model('    protected $hidden = self::SECRETS;'), $this->model("    protected \$hidden = ['secret'];")));
    }

    #[Test]
    public function guarded_deleted_whole_tightens_and_stays_a_contract_hazard(): void
    {
        // Without `$guarded` Eloquent guards every column, so the deletion is the opposite of a
        // widened write surface.
        $this->assertSame(['contract'], array_column($this->lanes('app/Models/Post.php', $this->model(''), $this->model("    protected \$guarded = ['id'];")), 'lane'));
    }

    // ------------------------------------------------------------ contract

    #[Test]
    public function a_removed_public_method_is_tier_two_and_a_private_one_is_nothing(): void
    {
        $head = "<?php\nnamespace App\\Services;\nclass Publisher\n{\n    public function keep(): void {}\n}\n";
        $base = "<?php\nnamespace App\\Services;\nclass Publisher\n{\n    public function keep(): void {}\n    public function publish(): void {}\n    private function helper(): void {}\n}\n";

        $hazards = $this->lanes('app/Services/Publisher.php', $head, $base);

        $this->assertSame(['App\Services\Publisher::publish'], array_column($hazards, 'member'));
        $this->assertSame([2], array_column($hazards, 'tier'));
    }

    #[Test]
    public function a_surviving_members_changed_parameter_list_is_tier_one(): void
    {
        $head = "<?php\nnamespace App\\Services;\nclass Publisher\n{\n    public function publish(int \$id, bool \$force = false): void {}\n}\n";
        $base = "<?php\nnamespace App\\Services;\nclass Publisher\n{\n    public function publish(int \$id): void {}\n}\n";

        $hazards = $this->lanes('app/Services/Publisher.php', $head, $base);

        $this->assertSame([1], array_column($hazards, 'tier'));
        $this->assertStringContainsString('parameter list changed', $hazards[0]->evidence);
    }

    #[Test]
    public function a_rename_surfaces_as_a_removal_rather_than_a_guess(): void
    {
        // Pairing a removal with an addition is a guess. The removal is the honest floor.
        $head = "<?php\nnamespace App\\Services;\nclass Publisher\n{\n    public function publishNow(): void {}\n}\n";
        $base = "<?php\nnamespace App\\Services;\nclass Publisher\n{\n    public function publish(): void {}\n}\n";

        $hazards = $this->lanes('app/Services/Publisher.php', $head, $base);

        $this->assertSame(['App\Services\Publisher::publish'], array_column($hazards, 'member'));
    }

    // ------------------------------------------------------------ boundary

    private function request(string $rules): string
    {
        return "<?php\nnamespace App\\Http\\Requests;\nclass StorePostRequest\n{\n    public function rules(): array\n    {\n        return {$rules};\n    }\n}\n";
    }

    private function fluentRequest(string $rules): string
    {
        return "<?php\nnamespace App\\Http\\Requests;\nuse SanderMuller\\FluentValidation\\FluentRule;\nclass StorePostRequest\n{\n    public function rules(): array\n    {\n        return {$rules};\n    }\n}\n";
    }

    /** @return list<string> */
    private function boundaryEvidence(string $head, string $base): array
    {
        $hazards = $this->lanes('app/Http/Requests/StorePostRequest.php', $this->fluentRequest($head), $this->fluentRequest($base));

        return array_column(array_filter($hazards, static fn (Hazard $hazard): bool => $hazard->lane === 'boundary'), 'evidence');
    }

    /** A request whose class body is given whole: constants, rules() and schema() as the test needs. */
    private function ruleSetRequest(string $body): string
    {
        return "<?php\nnamespace App\\Http\\Requests;\nuse Illuminate\\Foundation\\Http\\FormRequest;\nuse SanderMuller\\FluentValidation\\FluentRule;\nuse SanderMuller\\FluentValidation\\FluentSchema;\nuse SanderMuller\\FluentValidation\\HasFluentRules;\nuse SanderMuller\\FluentValidation\\RuleSet;\nfinal class StorePostRequest extends FormRequest\n{\n    use HasFluentRules;\n{$body}\n}\n";
    }

    /** @return list<string> */
    private function ruleSetEvidence(string $head, string $base): array
    {
        $hazards = $this->lanes('app/Http/Requests/StorePostRequest.php', $this->ruleSetRequest($head), $this->ruleSetRequest($base));

        return array_column(array_filter($hazards, static fn (Hazard $hazard): bool => $hazard->lane === 'boundary'), 'evidence');
    }

    private function rules(string $return): string
    {
        return "    public function rules(): RuleSet|array\n    {\n        return {$return};\n    }\n";
    }

    private function schema(string $return): string
    {
        return "    public function schema(FluentSchema \$rules): RuleSet|array\n    {\n        return {$return};\n    }\n";
    }

    #[Test]
    public function a_constraint_dropped_in_a_schema_method_is_a_boundary_hazard(): void
    {
        $this->assertSame(
            ['`q` no longer validates max'],
            $this->ruleSetEvidence($this->schema("RuleSet::from(['q' => \$rules->string()->nullable()])"), $this->schema("RuleSet::from(['q' => \$rules->string()->nullable()->max(255)])")),
        );
    }

    #[Test]
    public function a_form_change_inside_one_method_still_reports_a_dropped_constraint(): void
    {
        // The member is the same, so the comparison survives the change of form.
        $this->assertSame(
            ['`title` no longer validates max'],
            $this->ruleSetEvidence($this->rules("RuleSet::from(['title' => 'required'])"), $this->rules("['title' => 'required|max:255']")),
        );
        $this->assertSame(
            ['`title` no longer validates max'],
            $this->ruleSetEvidence("    public const string TITLE = 'title';\n" . $this->rules("[self::TITLE => 'required']"), "    public const string TITLE = 'title';\n" . $this->rules("[self::TITLE => 'required|max:255']")),
        );
    }

    #[Test]
    public function an_equivalent_change_of_form_root_or_constant_is_not_a_boundary_hazard(): void
    {
        $base = $this->rules("['title' => 'required|max:255']");

        foreach ([
            $this->rules("RuleSet::from(['title' => 'required|max:255'])"),
            $this->rules("RuleSet::make()->field('title', 'required|max:255')"),
            $this->rules("RuleSet::define(fn (FluentSchema \$r) => ['title' => \$r->string()->required()->max(255)])"),
            "    public const string HEADING = 'title';\n" . $this->rules('RuleSet::from([self::HEADING => FluentRule::string()->required()->max(255)])'),
        ] as $head) {
            $this->assertSame([], $this->ruleSetEvidence($head, $base), $head);
            // Not merely skipped: the head reads the same guarding rules as the base.
            $this->assertSame(['required', 'max'], array_values(array_intersect(ValidationRules::rulesByMember($this->ruleSetRequest($head))['App\\Http\\Requests\\StorePostRequest::rules']['title'] ?? [], ['required', 'max'])), $head);
        }

        $this->assertSame([], $this->ruleSetEvidence(
            $this->schema("['title' => \$rules->string()->required()->max(255)]"),
            $this->schema("['title' => FluentRule::string()->required()->max(255)]"),
        ));
        $this->assertSame(['string', 'required', 'max'], ValidationRules::rulesByMember($this->ruleSetRequest($this->schema("['title' => \$rules->string()->required()->max(255)]")))['App\\Http\\Requests\\StorePostRequest::schema']['title'] ?? null);

        // A constant renamed with the same value.
        $this->assertSame([], $this->ruleSetEvidence(
            "    public const string HEADING = 'title';\n" . $this->rules("[self::HEADING => 'required|max:255']"),
            "    public const string TITLE = 'title';\n" . $this->rules("[self::TITLE => 'required|max:255']"),
        ));
    }

    #[Test]
    public function a_field_both_hooks_declare_is_never_compared(): void
    {
        // schema() may be the declaration that wins, and it still enforces `max`.
        $schema = $this->schema("['title' => \$rules->string()->max(255)]");

        $this->assertSame([], $this->ruleSetEvidence($this->rules("['title' => 'required']") . $schema, $this->rules("['title' => 'required|max:255']") . $schema));
    }

    #[Test]
    public function moving_rules_from_rules_to_schema_is_not_a_boundary_hazard(): void
    {
        $this->assertSame([], $this->ruleSetEvidence($this->schema("['title' => \$rules->string()->required()->max(255)]"), $this->rules("['title' => 'required|max:255']")));
    }

    #[Test]
    public function a_constraint_dropped_from_a_fluent_chain_is_a_boundary_hazard(): void
    {
        $this->assertSame(
            ['`title` no longer validates max'],
            $this->boundaryEvidence("['title' => FluentRule::string()->required()]", "['title' => FluentRule::string()->required()->max(255)]"),
        );
        $this->assertSame(
            ['`title` no longer validates required'],
            $this->boundaryEvidence("['title' => FluentRule::string()->max(255)]", "['title' => FluentRule::string()->required()->max(255)]"),
        );
    }

    /** Guards a no-hazard assertion against passing only because the chain read as unknown. */
    private function assertChainReads(string $rules): void
    {
        $fields = ValidationRules::rulesByMember($this->fluentRequest($rules))['App\Http\Requests\StorePostRequest::rules'] ?? [];

        $this->assertNotContains(null, $fields, "a chain read as unknown: {$rules}");
    }

    #[Test]
    public function a_reordered_or_equivalent_chain_is_not_a_boundary_hazard(): void
    {
        $this->assertChainReads("['title' => FluentRule::string()->max(255)->required()]");
        $this->assertChainReads("['title' => FluentRule::string()->requiredIf(true)]");

        $this->assertSame([], $this->boundaryEvidence("['title' => FluentRule::string()->max(255)->required()]", "['title' => FluentRule::string()->required()->max(255)]"));
        $this->assertSame([], $this->boundaryEvidence("['title' => FluentRule::string()->requiredIf(true)]", "['title' => FluentRule::string()->required()]"));
        // The rector's migration: the chain reads every guarding rule the string had.
        $this->assertSame([], $this->boundaryEvidence("['title' => FluentRule::string()->required()->max(255)]", "['title' => 'required|string|max:255']"));
    }

    #[Test]
    public function min_and_max_replaced_by_between_reads_as_lost_as_for_string_rules(): void
    {
        // Accepted and documented: the reader emits only what the package emits.
        $this->assertSame(
            ['`title` no longer validates max, min'],
            $this->boundaryEvidence("['title' => FluentRule::string()->between(2, 10)]", "['title' => FluentRule::string()->min(2)->max(10)]"),
        );
    }

    #[Test]
    public function a_wildcard_key_migrated_into_each_raises_no_boundary_hazard(): void
    {
        $this->assertChainReads("['items' => FluentRule::array()->required()->each(FluentRule::string()->required())]");

        // The dotted key leaves the head side, which the lane reads as a removed field.
        $this->assertSame([], $this->boundaryEvidence(
            "['items' => FluentRule::array()->required()->each(FluentRule::string()->required())]",
            "['items' => 'required|array', 'items.*.title' => 'required|string']",
        ));
    }

    #[Test]
    public function a_chain_the_reader_cannot_vouch_for_draws_nothing(): void
    {
        // A chain inside an array, an unlisted method, and a RuleSet return all read as unknown.
        $this->assertSame([], $this->boundaryEvidence("['title' => [FluentRule::string(), 'required']]", "['title' => [FluentRule::string(), 'required', 'max:10']]"));
        $this->assertSame([], $this->boundaryEvidence("['title' => FluentRule::string()->someMacro()]", "['title' => FluentRule::string()->required()]"));
        $this->assertSame([], $this->boundaryEvidence("RuleSet::from(['title' => FluentRule::string()])", "RuleSet::from(['title' => FluentRule::string()->required()])"));
    }

    #[Test]
    public function a_dropped_constraint_on_a_surviving_field_is_tier_two(): void
    {
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->request("['title' => 'string|max:255']"),
            $this->request("['title' => 'required|string|max:255']"),
        );

        $this->assertSame(['boundary'], array_column($hazards, 'lane'));
        $this->assertSame([2], array_column($hazards, 'tier'));
        $this->assertSame('CWE-20', $hazards[0]->cwe);
        $this->assertStringContainsString('required', $hazards[0]->evidence);
    }

    #[Test]
    public function the_array_rule_syntax_is_read_the_same_way(): void
    {
        $hazards = $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->request("['avatar' => ['image']]"),
            $this->request("['avatar' => ['image', 'mimes:png']]"),
        );

        $this->assertStringContainsString('mimes', $hazards[0]->evidence);
    }

    #[Test]
    public function a_field_removed_entirely_belongs_to_the_parity_lane_not_this_one(): void
    {
        $this->assertSame([], $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->request("['title' => 'required']"),
            $this->request("['title' => 'required', 'subtitle' => 'required|max:80']"),
        ));
    }

    #[Test]
    public function a_rule_list_that_cannot_be_read_in_full_draws_nothing(): void
    {
        // `Rule::unique(…)` makes the list unknowable, and comparing a partial list against a full
        // one would invent removals.
        $this->assertSame([], $this->lanes(
            'app/Http/Requests/StorePostRequest.php',
            $this->request("['title' => ['required', Rule::unique('posts')]]"),
            $this->request("['title' => ['required', 'max:80', Rule::unique('posts')]]"),
        ));
    }

    #[Test]
    public function a_data_array_passed_beside_the_rules_is_not_read_as_rules(): void
    {
        // `Validator::make($data, $rules)` — the rules are the SECOND argument. Reading whichever
        // argument happens to be an array literal would let an edit to the data invent a hazard.
        $controller = static fn (string $data): string => "<?php\nnamespace App\\Http\\Controllers;\nuse Illuminate\\Support\\Facades\\Validator;\nclass PostController\n{\n    public function store() { return Validator::make({$data}, ['title' => 'required|max:80']); }\n}\n";

        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $controller("['title' => 'image']"),
            $controller("['title' => 'required|image']"),
        );

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_queued_jobs_changed_constructor_is_tier_two(): void
    {
        $head = "<?php\nnamespace App\\Jobs;\nuse Illuminate\\Contracts\\Queue\\ShouldQueue;\nclass ImportJob implements ShouldQueue\n{\n    public function __construct(public int \$postId, public bool \$force) {}\n}\n";
        $base = "<?php\nnamespace App\\Jobs;\nuse Illuminate\\Contracts\\Queue\\ShouldQueue;\nclass ImportJob implements ShouldQueue\n{\n    public function __construct(public int \$postId) {}\n}\n";

        $hazards = $this->lanes('app/Jobs/ImportJob.php', $head, $base);

        $this->assertContains('boundary', array_column($hazards, 'lane'));
        $this->assertContains('App\Jobs\ImportJob::__construct', array_column($hazards, 'member'));
    }

    #[Test]
    public function an_imported_validator_facade_is_still_recognised(): void
    {
        // The facade stays the bare `Validator` token in the AST. Matching on that rather than the
        // resolved name would miss every file that imports it, so a dropped `required` would fire no
        // hazard and a tested route would go on to read LOW.
        $controller = static fn (string $rules): string => "<?php\nnamespace App\\Http\\Controllers;\nuse Illuminate\\Support\\Facades\\Validator;\nclass PostController\n{\n    public function store(\$request) { return Validator::make(\$request->all(), {$rules}); }\n}\n";

        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $controller("['title' => 'string']"),
            $controller("['title' => 'required|string']"),
        );

        $this->assertSame(['boundary'], array_column($hazards, 'lane'));
        $this->assertStringContainsString('required', $hazards[0]->evidence);
    }

    #[Test]
    public function a_class_that_drops_should_queue_while_changing_its_constructor_reports_once(): void
    {
        // The base side was queued, so jobs are already on the wire against the old signature — the
        // class no longer declaring itself queued does not un-queue them. Checking only the head side
        // would defer nothing and report the same change at two tiers.
        $head = "<?php\nnamespace App\\Work;\nclass Importer\n{\n    public function __construct(public int \$id, public bool \$force) {}\n}\n";
        $base = "<?php\nnamespace App\\Work;\nuse Illuminate\\Contracts\\Queue\\ShouldQueue;\nclass Importer implements ShouldQueue\n{\n    public function __construct(public int \$id) {}\n}\n";

        $hazards = $this->lanes('app/Work/Importer.php', $head, $base);

        $this->assertSame(['boundary'], array_column($hazards, 'lane'));
        $this->assertSame([2], array_column($hazards, 'tier'));
    }

    #[Test]
    public function a_queued_constructor_change_is_one_hazard_not_two(): void
    {
        // The boundary lane owns it at tier 2 — jobs already on the queue were serialised against the
        // old signature. The contract lane defers rather than reporting the same change at tier 1.
        $job = static fn (string $params): string => "<?php\nnamespace App\\Jobs;\nuse Illuminate\\Contracts\\Queue\\ShouldQueue;\nclass ImportJob implements ShouldQueue\n{\n    public function __construct({$params}) {}\n}\n";

        $hazards = $this->lanes('app/Jobs/ImportJob.php', $job('public int $postId, public bool $force'), $job('public int $postId'));

        $this->assertCount(1, $hazards);
        $this->assertSame('boundary', $hazards[0]->lane);
        $this->assertSame(2, $hazards[0]->tier);
    }

    #[Test]
    public function an_unqueued_classes_constructor_change_stays_with_the_contract_lane(): void
    {
        $service = static fn (string $params): string => "<?php\nnamespace App\\Services;\nclass Publisher\n{\n    public function __construct({$params}) {}\n}\n";

        $hazards = $this->lanes('app/Services/Publisher.php', $service('int $id, bool $force = false'), $service('int $id'));

        $this->assertSame(['contract'], array_column($hazards, 'lane'));
        $this->assertSame([1], array_column($hazards, 'tier'));
    }

    // ------------------------------------------- against the fixture project

    #[Test]
    public function the_fixture_projects_own_constant_guard_is_seen_when_it_is_removed(): void
    {
        // Every other test here compares source I wrote for the occasion, which is how the constant
        // idiom went unnoticed: I authored both the lane and the shape it was tested against, and both
        // used a string literal. The fixture project has held the real idiom the whole time —
        // `request()->user()?->can(PostPolicy::UPDATE, $post)` in ReviewController::edit — so the
        // honest test REMOVES that call rather than adding a simpler one beside it.
        $file = 'app/Http/Controllers/Post/ReviewController.php';
        $base = (string) file_get_contents(self::fixtureProjectPath() . '/' . $file);
        $guard = '        request()->user()?->can(PostPolicy::UPDATE, $post);';

        $this->assertStringContainsString($guard, $base, 'the fixture project no longer holds the shape this test exists for');

        $head = str_replace($guard . "\n\n", '', $base);
        $this->assertNotSame($base, $head);

        $hazards = $this->lanes($file, $head, $base);

        $this->assertSame(['auth'], array_column($hazards, 'lane'));
        $this->assertSame([3], array_column($hazards, 'tier'));
        $this->assertSame('App\Http\Controllers\Post\ReviewController::edit', $hazards[0]->member);
        $this->assertStringContainsString('ability:App\Policies\PostPolicy::UPDATE', $hazards[0]->evidence);
    }

    #[Test]
    public function rewriting_the_fixture_projects_guard_between_call_shapes_draws_nothing(): void
    {
        // The reported false positive, against the real file: `can(PostPolicy::UPDATE)` becomes
        // `cannot(...)`, same ability, same policy. On 0.40.0 both sides tokenised `call:can` and
        // `call:cannot`, which never match, so this reported a removed guard at tier 3, HIGH.
        $file = 'app/Http/Controllers/Post/ReviewController.php';
        $base = (string) file_get_contents(self::fixtureProjectPath() . '/' . $file);
        $head = str_replace('?->can(PostPolicy::UPDATE, $post)', '?->cannot(PostPolicy::UPDATE, $post)', $base);

        $this->assertNotSame($base, $head, 'the fixture project no longer holds the shape this test exists for');
        $this->assertSame([], $this->lanes($file, $head, $base));
    }

    #[Test]
    public function the_fixture_project_untouched_draws_no_hazard(): void
    {
        // The other half of the same guarantee: comparing the file with itself must be silent. A lane
        // that fires on an unchanged file would fire on every diff that merely touches one.
        $file = 'app/Http/Controllers/Post/ReviewController.php';
        $source = (string) file_get_contents(self::fixtureProjectPath() . '/' . $file);

        $this->assertSame([], $this->lanes($file, $source, $source));
    }

    // ------------------------------------------------------------ refusals

    #[Test]
    public function a_new_file_fires_no_lane_because_every_predicate_is_a_comparison(): void
    {
        $source = "<?php\nnamespace App\\Models;\nclass Post\n{\n    protected \$fillable = ['title'];\n}\n";

        $this->assertSame([[], [], []], HazardLanes::for('app/Models/Post.php', isNew: true, headSrc: $source, baseSrc: null));
    }

    #[Test]
    public function an_unparseable_side_yields_nothing_rather_than_half_a_comparison(): void
    {
        $this->assertSame([], $this->lanes(
            'app/Models/Post.php',
            "<?php\nnamespace App\\Models;\nclass Post { protected \$fillable = ['title', 'status'];",
            $this->model("    protected \$fillable = ['title'];"),
        ));
    }

    #[Test]
    public function a_file_outside_app_is_never_classified(): void
    {
        $this->assertSame([], $this->lanes(
            'routes/web.php',
            "<?php\nRoute::get('/posts', [PostController::class, 'index']);\n",
            "<?php\nRoute::get('/posts', [PostController::class, 'index'])->middleware('auth');\n",
        ));
    }

    #[Test]
    public function the_middleware_kernel_contributes_arrivals_and_no_hazard(): void
    {
        // A Laravel 10 Kernel composes middleware groups. A guard moved out of a route and into one
        // of them lands here, and without the arrival the move reads as a tier-3 removal. The file
        // raises nothing of its own: group composition decides which routes a middleware runs on,
        // not whether one is guarded.
        $kernel = "<?php\nnamespace App\\Http;\nclass Kernel\n{\n    protected \$middlewareGroups = ['web' => [%s]];\n}\n";

        [$hazards, $added] = HazardLanes::for('app/Http/Kernel.php', isNew: false,
            headSrc: sprintf($kernel, "'auth'"), baseSrc: sprintf($kernel, ''));

        $this->assertSame([], $hazards);
        $this->assertSame(['middleware:auth'], $added);
    }

    #[Test]
    public function a_constructor_middleware_carries_the_cwe_for_the_guard_it_names(): void
    {
        // The constructor lane shares the vocabulary, so it inherited the per-guard CWE with it. It
        // had reported CWE-306 for every middleware since long before the route-file work.
        $constructor = "    public function __construct()\n    {\n%s    }\n";

        $hazards = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller('        return $post;', sprintf($constructor, '')),
            $this->controller('        return $post;', sprintf($constructor, "        \$this->middleware('throttle:60,1');\n")),
        );

        $this->assertSame(['middleware:throttle:60,1'], $hazards[0]->removedTokens);
        $this->assertSame('CWE-770', $hazards[0]->cwe);
    }

    #[Test]
    public function a_constructor_rate_limit_reads_the_same_way_as_a_routes(): void
    {
        // The constructor lane compared its tokens verbatim, so it reported a TIGHTENED limit as a
        // removed guard long after the route and group readers stopped doing that.
        $constructor = "    public function __construct()\n    {\n        \$this->middleware('throttle:%s');\n    }\n";
        $body = '        return $post;';

        $raised = $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller($body, sprintf($constructor, '120,1')),
            $this->controller($body, sprintf($constructor, '60,1')),
        );

        $this->assertCount(1, $raised);
        $this->assertSame(2, $raised[0]->tier);
        $this->assertStringContainsString('rose from `throttle:60,1` to `throttle:120,1`', $raised[0]->evidence);

        $this->assertSame([], $this->lanes(
            'app/Http/Controllers/PostController.php',
            $this->controller($body, sprintf($constructor, '30,1')),
            $this->controller($body, sprintf($constructor, '60,1')),
        ));
    }

    #[Test]
    public function a_guard_gone_from_a_middleware_group_is_tier_three(): void
    {
        // The other direction a route's guard can leave. Removing `auth` from the `web` group unguards
        // every route in that group at once, and reading only the route files would say nothing.
        $kernel = "<?php\nnamespace App\\Http;\nclass Kernel\n{\n    protected \$middlewareGroups = ['web' => [%s]];\n}\n";

        [$hazards, $added] = HazardLanes::for('app/Http/Kernel.php', isNew: false,
            headSrc: sprintf($kernel, ''), baseSrc: sprintf($kernel, "'auth'"));

        $this->assertCount(1, $hazards);
        $this->assertSame(3, $hazards[0]->tier);
        $this->assertSame('CWE-306', $hazards[0]->cwe);
        $this->assertSame(['middleware:auth'], $hazards[0]->removedTokens);
        $this->assertSame('middleware-group:web', $hazards[0]->suppressionKey());
        $this->assertSame([], $added);
    }

    #[Test]
    public function swapping_a_group_alias_for_its_middleware_class_is_not_a_removal(): void
    {
        // The reason the group reader is shape-aware rather than literal: a group lists its members as
        // classes far more often than as aliases, and this refactor changes nothing about who may
        // reach the routes behind it.
        $kernel = "<?php\nnamespace App\\Http;\nuse Illuminate\\Auth\\Middleware\\Authenticate;\nclass Kernel\n{\n    protected \$middlewareGroups = ['web' => [%s]];\n}\n";

        [$hazards] = HazardLanes::for('app/Http/Kernel.php', isNew: false,
            headSrc: sprintf($kernel, 'Authenticate::class'), baseSrc: sprintf($kernel, "'auth'"));

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_group_losing_a_guard_while_another_gains_one_still_reports_the_loss(): void
    {
        // Two groups are two surfaces, not one guard moving. Without the exclusion the arrival would
        // enter the whole-diff union and suppress the loss beside it.
        $kernel = "<?php\nnamespace App\\Http;\nclass Kernel\n{\n    protected \$middlewareGroups = ['web' => [%s], 'api' => [%s]];\n}\n";

        [$hazards, $added] = HazardLanes::for('app/Http/Kernel.php', isNew: false,
            headSrc: sprintf($kernel, '', "'auth'"), baseSrc: sprintf($kernel, "'auth'", ''));

        $this->assertCount(1, $hazards);
        $this->assertSame([], $added);
        $this->assertCount(1, HazardFindings::for([
            new ChangedFileSymbols('app/Http/Kernel.php', '', [], cosmeticOnly: false, hazards: $hazards, addedHazardTokens: $added),
        ]));
    }

    #[Test]
    public function a_guard_no_longer_removed_is_an_arrival(): void
    {
        // Dropping the `remove` entry puts the guard back. Nothing in the file's literals changed, so
        // only the group comparison can see it — and the arrival is what stops the reverse edit
        // elsewhere in the diff reading as a removal.
        $bootstrap = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->group('web', ['auth']);%s\n})->create();\n";

        [$hazards, $added] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, ''), sprintf($bootstrap, "\n    \$middleware->web(remove: ['auth']);"));

        $this->assertSame([], $hazards);
        $this->assertSame(['middleware:auth'], $added);
    }

    #[Test]
    public function removefromgroup_and_replaceingroup_are_removals(): void
    {
        $bootstrap = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    %s\n})->create();\n";
        $base = sprintf($bootstrap, "\$middleware->group('web', ['auth']);");

        [$removed] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, "\$middleware->group('web', ['auth']);\n    \$middleware->removeFromGroup('web', ['auth']);"), $base);

        $this->assertSame(['middleware:auth'], $removed[0]->removedTokens);

        [$replaced] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, "\$middleware->group('web', ['auth']);\n    \$middleware->replaceInGroup('web', 'auth', 'verified');"), $base);

        $this->assertSame(['middleware:auth'], $replaced[0]->removedTokens);
    }

    #[Test]
    public function a_remove_list_arriving_for_a_guard_the_group_ran_is_a_removal(): void
    {
        // `remove` subtracts from a default set richter does not model, so it counts only for a guard
        // the base group actually ran. Here it did, and the removal unguards every route in the group.
        $bootstrap = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->group('web', ['auth']);%s\n})->create();\n";

        [$hazards] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, "\n    \$middleware->web(remove: ['auth']);"), sprintf($bootstrap, ''));

        $this->assertCount(1, $hazards);
        $this->assertSame(['middleware:auth'], $hazards[0]->removedTokens);
        $this->assertSame("middleware group 'web'", $hazards[0]->member);
    }

    #[Test]
    public function a_guard_removed_and_then_restored_in_the_same_file_is_not_a_removal(): void
    {
        // These calls are a sequence, and the final state is what the group runs. Reading the guard as
        // "removed and also present" would report a tier-3 removal for a group that still guards.
        $bootstrap = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n%s\n})->create();\n";

        [$hazards] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, "    \$middleware->web(remove: ['auth']);\n    \$middleware->appendToGroup('web', ['auth']);"),
            sprintf($bootstrap, "    \$middleware->appendToGroup('web', ['auth']);"));

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_guard_appended_and_then_removed_still_runs(): void
    {
        // Laravel applies removals before appends, whatever the order in the file, so the guard runs.
        $bootstrap = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n%s\n})->create();\n";

        [$hazards] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, "    \$middleware->appendToGroup('web', ['auth']);\n    \$middleware->web(remove: ['auth']);"),
            sprintf($bootstrap, "    \$middleware->appendToGroup('web', ['auth']);"));

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_newly_added_middleware_kernel_still_contributes_arrivals(): void
    {
        $kernel = "<?php\nnamespace App\\Http;\nclass Kernel\n{\n    protected \$middlewareGroups = ['web' => ['auth']];\n}\n";

        [$hazards, $added] = HazardLanes::for('app/Http/Kernel.php', isNew: true, headSrc: $kernel, baseSrc: null);

        $this->assertSame([], $hazards);
        $this->assertSame(['middleware:auth'], $added);
    }

    #[Test]
    public function replacing_a_guard_middleware_in_a_group_is_a_removal(): void
    {
        // `replace` is a map, and reading only its values would leave the replaced guard in the
        // running set — the removal it just made would report nothing.
        $bootstrap = "<?php\nnamespace Boot;\nuse Illuminate\\Auth\\Middleware\\Authenticate;\nuse App\\Http\\Middleware\\Custom;\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->group('web', [Authenticate::class]);%s\n})->create();\n";

        [$hazards] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, "\n    \$middleware->web(replace: [Authenticate::class => Custom::class]);"), sprintf($bootstrap, ''));

        $this->assertCount(1, $hazards);
        $this->assertSame(['middleware:auth'], $hazards[0]->removedTokens);
    }

    #[Test]
    public function the_http_kernel_still_runs_the_other_hazard_lanes(): void
    {
        // The group reader is added to what the lanes find, never instead of it. The Kernel is a class
        // whose members can lose a guard like any other, and replacing the lanes would switch that
        // analysis off for the one file in `app/` most likely to hold one.
        $kernel = "<?php\nnamespace App\\Http;\nuse Illuminate\\Support\\Facades\\Gate;\nclass Kernel\n{\n    protected \$middlewareGroups = ['web' => []];\n    public function terminate()\n    {\n%s    }\n}\n";

        [$hazards] = HazardLanes::for('app/Http/Kernel.php', isNew: false,
            headSrc: sprintf($kernel, ''), baseSrc: sprintf($kernel, "        Gate::authorize('manage');\n"));

        $this->assertCount(1, $hazards);
        $this->assertSame('App\Http\Kernel::terminate', $hazards[0]->member);
    }

    #[Test]
    public function a_guard_joining_a_group_as_a_class_is_still_an_arrival(): void
    {
        // The literal scan finds no `'auth'` string here, so only the parsed groups can report the
        // arrival — and without it the route or controller the guard moved FROM stays reported as a
        // tier-3 removal.
        $kernel = "<?php\nnamespace App\\Http;\nuse Illuminate\\Auth\\Middleware\\Authenticate;\nclass Kernel\n{\n    protected \$middlewareGroups = ['web' => [%s]];\n}\n";

        [, $added] = MiddlewareGroupHazards::for('app/Http/Kernel.php',
            sprintf($kernel, 'Authenticate::class'), sprintf($kernel, ''));

        $this->assertSame(['middleware:auth'], $added);
    }

    #[Test]
    public function an_unrelated_call_named_like_a_group_helper_configures_nothing(): void
    {
        // Only calls inside a `withMiddleware` closure configure middleware. Matching the name
        // anywhere would let an unrelated object invent or suppress an authentication hazard.
        $bootstrap = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->appendToGroup('web', ['auth']);\n})->create();\n%s";

        [$hazards] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, "\$client->api(append: ['auth']);\n"), sprintf($bootstrap, ''));

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_raised_rate_limit_on_a_group_reads_the_same_way(): void
    {
        $kernel = "<?php\nnamespace App\\Http;\nclass Kernel\n{\n    protected \$middlewareGroups = ['api' => ['throttle:%s']];\n}\n";

        [$hazards] = MiddlewareGroupHazards::for('app/Http/Kernel.php',
            sprintf($kernel, '120,1'), sprintf($kernel, '60,1'));

        $this->assertCount(1, $hazards);
        $this->assertSame(2, $hazards[0]->tier);
        $this->assertStringContainsString('rose from `throttle:60,1` to `throttle:120,1`', $hazards[0]->evidence);

        // Tightening it says nothing, where comparing the written forms called it a removal.
        [$tightened] = MiddlewareGroupHazards::for('app/Http/Kernel.php',
            sprintf($kernel, '30,1'), sprintf($kernel, '60,1'));

        $this->assertSame([], $tightened);
    }

    #[Test]
    public function removing_a_guard_the_group_never_ran_is_not_a_removal(): void
    {
        // Laravel's default `web` group does not run `auth`, so writing `web(remove: ['auth'])` on a
        // configuration that never appended it unguards nothing. Calling that tier 3 would assert
        // something about framework defaults this reader cannot see.
        $bootstrap = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->api(append: ['throttle:api']);%s\n})->create();\n";

        [$hazards] = MiddlewareGroupHazards::for('bootstrap/app.php',
            sprintf($bootstrap, "\n    \$middleware->web(remove: ['auth']);"), sprintf($bootstrap, ''));

        $this->assertSame([], $hazards);
    }

    #[Test]
    public function a_group_rewritten_into_a_shape_richter_cannot_read_is_not_a_removal(): void
    {
        // The guard is still named in the file, and no shape this reader knows accounts for it. That
        // is a refactor it cannot follow, not an authentication removal.
        $base = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->web(append: ['auth']);\n})->create();\n";
        $head = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    configureWeb(\$middleware, ['auth']);\n})->create();\n";

        [$hazards, , $findings] = MiddlewareGroupHazards::for('bootstrap/app.php', $head, $base);

        $this->assertSame([], $hazards);
        $this->assertCount(1, $findings);
    }

    #[Test]
    public function a_group_rewritten_as_a_group_declaration_is_compared_and_unchanged(): void
    {
        // `group('web', [...])` assigns the members, so the reader compares it like any other shape.
        $base = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->web(append: ['auth']);\n})->create();\n";
        $head = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->group('web', ['auth']);\n})->create();\n";

        $this->assertSame([[], [], []], MiddlewareGroupHazards::for('bootstrap/app.php', $head, $base));
    }

    #[Test]
    public function a_group_declaration_that_drops_a_guard_is_a_removal(): void
    {
        $base = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->group('admin', ['auth', 'throttle:api']);\n})->create();\n";
        $head = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->group('admin', ['throttle:api']);\n})->create();\n";

        [$hazards] = MiddlewareGroupHazards::for('bootstrap/app.php', $head, $base);

        $this->assertCount(1, $hazards);
    }

    #[Test]
    public function deleting_the_last_group_declaration_is_still_a_removal(): void
    {
        // The head file parses and names no group at all. That is a real comparison — the guards that
        // group ran are gone — not a shape richter could not read.
        $base = "<?php\nreturn Application::configure()->withMiddleware(function (\$middleware): void {\n    \$middleware->web(append: ['auth']);\n})->create();\n";
        $head = "<?php\nreturn Application::configure()->create();\n";

        [$hazards, , $findings] = MiddlewareGroupHazards::for('bootstrap/app.php', $head, $base);

        $this->assertSame(['middleware:auth'], $hazards[0]->removedTokens);
        $this->assertSame([], $findings);
    }

    #[Test]
    public function a_middleware_group_shape_richter_cannot_read_reports_a_finding(): void
    {
        // Through the dispatch, not the reader directly: the finding has to survive the lane contract
        // and reach `ChangedFileSymbols`, or the normal analysis reports neither hazard nor warning.
        $head = "<?php\nnamespace App\\Http;\nclass Kernel\n{\n    protected \$groups = [];\n}\n";
        $base = "<?php\nnamespace App\\Http;\nclass Kernel\n{\n    protected \$groups = ['auth'];\n}\n";

        [$hazards, , $findings] = HazardLanes::for('app/Http/Kernel.php', isNew: false, headSrc: $head, baseSrc: $base);

        $this->assertSame([], $hazards);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('a shape richter does not read', $findings[0]);
    }
}
