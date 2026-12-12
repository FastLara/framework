<?php

namespace Illuminate\Tests\Database;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Tests\Database\Concerns\RestoresConnectionResolver;
use PHPUnit\Framework\TestCase;

class DatabaseEloquentJoinedHydrationTest extends TestCase
{
    use RestoresConnectionResolver;

    public function testJoinedHydrationPreservesAttributesAndSharedRelationsWithOneQuery()
    {
        $connection = $this->useInMemoryConnection();
        $connection->statement('create table joined_posts (id integer primary key, title text, author_id integer)');
        $connection->statement('create table joined_authors (id integer, name text, title text)');
        $connection->table('joined_posts')->insert([
            ['id' => 1, 'title' => 'first', 'author_id' => 10],
            ['id' => 2, 'title' => 'second', 'author_id' => 10],
            ['id' => 3, 'title' => 'third', 'author_id' => null],
        ]);
        $connection->table('joined_authors')->insert(['id' => 10, 'name' => 'author', 'title' => 'related']);

        $previous = Container::getInstance();
        $dispatcher = Model::getEventDispatcher();
        $container = new Container;
        $config = new Repository(['database' => ['eloquent_hydration' => 'object']]);
        $container->instance('config', $config);
        Container::setInstance($container);
        Model::unsetEventDispatcher();

        try {
            $connection->enableQueryLog();
            $query = JoinedHydrationPost::with('author')->orderBy('id');
            $expected = $query->get();
            $this->assertCount(2, $connection->getQueryLog());

            $connection->flushQueryLog();
            $config->set('database.eloquent_hydration', 'scalar');
            $query->get();
            $this->assertCount(2, $connection->getQueryLog());

            $connection->flushQueryLog();
            $actual = JoinedHydrationPost::with('author')->orderBy('id')->get();

            $this->assertCount(1, $connection->getQueryLog());
            $this->assertSame($expected->toJson(), $actual->toJson());
            $this->assertSame($actual[0]->author, $actual[1]->author);
            $this->assertNull($actual[2]->author);
            $this->assertFalse($actual[0]->isDirty());
            $this->assertFalse($actual[0]->author->isDirty());
            $this->assertSame($expected[0]->author->getRawOriginal(), $actual[0]->author->getRawOriginal());

            $connection->flushQueryLog();
            $page = JoinedHydrationPost::with(['author'])->orderBy('id')->paginate(1, ['*'], 'page', 2);
            $this->assertSame([2], $page->getCollection()->modelKeys());
            $this->assertSame(3, $page->total());
            $this->assertCount(1, $connection->getQueryLog());
            $this->assertArrayNotHasKey('__lf_page_total', $page->items()[0]->getAttributes());
            $this->assertArrayNotHasKey('__lf_page_total', $page->items()[0]->author->getAttributes());

            $connection->flushQueryLog();
            $empty = JoinedHydrationPost::with('author')->orderBy('id')->paginate(1, ['*'], 'page', 8);
            $this->assertSame(3, $empty->total());
            $this->assertSame([], $empty->items());

            $connection->table('joined_authors')->insert(['id' => 11, 'name' => 'second author', 'title' => 'related']);
            $connection->table('joined_posts')->where('id', 3)->update(['author_id' => 11]);
            $config->set('database.eloquent_hydration', 'object');
            $expected = JoinedHydrationPost::with('author')->orderBy('id')->get();
            $config->set('database.eloquent_hydration', 'scalar');
            $connection->flushQueryLog();
            $actual = JoinedHydrationPost::with('author')->orderBy('id')->get();
            $this->assertCount(1, $connection->getQueryLog());
            $this->assertSame($expected->toJson(), $actual->toJson());
            $this->assertSame($actual[0]->author, $actual[1]->author);
            $this->assertNotSame($actual[0]->author, $actual[2]->author);
            $this->assertSame($expected[2]->author->getRawOriginal(), $actual[2]->author->getRawOriginal());

            $connection->flushQueryLog();
            $query->where('id', 1)->get();
            $this->assertCount(2, $connection->getQueryLog());

            $connection->flushQueryLog();
            JoinedHydrationPost::with(['author' => fn ($query) => $query->where('name', 'author')])
                ->orderBy('id')->get();
            $this->assertCount(2, $connection->getQueryLog());

            // A model key need not be backed by a unique database index.
            $connection->table('joined_authors')->insert(['id' => 10, 'name' => 'duplicate', 'title' => 'related']);
            $connection->flushQueryLog();
            $actual = JoinedHydrationPost::with('author')->orderBy('id')->limit(1)->get();
            $this->assertCount(1, $actual);
            $this->assertCount(3, $connection->getQueryLog());

            $connection->flushQueryLog();
            JoinedHydrationCustomPost::with('author')->orderBy('id')->get();
            JoinedHydrationCustomPost::with('author')->orderBy('id')->get();
            $this->assertCount(4, $connection->getQueryLog());
            $this->assertSame(2, JoinedHydrationCustomPost::$relationCalls);

            $config->set('database.eloquent_hydration', 'object');
            $connection->flushQueryLog();
            JoinedHydrationPost::with('author')->orderBy('id')->get();
            $this->assertCount(2, $connection->getQueryLog());
        } finally {
            Container::setInstance($previous);
            $dispatcher ? Model::setEventDispatcher($dispatcher) : Model::unsetEventDispatcher();
        }
    }

