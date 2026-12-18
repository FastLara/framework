<?php

namespace Illuminate\Tests\Database;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Eloquent\Model as Eloquent;
use PHPUnit\Framework\TestCase;
use WeakReference;

class DatabaseEloquentBelongsToManyEachByIdTest extends TestCase
{
    protected function setUp(): void
    {
        $db = new DB;

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $db->bootEloquent();
        $db->setAsGlobal();

        $this->createSchema();
    }

    /**
     * Setup the database schema.
     *
     * @return void
     */
    public function createSchema()
    {
        $this->schema()->create('users', function ($table): void {
            $table->increments('id');
            $table->string('email')->unique();
        });

        $this->schema()->create('articles', function ($table): void {
            $table->increments('id');
            $table->string('title');
        });

        $this->schema()->create('article_user', function ($table): void {
            $table->increments('id');
            $table->integer('article_id')->unsigned();
            $table->foreign('article_id')->references('id')->on('articles');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('id')->on('users');
        });
    }

    public function testPivotProjectionFollowsCurrentColumnsAndParent()
    {
        $this->seedData();
        $user = BelongsToManyEachByIdTestTestUser::query()->first();
        $relation = $user->articles()->withPivot('id', 'id');
        $this->assertSame('articles', $relation->getRelationName());
        $this->assertNotNull($relation->first()->pivot->id);
        $this->assertNotNull($user->articles()->withPivot('id', 'id')->first()->pivot->id);
        $this->assertArrayNotHasKey('id', $user->articles()->first()->pivot->getAttributes());
        $this->assertNull((new BelongsToManyEachByIdTestTestUser(['id' => 99]))->articles()->first());
    }

    public function testRelationBatchesLoadOnlyMissingSiblingsFromTheSameQueryOnFirstAccess()
    {
        $this->seedData();
        $class = BelongsToManyEachByIdTestTestUser::class;
        $class::create(['id' => 2, 'email' => 'second@example.com']);
        $class::create(['id' => 3, 'email' => 'third@example.com']);
        $plain = $class::all();
        $plain[0]->articles;
        $this->assertFalse($plain[1]->relationLoaded('articles'));

        $connection = new \Illuminate\Database\SQLiteConnection($this->connection()->getPdo(), config: [
            'relation_batches' => [$class => ['articles']],
        ]);
        $resolver = Eloquent::getConnectionResolver();
        Eloquent::setConnectionResolver(new \Illuminate\Database\ConnectionResolver(['default' => $connection]));
        Eloquent::getConnectionResolver()->setDefaultConnection('default');

        try {
            $users = $class::orderBy('id')->get();
            $other = $class::all();
            $users[2]->setRelation('articles', null);
            $connection->enableQueryLog();

            $this->assertFalse($users[0]->relationLoaded('articles'));
            $this->assertCount(3, $users[0]->articles);
            $this->assertTrue($users[1]->relationLoaded('articles'));
            $this->assertCount(0, $users[1]->articles);
            $this->assertNull($users[2]->articles);
            $this->assertFalse($other[0]->relationLoaded('articles'));
            $this->assertCount(1, $connection->getQueryLog());

            $first = $other[0];
            $sibling = WeakReference::create($other[1]);
            unset($other);
            $this->assertNull($sibling->get());
            $this->assertCount(3, $first->articles);
        } finally {
            Eloquent::setConnectionResolver($resolver);
        }
    }

    public function testBelongsToEachById(): void
    {
        $this->seedData();

        $user = BelongsToManyEachByIdTestTestUser::query()->first();
        $i = 0;

        $user->articles()->eachById(function (BelongsToManyEachByIdTestTestArticle $model) use (&$i): void {
            $i++;
            $this->assertEquals($i, $model->id);
        });

        $this->assertSame(3, $i);
    }

    /**
     * Tear down the database schema.
     */
    protected function tearDown(): void
    {
        $this->schema()->drop('users');
        $this->schema()->drop('articles');
        $this->schema()->drop('article_user');
    }

    /**
     * Helpers...
     */
    protected function seedData(): void
    {
        $user = BelongsToManyEachByIdTestTestUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        BelongsToManyEachByIdTestTestArticle::query()->insert([
            ['id' => 1, 'title' => 'Another title'],
            ['id' => 2, 'title' => 'Another title'],
            ['id' => 3, 'title' => 'Another title'],
        ]);

        $user->articles()->sync([3, 1, 2]);
    }

    /**
     * Get a database connection instance.
     *
     * @return \Illuminate\Database\ConnectionInterface
     */
    protected function connection()
    {
        return Eloquent::getConnectionResolver()->connection();
    }

    /**
     * Get a schema builder instance.
     *
     * @return \Illuminate\Database\Schema\Builder
     */
    protected function schema()
    {
        return $this->connection()->getSchemaBuilder();
    }
}

class BelongsToManyEachByIdTestTestUser extends Eloquent
{
    protected $table = 'users';
    protected $fillable = ['id', 'email'];
    public $timestamps = false;

    public function articles()
    {
        return $this->belongsToMany(BelongsToManyEachByIdTestTestArticle::class, 'article_user', 'user_id', 'article_id');
    }
}

class BelongsToManyEachByIdTestTestArticle extends Eloquent
{
    protected $table = 'articles';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $fillable = ['id', 'title'];
}
