<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Model;

use Larmias\Database\Model;
use Larmias\Database\Model\Pivot;
use Larmias\Database\Model\Relations\BelongsTo;
use Larmias\Database\Model\Relations\HasMany;
use Larmias\Database\Model\Relations\HasManyThrough;
use Larmias\Database\Model\Relations\HasOneThrough;
use Larmias\Database\Model\Relations\MorphMany;
use Larmias\Database\Model\Relations\MorphOne;
use Larmias\Database\Model\Relations\MorphTo;
use Larmias\Database\Model\Relations\MorphToMany;
use LarmiasTest\Database\TestCase;
use RuntimeException;

class RelCountryModel extends Model
{
    protected ?string $table = 't_rel_country';

    public function relatedCountries(): HasManyThrough
    {
        return $this->hasManyThrough(self::class, RelUserModel::class, 'country_id', 'id', 'id', 'country_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(RelUserModel::class, 'country_id', 'id');
    }

    public function posts(): HasManyThrough
    {
        return $this->hasManyThrough(RelPostModel::class, RelUserModel::class, 'country_id', 'user_id', 'id', 'id');
    }

    public function firstPost(): HasOneThrough
    {
        return $this->hasOneThrough(RelPostModel::class, RelUserModel::class, 'country_id', 'user_id', 'id', 'id');
    }
}

class RelUserModel extends Model
{
    protected ?string $table = 't_rel_user';

    public function posts(): HasMany
    {
        return $this->hasMany(RelPostModel::class, 'user_id', 'id');
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(RelCommentModel::class, 'commentable');
    }

    public function profile(): MorphOne
    {
        return $this->morphOne(RelCommentModel::class, 'commentable');
    }
}

class RelPostModel extends Model
{
    protected ?string $table = 't_rel_post';

    public function user(): BelongsTo
    {
        return $this->belongsTo(RelUserModel::class, 'user_id', 'id');
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(RelCommentModel::class, 'commentable');
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(RelTagModel::class, 'taggable', RelTaggableModel::class, 'taggable_id', 'tag_id');
    }
}

class RelCommentModel extends Model
{
    protected ?string $table = 't_rel_comment';
    protected bool $autoWriteTimestamp = false;

    public function commentable(): MorphTo
    {
        return $this->morphTo('commentable');
    }
}

class RelTagModel extends Model
{
    protected ?string $table = 't_rel_tag';

    public function posts(): MorphToMany
    {
        return $this->morphedByMany(RelPostModel::class, 'taggable', RelTaggableModel::class, 'tag_id', 'taggable_id');
    }
}

class RelTaggableModel extends Pivot
{
    protected ?string $table = 't_rel_taggable';
}

class RelationExtendTest extends TestCase
{
    /**
     * @var string[]
     */
    protected array $tables = [
        't_rel_country',
        't_rel_user',
        't_rel_post',
        't_rel_comment',
        't_rel_tag',
        't_rel_taggable',
    ];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $query = $this->newQuery();
        foreach ($this->tables as $table) {
            $query->execute('DROP TABLE IF EXISTS ' . $table);
        }

