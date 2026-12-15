<?php

namespace Illuminate\Routing;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Matching\HostValidator;
use Illuminate\Routing\Matching\MethodValidator;
use Illuminate\Routing\Matching\SchemeValidator;
use Illuminate\Routing\Matching\UriValidator;
use Symfony\Component\Routing\CompiledRoute;

use function array_key_exists;
use function array_slice;
use function count;
use function is_array;
use function is_null;
use function strlen;

class RouteCollection extends AbstractRouteCollection
{
    /**
     * An array of the routes keyed by method.
     *
     * @var array
     */
    protected $routes = [];

    /**
     * Domain routes keyed by method, used to maintain domain-first ordering.
     *
     * @var array
     */
    protected $domainRoutes = [];

    /**
     * A flattened array of all of the routes.
     *
     * @var \Illuminate\Routing\Route[]
     */
    protected $allRoutes = [];

    /**
     * Domain routes in the flattened array, used to maintain domain-first ordering.
     *
     * @var \Illuminate\Routing\Route[]
     */
    protected $allDomainRoutes = [];

    /**
     * A look-up table of routes by their names.
     *
     * @var \Illuminate\Routing\Route[]
     */
    protected $nameList = [];

    /**
     * A look-up table of routes by controller action.
     *
     * @var \Illuminate\Routing\Route[]
     */
    protected $actionList = [];

    /**
     * Indexes of warmed routes, keyed by HTTP method.
     *
     * @var array<string, array{regexes: list<string>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}|false>
     */
    private array $routeIndexes = [];

    /**
     * Add a Route instance to the collection.
     *
     * @return \Illuminate\Routing\Route
     */
    public function add(Route $route)
    {
        $this->addToCollections($route);

        $this->addLookups($route);

        $this->routeIndexes = [];

        return $route;
    }

    /**
     * Add the given route to the arrays of routes.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return void
     */
    protected function addToCollections($route)
    {
        $methods = $route->methods();
        $domainAndUri = $route->getDomain().$route->uri();
        $allRoutesKey = implode('|', $methods).$domainAndUri;

        if ($route->getDomain()) {
            foreach ($methods as $method) {
                $this->domainRoutes[$method][$domainAndUri] = $route;
            }

            $this->allDomainRoutes[$allRoutesKey] = $route;
        } else {
            foreach ($methods as $method) {
                $this->routes[$method][$domainAndUri] = $route;
            }

            $this->allRoutes[$allRoutesKey] = $route;
        }
    }

    /**
     * Add the route to any look-up tables if necessary.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return void
     */
    protected function addLookups($route)
    {
        // If the route has a name, we will add it to the name look-up table, so that we
        // will quickly be able to find the route associated with a name and not have
        // to iterate through every route every time we need to find a named route.
        if (($name = $route->getName()) && ! $this->inNameLookup($name)) {
            $this->nameList[$name] = $route;
        }

        // When the route is routing to a controller we will also store the action that
        // is used by the route. This will let us reverse route to controllers while
        // processing a request and easily generate URLs to the given controllers.
        $action = $route->getAction();

        if (($controller = $action['controller'] ?? null) && ! $this->inActionLookup($controller)) {
            $this->addToActionList($action, $route);
        }
    }

    /**
     * Add a route to the controller action dictionary.
     *
     * @param  array  $action
     * @param  \Illuminate\Routing\Route  $route
     * @return void
     */
    protected function addToActionList($action, $route)
    {
        $this->actionList[trim($action['controller'], '\\')] = $route;
    }

    /**
     * Determine if the given controller is in the action lookup table.
     *
     * @param  string  $controller
     * @return bool
     */
    protected function inActionLookup($controller)
    {
        return array_key_exists($controller, $this->actionList);
    }

    /**
     * Determine if the given name is in the name lookup table.
     *
     * @param  string  $name
     * @return bool
     */
    protected function inNameLookup($name)
    {
        return array_key_exists($name, $this->nameList);
    }

    /**
     * Refresh the name look-up table.
     *
     * This is done in case any names are fluently defined or if routes are overwritten.
     *
     * @return void
     */
    public function refreshNameLookups()
    {
        $this->nameList = [];

        foreach ($this->allDomainRoutes + $this->allRoutes as $route) {
            if (($name = $route->getName()) && ! $this->inNameLookup($name)) {
                $this->nameList[$name] = $route;
            }
        }
    }

