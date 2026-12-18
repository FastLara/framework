<?php

namespace Illuminate\Tests\Routing;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteBinding;
use PHPUnit\Framework\TestCase;

class RouteBindingTest extends TestCase
{
    public function test_custom_parameter_names_preserve_matched_parameter_order()
    {
        $route = new class('GET', '/catalog/{category}/{item}', fn () => null) extends Route
        {
            public function parameterNames()
            {
                return array_reverse(parent::parameterNames());
            }
        };

        $route->bind(Request::create('/catalog/books/novel'));

        $this->assertSame(['category' => 'books', 'item' => 'novel'], $route->parameters());
    }

    public function test_parameterless_route_preserves_custom_request_path_hook()
    {
        $request = new class extends Request
        {
            public int $pathReads = 0;

            public function decodedPath()
            {
                $this->pathReads++;

                return parent::decodedPath();
            }
        };

        $request->initialize([], [], [], [], [], ['REQUEST_URI' => '/catalog', 'REQUEST_METHOD' => 'GET']);
        $route = new Route('GET', '/catalog', fn () => null);
        $route->bind($request);

        $this->assertSame(1, $request->pathReads);
        $this->assertSame([], $route->parameters());
    }

    public function test_it_can_resolve_the_explicit_model_for_the_given_route(): void
    {
        $container = Container::getInstance();

        $route = new Route('GET', '/users/{user}', function (): void {
        });

        $callback = RouteBinding::forModel($container, ExplicitRouteBindingUser::class);
        $this->assertInstanceOf(ExplicitRouteBindingUser::class, $callback(1, $route));
    }

    public function test_it_cannot_resolve_the_explicit_soft_deleted_model_for_the_given_route(): void
    {
        $container = Container::getInstance();

        $route = new Route('GET', '/users/{user}', function (): void {
        });

        $callback = RouteBinding::forModel($container, ExplicitRouteBindingSoftDeletableUser::class);

        $this->expectException(ModelNotFoundException::class);
        $callback(1, $route);
    }

    public function test_it_can_resolve_the_explicit_soft_deleted_model_for_the_given_route_with_trashed(): void
    {
        $container = Container::getInstance();

        $route = (new Route('GET', '/users/{user}', function (): void {
        }))->withTrashed();

        $callback = RouteBinding::forModel($container, ExplicitRouteBindingSoftDeletableUser::class);
        $this->assertInstanceOf(ExplicitRouteBindingSoftDeletableUser::class, $callback(1, $route));
    }
}

class ExplicitRouteBindingUser extends Model
{
    public function resolveRouteBinding($value, $field = null): self
    {
        return new self();
    }
}

class ExplicitRouteBindingSoftDeletableUser extends Model
{
    use SoftDeletes;

    public function resolveRouteBinding($value, $field = null)
    {
        return null;
    }

    public function resolveSoftDeletableRouteBinding($value, $field = null)
    {
        return new self();
    }
}
