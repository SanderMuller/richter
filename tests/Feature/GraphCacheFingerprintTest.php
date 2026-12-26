<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Graph\CodeGraphBuilder;
use SanderMuller\Richter\Graph\GraphCache;
use SanderMuller\Richter\Tests\TestCase;

/**
 * The fingerprint's in-process stat-cache (plan 051 lever B, safe form): it skips re-reading a file
 * whose stat signature is unchanged, but must produce a fingerprint byte-identical to hashing every
 * file and must never miss a real content change.
 */
final class GraphCacheFingerprintTest extends TestCase
{
    private string $project = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = sys_get_temp_dir() . '/richter-fp-' . bin2hex(random_bytes(6));
        mkdir($this->project . '/app', recursive: true);
        file_put_contents($this->project . '/app/Alpha.php', "<?php\nnamespace App;\nclass Alpha { public function a() { return 1; } }\n");
        file_put_contents($this->project . '/app/Beta.php', "<?php\nnamespace App;\nclass Beta { public function b() { return 2; } }\n");
        // Age both files out of the current second so the first fingerprint caches them (not racy).
        touch($this->project . '/app/Alpha.php', Date::now()
            ->subSeconds(5)
            ->getTimestamp());
        touch($this->project . '/app/Beta.php', Date::now()
            ->subSeconds(5)
            ->getTimestamp());
        clearstatcache();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->project);
        parent::tearDown();
    }

    #[Test]
    public function the_stat_cache_yields_a_fingerprint_identical_to_a_cold_compute(): void
    {
        $cache = new GraphCache(new CodeGraphBuilder());

        $first = $cache->fingerprint($this->project);   // reads + caches every file
        $second = $cache->fingerprint($this->project);  // reuses the stat cache — no content read

        $this->assertSame($first, $second, 'repeated fingerprint must be stable');

        // A fresh instance content-hashes from scratch; the stat-cached value must equal it exactly.
        $cold = new GraphCache(new CodeGraphBuilder())->fingerprint($this->project);
        $this->assertSame($first, $cold, 'the stat cache must not change the fingerprint value');
    }

    /** The graph follows calls through the docblocks of the installed version, and `vendor/` is not hashed. */
    #[Test]
    public function the_laravel_version_is_an_input(): void
    {
        $record = new GraphCache(new CodeGraphBuilder())->inputRecord($this->project);

        $this->assertStringContainsString('"laravel":"' . InstalledVersions::getVersion('laravel/framework') . '"', $record['nonFile']['config']);
    }

    /** A package can register an alias, with no change in a file of the project. */
    #[Test]
    public function a_registered_component_of_the_app_is_an_input(): void
    {
        $cache = new GraphCache(new CodeGraphBuilder());
        $before = $cache->fingerprint(base_path());

        Blade::component('Acme\\Kit\\Alert', 'kit-alert');
        $this->assertSame($before, $cache->fingerprint(base_path()));

        Blade::component('App\\Kit\\Alert', 'app-alert');
        $this->assertNotSame($before, $cache->fingerprint(base_path()));
    }

    /** The graph holds what each model factory runs. */
    #[Test]
    public function a_model_factory_is_an_input(): void
    {
        File::ensureDirectoryExists($this->project . '/database/factories');
        File::put($this->project . '/database/factories/AlphaFactory.php', "<?php\n");

        $record = new GraphCache(new CodeGraphBuilder())->inputRecord($this->project);

        $this->assertArrayHasKey('database/factories/AlphaFactory.php', $record['files']);
    }

    #[Test]
    public function a_content_change_is_detected_through_the_stat_cache(): void
    {
        $cache = new GraphCache(new CodeGraphBuilder());

        $before = $cache->fingerprint($this->project);  // caches both files (aged, not racy)

        // Change content. Real mtime/ctime jump to now → the file is racily-recent → re-hashed
        // (and only visible at all because fingerprint() calls clearstatcache()).
        file_put_contents($this->project . '/app/Alpha.php', "<?php\nnamespace App;\nclass Alpha { public function a() { return 999; } }\n");

        $after = $cache->fingerprint($this->project);

        $this->assertNotSame($before, $after, 'a changed file must change the fingerprint even with the stat cache warm');
    }
}
