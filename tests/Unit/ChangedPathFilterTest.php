<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use InvalidArgumentException;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Changes\ChangedPathFilter;
use SanderMuller\Richter\Tests\TestCase;

final class ChangedPathFilterTest extends TestCase
{
    #[Test]
    public function a_path_keeps_itself_and_what_is_under_it_at_a_directory_boundary(): void
    {
        $filter = ChangedPathFilter::of(['app/']);

        $this->assertTrue($filter->keeps('app/Models/Post.php'));
        $this->assertTrue($filter->keeps('app'));
        $this->assertFalse($filter->keeps('apple/Post.php'));
        $this->assertFalse($filter->keeps('routes/web.php'));
    }

    #[Test]
    public function a_rename_is_kept_when_either_path_is_under_the_filter(): void
    {
        $filter = ChangedPathFilter::of(['app']);

        $this->assertTrue($filter->keeps('lib/Post.php', 'app/Models/Post.php'));
        $this->assertTrue($filter->keeps('app/Models/Post.php', 'lib/Post.php'));
        $this->assertFalse($filter->keeps('lib/Post.php', 'src/Post.php'));
    }

    #[Test]
    public function the_diff_keeps_a_rename_with_either_path_under_the_filter(): void
    {
        $hunk = static fn (string $oldPath): array => ['added' => [], 'removed' => [], 'oldPath' => $oldPath, 'isNew' => false];

        $kept = ChangedPathFilter::of(['app'])->diff([
            'lib/Post.php' => $hunk('app/Models/Post.php'),
            'app/Models/Tag.php' => $hunk('lib/Tag.php'),
            'lib/Comment.php' => $hunk('lib/Comment.php'),
        ]);

        $this->assertSame(['lib/Post.php', 'app/Models/Tag.php'], array_keys($kept));
    }

    #[Test]
    public function an_untracked_directory_above_the_path_is_kept(): void
    {
        $filter = ChangedPathFilter::of(['app/Models']);

        $this->assertTrue($filter->keeps('app/'));
        $this->assertTrue($filter->keeps('app/Models/'));
        $this->assertFalse($filter->keeps('app/Http/'));
        $this->assertFalse($filter->keeps('app'));
    }

    /** @return Iterator<string, array{string}> */
    public static function pathsThatMatchNoChangedFile(): Iterator
    {
        yield 'missing' => ['ap'];
        yield 'empty' => [''];
        yield 'absolute' => ['/app'];
        yield 'dot segment' => ['./app'];
        yield 'parent segment' => ['app/../config'];
        yield 'glob' => ['app/*.php'];
        // Only a case-insensitive filesystem tells this row apart from 'missing'; CI runs on Linux.
        yield 'wrong case' => ['App'];
        yield 'padded' => [' app'];
    }

    #[Test]
    #[DataProvider('pathsThatMatchNoChangedFile')]
    public function a_path_that_can_match_no_changed_file_is_rejected(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Cannot limit the diff to \"{$path}\"");

        ChangedPathFilter::of([$path]);
    }
}