    public function testJoinedHydrationSupportsHasFactoryAndScalarCastsAndFallsBackOnStringKeyCast()
    {
        $connection = $this->useInMemoryConnection();
        $connection->statement('create table joined_cast_posts (id integer primary key, title text, is_published integer, author_id integer)');
        $connection->statement('create table joined_cast_authors (id integer, name text, is_verified integer)');
        $connection->table('joined_cast_posts')->insert([
            ['id' => 1, 'title' => 'first', 'is_published' => 1, 'author_id' => 10],
            ['id' => 2, 'title' => 'second', 'is_published' => 0, 'author_id' => 10],
            ['id' => 3, 'title' => 'third', 'is_published' => 1, 'author_id' => null],
        ]);
        $connection->table('joined_cast_authors')->insert([
            ['id' => 10, 'name' => 'Ada', 'is_verified' => 1],
        ]);

        $previous = Container::getInstance();
        $dispatcher = Model::getEventDispatcher();
        $container = new Container;
        $config = new Repository(['database' => ['eloquent_hydration' => 'object']]);
        $container->instance('config', $config);
        Container::setInstance($container);
        Model::unsetEventDispatcher();

        try {
            $connection->enableQueryLog();
            $expected = JoinedHydrationCastPost::with('author')->orderBy('id')->get();
            $this->assertCount(2, $connection->getQueryLog());

            $config->set('database.eloquent_hydration', 'scalar');
            $connection->flushQueryLog();
            // First query in scalar mode discovers the joinable relation; second query runs as a single joined query.
            JoinedHydrationCastPost::with('author')->orderBy('id')->get();
            $this->assertCount(2, $connection->getQueryLog());

            $connection->flushQueryLog();
            $actual = JoinedHydrationCastPost::with('author')->orderBy('id')->get();

            $this->assertCount(1, $connection->getQueryLog());
            $this->assertSame($expected->toJson(), $actual->toJson());
            $this->assertSame($actual[0]->author, $actual[1]->author);
            $this->assertTrue($actual[0]->is_published);
            $this->assertFalse($actual[1]->is_published);
            $this->assertTrue($actual[0]->author->is_verified);
            $this->assertNull($actual[2]->author);
            $this->assertFalse($actual[0]->isDirty());
            $this->assertFalse($actual[0]->author->isDirty());

            // Non-integer primary or foreign key casts must fall back to standard two-query loading.
            $connection->flushQueryLog();
            $stringKeyPosts = JoinedHydrationStringKeyPost::with('author')->orderBy('id')->get();
            $this->assertCount(2, $connection->getQueryLog());
            $this->assertSame('1', $stringKeyPosts[0]->id);
            $this->assertSame('Ada', $stringKeyPosts[0]->author->name);
        } finally {
            Container::setInstance($previous);
            $dispatcher ? Model::setEventDispatcher($dispatcher) : Model::unsetEventDispatcher();
        }
    }
}

class JoinedHydrationCastPost extends Model
{
    use HasFactory;

    protected $table = 'joined_cast_posts';

    public $timestamps = false;

    protected $casts = [
        'is_published' => 'bool',
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(JoinedHydrationCastAuthor::class);
    }
}

class JoinedHydrationCastAuthor extends Model
{
    use HasFactory;

    protected $table = 'joined_cast_authors';

    public $timestamps = false;

    protected $casts = [
        'is_verified' => 'bool',
    ];
}

class JoinedHydrationStringKeyPost extends Model
{
    use HasFactory;

    protected $table = 'joined_cast_posts';

    public $timestamps = false;

    protected $casts = [
        'id' => 'string',
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(JoinedHydrationCastAuthor::class);
    }
}

class JoinedHydrationPost extends Model
{
    protected $table = 'joined_posts';

    public $timestamps = false;

    public function author(): BelongsTo
    {
        return $this->belongsTo(JoinedHydrationAuthor::class);
    }
}

class JoinedHydrationAuthor extends Model
{
    protected $table = 'joined_authors';

    public $timestamps = false;
}

class JoinedHydrationCustomPost extends Model
{
    protected $table = 'joined_posts';

    public $timestamps = false;

    public static int $relationCalls = 0;

    public function author(): BelongsTo
    {
        static::$relationCalls++;

        return $this->belongsTo(JoinedHydrationAuthor::class);
    }
}
