<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\BenchmarkCase;
use SanderMuller\Richter\Analysis\RiskLevel;
use SanderMuller\Richter\Support\RichterConfig;
use SanderMuller\Richter\Tests\TestCase;

final class RichterConfigTest extends TestCase
{
    #[Test]
    public function the_second_hop_scope_defaults_to_reading_the_called_methods(): void
    {
        config()->set('richter.second_hop');

        $this->assertSame('methods', RichterConfig::secondHopScope());
    }

    #[Test]
    public function the_second_hop_booleans_keep_their_meanings(): void
    {
        // A published config file must keep working: the widening adds a tier, it does not replace
        // the two values every installation already has.
        config()->set('richter.second_hop', true);
        $this->assertSame('methods', RichterConfig::secondHopScope());

        config()->set('richter.second_hop', false);
        $this->assertSame('none', RichterConfig::secondHopScope());
    }

    #[Test]
    public function the_second_hop_class_tier_is_accepted(): void
    {
        config()->set('richter.second_hop', 'class');

        $this->assertSame('class', RichterConfig::secondHopScope());
    }

    #[Test]
    public function the_default_tier_has_one_spelling_only(): void
    {
        // Accepting `'methods'` as well as `true` would let two config files describe one behaviour
        // two ways, and a reader could not tell which the build used.
        config()->set('richter.second_hop', 'methods');

        $this->expectException(InvalidArgumentException::class);

        RichterConfig::secondHopScope();
    }

    #[Test]
    public function a_second_hop_value_outside_the_set_is_rejected(): void
    {
        config()->set('richter.second_hop', 'yes');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("must be true, false, or 'class'");

        RichterConfig::secondHopScope();
    }

    #[Test]
    public function an_explicit_base_option_wins_over_the_config_value(): void
    {
        config()->set('richter.default_base', 'origin/develop');

        $this->assertSame('origin/feature', RichterConfig::baseRef('origin/feature'));
    }

    #[Test]
    public function the_configured_base_is_used_when_no_option_is_passed(): void
    {
        config()->set('richter.default_base', 'origin/develop');

        $this->assertSame('origin/develop', RichterConfig::baseRef());
    }

    #[Test]
    public function the_base_falls_back_to_origin_main_without_config(): void
    {
        config()->set('richter.default_base');

        $this->assertSame('origin/main', RichterConfig::baseRef());
    }

    #[Test]
    public function configured_dispatch_helpers_are_returned_as_a_list(): void
    {
        config()->set('richter.dispatch_helpers', ['dispatch_with_retries', 'dispatch_sync_with_retries']);

        $this->assertSame(['dispatch_with_retries', 'dispatch_sync_with_retries'], RichterConfig::dispatchHelpers());
    }

