<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Tests\Support\SelectsForWrittenCode;
use SanderMuller\Richter\Tests\TestCase;

/**
 * Two enums implement one app interface. `PanelTab::icon()` changes, and only a view calls it, on an
 * untyped value. The test that renders the view runs the change. The test of the other enum does
 * not: it shares only the interface, through a method that did not change.
 */
final class SharedInterfaceSelectionTest extends TestCase
{
    use SelectsForWrittenCode;

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/tabs/panel', ['App\\Http\\Controllers\\TabController', 'panel'])->name('tabs.panel');
        $this->write('routes/web.php', "<?php\n\nuse App\\Http\\Controllers\\TabController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/tabs/panel', [TabController::class, 'panel'])->name('tabs.panel');\n");
        $this->write('app/Tabs/Labelled.php', "<?php\nnamespace App\\Tabs;\n\ninterface Labelled\n{\n    public function label(): string;\n}\n");
        $this->write('app/Tabs/ReportTab.php', "<?php\nnamespace App\\Tabs;\n\nenum ReportTab: string implements Labelled\n{\n    case Daily = 'daily';\n\n    public function label(): string\n    {\n        return 'Daily';\n    }\n}\n");
        $this->write('app/Http/Controllers/TabController.php', "<?php\nnamespace App\\Http\\Controllers;\n\nfinal class TabController\n{\n    public function panel(): mixed\n    {\n        return view('tabs.panel');\n    }\n}\n");
        $this->write('resources/views/tabs/panel.blade.php', "@foreach (\\App\\Tabs\\PanelTab::cases() as \$tab)\n    <i>{{ \$tab->icon() }}</i>\n@endforeach\n");
        $this->write('tests/Feature/PanelTabTest.php', "<?php\nit('shows the tabs', fn () => \$this->get(route('tabs.panel'))->assertOk());\n");
        $this->write('tests/Feature/ReportTabTest.php', "<?php\nuse App\\Tabs\\ReportTab;\nit('labels the tab', fn () => expect(ReportTab::Daily->label())->toBe('Daily'));\n");
        $this->autoload('App\\Tabs\\', 'app/Tabs/');
    }

    #[Test]
    public function a_change_only_a_view_calls_selects_the_test_of_that_view_and_not_of_a_sibling(): void
    {
        $tab = static fn (string $icon): string => "<?php\nnamespace App\\Tabs;\n\nenum PanelTab: string implements Labelled\n{\n    case Main = 'main';\n\n    public function label(): string\n    {\n        return 'Main';\n    }\n\n    public function icon(): string\n    {\n        return '{$icon}';\n    }\n}\n";
        $this->change(['app/Tabs/PanelTab.php' => [$tab('old'), $tab('new')]]);

        $this->assertSame(['exit' => 0, 'tests' => ['tests/Feature/PanelTabTest.php'], 'reasons' => []], $this->select());
    }
}
