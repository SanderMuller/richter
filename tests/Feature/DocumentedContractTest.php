<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Tool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Analysis\SelectionProvenance;
use SanderMuller\Richter\Mcp\Tools\AffectedTestsTool;
use SanderMuller\Richter\Mcp\Tools\DetectChangesTool;
use SanderMuller\Richter\Mcp\Tools\ImpactTool;
use SanderMuller\Richter\Mcp\Tools\LocateTool;
use SanderMuller\Richter\Mcp\Tools\TaskSliceTool;
use SanderMuller\Richter\Mcp\Tools\TraceTool;
use SanderMuller\Richter\Tests\TestCase;

/**
 * The `--json` keys and the config keys are a contract, and the docs are where a consumer reads it.
 * A key added to the code and forgotten in the docs fails here.
 */
final class DocumentedContractTest extends TestCase
{
    /** The keys the MCP tools add when they cap a document; the CLI output never carries them. */
    private const array MCP_ONLY_KEYS = [
        'bounded', 'callersTotal', 'dependenciesTotal', 'entryPointsTotal', 'associationEntryPointsTotal',
        'relatedModelsTotal', 'traitAndOverrideReachTotal',
    ];

    #[Test]
    #[Group('requires-mcp')]
    public function the_detect_changes_table_has_one_row_per_json_key(): void
    {
        $documented = array_keys($this->tableRows('07-output-formats.md'));
        // `gate` is on the document only under a `--fail-on*` flag, so no schema lists it.
        $emitted = [...array_diff($this->schemaKeys(resolve(DetectChangesTool::class)), self::MCP_ONLY_KEYS), 'gate'];

        $this->assertEqualsCanonicalizing($emitted, $documented);
    }

    #[Test]
    #[Group('requires-mcp')]
    public function every_other_json_key_is_on_the_page_of_its_command(): void
    {
        $keysByPage = [
            '10-impact.md' => array_diff($this->schemaKeys(resolve(ImpactTool::class)), self::MCP_ONLY_KEYS),
            '11-trace.md' => $this->schemaKeys(resolve(TraceTool::class)),
            '12-affected-tests.md' => $this->schemaKeys(resolve(AffectedTestsTool::class)),
            '20-task-slice.md' => $this->schemaKeys(resolve(TaskSliceTool::class)),
            '21-locate.md' => $this->schemaKeys(resolve(LocateTool::class)),
            '28-explain-selection.md' => $this->explanationKeys(),
        ];

        $missing = [];

        foreach ($keysByPage as $page => $keys) {
            $code = $this->code($page);

            foreach ($keys as $key) {
                if (preg_match('/(?<![\w.$\/-])' . preg_quote($key, '/') . '(?![\w\/-])/', $code) !== 1) {
                    $missing[] = "{$page}: {$key}";
                }
            }
        }

        $this->assertSame([], $missing);
    }

    #[Test]
    public function the_configuration_page_has_every_config_key_and_no_other(): void
    {
        $rows = $this->tableRows('17-configuration.md');
        $config = require dirname(__DIR__, 2) . '/config/richter.php';
        $this->assertIsArray($config);

        $known = [];
        $missing = [];

        foreach ($config as $key => $value) {
            $known[] = $key;
            $nested = is_array($value) && Arr::isAssoc($value) ? array_keys($value) : [];

            foreach ($nested as $child) {
                $known[] = "{$key}.{$child}";

                // A nested key has a row of its own, or its parent's row lists it.
                if (! isset($rows["{$key}.{$child}"]) && ! str_contains($rows[$key] ?? '', "{$child}:")) {
                    $missing[] = "{$key}.{$child}";
                }
            }

            if ($nested === [] && ! isset($rows[$key])) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing, 'config keys without a row');
        $this->assertSame([], array_values(array_diff(array_keys($rows), $known)), 'rows for a key the config does not have');
    }

    /**
     * Every key `affected-tests --explain --json` can emit. The document is sparse, so it takes one
     * test file per answer to see them all.
     *
     * @return list<string>
     */
    private function explanationKeys(): array
    {
        $provenance = new SelectionProvenance();
        $provenance->changedFile('tests/ChangedTest.php');
        $provenance->excludedBy(['tests/ExcludedTest.php' => 'tests/Excluded*']);
        $provenance->importingOnly(['tests/UnusedImportTest.php'], 'App\\Models\\Post', 'changed', ['publish']);
        $provenance->withheldByUnreadFile('tests/WithheldTest.php', ['file' => 'config/posts.php', 'via' => 'config', 'blockers' => []]);

        $keys = [];

        foreach (['Changed', 'Excluded', 'UnusedImport', 'Withheld'] as $name) {
            $keys = [...$keys, ...array_keys($provenance->explain("tests/{$name}Test.php", determinable: true))];
        }

        return array_values(array_unique($keys));
    }

    /** @return list<string> */
    private function schemaKeys(Tool $tool): array
    {
        $schema = $tool->toArray()['outputSchema'] ?? [];
        $this->assertIsArray($schema);
        $properties = $schema['properties'] ?? [];
        $this->assertIsArray($properties);
        $this->assertNotSame([], $properties, $tool::class);

        return array_map(strval(...), array_keys($properties));
    }

    /** @return array<string, string> the key in the first cell => the row */
    private function tableRows(string $page): array
    {
        preg_match_all('/^\| `([\w.]+)` \|.*$/m', $this->page($page), $matches);

        return array_combine($matches[1], $matches[0]);
    }

    /** The fenced blocks and the code spans of a page, so a key that is also a word counts only as code. */
    private function code(string $page): string
    {
        preg_match_all('/^```.*?^```|`[^`\n]+`/ms', $this->page($page), $matches);

        return implode("\n", $matches[0]);
    }

    private function page(string $page): string
    {
        $markdown = file_get_contents(dirname(__DIR__, 2) . "/docs/{$page}");
        $this->assertIsString($markdown);

        return $markdown;
    }
}