    #[Test]
    public function a_non_string_dispatch_helper_entry_throws(): void
    {
        config()->set('richter.dispatch_helpers', ['dispatch_with_retries', 42]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.dispatch_helpers');

        RichterConfig::dispatchHelpers();
    }

    #[Test]
    public function feature_gate_methods_default_to_an_empty_list(): void
    {
        config()->offsetUnset('richter.feature_gate_methods');

        $this->assertSame([], RichterConfig::featureGateMethods());
    }

    #[Test]
    public function tooling_attributes_default_to_an_empty_map(): void
    {
        config()->offsetUnset('richter.tests.tooling_attributes');

        $this->assertSame([], RichterConfig::toolingAttributes());
    }

    #[Test]
    public function configured_feature_gate_methods_are_returned_as_a_list(): void
    {
        config()->set('richter.feature_gate_methods', ['App\\Enums\\FeatureToggle::isActive']);

        $this->assertSame(['App\\Enums\\FeatureToggle::isActive'], RichterConfig::featureGateMethods());
    }

    #[Test]
    public function a_non_string_feature_gate_method_entry_throws(): void
    {
        config()->set('richter.feature_gate_methods', ['App\\Enums\\FeatureToggle::isActive', 42]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.feature_gate_methods');

        RichterConfig::featureGateMethods();
    }

    #[Test]
    public function the_editor_is_null_when_unset_and_the_configured_name_otherwise(): void
    {
        config()->set('richter.editor');
        $this->assertNull(RichterConfig::editor());

        config()->set('richter.editor', 'phpstorm');
        $this->assertSame('phpstorm', RichterConfig::editor());
    }

    #[Test]
    public function a_non_string_editor_throws(): void
    {
        config()->set('richter.editor', ['phpstorm']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.editor');

        RichterConfig::editor();
    }

    #[Test]
    public function a_non_array_entry_point_roots_value_throws(): void
    {
        config()->set('richter.entry_point_roots', 'Jobs');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.entry_point_roots');

        RichterConfig::entryPointRoots();
    }

    #[Test]
    public function tooling_attributes_drop_the_leading_slash_of_a_class(): void
    {
        config()->set('richter.tests.tooling_attributes', ['\\Vendor\\Attributes\\Exported' => ['tests/Feature/Types/*']]);

        $this->assertSame(['Vendor\\Attributes\\Exported' => ['tests/Feature/Types/*']], RichterConfig::toolingAttributes());
    }

    #[Test]
    public function a_tooling_attribute_without_a_list_of_globs_throws(): void
    {
        config()->set('richter.tests.tooling_attributes', ['Vendor\\Attributes\\Exported' => ['tests/Feature/Types/*', 3]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.tests.tooling_attributes');

        RichterConfig::toolingAttributes();
    }

    #[Test]
    public function a_dash_prefixed_base_ref_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RichterConfig::baseRef('--upload-pack=evil');
    }

    #[Test]
    public function the_cache_is_enabled_by_default_and_a_non_boolean_value_throws(): void
    {
        config()->set('richter.cache.enabled');
        $this->assertTrue(RichterConfig::cacheEnabled());

        config()->set('richter.cache.enabled', 'yes');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.cache.enabled');

        RichterConfig::cacheEnabled();
    }

    #[Test]
    public function the_cache_directory_defaults_to_storage_and_honours_an_override(): void
    {
        config()->set('richter.cache.directory');
        $this->assertSame(storage_path('framework/cache/richter'), RichterConfig::cacheDirectory());

        config()->set('richter.cache.directory', '');
        $this->assertSame(storage_path('framework/cache/richter'), RichterConfig::cacheDirectory());

        config()->set('richter.cache.directory', '/tmp/custom-richter');
        $this->assertSame('/tmp/custom-richter', RichterConfig::cacheDirectory());
    }

    #[Test]
    public function a_non_string_cache_directory_throws(): void
    {
        config()->set('richter.cache.directory', ['nope']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.cache.directory');

        RichterConfig::cacheDirectory();
    }

    #[Test]
    public function a_non_array_benchmark_cases_value_throws(): void
    {
        config()->set('richter.benchmark_cases', 'abc1234');

        $this->expectException(InvalidArgumentException::class);

        RichterConfig::benchmarkCases();
    }

    #[Test]
    public function a_malformed_benchmark_case_throws_naming_its_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"CASE-BROKEN"');

        BenchmarkCase::fromArray([
            'key' => 'CASE-BROKEN',
            'fix_commit' => 'abc1234',
            'bug_class' => 'background-job change',
            // expect_signal missing
        ]);
    }

    #[Test]
    public function an_invalid_max_risk_string_throws_naming_its_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"CASE-3"');

        BenchmarkCase::fromArray([
            'key' => 'CASE-3',
            'fix_commit' => 'abc1234',
            'bug_class' => 'benign control',
            'expect_signal' => false,
            'max_risk' => 'critical',
        ]);
    }

    #[Test]
    public function a_risk_level_instance_is_accepted_as_max_risk(): void
    {
        $case = BenchmarkCase::fromArray([
            'key' => 'CASE-4',
            'fix_commit' => 'abc1234',
            'bug_class' => 'benign control',
            'expect_signal' => false,
            'max_risk' => RiskLevel::Low,
        ]);

        $this->assertSame(RiskLevel::Low, $case->maxRisk);
    }

    #[Test]
    public function unconfigured_entry_point_roots_stay_null_so_the_tracer_default_applies(): void
    {
        config()->set('richter.entry_point_roots');

        $this->assertNull(RichterConfig::entryPointRoots());
    }

    #[Test]
    public function configured_entry_point_roots_are_returned_as_a_list(): void
    {
        config()->set('richter.entry_point_roots', ['Jobs', 'Domain/Listeners']);

        $this->assertSame(['Jobs', 'Domain/Listeners'], RichterConfig::entryPointRoots());
    }

    #[Test]
    public function benchmark_cases_map_onto_benchmark_case_objects(): void
    {
        config()->set('richter.benchmark_cases', [
            [
                'key' => 'CASE-1',
                'fix_commit' => 'abc1234',
                'bug_class' => 'background-job change',
                'expect_signal' => true,
                'max_risk' => 'medium',
            ],
        ]);

        $cases = RichterConfig::benchmarkCases();

        $this->assertCount(1, $cases);
        $this->assertSame('CASE-1', $cases[0]->key);
        $this->assertSame('abc1234', $cases[0]->fixCommit);
        $this->assertTrue($cases[0]->expectSignal);
        $this->assertSame(RiskLevel::Medium, $cases[0]->maxRisk);
    }

    #[Test]
    public function no_configured_benchmark_cases_yields_an_empty_list(): void
    {
        config()->set('richter.benchmark_cases');

        $this->assertSame([], RichterConfig::benchmarkCases());
    }

    #[Test]
    public function a_case_without_max_risk_defaults_to_high(): void
    {
        $case = BenchmarkCase::fromArray([
            'key' => 'CASE-2',
            'fix_commit' => 'def5678',
            'bug_class' => 'benign control',
            'expect_signal' => false,
        ]);

        $this->assertSame(RiskLevel::High, $case->maxRisk);
    }

    #[Test]
    public function frontend_roots_default_to_off(): void
    {
        config()->offsetUnset('richter.frontend');

        $this->assertSame([], RichterConfig::frontendRoots());
    }

    #[Test]
    public function configured_frontend_roots_and_generated_paths_pass_through(): void
    {
        config()->set('richter.frontend.roots', ['resources/js']);
        config()->set('richter.frontend.generated_paths', ['generated']);

        $this->assertSame(['resources/js'], RichterConfig::frontendRoots());
        $this->assertSame(['generated'], RichterConfig::frontendGeneratedPaths());
    }

    #[Test]
    public function unset_generated_paths_default_to_the_wayfinder_trees_and_ziggy(): void
    {
        config()->offsetUnset('richter.frontend');

        $this->assertSame(['actions', 'routes', 'wayfinder', 'ziggy.js'], RichterConfig::frontendGeneratedPaths());
    }

    #[Test]
    public function the_pages_path_defaults_to_the_inertia_convention(): void
    {
        config()->offsetUnset('richter.frontend');
        $this->assertSame('resources/js/Pages', RichterConfig::frontendPagesPath());

        config()->set('richter.frontend.pages_path', 'resources/js/pages');
        $this->assertSame('resources/js/pages', RichterConfig::frontendPagesPath());
    }

    #[Test]
    public function frontend_http_callees_default_to_empty(): void
    {
        config()->offsetUnset('richter.frontend');

        $this->assertSame([], RichterConfig::frontendHttpCallees());
    }

    #[Test]
    public function configured_frontend_http_callees_pass_through(): void
    {
        config()->set('richter.frontend.http_callees', ['myHttpClient']);

        $this->assertSame(['myHttpClient'], RichterConfig::frontendHttpCallees());
    }

    #[Test]
    public function payload_parity_is_enabled_by_default(): void
    {
        config()->offsetUnset('richter.payload_parity');

        $this->assertTrue(RichterConfig::payloadParityEnabled());
    }

    #[Test]
    public function payload_parity_enabled_reads_the_configured_value(): void
    {
        config()->set('richter.payload_parity.enabled', false);

        $this->assertFalse(RichterConfig::payloadParityEnabled());
    }

    #[Test]
    public function a_non_bool_payload_parity_enabled_value_throws(): void
    {
        config()->set('richter.payload_parity.enabled', 'yes');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.payload_parity.enabled');

        RichterConfig::payloadParityEnabled();
    }

    #[Test]
    public function the_mirror_threshold_defaults_to_an_exact_predicate(): void
    {
        config()->offsetUnset('richter.payload_parity');

        $this->assertEqualsWithDelta(1.0, RichterConfig::payloadParityMirrorThreshold(), PHP_FLOAT_EPSILON);
    }

    #[Test]
    public function a_configured_mirror_threshold_is_returned_as_a_float(): void
    {
        config()->set('richter.payload_parity.mirror_threshold', 0.5);

        $this->assertEqualsWithDelta(0.5, RichterConfig::payloadParityMirrorThreshold(), PHP_FLOAT_EPSILON);
    }

    #[Test]
    public function a_non_numeric_mirror_threshold_throws(): void
    {
        config()->set('richter.payload_parity.mirror_threshold', 'high');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.payload_parity.mirror_threshold');

        RichterConfig::payloadParityMirrorThreshold();
    }

    #[Test]
    public function an_out_of_range_mirror_threshold_throws(): void
    {
        config()->set('richter.payload_parity.mirror_threshold', 1.5);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('richter.payload_parity.mirror_threshold');

        RichterConfig::payloadParityMirrorThreshold();
    }

    #[Test]
    public function payload_parity_ignore_defaults_to_an_empty_list(): void
    {
        config()->offsetUnset('richter.payload_parity');

        $this->assertSame([], RichterConfig::payloadParityIgnore());
    }

    #[Test]
    public function configured_payload_parity_ignore_entries_round_trip(): void
    {
        config()->set('richter.payload_parity.ignore', ['App\\Models\\Post::layout', 'App\\Http\\Resources\\Api\\v2\\Post\\ReviewPlayerResource']);

        $this->assertSame(
            ['App\\Models\\Post::layout', 'App\\Http\\Resources\\Api\\v2\\Post\\ReviewPlayerResource'],
            RichterConfig::payloadParityIgnore(),
        );
    }

    #[Test]
    public function unrunnable_test_paths_default_to_an_empty_list(): void
    {
        config()->offsetUnset('richter.tests');

        $this->assertSame([], RichterConfig::unrunnableTestPaths());
    }

    #[Test]
    public function configured_unrunnable_test_paths_round_trip(): void
    {
        config()->set('richter.tests.unrunnable_paths', ['tests/Browser/*', 'tests/Smoke/*']);

        $this->assertSame(['tests/Browser/*', 'tests/Smoke/*'], RichterConfig::unrunnableTestPaths());
    }

    #[Test]
    public function a_non_string_unrunnable_test_path_is_rejected_where_the_reader_can_see_it(): void
    {
        config()->set('richter.tests.unrunnable_paths', [123]);

        $this->expectException(InvalidArgumentException::class);

        RichterConfig::unrunnableTestPaths();
    }
}
