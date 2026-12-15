<?php

namespace Illuminate\Database\Eloquent\Concerns;

use Illuminate\Support\Arr;
use Illuminate\Support\Onceable;
use WeakMap;

use function array_key_exists;
use function call_user_func;
use function is_callable;
use function is_null;

trait PreventsCircularRecursion
{
    /**
     * The cache of objects processed to prevent infinite recursion.
     *
     * @var WeakMap<static, array<string, mixed>>
     */
    protected static $recursionCache;

    /**
     * Prevent a method from being called multiple times on the same object within the same call stack.
     *
     * @param  callable  $callback
     * @param  mixed  $default
     * @return mixed
     */
    protected function withoutRecursion($callback, $default = null)
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 2);

        $onceable = Onceable::tryFromTrace($trace, $callback);

        if (is_null($onceable)) {
            return call_user_func($callback);
        }

        $stack = static::getRecursiveCallStack($this);

        if (array_key_exists($onceable->hash, $stack)) {
            return is_callable($stack[$onceable->hash])
                ? static::setRecursiveCallValue($this, $onceable->hash, call_user_func($stack[$onceable->hash]))
                : $stack[$onceable->hash];
        }

        try {
            static::setRecursiveCallValue($this, $onceable->hash, $default);

            return call_user_func($onceable->callable);
        } finally {
            static::clearRecursiveCallValue($this, $onceable->hash);
        }
    }

    /**
     * Guard the fixed model serialization call site without inspecting the call stack.
     *
     * @return array<string, mixed>
     */
    private function arrayWithRecursionGuard()
    {
        $cache = static::getRecursionCache();

        if (! $cache instanceof WeakMap) {
            return $this->withoutRecursion(
                fn () => array_merge($this->attributesToArray(), $this->relationsToArray()),
                fn () => $this->attributesToArray(),
            );
        }

        $key = '@toArray';
        $stack = $cache[$this] ?? [];

        if (array_key_exists($key, $stack)) {
            $value = $stack[$key];

            if (is_callable($value)) {
                $value = $value();

                if (static::$recursionCache !== $cache) {
                    return static::setRecursiveCallValue($this, $key, $value);
                }

                $stack = $cache[$this] ?? [];
                $stack[$key] = $value;
                $cache[$this] = $stack;
            }

            return $value;
        }

        $stack[$key] = fn () => $this->attributesToArray();
        $cache[$this] = $stack;

        try {
            return array_merge($this->attributesToArray(), $this->relationsToArray());
        } finally {
            if (static::$recursionCache !== $cache) {
                static::clearRecursiveCallValue($this, $key);
            } else {
                $stack = $cache[$this] ?? [];
                unset($stack[$key]);

                if ($stack) {
                    $cache[$this] = $stack;
                } elseif (isset($cache[$this])) {
                    unset($cache[$this]);
                }
            }
        }
    }

    /**
     * Remove an entry from the recursion cache for an object.
     *
     * @param  object  $object
     */
    protected static function clearRecursiveCallValue($object, string $hash)
    {
        $stack = static::getRecursiveCallStack($object);

        if (array_key_exists($hash, $stack)) {
            unset($stack[$hash]);
        } else {
            $stack = Arr::except($stack, $hash);
        }

        if ($stack) {
            static::getRecursionCache()->offsetSet($object, $stack);
        } elseif (static::getRecursionCache()->offsetExists($object)) {
            static::getRecursionCache()->offsetUnset($object);
        }
    }

    /**
     * Get the stack of methods being called recursively for the current object.
     *
     * @param  object  $object
     */
    protected static function getRecursiveCallStack($object): array
    {
        return static::getRecursionCache()->offsetExists($object)
            ? static::getRecursionCache()->offsetGet($object)
            : [];
    }

    /**
     * Get the current recursion cache being used by the model.
     *
     * @return WeakMap
     */
    protected static function getRecursionCache()
    {
        return static::$recursionCache ??= new WeakMap();
    }

    /**
     * Set a value in the recursion cache for the given object and method.
     *
     * @param  object  $object
     * @param  mixed  $value
     * @return mixed
     */
    protected static function setRecursiveCallValue($object, string $hash, $value)
    {
        $cache = static::getRecursionCache();
        $stack = static::getRecursiveCallStack($object);
        $stack[$hash] = $value;

        $cache->offsetSet($object, $stack);

        return static::getRecursiveCallStack($object)[$hash];
    }
}
