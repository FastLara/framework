<?php

namespace Illuminate\Tests\Routing;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Routing\SortedMiddleware;
use PHPUnit\Framework\TestCase;

class RoutingSortedMiddlewareTest extends TestCase
{
    public function testMiddlewareCanBeSortedByPriority(): void
    {
        $priority = [
            'First',
            'Second',
            'Third',
        ];

        $middleware = [
            'Something',
            'Something',
            'Something',
            'Something',
            'Second',
            'Otherthing',
            'First:api',
            'Third:foo',
            'First:foo,bar',
            'Third',
            'Second',
        ];

        $expected = [
            'Something',
            'First:api',
            'First:foo,bar',
            'Second',
            'Otherthing',
            'Third:foo',
            'Third',
        ];

        $this->assertEquals($expected, (new SortedMiddleware($priority, $middleware))->all());

        $this->assertSame([], (new SortedMiddleware(['First'], []))->all());
        $this->assertEquals(['First'], (new SortedMiddleware(['First'], ['First']))->all());
        $this->assertEquals(['First', 'Second'], (new SortedMiddleware(['First', 'Second'], ['Second', 'First']))->all());
    }

    public function testItDoesNotMoveNonStringValues(): void
    {
        $closure = function (): string {
            return 'foo';
        };

        $closure2 = function (): string {
            return 'bar';
        };

        $this->assertEquals([2, 1], (new SortedMiddleware([1, 2], [2, 1]))->all());
        $this->assertEquals(['Second', $closure], (new SortedMiddleware(['First', 'Second'], ['Second', $closure]))->all());
        $this->assertEquals(['a', 'b', $closure], (new SortedMiddleware(['a', 'b'], ['b', $closure, 'a']))->all());
        $this->assertEquals([$closure2, 'a', 'b', $closure, 'foo'], (new SortedMiddleware(['a', 'b'], [$closure2, 'b', $closure, 'a', 'foo']))->all());
        $this->assertEquals([$closure, 'a', 'b', $closure2, 'foo'], (new SortedMiddleware(['a', 'b'], [$closure, 'b', $closure2, 'foo', 'a']))->all());
        $this->assertEquals(['a', $closure, 'b', $closure2, 'foo'], (new SortedMiddleware(['a', 'b'], ['a', $closure, 'b', $closure2, 'foo']))->all());
        $this->assertEquals([$closure, $closure2, 'foo', 'a'], (new SortedMiddleware(['a', 'b'], [$closure, $closure2, 'foo', 'a']))->all());
    }

    public function testItSortsUsingParentsAndContracts(): void
    {
        $priority = [
            FirstContractStub::class,
            SecondStub::class,
            'Third',
        ];

        $middleware = [
            'Something',
            'Something',
            'Something',
            'Something',
            SecondChildStub::class,
            'Otherthing',
            FirstStub::class.':api',
            'Third:foo',
            FirstStub::class.':foo,bar',
            'Third',
            SecondChildStub::class,
        ];

        $expected = [
            'Something',
            FirstStub::class.':api',
            FirstStub::class.':foo,bar',
            SecondChildStub::class,
            'Otherthing',
            'Third:foo',
            'Third',
        ];

        $this->assertEquals($expected, (new SortedMiddleware($priority, $middleware))->all());
    }

    public function testCachedPriorityOrderReflectsCurrentAliasesGroupsPrioritiesAndExclusions()
    {
        $router = new Router(new Dispatcher, new Container);
        $router->aliasMiddleware('first', FirstStub::class);
        $router->aliasMiddleware('second', SecondChildStub::class);
        $router->middlewareGroup('stack', ['second', 'first']);
        $router->middlewarePriority = [FirstContractStub::class, SecondStub::class];

        $this->assertSame([FirstStub::class, SecondChildStub::class], $router->resolveMiddleware(['stack']));
        $this->assertSame([FirstStub::class, SecondChildStub::class], $router->resolveMiddleware(['stack']));
        $this->assertSame([FirstStub::class], $router->resolveMiddleware(['stack'], [SecondStub::class]));

        $router->middlewarePriority = [SecondStub::class, FirstContractStub::class];

        $this->assertSame([SecondChildStub::class, FirstStub::class], $router->resolveMiddleware(['stack']));

        $router->aliasMiddleware('second', SecondStub::class);

        $this->assertSame([SecondStub::class, FirstStub::class], $router->resolveMiddleware(['stack']));

        $router->middlewareGroup('stack', ['first']);

        $this->assertSame([FirstStub::class], $router->resolveMiddleware(['stack']));

        $router->pushMiddlewareToGroup('stack', 'second');

        $this->assertSame([SecondStub::class, FirstStub::class], $router->resolveMiddleware(['stack']));
    }

    public function testPriorityOrderDoesNotCacheUnloadedClassesOrMiddlewareClosures()
    {
        $router = new Router(new Dispatcher, new Container);
        $alias = __NAMESPACE__.'\DynamicPriorityMiddlewareAlias';
        $router->middlewarePriority = [FirstContractStub::class, SecondStub::class];

        $this->assertSame([SecondStub::class, $alias], $router->resolveMiddleware([SecondStub::class, $alias]));

        class_alias(FirstStub::class, $alias);

        $this->assertSame([$alias, SecondStub::class], $router->resolveMiddleware([SecondStub::class, $alias]));

        $first = fn () => 'first';
        $second = fn () => 'second';
        $router->aliasMiddleware('closure', $first);

        $this->assertSame([$first], $router->resolveMiddleware(['closure']));

        $router->aliasMiddleware('closure', $second);

        $this->assertSame([$second], $router->resolveMiddleware(['closure']));
    }

    public function testResolvedMiddlewarePlanDoesNotRetainConfigurationReferences()
    {
        $router = new Router(new Dispatcher, new Container);
        $first = FirstStub::class;
        $router->middlewareGroup('stack', [&$first, SecondStub::class]);
        $router->middlewarePriority = [FirstContractStub::class, SecondStub::class];

        $this->assertSame([FirstStub::class, SecondStub::class], $router->resolveMiddleware(['stack']));
        $this->assertSame([FirstStub::class, SecondStub::class], $router->resolveMiddleware(['stack']));

        $first = SecondChildStub::class;

        $this->assertSame([SecondChildStub::class, SecondStub::class], $router->resolveMiddleware(['stack']));
    }

    public function testCachedPriorityOrderUsesCurrentParametersAndDeduplicatesCurrentMiddleware()
    {
        $router = new Router(new Dispatcher, new Container);
        $router->middlewarePriority = [FirstContractStub::class, SecondStub::class];

        $this->assertSame([
            FirstStub::class.':one',
            FirstStub::class.':two',
            SecondStub::class,
        ], $router->resolveMiddleware([
            SecondStub::class,
            FirstStub::class.':one',
            FirstStub::class.':two',
            FirstStub::class.':one',
        ]));

        $this->assertSame([
            FirstStub::class.':three',
            FirstStub::class.':four',
            SecondStub::class,
        ], $router->resolveMiddleware([
            SecondStub::class,
            FirstStub::class.':three',
            FirstStub::class.':three',
            FirstStub::class.':four',
        ]));
    }
}

interface FirstContractStub
{
    //
}

class FirstStub implements FirstContractStub
{
    //
}

class SecondStub
{
    //
}

class SecondChildStub extends SecondStub
{
    //
}