        $query->execute('CREATE TABLE `t_rel_country` (`id` int unsigned NOT NULL AUTO_INCREMENT, `name` varchar(50) NOT NULL DEFAULT \'\', PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $query->execute('CREATE TABLE `t_rel_user` (`id` int unsigned NOT NULL AUTO_INCREMENT, `country_id` int unsigned NOT NULL DEFAULT 0, `name` varchar(50) NOT NULL DEFAULT \'\', PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $query->execute('CREATE TABLE `t_rel_post` (`id` int unsigned NOT NULL AUTO_INCREMENT, `user_id` int unsigned NOT NULL DEFAULT 0, `title` varchar(50) NOT NULL DEFAULT \'\', PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $query->execute('CREATE TABLE `t_rel_comment` (`id` int unsigned NOT NULL AUTO_INCREMENT, `commentable_type` varchar(100) NOT NULL DEFAULT \'\', `commentable_id` int unsigned NOT NULL DEFAULT 0, `content` varchar(50) NOT NULL DEFAULT \'\', PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $query->execute('CREATE TABLE `t_rel_tag` (`id` int unsigned NOT NULL AUTO_INCREMENT, `name` varchar(50) NOT NULL DEFAULT \'\', PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $query->execute('CREATE TABLE `t_rel_taggable` (`id` int unsigned NOT NULL AUTO_INCREMENT, `tag_id` int unsigned NOT NULL DEFAULT 0, `taggable_type` varchar(100) NOT NULL DEFAULT \'\', `taggable_id` int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $query->table('t_rel_country')->insertAll([['name' => 'CN'], ['name' => 'US']]);
        $query->table('t_rel_user')->insertAll([
            ['country_id' => 1, 'name' => 'u1'],
            ['country_id' => 1, 'name' => 'u2'],
            ['country_id' => 2, 'name' => 'u3'],
        ]);
        $query->table('t_rel_post')->insertAll([
            ['user_id' => 1, 'title' => 'p1'],
            ['user_id' => 1, 'title' => 'p2'],
            ['user_id' => 2, 'title' => 'p3'],
            ['user_id' => 3, 'title' => 'p4'],
        ]);
        $query->table('t_rel_comment')->insertAll([
            ['commentable_type' => RelPostModel::class, 'commentable_id' => 1, 'content' => 'c1'],
            ['commentable_type' => RelPostModel::class, 'commentable_id' => 1, 'content' => 'c2'],
            ['commentable_type' => RelUserModel::class, 'commentable_id' => 1, 'content' => 'c3'],
        ]);
        $query->table('t_rel_tag')->insertAll([['name' => 'tag1'], ['name' => 'tag2']]);
        $query->table('t_rel_taggable')->insertAll([
            ['tag_id' => 1, 'taggable_type' => RelPostModel::class, 'taggable_id' => 1],
            ['tag_id' => 2, 'taggable_type' => RelPostModel::class, 'taggable_id' => 1],
            ['tag_id' => 1, 'taggable_type' => RelPostModel::class, 'taggable_id' => 2],
        ]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        try {
            $query = $this->newQuery();
            foreach ($this->tables as $table) {
                $query->execute('DROP TABLE IF EXISTS ' . $table);
            }
        } catch (\Throwable) {
        }

        RelPostModel::morphMap([], false);

        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testHasManyThrough(): void
    {
        $country = RelCountryModel::find(1);

        $this->assertSame(3, $country->posts()->count());
        $this->assertSame(['p1', 'p2', 'p3'], $country->posts->pluck('title')->toArray());
        $this->assertSame(1, RelCountryModel::find(2)->posts()->count());
    }

    /**
     * @return void
     */
    public function testEmptyParentCannotReadOrModifyAnotherParentsRows(): void
    {
        $relation = (new RelUserModel())->posts()->orWhere('id', 1);
        self::assertSame(0, $relation->count());
        self::assertSame(0, $relation->delete());
        self::assertSame(4, RelPostModel::query()->count());
        self::assertSame(4, RelPostModel::has('comments', '>=', 0)->count());
    }

    public function testThroughRelationUsesAliasForTheOuterTable(): void
    {
        self::assertSame(2, RelCountryModel::has('relatedCountries')->count());
    }

    public function testGroupedCountKeepsFilterBindings(): void
    {
        self::assertSame(2, RelPostModel::where('id', '<', 4)->groupBy('user_id')->count());
    }

    public function testLazyCursorAdvancesAcrossOrBranches(): void
    {
        $ids = [];
        foreach (RelPostModel::where('id', 1)->orWhere('id', 3)->lazy(1) as $post) {
            $ids[] = $post->id;
            self::assertLessThanOrEqual(2, count($ids));
        }
        self::assertSame([1, 3], $ids);

        $this->expectException(\Larmias\Database\Exceptions\QueryException::class);
        RelPostModel::field('title')->lazy(1)->current();
    }

    public function testNestedBranchesAndLoadMissing(): void
    {
        $country = RelCountryModel::find(1);
        $users = $country->users;
        self::assertTrue($country->isRelationLoaded('users'));
        $country->loadMissing('users.posts.user', ['users.posts.comments' => fn($q) => $q->where('content', 'c1')]);
        self::assertSame($users, $country->users);
        $post = $users->first()->posts->first();
        self::assertTrue($post->isRelationLoaded('user'));
        self::assertSame(['c1'], $post->comments->pluck('content')->toArray());
    }

    public function testMorphWritesIncludeTypeAlias(): void
    {
        RelPostModel::morphMap(['post' => RelPostModel::class, 'user' => RelUserModel::class]);
        $post = RelPostModel::find(1);
        $post->comments()->saveMany([['content' => 'alias']]);
        self::assertSame('post', $post->comments()->first()->commentable_type);
        $user = RelUserModel::find(1);
        $user->profile()->create(['content' => 'profile']);
        self::assertSame('user', $user->profile->commentable_type);
    }

    public function testHasOneThrough(): void
    {
        $country = RelCountryModel::find(1);

        $this->assertNotNull($country->firstPost);
        $this->assertSame('p1', $country->firstPost->title);
    }

    /**
     * @return void
     */
    public function testHasManyThroughEagerLoading(): void
    {
        $list = RelCountryModel::with('posts')->orderBy('id')->get();

        $this->assertSame(3, $list[0]->posts->count());
        $this->assertSame(1, $list[1]->posts->count());
    }

    /**
     * @return void
     */
    public function testHasManyThroughExistence(): void
    {
        $this->assertSame(2, RelCountryModel::has('posts')->count());
        $this->assertSame(1, RelCountryModel::has('posts', '>=', 3)->count());
        $this->assertSame(0, RelCountryModel::has('posts', '>=', 4)->count());
    }

    /**
     * @return void
     */
    public function testMorphMany(): void
    {
        $post = RelPostModel::find(1);

        $this->assertSame(2, $post->comments()->count());
        $this->assertSame(['c1', 'c2'], $post->comments->pluck('content')->toArray());
        $this->assertSame(0, RelPostModel::find(2)->comments()->count());
    }

    /**
     * @return void
     */
    public function testMorphOne(): void
    {
        $user = RelUserModel::find(1);

        $this->assertNotNull($user->profile);
        $this->assertSame('c3', $user->profile->content);
    }

    /**
     * @return void
     */
    public function testMorphTo(): void
    {
        $comment = RelCommentModel::find(1);
        $this->assertInstanceOf(RelPostModel::class, $comment->commentable);
        $this->assertSame(1, $comment->commentable->id);

        $comment = RelCommentModel::find(3);
        $this->assertInstanceOf(RelUserModel::class, $comment->commentable);
        $this->assertSame(1, $comment->commentable->id);
    }

    /**
     * @return void
     */
    public function testMorphToMany(): void
    {
        $post = RelPostModel::find(1);

        $this->assertSame(2, $post->tags()->count());
        $this->assertSame(['tag1', 'tag2'], $post->tags->pluck('name')->toArray());
        $this->assertSame(1, RelPostModel::find(2)->tags()->count());
    }

    /**
     * @return void
     */
    public function testMorphedByMany(): void
    {
        $tag = RelTagModel::find(1);

        $this->assertSame(2, $tag->posts()->count());
        $this->assertSame([1, 2], $tag->posts->pluck('id')->toArray());
        $this->assertSame(1, RelTagModel::find(2)->posts()->count());
    }

    /**
     * @return void
     */
    public function testMorphEagerLoading(): void
    {
        $posts = RelPostModel::with('comments')->orderBy('id')->get();

        $this->assertSame(2, $posts[0]->comments->count());
        $this->assertSame(0, $posts[1]->comments->count());
    }

    /**
     * @return void
     */
    public function testMorphMap(): void
    {
        $this->assertSame(RelPostModel::class, RelPostModel::make()->getMorphClass());
        $this->assertSame(RelPostModel::class, RelPostModel::resolveMorphClass(RelPostModel::class));

        RelPostModel::morphMap(['post' => RelPostModel::class]);

        $this->assertSame('post', RelPostModel::make()->getMorphClass());
        $this->assertSame(RelPostModel::class, RelPostModel::resolveMorphClass('post'));
        $this->assertSame('post', RelPostModel::getMorphAliasFor(RelPostModel::class));

        RelPostModel::morphMap([], false);
        $this->assertSame([], RelPostModel::morphMap());
    }

    /**
     * @return void
     */
    public function testResolveMorphClassNotFound(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('morph class not found: not_exists');

        RelPostModel::resolveMorphClass('not_exists');
    }

    /**
     * 末层关联与外层同表时需要使用别名
     * @return void
     */
    public function testNestedWithCountWithSelfReference(): void
    {
        $this->assertSame(2, RelUserModel::withCount('posts.user.posts')->where('id', 1)->first()->posts_count);
        $this->assertSame(1, RelUserModel::withCount('posts.user.posts')->where('id', 2)->first()->posts_count);
        $this->assertSame(1, RelUserModel::withCount('posts.user.posts')->where('id', 3)->first()->posts_count);
    }

    /**
     * @return void
     */
    public function testNestedWithCount(): void
    {
        $this->assertSame(3, RelCountryModel::withCount('users.posts')->where('id', 1)->first()->posts_count);
        $this->assertSame(1, RelCountryModel::withCount('users.posts')->where('id', 2)->first()->posts_count);
    }

    /**
     * @return void
     */
    public function testNestedHasWithSelfReference(): void
    {
        $this->assertTrue(RelUserModel::has('posts.user')->where('id', 1)->exists());
        $this->assertFalse(RelUserModel::has('posts.user', '>=', 5)->where('id', 1)->exists());
    }
}
