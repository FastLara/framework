<?php

namespace Illuminate\Tests\Database;

use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use PDO;
use PHPUnit\Framework\TestCase;

use function in_array;

class DatabasePlainSelectCompilationTest extends TestCase
{
    public function testOrdinaryReadShapesAcrossStockGrammars()
    {
        foreach ([MySqlConnection::class, MariaDbConnection::class, PostgresConnection::class, SQLiteConnection::class] as $class) {
            $connection = new $class(null);
            $quote = in_array($class, [MySqlConnection::class, MariaDbConnection::class], true) ? '`' : '"';

            $query = $connection->table('users')->where('users.id', 1)
                ->whereNull('users.deleted_at')->orderByDesc('users.id')->limit(10)->offset(20);

            $this->assertSame(
                str_replace('"', $quote, 'select * from "users" where "users"."id" = ? and "users"."deleted_at" is null order by "users"."id" desc limit 10 offset 20'),
                $query->toSql()
            );
            $this->assertNull($query->columns);
            $this->assertSame([1], $query->getBindings());
        }
    }

    public function testReadsUseCurrentBindingsPrefixAndQueryShape()
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $connection->statement('create table users (id integer)');
        $connection->statement('insert into users values (1), (2)');

        $query = $connection->table('users')->where('id', 1);
        $this->assertSame(1, $query->first()->id);

        $query->setBindings([2], 'where');
        $this->assertSame(2, $query->first()->id);
        $this->assertSame(2, $connection->table('users')->count());
        $this->assertSame('select "users"."id" from "users"', $connection->table('users')->select('users.id')->toSql());

        $connection->setTablePrefix('tenant_');
        $this->assertSame('select * from "tenant_users" where "id" = ? limit 1', $query->toSql());

        $query->orWhere('id', 3);
        $this->assertSame('select * from "tenant_users" where "id" = ? or "id" = ? limit 1', $query->toSql());
        $this->assertSame([2, 3], $query->getBindings());
    }

    public function testCallbacksAndCustomGrammarKeepTheirNormalCompilationBehavior()
    {
        $connection = new SQLiteConnection(null);
        $query = $connection->table('users')->beforeQuery(fn ($query) => $query->where('id', 7));

        $this->assertSame('select * from "users" where "id" = ?', $query->toSql());
        $this->assertSame([7], $query->getBindings());

        $grammar = new class($connection) extends SQLiteGrammar
        {
            protected function compileColumns(Builder $query, $columns)
            {
                return 'select distinct '.$this->columnize($columns);
            }
        };
        $connection->setQueryGrammar($grammar);

        $this->assertSame('select distinct * from "users"', $connection->table('users')->toSql());
    }

    public function testIntegerInValuesAreCompiledFresh()
    {
        $connection = new SQLiteConnection(null);
        $first = $connection->table('users')->whereIntegerInRaw('id', [1, 2]);
        $second = $connection->table('users')->whereIntegerInRaw('id', [3, 4]);

        $this->assertSame('select * from "users" where "id" in (1, 2)', $first->toSql());
        $this->assertSame('select * from "users" where "id" in (3, 4)', $second->toSql());
        $this->assertSame([], $second->getBindings());
    }

    public function testEloquentScopesAndRetrievedEventsRunOnEveryRead()
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $connection->statement('create table users (id integer, tenant integer)');
        $connection->statement('insert into users values (1, 1), (2, 2)');
        $resolver = new ConnectionResolver(['default' => $connection]);
        $resolver->setDefaultConnection('default');
        $previousResolver = Model::getConnectionResolver();
        $previousDispatcher = Model::getEventDispatcher();
        Model::setConnectionResolver($resolver);
        Model::setEventDispatcher(new Dispatcher);

        try {
            $tenant = 1;
            $retrieved = [];
            PlainSelectCompilationModel::addGlobalScope('tenant', function ($query) use (&$tenant) {
                $query->where('tenant', $tenant);
            });
            PlainSelectCompilationModel::retrieved(function ($model) use (&$retrieved) {
                $retrieved[] = $model->id;
            });

            $this->assertSame(1, PlainSelectCompilationModel::first()->id);
            $tenant = 2;
            $this->assertSame(2, PlainSelectCompilationModel::first()->id);
            $this->assertSame([1, 2], $retrieved);
        } finally {
            $previousResolver === null ? Model::unsetConnectionResolver() : Model::setConnectionResolver($previousResolver);
            $previousDispatcher === null ? Model::unsetEventDispatcher() : Model::setEventDispatcher($previousDispatcher);
        }
    }
}

class PlainSelectCompilationModel extends Model
{
    protected $table = 'users';
}
