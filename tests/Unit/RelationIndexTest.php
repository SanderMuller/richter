<?php declare(strict_types=1);

namespace SanderMuller\Richter\Tests\Unit;

use Iterator;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SanderMuller\Richter\Support\AppFiles;
use SanderMuller\Richter\Support\RelationIndex;
use SanderMuller\Richter\Tests\TestCase;

/**
 * The map Brain drops: which model a relation method returns. Most of what these cover is the refusal
 * side — a target the index cannot name for certain contributes nothing, because every later hop of a
 * traversal is only as sound as this lookup.
 */
final class RelationIndexTest extends TestCase
{
    #[Test]
    public function a_has_many_is_indexed_as_to_many(): void
    {
        $index = $this->index([$this->model('Post', 'public function comments() { return $this->hasMany(\\App\\Models\\Comment::class); }')]);

        $this->assertSame(
            ['owner' => 'App\\Models\\Post', 'method' => 'comments', 'related' => 'App\\Models\\Comment', 'toMany' => true],
            $index->relationOf('App\\Models\\Post', 'comments'),
        );
    }

    #[Test]
    public function a_belongs_to_is_indexed_as_to_one(): void
    {
        $index = $this->index([$this->model('Comment', 'public function author() { return $this->belongsTo(\\App\\Models\\User::class); }')]);

        $this->assertFalse($index->relationOf('App\\Models\\Comment', 'author')['toMany'] ?? true);
    }

    #[Test]
    public function every_to_many_kind_is_recognised(): void
    {
        // The kind decides where a body chain stops, so a miscategorised one would either cut a
        // chain short or continue it past a collection.
        foreach (['hasMany', 'hasManyThrough', 'belongsToMany', 'morphMany', 'morphToMany', 'morphedByMany'] as $kind) {
            $index = $this->index([$this->model('Post', "public function rel() { return \$this->{$kind}(\\App\\Models\\Comment::class); }")]);

            $this->assertTrue($index->relationOf('App\\Models\\Post', 'rel')['toMany'] ?? false, $kind);
        }
    }

    #[Test]
    public function every_to_one_kind_is_recognised(): void
    {
        foreach (['hasOne', 'hasOneThrough', 'belongsTo', 'morphOne'] as $kind) {
            $index = $this->index([$this->model('Post', "public function rel() { return \$this->{$kind}(\\App\\Models\\Comment::class); }")]);

            $this->assertFalse($index->relationOf('App\\Models\\Post', 'rel')['toMany'] ?? true, $kind);
        }
    }

    #[Test]
    public function a_morph_to_names_no_target_and_is_not_indexed(): void
    {
        $index = $this->index([$this->model('Comment', 'public function commentable() { return $this->morphTo(); }')]);

        $this->assertNull($index->relationOf('App\\Models\\Comment', 'commentable'));
    }

    #[Test]
    public function a_variable_target_is_not_indexed(): void
    {
        $index = $this->index([$this->model('Post', 'public function rel(string $class) { return $this->hasMany($class); }')]);

        $this->assertNull($index->relationOf('App\\Models\\Post', 'rel'));
    }

    #[Test]
    public function a_method_naming_two_targets_is_not_indexed(): void
    {
        // The runtime picks from state this cannot see; naming one would send a reader to a model the
        // method may never return.
        $index = $this->index([$this->model('Post', 'public function rel(bool $flag) { return $flag ? $this->hasMany(\\App\\Models\\Comment::class) : $this->hasMany(\\App\\Models\\Tag::class); }')]);

        $this->assertNull($index->relationOf('App\\Models\\Post', 'rel'));
    }

    #[Test]
    public function the_same_target_named_twice_in_one_method_is_still_indexed(): void
    {
        $index = $this->index([$this->model('Post', 'public function rel(bool $flag) { return $flag ? $this->hasMany(\\App\\Models\\Comment::class) : $this->hasMany(\\App\\Models\\Comment::class)->limit(1); }')]);

        $this->assertSame('App\\Models\\Comment', $index->relationOf('App\\Models\\Post', 'rel')['related'] ?? null);
    }