    /**
     * Refresh the action look-up table.
     *
     * This is done in case any actions are overwritten with new controllers.
     *
     * @return void
     */
    public function refreshActionLookups()
    {
        $this->actionList = [];

        foreach ($this->allDomainRoutes + $this->allRoutes as $route) {
            if (($controller = $route->getAction()['controller'] ?? null) && ! $this->inActionLookup($controller)) {
                $this->addToActionList($route->getAction(), $route);
            }
        }
    }

    /**
     * Find the first route matching a given request.
     *
     * @return \Illuminate\Routing\Route
     *
     * @throws \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
     */
    public function match(Request $request)
    {
        $method = $request->getMethod();
        $routes = $this->get($method);

        // First, we will see if we can find a matching route for this current request
        // method. If we can, great, we can just return it so that it can be called
        // by the consumer. Otherwise we will check for routes with another verb.
        $route = $this::class === self::class && $request::class === Request::class &&
            ($this->routeIndexes[$method] ?? null) !== false &&
            count($routes) >= 64 && $this->usesDefaultValidators()
                ? $this->matchIndexedRoutes($routes, $request, $method)
                : $this->matchAgainstRoutes($routes, $request);

        return $this->handleMatchedRoute($request, $route);
    }

    /**
     * Match the first few routes normally before consulting the path index.
     *
     * @param  \Illuminate\Routing\Route[]  $routes
     */
    private function matchIndexedRoutes(array $routes, Request $request, string $method): ?Route
    {
        $leading = array_slice($routes, 0, 16, true);

        foreach ($leading as $route) {
            if ($route::class !== Route::class) {
                $this->routeIndexes[$method] = false;

                return $this->matchAgainstRoutes($routes, $request);
            }
        }

        $first = $this->matchAgainstRoutes($leading, $request);

        if ($first && ! $first->isFallback) {
            return $first;
        }

        $remaining = array_slice($routes, 16, null, true);
        $candidates = $this->indexedCandidates($remaining, $request, $method);
        $route = $this->matchAgainstRoutes($candidates, $request);

        return $route && ! $route->isFallback ? $route : ($first ?? $route);
    }

    /**
     * Select candidates using the actual compiled patterns, preserving registration order.
     *
     * @param  \Illuminate\Routing\Route[]  $routes
     * @return \Illuminate\Routing\Route[]
     */
    private function indexedCandidates(array $routes, Request $request, string $method): array
    {
        if (! $this->usesDefaultValidators()) {
            return $routes;
        }

        $regexes = [];
        $indexedRoutes = [];

        // Route::compiled is public and can be replaced or modified between requests.
        // Do not eagerly compile routes or reuse an index when its patterns have changed.
        foreach ($routes as $route) {
            if ($route::class !== Route::class) {
                $this->routeIndexes[$method] = false;

                return $routes;
            }

            if (! $route->compiled instanceof CompiledRoute || $route->compiled::class !== CompiledRoute::class) {
                return $routes;
            }

            try {
                $regexes[] = $route->compiled->getRegex();
            } catch (\Error) {
                return $routes;
            }

            $indexedRoutes[] = $route;
        }

        $path = rawurldecode(rtrim($request->getPathInfo(), '/') ?: '/');

        if (preg_match('//u', $path) !== 1) {
            return $routes;
        }

        $index = $this->routeIndexes[$method] ?? null;

        if ($index === null || $index['regexes'] !== $regexes) {
            $index = $this->buildRouteIndex($indexedRoutes, $regexes);

            $this->routeIndexes[$method] = $index ?? false;

            if ($index === null) {
                return $routes;
            }
        }

        $matches = $index['always'];
        array_push($matches, ...(array) ($index['exact'][$path] ?? []));

        $prefix = $path;

        do {
            array_push($matches, ...(array) ($index['paths'][$prefix] ?? []));
            $separator = strrpos($prefix, '/');
            $prefix = $separator === false ? '' : substr($prefix, 0, $separator);
        } while ($prefix !== '');

        sort($matches, SORT_NUMERIC);

        $candidates = [];

        foreach ($matches as $position) {
            $candidates[] = $indexedRoutes[$position];
        }

        return $candidates;
    }

