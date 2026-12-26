/**
 * Single source of truth for the documentation order.
 *
 * Filenames keep their NN- prefix so GitHub renders docs/ in reading order;
 * `slug` strips the prefix so site URLs stay stable when pages are reordered.
 * `blurb` is what the end-of-page "Next" call to action shows, so it reads as
 * a reason to continue rather than a bare page title.
 * `index` is the page's line in llms.txt, where an agent decides whether the page holds its answer;
 * `optional` lists it under the heading an agent can skip. Without an `index` the blurb is used.
 */
export type DocPage = {
    file: string
    text: string
    blurb: string
    index?: string
    optional?: boolean
}

export type DocSection = {
    text: string
    pages: DocPage[]
}

export const sections: DocSection[] = [
    {
        text: 'Getting started',
        pages: [
            {
                file: '01-why-richter',
                text: 'Why Richter?',
                blurb: 'What a report tells you that a diff does not, and what the package refuses to guess at.',
                index: 'what a report tells you, what it refuses to guess at, how the analysis runs',
            },
            {
                file: '02-installation',
                text: 'Installation',
                blurb: 'Require the package, check the PHP and Laravel versions, and publish the config.',
                index: 'requirements (PHP 8.4+, Laravel 12/13), the `laravel/mcp` version constraint, the command list',
            },
            {
                file: '03-getting-started',
                text: 'Getting started',
                blurb: 'One command on a branch, and the line in the report worth acting on.',
                index: 'one command on a branch, reading the report, and the advisory exit code',
            },
            {
                file: '04-project-setup',
                text: 'Set up your project',
                blurb: 'Teach Richter your app\'s shape with an agent skill, or with two prompts you can paste anywhere.',
                index: 'the config keys that make the analysis accurate for a given app',
            },
        ],
    },
    {
        text: 'Change impact',
        pages: [
            {
                file: '05-detect-changes',
                text: 'Detecting change impact',
                blurb: 'Run the main command, read the report, and see how each entry point is reached.',
                index: 'the main command, which diff is analysed, reading the report, `--explain`',
            },
            {
                file: '06-report-annotations',
                text: 'Report annotations',
                blurb: 'Who can reach a route, which feature flag is in front of it, and what a middleware group runs on.',
                index: 'security exposure per route, Pennant gates, middleware group membership — exposure sets the reach of a hazard, the rest is advisory',
            },
            {
                file: '07-output-formats',
                text: 'Output formats',
                blurb: 'Markdown for a pull request, HTML for a visual report, and JSON for a script.',
                index: '`--markdown`, `--html`, and the semver-governed `--json` key reference',
            },
            {
                file: '08-risk-levels',
                text: 'Risk levels',
                blurb: 'The hazard tiers, the reach matrix, and the ladder that turns them into a level.',
                index: 'the hazard tiers, the reach matrix, and the steps that decide the level',
            },
            {
                file: '30-guard-hazards',
                text: 'Guard and rate-limit hazards',
                blurb: 'What richter reports when an authorization check, a middleware or a rate limit goes away or moves.',
                index: 'the checks and middleware that count as a guard, moved checks, raised rate limits, and what is not read',
            },
            {
                file: '31-data-hazards',
                text: 'Migration, validation and model hazards',
                blurb: 'The migrations, dropped rules and model changes that destroy or expose data.',
                index: 'destructive migrations, dropped validation rules, `$hidden`/`$fillable`/cast changes, queued constructors, removed members',
            },
            {
                file: '32-parity-checks',
                text: 'Parity checks',
                blurb: 'Find the resource, request or frontend file that had to change too.',
                index: 'payload parity between model, resource, request and frontend (tier-2 hazards), and reads without the fallback that sibling code uses (findings)',
            },
            {
                file: '09-ci-gating',
                text: 'Gating in CI',
                blurb: 'Turn the advisory report into a pull-request check with --fail-on, --fail-on-hazard and --fail-on-unresolved.',
                index: '`--fail-on`, `--fail-on-hazard`, `--fail-on-unresolved`, a pull-request workflow, fork safety',
            },
        ],
    },
    {
        text: 'Commands',
        pages: [
            {
                file: '10-impact',
                text: 'Blast radius of a symbol',
                blurb: 'List a symbol\'s callers, its dependencies, and the entry surfaces behind them.',
                index: '`richter:impact`: callers, dependencies, reached entry surfaces',
            },
            {
                file: '11-trace',
                text: 'Shortest path between symbols',
                blurb: 'Answer "how does this even reach that?" with the shortest call chain.',
                index: '`richter:trace`: call-direction chains and depth',
            },
            {
                file: '20-task-slice',
                text: 'Task slice',
                blurb: 'One document for work in progress: the surfaces this task owns, and what to run.',
                index: '`richter:task-slice`: the entry surfaces the current task owns, its hazards and its test selection, as one JSON document',
            },
            {
                file: '21-locate',
                text: 'Where a symbol or file is',
                blurb: 'Find the exact node id impact and trace need, without paying for a walk.',
                index: '`richter:locate`: the exact node id and `file:line` of a symbol, or the nodes a file defines',
            },
        ],
    },
    {
        text: 'Affected tests',
        pages: [
            {
                file: '12-affected-tests',
                text: 'Affected-test selection',
                blurb: 'Run only the tests your diff can affect, with an exit code that says when to run them all.',
                index: '`richter:affected-tests`: options, the exit-code contract (0 determined, 2 run the full suite, 1 error), the CI recipe, the `--json` keys',
            },
            {
                file: '23-full-suite-runs',
                text: 'When the full suite runs',
                blurb: 'Look up the reason the command printed, and see what you can do about it.',
                index: 'every reason behind exit 2 (`determinable: false`), with its cause and its fix',
            },
            {
                file: '24-selection-rules',
                text: 'Which tests are selected',
                blurb: 'The links from a test to a change that richter follows, and the ones it misses.',
                index: 'how a test is matched: entry points, imports, method names, and what is not selected',
            },
            {
                file: '33-entry-point-tests',
                text: 'Tests that name an entry point',
                blurb: 'What counts as the name of a route, a command or another way into the app.',
                index: 'which names of a route, a command, a component or an MCP server count, and how a URI with a variable part is read',
            },
            {
                file: '25-models-in-tests',
                text: 'Models in tests',
                blurb: 'How a test that only builds, loads or saves a model is linked to the code that runs.',
                index: 'the links through factories, relations, model events and model writes',
            },
            {
                file: '26-changes-outside-app',
                text: 'Changes outside app/',
                blurb: 'What a changed test trait, factory, config file or seeder selects.',
                index: 'what a changed config file, factory, seeder, fixture, test helper or `composer.lock` selects, and which files always need the full suite',
            },
            {
                file: '27-unfollowable-dispatches',
                text: 'Dispatches richter cannot follow',
                blurb: 'Rewrite the one dispatch that keeps every run at exit 2.',
                index: 'which job dispatches block a selection, how to rewrite them, and the shapes richter follows',
            },
            {
                file: '28-explain-selection',
                text: 'Why a test is selected',
                blurb: 'Ask about one test file, and get every reason it is in the list or out of it.',
                index: '`richter:affected-tests --explain`: the answers and their JSON keys',
            },
            {
                file: '29-tune-selection',
                text: 'Limit and tune the selection',
                blurb: 'Select for a part of the diff, and state what richter cannot read about your tests.',
                index: '`--diff-path` and the five `tests.*` config keys, with the risk of each',
            },
        ],
    },
    {
        text: 'Digging deeper',
        pages: [
            {
                file: '13-frontend',
                text: 'Frontend changes',
                blurb: 'See which routes a changed Vue or React file calls, and select their tests.',
                index: 'the opt-in link from frontend files to routes (Wayfinder, Ziggy, URLs), and what it misses',
                optional: true,
            },
            {
                file: '14-mcp-server',
                text: 'MCP server',
                blurb: 'Give a coding agent every analysis as a read-only tool, without shelling out.',
                index: 'the read-only tools and resources, and their URIs',
            },
            {
                file: '15-graph-cache',
                text: 'Graph cache',
                blurb: 'Build the graph in your deploy, and check that the server uses it.',
                index: 'the on-disk cache, `richter:warm` at deploy time, profiling, scoped rebuilds',
                optional: true,
            },
            {
                file: '16-coverage',
                text: 'Coverage beyond Laravel Brain',
                blurb: 'The links that richter follows through your code, and the ones it misses.',
                index: 'the links traced beyond a route-anchored analysis, and the known limits',
            },
        ],
    },
    {
        text: 'Reference',
        pages: [
            {
                file: '22-programmatic-use',
                text: 'Using richter from your own code',
                blurb: 'Call the same classes the commands and MCP tools call, and know which ones are supported.',
                index: 'the classes a PHP script can call, and which of them are supported API',
                optional: true,
            },
            {
                file: '17-configuration',
                text: 'Configuration reference',
                blurb: 'The keys most projects set, and a line for each of the others.',
                index: 'every key in `config/richter.php`',
                optional: true,
            },
            {
                file: '18-benchmark',
                text: 'Benchmarking',
                blurb: 'Score accuracy against replayable history before and after a change to the model.',
                index: 'scoring accuracy against replayable history',
                optional: true,
            },
            {
                file: '19-troubleshooting',
                text: 'Troubleshooting',
                blurb: 'Find the symptom: an empty report, an UNRESOLVED file, medium everywhere, exit 2.',
                index: 'symptom index: empty reports, UNRESOLVED files, `medium` everywhere, exit 2',
            },
        ],
    },
]

/** Flat reading order — drives rewrites, the sidebar, and the "Next" call to action. */
export const pages: DocPage[] = sections.flatMap(section => section.pages)

export const slug = (file: string) => file.replace(/^\d+-/, '')

export const link = (file: string) => `/${slug(file)}`

/**
 * The three cards the home page shows under "Where to next".
 *
 * Resolved here rather than in the component: this module is imported while VitePress
 * loads its config, so a stale id fails the build. Thrown from inside the component it
 * would only be logged, and the section would render empty — which is how a renumbering
 * once emptied it on three sites at once without a red build.
 */
export const homeSteps: DocPage[] = ['02-installation', '03-getting-started', '04-project-setup'].map(file => {
    const page = pages.find(entry => entry.file === file)

    if (!page) {
        throw new Error(`Home page step "${file}" is missing from the documentation page list.`)
    }

    return page
})
