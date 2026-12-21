<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\HydrationSurface;
use SanderMuller\Richter\Support\RelationIndex;
use SanderMuller\Richter\Tests\TestCase;
use SanderMuller\Richter\Tracers\TypedCallTracer;

/**
 * A call on a value whose class the code states somewhere else. The app classes are written here. The
 * framework half reads the fixture project's `Post` and `Comment`, which are real Eloquent models.
 */
final class TypedCallTracerTest extends TestCase
{
    private const string ARCHIVE = 'App\\Models\\Post::archive instance-call';

    private const string APP = <<<'PHP'
        <?php
        namespace App\Models;

        use App\Support\Draft;

        class Post
        {
            public function archive(): void {}
            public function comments() { return $this->hasMany(Comment::class); }
            public function author() { return $this->belongsTo(User::class); }
            public function scopePublished($query) { return $query; }
            public function draft(): Draft { return new Draft($this); }
            /** @return list<Comment> */
            public function flagged(): array { return []; }
            public function rename(string $title): static { return $this; }
        }

        #[\Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder(\App\Builders\CommentBuilder::class)]
        class Comment
        {
            protected static string $collectionClass = \App\Collections\CommentCollection::class;
            public function publish(): void {}
            public function post() { return $this->belongsTo(Post::class); }
        }

        class User
        {
            public function notify(): void {}
            public function newEloquentBuilder($query): \App\Builders\UserBuilder { return new \App\Builders\UserBuilder($query); }
        }

        #[\Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder(\App\Builders\NamedBuilder::class)]
        abstract class Listed {}

        class Tag extends Listed
        {
            protected static string $builder = \App\Builders\UserBuilder::class;
        }

        class Review extends Tag
        {
            public function newEloquentBuilder($query): \App\Builders\CommentBuilder { return new \App\Builders\CommentBuilder($query); }
        }

        namespace App\Builders;

        class CommentBuilder
        {
            public function whereApproved(): static { return $this; }
            public function delete() {}
            public function latest($column = null) { return $this; }
        }

        class NamedBuilder
        {
            public function whereNamed(): static { return $this; }
        }

        class UserBuilder
        {
            public function whereActive(): static { return $this; }
        }

        namespace App\Collections;

        class CommentCollection
        {
            public function approved(): static { return $this; }
            public function firstApproved(): ?\App\Models\Comment { return null; }
            public function reverse() { return $this; }
        }

        namespace App\Enums;

        enum Stage: string
        {
            case Open = 'open';
            public const DEFAULT = 'open';
            public function label(): string { return ''; }
        }

        namespace App\Support;

        use App\Models\Post;

        trait HoldsPost
        {
            protected ?Post $held = null;
        }

        abstract class Action
        {
            protected Post $inherited;
        }

        class Draft
        {
            public function publish(): Post {}
        }

        class QuietDraft extends Draft
        {
            public function publish() {}
        }
        PHP;