    /**
     * Index literal paths and common segment-based Symfony route patterns.
     *
     * Unrecognized regular expressions retain the original matching algorithm.
     *
     * @param  list<\Illuminate\Routing\Route>  $routes
     * @param  list<string>  $regexes
     * @return array{regexes: list<string>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}|null
     */
    private function buildRouteIndex(array $routes, array $regexes): ?array
    {
        $index = ['regexes' => $regexes, 'exact' => [], 'paths' => [], 'always' => []];
        $parameter = '/\(\?P<[A-Za-z_][A-Za-z0-9_]{0,31}>(?:\[\^/\]\+\+|\[0-9\]\+|\.\*)\)';
        $segments = '~\A(?:/[A-Za-z0-9_]+|'.$parameter.')*(?:\(\?:'.$parameter.'\)\?)?\z~D';

        foreach ($routes as $position => $route) {
            try {
                $prefix = $route->compiled->getStaticPrefix();
            } catch (\Error) {
                return null;
            }

            $start = '{^'.preg_quote($prefix);
            $regex = $regexes[$position];

            if (strlen($regex) > 4096 || ! str_starts_with($regex, $start) || ! str_ends_with($regex, '$}sDu') ||
                preg_match('//u', $prefix) !== 1) {
                return null;
            }

            $suffix = substr($regex, strlen($start), -5);

            if ($suffix !== '') {
                if (preg_match($segments, $suffix) !== 1) {
                    return null;
                }

                if (preg_match_all('~\(\?P<([A-Za-z_][A-Za-z0-9_]{0,31})>~', $suffix, $names) === false ||
                    count($names[1]) !== count(array_unique($names[1]))) {
                    return null;
                }

                if ($prefix === '') {
                    $index['always'][] = $position;

                    continue;
                }
            }

            $bucket = $suffix === '' ? 'exact' : 'paths';

            // Most prefixes identify just one route. Allocate a list only on collision.
            if (! isset($index[$bucket][$prefix])) {
                $index[$bucket][$prefix] = $position;
            } else {
                if (! is_array($index[$bucket][$prefix])) {
                    $index[$bucket][$prefix] = [$index[$bucket][$prefix]];
                }

                $index[$bucket][$prefix][] = $position;
            }
        }

        return $index;
    }

    /**
     * Custom validators must continue to receive every route in registration order.
     */
    private function usesDefaultValidators(): bool
    {
        return is_array(Route::$validators) && array_map('get_debug_type', Route::$validators) === [
            UriValidator::class, MethodValidator::class, SchemeValidator::class, HostValidator::class,
        ];
    }

    /**
     * Get routes from the collection by method.
     *
     * @param  string|null  $method
     * @return \Illuminate\Routing\Route[]
     */
    public function get($method = null)
    {
        if (is_null($method)) {
            return $this->getRoutes();
        }

        $domainRoutes = $this->domainRoutes[$method] ?? [];
        $routes = $this->routes[$method] ?? [];

        if ($domainRoutes === []) {
            return $routes;
        }

        return $routes === [] ? $domainRoutes : $domainRoutes + $routes;
    }

    /**
     * Determine if the route collection contains a given named route.
     *
     * @param  string  $name
     * @return bool
     */
    public function hasNamedRoute($name)
    {
        return ! is_null($this->getByName($name));
    }

    /**
     * Get a route instance by its name.
     *
     * @param  string  $name
     * @return \Illuminate\Routing\Route|null
     */
    public function getByName($name)
    {
        return $this->nameList[$name] ?? null;
    }

    /**
     * Get a route instance by its controller action.
     *
     * @param  string  $action
     * @return \Illuminate\Routing\Route|null
     */
    public function getByAction($action)
    {
        return $this->actionList[$action] ?? null;
    }

    /**
     * Get all of the routes in the collection.
     *
     * @return \Illuminate\Routing\Route[]
     */
    public function getRoutes()
    {
        return array_values($this->allDomainRoutes + $this->allRoutes);
    }

    /**
     * Get all of the routes keyed by their HTTP verb / method.
     *
     * @return array
     */
    public function getRoutesByMethod()
    {
        $result = $this->domainRoutes;

        foreach ($this->routes as $method => $routes) {
            $result[$method] = ($result[$method] ?? []) + $routes;
        }

        return $result;
    }

    /**
     * Get all of the routes keyed by their name.
     *
     * @return \Illuminate\Routing\Route[]
     */
    public function getRoutesByName()
    {
        return $this->nameList;
    }

    /**
     * Convert the collection to a Symfony RouteCollection instance.
     *
     * @return \Symfony\Component\Routing\RouteCollection
     */
    public function toSymfonyRouteCollection()
    {
        $symfonyRoutes = parent::toSymfonyRouteCollection();

        $this->refreshNameLookups();

        return $symfonyRoutes;
    }

    /**
     * Convert the collection to a CompiledRouteCollection instance.
     *
     * @return \Illuminate\Routing\CompiledRouteCollection
     */
    public function toCompiledRouteCollection(Router $router, Container $container)
    {
        ['compiled' => $compiled, 'attributes' => $attributes] = $this->compile();

        return (new CompiledRouteCollection($compiled, $attributes))
            ->setRouter($router)
            ->setContainer($container);
    }
}
