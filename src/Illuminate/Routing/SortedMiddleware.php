<?php

namespace Illuminate\Routing;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use ReflectionClass;
use ReflectionFunction;
use ReflectionReference;

use function array_key_exists;
use function count;
use function dirname;
use function is_string;

class SortedMiddleware extends Collection
{
    /**
     * Whether the loaded-class fast path has already been attempted.
     */
    private bool $loadedSortAttempted = false;

    /**
     * Create a new Sorted Middleware container.
     *
     * @param  \Illuminate\Support\Collection|array  $middlewares
     */
    public function __construct(array $priorityMap, $middlewares)
    {
        if ($middlewares instanceof Collection) {
            $middlewares = $middlewares->all();
        }

        $this->items = $this->sortMiddleware($priorityMap, $middlewares);
    }

    /**
     * Sort the middlewares by the given priority map.
     *
     * Each call to this method makes one discrete middleware movement if necessary.
     *
     * @param  array  $priorityMap
     * @param  array  $middlewares
     * @return array
     */
    protected function sortMiddleware($priorityMap, $middlewares)
    {
        $lastIndex = 0;

        foreach ($middlewares as $index => $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            $priorityIndex = $this->priorityMapIndex($priorityMap, $middleware);

            if ($priorityIndex !== null) {
                if (isset($lastPriorityIndex) && $priorityIndex < $lastPriorityIndex) {
                    // Loaded classes have immutable priority metadata. Insert each
                    // out-of-order item once instead of restarting after every move.
                    if (! $this->loadedSortAttempted) {
                        $this->loadedSortAttempted = true;

                        if (($sorted = $this->sortLoadedMiddleware($priorityMap, $middlewares)) !== null) {
                            return $sorted;
                        }
                    }

                    return $this->sortMiddleware(
                        $priorityMap, array_values($this->moveMiddleware($middlewares, $index, $lastIndex))
                    );
                }

                $lastIndex = $index;
                $lastPriorityIndex = $priorityIndex;
            }
        }

        return Router::uniqueMiddleware($middlewares);
    }

    /**
     * Sort known priorities without changing the original movement of unprioritized middleware.
     */
    private function sortLoadedMiddleware(array $priorityMap, array $middlewares): ?array
    {
        if ($this::class !== self::class || ! array_is_list($priorityMap) || ! array_is_list($middlewares)) {
            return null;
        }

        static $frameworkHead;

        $frameworkHead ??= (new ReflectionFunction('head'))->getFileName() ===
            dirname((new ReflectionClass(Arr::class))->getFileName()).'/helpers.php';

        if (! $frameworkHead) {
            return null;
        }

        foreach ($priorityMap as $key => $priority) {
            if (! is_string($priority) || ReflectionReference::fromArrayElement($priorityMap, $key) !== null) {
                return null;
            }
        }

        // Do not change the order of autoload attempts or custom priority hooks.
        foreach ($middlewares as $middleware) {
            if (is_string($middleware)) {
                $class = explode(':', $middleware, 2)[0];

                if (! class_exists($class, false) && ! interface_exists($class, false) &&
                    array_search($class, $priorityMap) === false) {
                    return null;
                }
            }
        }

        $priorities = [];

        foreach ($middlewares as $middleware) {
            if (is_string($middleware) && ! array_key_exists($middleware, $priorities)) {
                $priorities[$middleware] = $this->priorityMapIndex($priorityMap, $middleware);
            }
        }

        for ($index = 1, $count = count($middlewares); $index < $count; $index++) {
            $middleware = $middlewares[$index];
            $priority = is_string($middleware) ? $priorities[$middleware] : null;

            if ($priority === null) {
                continue;
            }

            $target = $index;

            for ($previous = $index - 1; $previous >= 0; $previous--) {
                $candidate = $middlewares[$previous];
                $candidatePriority = is_string($candidate) ? $priorities[$candidate] : null;

                if ($candidatePriority === null) {
                    continue;
                }

                if ($candidatePriority <= $priority) {
                    break;
                }

                $target = $previous;
            }

            if ($target !== $index) {
                $middlewares = array_values($this->moveMiddleware($middlewares, $index, $target));
            }
        }

        return Router::uniqueMiddleware($middlewares);
    }

    /**
     * Calculate the priority map index of the middleware.
     *
     * @param  array  $priorityMap
     * @param  string  $middleware
     * @return int|null
     */
    protected function priorityMapIndex($priorityMap, $middleware)
    {
        foreach ($this->middlewareNames($middleware) as $name) {
            $priorityIndex = array_search($name, $priorityMap);

            if ($priorityIndex !== false) {
                return $priorityIndex;
            }
        }
    }

    /**
     * Resolve the middleware names to look for in the priority array.
     *
     * @param  string  $middleware
     * @return \Generator
     */
    protected function middlewareNames($middleware)
    {
        $stripped = head(explode(':', $middleware));

        yield $stripped;

        $interfaces = @class_implements($stripped);

        if ($interfaces !== false) {
            foreach ($interfaces as $interface) {
                yield $interface;
            }
        }

        $parents = @class_parents($stripped);

        if ($parents !== false) {
            foreach ($parents as $parent) {
                yield $parent;
            }
        }
    }

    /**
     * Splice a middleware into a new position and remove the old entry.
     *
     * @param  array  $middlewares
     * @param  int  $from
     * @param  int  $to
     * @return array
     */
    protected function moveMiddleware($middlewares, $from, $to)
    {
        array_splice($middlewares, $to, 0, $middlewares[$from]);

        unset($middlewares[$from + 1]);

        return $middlewares;
    }
}