    #[Test]
    public function a_relation_to_a_vendor_model_is_not_indexed(): void
    {
        $index = $this->index([$this->model('Post', 'public function users() { return $this->hasMany(\\Illuminate\\Foundation\\Auth\\User::class); }')]);

        $this->assertNull($index->relationOf('App\\Models\\Post', 'users'));
    }

    #[Test]
    public function a_relationship_call_on_another_receiver_is_not_indexed(): void
    {
        $index = $this->index([$this->model('Post', 'public function rel(\\App\\Models\\Tag $tag) { return $tag->hasMany(\\App\\Models\\Comment::class); }')]);

        $this->assertNull($index->relationOf('App\\Models\\Post', 'rel'));
    }

    #[Test]
    public function the_pivot_class_of_a_relation_is_indexed_and_linked(): void
    {
        $index = $this->index([$this->model('Post', 'public function tags() { return $this->belongsToMany(\\App\Models\Tag::class)->withTimestamps()->using(\\App\Models\Tagging::class); }')]);

        $this->assertSame('App\\Models\\Tagging', $index->relationOf('App\\Models\\Post', 'tags')['pivot'] ?? null);
        $this->assertSame(['App\\Models\\Tag', 'App\\Models\\Tagging'], array_column($index->modelEdges(), 'target'));
    }

    #[Test]
    public function an_inherited_relation_resolves_to_the_declaring_ancestor(): void
    {
        $base = $this->model('BaseModel', 'public function comments() { return $this->hasMany(\\App\\Models\\Comment::class); }');
        $subclass = <<<'PHP'
            <?php
            namespace App\Models;
            final class Post extends BaseModel {}
            PHP;

        $relation = $this->index([$base, $subclass])->relationOf('App\\Models\\Post', 'comments');

        $this->assertNotNull($relation);
        $this->assertSame('App\\Models\\BaseModel', $relation['owner']);
        $this->assertSame('App\\Models\\Comment', $relation['related']);
    }

    #[Test]
    public function a_trait_relation_is_copied_into_the_using_class(): void
    {
        // A trait method is copied into the using class, not dispatched — the rule the hierarchy and
        // constant lanes both follow — so the owner is the model, never the trait.
        $relation = $this->index([$this->commentableTrait(), $this->usingModel('Post')])->relationOf('App\\Models\\Post', 'comments');

        $this->assertNotNull($relation);
        $this->assertSame('App\\Models\\Post', $relation['owner']);
        $this->assertSame('App\\Models\\Comment', $relation['related']);
    }

    #[Test]
    public function a_trait_used_by_two_models_resolves_for_each(): void
    {
        $index = $this->index([$this->commentableTrait(), $this->usingModel('Post'), $this->usingModel('Video')]);
        $post = $index->relationOf('App\\Models\\Post', 'comments');
        $video = $index->relationOf('App\\Models\\Video', 'comments');

        $this->assertNotNull($post);
        $this->assertNotNull($video);
        $this->assertSame('App\\Models\\Post', $post['owner']);
        $this->assertSame('App\\Models\\Video', $video['owner']);
    }

    #[Test]
    public function a_class_declaring_the_relation_itself_wins_over_the_trait(): void
    {
        $model = <<<'PHP'
            <?php
            namespace App\Models;
            final class Post
            {
                use \App\Models\Concerns\Commentable;

                public function comments() { return $this->hasMany(\App\Models\Note::class); }
            }
            PHP;

        $this->assertSame(
            'App\\Models\\Note',
            $this->index([$this->commentableTrait(), $model])->relationOf('App\\Models\\Post', 'comments')['related'] ?? null,
        );
    }

