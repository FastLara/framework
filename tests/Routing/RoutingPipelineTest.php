<?php

namespace Illuminate\Tests\Routing;

use Illuminate\Container\Container;
use Illuminate\Routing\Pipeline;
use PHPUnit\Framework\TestCase;

class RoutingPipelineTest extends TestCase
{
    public function testStringMiddlewareIsResolvedEachTimeTheNextCallbackIsCalled()
    {
        $container = new Container;
        $container->bind('middleware', fn () => new RoutingPipelineTestMiddleware);

        $result = (new Pipeline($container))
            ->send('first')
            ->through([
                function ($passable, $next) use ($container) {
                    $first = $next($passable);

                    $container->bind('middleware', fn () => new RoutingPipelineTestMiddleware('rebound'));

                    return [$first, $next('second')];
                },
                'middleware:a,b',
            ])
            ->thenReturn();

        $this->assertSame(['first:a:b', 'second:rebound:a:b'], $result);
    }

    public function testCompiledMiddlewareDoesNotRetainAnotherExecutionDestination()
    {
        $container = new Container;
        $container->bind('middleware', fn () => new RoutingPipelineTestMiddleware);

        $nextCallbacks = [];
        $pipeline = new Pipeline($container);
        $pipeline->through([
            function ($passable, $next) use (&$nextCallbacks) {
                $nextCallbacks[] = $next;

                return $next($passable);
            },
            'middleware:a,b',
        ]);

        $this->assertSame('one:first:a:b', $pipeline->send('first')->then(fn ($value) => 'one:'.$value));
        $this->assertSame('two:second:a:b', $pipeline->send('second')->then(fn ($value) => 'two:'.$value));
        $this->assertSame('one:later:a:b', $nextCallbacks[0]('later'));
    }

    public function testCallableStringsAndCustomMiddlewareMethods()
    {
        $container = new Container;
        $container->bind('middleware', fn () => new RoutingPipelineTestMiddleware);

        $result = (new Pipeline($container))
            ->send('value')
            ->via('process')
            ->through([RoutingPipelineTestMiddleware::class.'::callableMiddleware', 'middleware:x'])
            ->thenReturn();

        $this->assertSame('value:callable:process:x', $result);
    }
}

class RoutingPipelineTestMiddleware
{
    public function __construct(public string $prefix = '')
    {
    }

    public function handle($passable, $next, ...$parameters)
    {
        return $next(implode(':', array_filter([$passable, $this->prefix, ...$parameters])));
    }

    public function process($passable, $next, ...$parameters)
    {
        return $next(implode(':', [$passable, 'process', ...$parameters]));
    }

    public static function callableMiddleware($passable, $next)
    {
        return $next($passable.':callable');
    }
}
