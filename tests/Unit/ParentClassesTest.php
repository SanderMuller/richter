<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\ParentClasses;
use SanderMuller\Richter\Tests\TestCase;

final class ParentClassesTest extends TestCase
{
    #[Test]
    public function only_a_parent_inside_the_app_is_kept(): void
    {
        $this->assertSame(['App\Models\Article' => 'App\Models\Post'], ParentClasses::in([
            'App\Models\Post' => ['parent' => 'Illuminate\Database\Eloquent\Model', 'declared' => []],
            'App\Models\Article' => ['parent' => 'App\Models\Post', 'declared' => ['title']],
            'App\Models\Concerns\HasTitle' => ['parent' => null, 'declared' => ['title']],
        ]));
    }

    #[Test]
    public function descendants_are_the_children_at_every_depth(): void
    {
        $parents = [
            'App\Models\Review' => 'App\Models\Article',
            'App\Models\Draft' => 'App\Models\Post',
            'App\Models\Article' => 'App\Models\Post',
            'App\Models\SubComment' => 'App\Models\Comment',
        ];

        $this->assertSame(['App\Models\Article', 'App\Models\Draft', 'App\Models\Review'], ParentClasses::descendantsOf(['App\Models\Post'], $parents));
        $this->assertSame(['App\Models\Draft', 'App\Models\Review'], ParentClasses::descendantsOf(['App\Models\Article', 'App\Models\Post'], $parents));
        $this->assertSame([], ParentClasses::descendantsOf(['App\Models\Review'], $parents));
    }

    #[Test]
    public function classes_that_extend_each_other_end_the_walk(): void
    {
        // No valid PHP, and still a map the build can write from two files.
        $this->assertSame(['App\B'], ParentClasses::descendantsOf(['App\A'], ['App\A' => 'App\B', 'App\B' => 'App\A']));
    }
}