    /** @return Iterator<string, array{string, list<string>}> */
    public static function typedReceivers(): Iterator
    {
        $archive = [self::ARCHIVE];

        yield 'a parameter' => ['public function run(Post $post) { $post->archive(); }', $archive];
        yield 'a nullable parameter, called null-safe' => ['public function run(?Post $post) { $post?->archive(); }', $archive];
        yield 'a union parameter, each class that declares the method' => ['public function run(Post|Comment|Stage $value) { $value->archive(); $value->publish(); }', [self::ARCHIVE, 'App\\Models\\Comment::publish instance-call']];
        yield 'a variadic parameter in a loop' => ['public function run(Post ...$posts) { foreach ($posts as $post) { $post->archive(); } }', $archive];
        yield 'a documented list in a loop' => ["/** @param  list<Post>  \$posts */\npublic function run(array \$posts) { foreach (\$posts as \$post) { \$post->archive(); } }", $archive];
        yield 'an item of a documented list' => ["/** @param array<int, Post> \$posts */\npublic function run(array \$posts) { \$posts[0]->archive(); }", $archive];
        yield 'a documented query' => ["/** @param Builder<Post> \$query */\npublic function run(\$query) { \$query->first()->archive(); }", $archive];
        yield 'a property' => ['private Post $post; public function run() { $this->post->archive(); }', $archive];
        yield 'an object from resolve()' => ['public function run() { resolve(Post::class)->archive(); }', $archive];
        yield 'an object from the container' => ['public function run($app) { $app->make(Post::class)->archive(); }', $archive];
        yield 'a list in bracket form' => ["/** @param Post[] \$posts */\npublic function run(array \$posts) { foreach (\$posts as \$post) { \$post->archive(); } }", $archive];
        yield 'a documented collection' => ["/** @param Collection<int, Post> \$posts */\npublic function run(\$posts) { foreach (\$posts as \$post) { \$post->archive(); } }", $archive];
        yield 'a full name in a docblock' => ["/** @param \\App\\Models\\Post \$post */\npublic function run(\$post) { \$post->archive(); }", $archive];
        yield 'a list of a nullable type' => ["/** @param (Post|null)[] \$posts */\npublic function run(\$posts) { \$posts[0]->archive(); }", $archive];
        yield 'a short choice' => ['public function run(Post $a, $b) { ($a ?: $b)->archive(); }', $archive];
        yield 'a clone' => ['public function run(Post $a) { (clone $a)->archive(); }', $archive];
        yield 'a nullsafe property' => ['public function run(?Comment $comment) { $comment?->post->archive(); }', $archive];
        yield 'the result of a nullsafe call' => ['public function run(?Post $post) { $post?->fresh()->archive(); }', $archive];
        yield 'each() on a query' => ['public function run() { Post::query()->each(function ($post) { $post->archive(); }); }', $archive];
        yield 'when() on a query' => ['public function run() { Post::query()->when(true, fn ($query) => $query->first()->archive()); }', $archive];
        yield 'a scope that is called statically' => ['public function run() { Post::published()->first()->archive(); }', $archive];
        yield 'a page of a query' => ['public function run() { foreach (Post::query()->paginate() as $post) { $post->archive(); } }', $archive];
        yield 'an intersection type' => ['public function run(Post&\\Countable $post) { $post->archive(); }', $archive];
        yield 'a caught exception' => ['public function run() { try { $this->x(); } catch (Post $post) { $post->archive(); } }', $archive];
        yield 'an override that leaves the type to its parent' => ['public function run(\\App\\Support\\QuietDraft $draft) { $draft->publish()->archive(); }', ['App\\Support\\QuietDraft::publish instance-call', self::ARCHIVE]];
        yield 'tryFrom() of an enum' => ['public function run() { Stage::tryFrom("open")?->label(); }', ['App\\Enums\\Stage::label instance-call']];
        yield 'cases() of an enum' => ['public function run() { foreach (Stage::cases() as $stage) { $stage->label(); } }', ['App\\Enums\\Stage::label instance-call']];
        yield 'a promoted property' => ['public function __construct(private readonly Post $post) {} public function run() { $this->post->archive(); }', $archive];
        yield 'a property with a docblock type' => ["/** @var Post|null */\nprivate \$post; public function run() { \$this->post->archive(); }", $archive];
        yield 'a property of the parent' => ['public function run() { $this->inherited->archive(); }', $archive];
        yield 'a property of a trait' => ['use HoldsPost; public function run() { $this->held->archive(); }', $archive];
        yield 'a property in the class docblock' => ['public function run() { $this->resource->archive(); }', $archive];
        yield 'a new instance in a local' => ['public function run() { $post = new Post(); $post->archive(); }', $archive];
        yield 'a local bound in a branch' => ['public function run($flag) { if ($flag) { $post = new Post(); } $post->archive(); }', $archive];
        yield 'a local with a docblock type' => ["public function run() { /** @var Post \$post */\n\$post = cache('post'); \$post->archive(); }", $archive];
        yield 'a local under an unnamed docblock type' => ["public function run() { /** @var Post */\n\$post = cache('post'); \$post->archive(); }", $archive];
        yield 'an instanceof check' => ['public function run($value) { if ($value instanceof Post) { $value->archive(); } }', $archive];
        yield 'a container lookup' => ['public function run() { app(Post::class)->archive(); }', $archive];
        yield 'a choice' => ['public function run(Post $a, Comment $b, $flag) { ($flag ? $a : $b)->archive(); ($b ?? $a)->archive(); (match ($flag) { 1 => $a, default => $b })->archive(); }', $archive];
        yield 'an enum case' => ['public function run() { Stage::Open->label(); Stage::from("open")->label(); }', ['App\\Enums\\Stage::label instance-call']];
        yield 'the result of an app method' => ['public function run(Post $post) { $post->draft()->publish()->archive(); }', ['App\\Models\\Post::draft instance-call', 'App\\Support\\Draft::publish instance-call', self::ARCHIVE]];
        yield 'the documented result of an app method' => ['public function run(Post $post) { foreach ($post->flagged() as $comment) { $comment->publish(); } }', ['App\\Models\\Post::flagged instance-call', 'App\\Models\\Comment::publish instance-call']];
        yield 'a method that returns static' => ['public function run(Post $post) { $post->rename("a")->archive(); }', ['App\\Models\\Post::rename instance-call', self::ARCHIVE]];
        yield 'a captured local in a closure' => ['public function run(Post $post) { DB::afterCommit(function () use ($post) { $post->archive(); }); }', $archive];
        yield 'an outer local in an arrow function' => ['public function run(Post $post) { return fn () => $post->archive(); }', $archive];
        yield 'a closure parameter' => ['public function run() { return fn (Post $post) => $post->archive(); }', $archive];
        yield 'a variable rebound from itself' => ['public function run(Post $post) { $post = $post->fresh(); $post->archive(); }', $archive];
        yield 'a relation property' => ['public function run(Comment $comment) { $comment->post->archive(); }', $archive];
        yield 'a relation method' => ['public function run(Post $post) { $post->comments()->count(); }', ['App\\Models\\Post::comments loads-relation']];
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function frameworkResults(): Iterator
    {
        $archive = [self::ARCHIVE];
        $publish = ['App\\Models\\Comment::publish instance-call'];

        yield 'a static that returns the model' => ['public function run() { $post = Post::make(); $post->archive(); }', $archive];
        yield 'a fluent model method' => ['public function run() { Post::make()->forceFill([])->refresh()->archive(); }', $archive];
        yield 'a query' => ['public function run() { Post::query()->where("a", 1)->latest()->firstOrFail()->archive(); }', $archive];
        yield 'a query with methods that Eloquent forwards to the base query' => ['public function run() { Post::query()->orderBy("a")->limit(5)->firstOrFail()->archive(); }', $archive];
        yield 'a relation with a method that Eloquent forwards to the base query' => ['public function run(Post $post) { $post->comments()->whereIn("a", [1])->first()->publish(); }', ['App\\Models\\Post::comments loads-relation', ...$publish]];
        yield 'a query without query()' => ['public function run() { Post::where("a", 1)->first()?->archive(); }', $archive];
        yield 'find, which returns one model or a list' => ['public function run($id) { Post::find($id)->archive(); }', $archive];
        yield 'a list from a query' => ['public function run() { foreach (Post::query()->get() as $post) { $post->archive(); } }', $archive];
        yield 'associate, which returns the model that holds the relation' => ['public function run(Comment $comment, Post $post) { $comment->post()->associate($post)->publish(); }', ['App\\Models\\Comment::post loads-relation', ...$publish]];
        yield 'a model that a relation creates' => ['public function run(Post $post) { $post->comments()->create([])->publish(); }', ['App\\Models\\Post::comments loads-relation', ...$publish]];
        yield 'a closure on a list' => ['public function run(Post $post) { $post->comments->filter(fn ($c) => $c->seen)->each(function ($comment) { $comment->publish(); }); }', $publish];
        yield 'a higher-order call on a list' => ['public function run(Post $post) { $post->comments->each->publish(); }', $publish];
        yield 'a query read in parts' => ['public function run() { Post::query()->chunkById(10, function ($posts) { foreach ($posts as $post) { $post->archive(); } }); }', $archive];
        yield 'a scope on a query' => ['public function run() { Post::query()->published()->first()->archive(); }', ['App\\Models\\Post::scopePublished instance-call', self::ARCHIVE]];
    }

    /**
     * A model's query, a relation and a list run the custom builder and collection the model names.
     *
     * @return Iterator<string, array{string, list<string>}>
     */
    public static function customQueriesAndLists(): Iterator
    {
        $publish = 'App\\Models\\Comment::publish instance-call';

        yield 'a builder method on a query, which hands the query back' => ['public function run() { Comment::query()->oldest()->whereApproved()->first()->publish(); }', ['App\\Builders\\CommentBuilder::whereApproved instance-call', $publish]];
        yield 'a builder method on a relation' => ['public function run(Post $post) { $post->comments()->whereApproved(); }', ['App\\Models\\Post::comments loads-relation', 'App\\Builders\\CommentBuilder::whereApproved instance-call']];
        yield 'collection methods on a list' => ['public function run(Post $post) { $post->comments->approved()->firstApproved()->publish(); }', ['App\\Collections\\CommentCollection::approved instance-call', 'App\\Collections\\CommentCollection::firstApproved instance-call', $publish]];
        yield 'an override with no return type, which the framework type continues' => ['public function run(Post $post) { $post->comments->reverse()->first()->publish(); }', ['App\\Collections\\CommentCollection::reverse instance-call', $publish]];
        yield 'a builder the model returns from newEloquentBuilder()' => ['public function run() { \\App\\Models\\User::query()->whereActive(); }', ['App\\Builders\\UserBuilder::whereActive instance-call']];
        yield 'a model that names no builder' => ['public function run() { Post::query()->whereApproved(); }', []];
        yield 'a builder method called on the model, which passes it to a query' => ['public function run() { Comment::whereApproved()->first()->publish(); }', ['App\\Builders\\CommentBuilder::whereApproved instance-call', $publish]];
        yield 'a builder method called on a model' => ['public function run(Comment $comment) { $comment->whereApproved(); }', ['App\\Builders\\CommentBuilder::whereApproved instance-call']];
        yield 'an override with no return type, called on the model' => ['public function run() { Comment::latest()->first()->publish(); }', ['App\\Builders\\CommentBuilder::latest instance-call', $publish]];
        yield 'a method the base model has, which it does not pass on' => ['public function run(Comment $comment) { $comment->delete(); }', []];
        yield "an ancestor's attribute, which wins over the static property" => ["/** @param Builder<\\App\\Models\\Tag> \$query */\npublic function run(\$query) { \$query->whereNamed()->whereActive(); }", ['App\\Builders\\NamedBuilder::whereNamed instance-call']];
        yield 'an override of newEloquentBuilder(), which wins over the names' => ["/** @param Builder<\\App\\Models\\Review> \$query */\npublic function run(\$query) { \$query->whereApproved()->whereNamed(); }", ['App\\Builders\\CommentBuilder::whereApproved instance-call']];
    }

    /** @param  list<string>  $expected */
    #[Test]
    #[DataProvider('typedReceivers')]
    #[DataProvider('frameworkResults')]
    #[DataProvider('customQueriesAndLists')]
    public function a_call_on_a_value_with_a_stated_type_links_the_method(string $members, array $expected): void
    {
        $this->assertEqualsCanonicalizing($expected, $this->targets($members));
    }

    /** @return Iterator<string, array{string}> */
    public static function unstatedReceivers(): Iterator
    {
        yield 'no type' => ['public function run($post) { $post->archive(); }'];
        yield 'a vendor type' => ['public function run(Model $post) { $post->archive(); }'];
        yield 'a method the app does not declare' => ['public function run(Post $post) { $post->increment("views"); }'];
        yield 'a list, not one of its items' => ['public function run(Post ...$posts) { $posts->archive(); }'];
        yield 'a closure parameter that hides the outer variable' => ['public function run(Post $post) { return fn ($post) => $post->archive(); }'];
        yield 'an outer variable the closure does not capture' => ['public function run(Post $post) { return function () { $post->archive(); }; }'];
        yield 'the first argument of reduce, which is no item' => ['public function run(Post $post) { $post->comments->reduce(fn ($carry, $comment) => $carry->publish()); }'];
        yield 'an enum constant that is no case' => ['public function run() { Stage::DEFAULT->label(); }'];
        yield 'a closure made from a method' => ['public function run(Draft $draft) { ($draft->publish(...))->archive(); }'];
        yield 'this, which InstanceCallEdgeTracer draws' => ['public function run() { $this->finish(); } private function finish() {}'];
        yield 'this in an anonymous class' => ['private Post $post; public function run() { return new class { public function go() { $this->post->archive(); } }; }'];
    }

    #[Test]
    #[DataProvider('unstatedReceivers')]
    public function a_call_on_a_value_with_no_stated_type_links_nothing(string $members): void
    {
        $this->assertNotContains(self::ARCHIVE, $this->targets($members));
        $this->assertNotContains('App\\Models\\Comment::publish instance-call', $this->targets($members));
        $this->assertNotContains('App\\Enums\\Stage::label instance-call', $this->targets($members));
        $this->assertNotContains('App\\Actions\\ArchivePosts::finish instance-call', $this->targets($members));
    }

    #[Test]
    public function a_method_that_calls_itself_on_another_instance_draws_no_loop(): void
    {
        $this->assertSame([], $this->targets('public function run(ArchivePosts $other) { $other->run($this); }'));
    }

    /**
     * The edges out of `App\Actions\ArchivePosts`, as `target type`. The markers for model writes are
     * {@see ModelWritesTest}'s.
     *
     * @return list<string>
     */
    private function targets(string $members): array
    {
        $tracer = new TypedCallTracer();
        $relations = new RelationIndex();
        $action = <<<PHP
            <?php
            namespace App\\Actions;

            use App\\Enums\\Stage;
            use App\\Models\\Comment;
            use App\\Models\\Post;
            use App\\Support\\Action;
            use App\\Support\\Draft;
            use App\\Support\\HoldsPost;
            use Illuminate\\Database\\Eloquent\\Model;
            use Illuminate\\Support\\Facades\\DB;

            /** @property Post \$resource */
            final class ArchivePosts extends Action
            {
                {$members}
            }
            PHP;

        foreach ([self::APP, $action] as $source) {
            $ast = AppFiles::parseResolved($source);
            $this->assertNotNull($ast);
            $classLikes = array_values(new NodeFinder()->findInstanceOf($ast, ClassLike::class));
            $relations->collect($classLikes);
            $tracer->collect($classLikes, array_values(new NodeFinder()->findInstanceOf($ast, Use_::class)));
        }

        $targets = [];

        foreach ($tracer->edges($relations, new HydrationSurface()) as $edge) {
            if (str_starts_with($edge['source'], 'App\\Actions\\ArchivePosts::') && ! str_contains($edge['type'], ':')) {
                $targets[] = "{$edge['target']} {$edge['type']}";
            }
        }

        return $targets;
    }
}
