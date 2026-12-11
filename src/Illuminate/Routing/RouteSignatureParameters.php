<?php

namespace Illuminate\Routing;

use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionMethod;

class RouteSignatureParameters
{
    /**
     * Verified controller methods that have no declared parameters.
     */
    private static array $emptyControllerSignatures = [];

    /**
     * Extract the route action's signature parameters.
     *
     * @param  array  $conditions
     * @return array
     */
    public static function fromAction(array $action, $conditions = [])
    {
        $callback = RouteAction::containsSerializedClosure($action)
            ? unserialize($action['uses'], ['allowed_classes' => [
                \Laravel\SerializableClosure\SerializableClosure::class,
                \Laravel\SerializableClosure\UnsignedSerializableClosure::class,
                \Laravel\SerializableClosure\Serializers\Native::class,
                \Laravel\SerializableClosure\Serializers\Signed::class,
                \Laravel\SerializableClosure\Support\SelfReference::class,
            ]])->getClosure()
            : $action['uses'];

        $parameters = is_string($callback)
            ? static::fromClassMethodString($callback)
            : (new ReflectionFunction($callback))->getParameters();

        return match (true) {
            ! empty($conditions['subClass']) => array_filter($parameters, fn ($p) => Reflector::isParameterSubclassOf($p, $conditions['subClass'])),
            ! empty($conditions['backedEnum']) => array_filter($parameters, fn ($p) => Reflector::isParameterBackedEnumWithStringBackingType($p)),
            default => $parameters,
        };
    }

    /**
     * Get the parameters for the given class / method by string.
     *
     * @param  string  $uses
     * @return array
     *
     * @throws \ReflectionException
     */
    protected static function fromClassMethodString($uses)
    {
        if (static::class === self::class && isset(self::$emptyControllerSignatures[$uses])) {
            return [];
        }

        [$class, $method] = Str::parseCallback($uses);

        if (! method_exists($class, $method) && Reflector::isCallable($class, $method)) {
            return [];
        }

        $parameters = (new ReflectionMethod($class, $method))->getParameters();

        if (static::class === self::class && $parameters === [] && count(self::$emptyControllerSignatures) < 256) {
            self::$emptyControllerSignatures[$uses] = true;
        }

        return $parameters;
    }

    /**
     * Determine if the given controller method is known to declare no parameters.
     *
     * @param  string  $class
     * @param  string  $method
     * @return bool
     *
     * @internal
     */
    public static function hasEmptyControllerSignature(string $class, string $method): bool
    {
        return isset(self::$emptyControllerSignatures[$class.'@'.$method]);
    }
}