    /** @return Iterator<string, array{0: string, 1: array{0: string, 1: bool}|null}> the body of the class, and the model and the kind of its relation `rel` */
    public static function narrowedRelations(): Iterator
    {
        $type = '\\Illuminate\\Database\\Eloquent\\Relations\\';
        $members = 'public function members() { return $this->hasMany(\\App\\Models\\User::class); } public function guests() { return $this->hasMany(\\App\\Models\\Guest::class); }';

        yield 'more conditions' => ["{$members} public function rel(): {$type}HasMany { return \$this->members()->where('a', 1)->latest(); }", ['App\\Models\\User', true]];
        yield 'a closure in the chain' => ["{$members} public function rel(): {$type}HasMany { return \$this->members()->where(function (\$q) { return \$q->where('a', 1); }); }", ['App\\Models\\User', true]];
        yield 'one of many' => ["{$members} public function rel(): {$type}HasOne { return \$this->members()->one()->latestOfMany(); }", ['App\\Models\\User', false]];
        yield 'the same relation twice' => ["{$members} public function rel(): {$type}HasMany { if (\$this->a) { return \$this->members()->where('a', 1); } return \$this->members(); }", ['App\\Models\\User', true]];
        yield 'one of two relations' => ["{$members} public function rel(): {$type}HasMany { if (\$this->a) { return \$this->members()->where('a', 1); } return \$this->guests(); }", null];
        yield 'a relation of a loaded model' => ["{$members} public function rel(): {$type}HasMany { return \$this->members()->firstOrFail()->posts(); }", null];
        yield 'no declared type' => ["{$members} public function rel() { return \$this->members()->first(); }", null];
        yield 'a scope with the name of a model call' => ["{$members} public function rel(): {$type}HasMany { return \$this->members()->createdAfter(1); }", ['App\\Models\\User', true]];
        yield 'a model of its own class' => ['public function rel(): self { return $this->belongsTo(self::class)->firstOrFail(); }', null];
        yield 'an untyped model of its own class' => ['public function rel() { return $this->belongsTo(static::class)->first(); }', null];
        yield 'an untyped relation to its own class' => ['public function rel() { return $this->belongsTo(self::class)->withDefault(); }', ['App\\Models\\Post', false]];
        yield 'itself or another model' => ['public function rel() { return $this->a ? $this->hasMany(self::class) : $this->hasMany(\\App\\Models\\User::class); }', ['App\\Models\\User', true]];
    }

    /** @param  array{0: string, 1: bool}|null  $expected */
    #[DataProvider('narrowedRelations')]
    #[Test]
    public function a_relation_that_narrows_another_one_has_its_model(string $body, ?array $expected): void
    {
        $relation = $this->index([$this->model('Post', $body)])->relationOf('App\\Models\\Post', 'rel');

        $this->assertSame($expected, $relation === null ? null : [$relation['related'], $relation['toMany']]);
    }

    #[Test]
    public function a_static_relation_of_a_parent_gives_the_class_it_is_asked_for(): void
    {
        $base = $this->model('Node', 'public function parent() { return $this->belongsTo(static::class); } public function root(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->parent()->whereNull("a"); } public function first() { return $this->belongsTo(self::class); }');
        $index = $this->index([$base, "<?php\nnamespace App\\Models;\nclass Page extends Node {}\n"]);

        $this->assertSame(['App\\Models\\Page', 'App\\Models\\Page', 'App\\Models\\Node'], array_map(static fn (string $method): ?string => $index->relationOf('App\\Models\\Page', $method)['related'] ?? null, ['parent', 'root', 'first']));
        $this->assertSame(['owner' => 'App\\Models\\Node', 'method' => 'parent', 'related' => 'App\\Models\\Node', 'toMany' => false], $index->relationOf('App\\Models\\Node', 'parent'));
    }

    #[Test]
    public function a_narrowed_relation_follows_the_class_that_replaces_the_other_one(): void
    {
        $type = '\\Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany';
        $club = $this->model('Club', "public function members() { return \$this->belongsToMany(User::class); } public function admins(): {$type} { return \$this->members()->where('a', 1); }");
        $index = $this->index([
            $club,
            "<?php\nnamespace App\\Models;\nclass VipClub extends Club { public function members() { return \$this->belongsToMany(Vip::class); } }\n",
            "<?php\nnamespace App\\Models;\ntrait HasAdmins { public function admins() { return \$this->belongsToMany(Guest::class); } }\n",
            "<?php\nnamespace App\\Models;\nclass OwnClub { use HasAdmins; public function members() { return \$this->belongsToMany(User::class); } public function admins(): {$type} { return \$this->members()->where('a', 1); } }\n",
        ]);

        $this->assertSame(['App\\Models\\User', 'App\\Models\\Vip', 'App\\Models\\User'], array_map(static fn (string $class): ?string => $index->relationOf("App\\Models\\{$class}", 'admins')['related'] ?? null, ['Club', 'VipClub', 'OwnClub']));
    }

    #[Test]
    public function a_narrowed_relation_can_name_its_own_pivot(): void
    {
        $index = $this->index([$this->model('Post', 'public function tags() { return $this->belongsToMany(Tag::class)->using(Tagging::class); } public function pins(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany { return $this->tags()->using(Pin::class); }')]);

        $this->assertSame('App\\Models\\Pin', $index->relationOf('App\\Models\\Post', 'pins')['pivot'] ?? null);
        $this->assertContains(['source' => 'App\\Models\\Post::pins', 'target' => 'App\\Models\\Pin', 'type' => 'relation-to-model'], $index->modelEdges());
    }

    #[Test]
    public function a_model_outside_app_models_is_indexed_too(): void
    {
        // The scan is shape-based: the `$this->hasMany(...)` call is the signal, not the directory.
        $domain = <<<'PHP'
            <?php
            namespace App\Domain\Billing;
            final class Invoice
            {
                public function lines() { return $this->hasMany(\App\Domain\Billing\InvoiceLine::class); }
            }
            PHP;

        $this->assertSame(
            'App\\Domain\\Billing\\InvoiceLine',
            $this->index([$domain])->relationOf('App\\Domain\\Billing\\Invoice', 'lines')['related'] ?? null,
        );
    }

    #[Test]
    public function a_method_that_declares_no_relation_resolves_to_nothing(): void
    {
        $index = $this->index([$this->model('Post', 'public function title() { return "x"; }')]);

        $this->assertNull($index->relationOf('App\\Models\\Post', 'title'));
        $this->assertNull($index->relationOf('App\\Models\\Unknown', 'comments'));
    }

    #[Test]
    public function each_relation_gets_an_edge_to_the_model_it_returns(): void
    {
        $index = $this->index([$this->model('Post', 'public function comments() { return $this->hasMany(\\App\\Models\\Comment::class); }')]);

        $this->assertSame(
            [['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model']],
            $index->modelEdges(),
        );
    }

    #[Test]
    public function a_trait_relation_edges_from_the_using_class_and_from_the_trait(): void
    {
        // Both are real code a change to `Comment` affects: the copy that runs on `Post`, and the
        // declaration in the trait — which richter already nodes, so that a change to the trait's own
        // method is placeable rather than unresolvable.
        $edges = $this->index([$this->commentableTrait(), $this->usingModel('Post')])->modelEdges();

        $this->assertContains(
            ['source' => 'App\\Models\\Post::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model'],
            $edges,
        );
        $this->assertContains(
            ['source' => 'App\\Models\\Concerns\\Commentable::comments', 'target' => 'App\\Models\\Comment', 'type' => 'relation-to-model'],
            $edges,
        );
    }

    #[Test]
    public function a_class_with_no_readable_relation_contributes_no_edge(): void
    {
        $index = $this->index([$this->model('Post', 'public function commentable() { return $this->morphTo(); }')]);

        $this->assertSame([], $index->modelEdges());
    }

    private function commentableTrait(): string
    {
        return <<<'PHP'
            <?php
            namespace App\Models\Concerns;
            trait Commentable
            {
                public function comments() { return $this->hasMany(\App\Models\Comment::class); }
            }
            PHP;
    }

    private function usingModel(string $name): string
    {
        return <<<PHP
            <?php
            namespace App\\Models;
            final class {$name}
            {
                use \\App\\Models\\Concerns\\Commentable;
            }
            PHP;
    }

    private function model(string $name, string $body): string
    {
        return <<<PHP
            <?php
            namespace App\\Models;
            class {$name}
            {
                {$body}
            }
            PHP;
    }

    /** @param  list<string>  $sources */
    private function index(array $sources): RelationIndex
    {
        $index = new RelationIndex();

        foreach ($sources as $source) {
            $ast = AppFiles::parseResolved($source);
            $this->assertNotNull($ast);
            $index->collect(array_values(new NodeFinder()->findInstanceOf($ast, ClassLike::class)));
        }

        return $index;
    }
}
