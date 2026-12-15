<?php

namespace Illuminate\View;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Container\Util;
use Illuminate\Contracts\Container\SelfBuilding;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionProperty;
use ReflectionUnionType;

abstract class Component
{
    /**
     * The properties / methods that should not be exposed to the component.
     *
     * @var array
     */
    protected $except = [];

    /**
     * The component alias name.
     *
     * @var string
     */
    public $componentName;

    /**
     * The component attributes.
     *
     * @var \Illuminate\View\ComponentAttributeBag
     */
    public $attributes;

    /**
     * The view factory instance, if any.
     *
     * @var \Illuminate\Contracts\View\Factory|null
     */
    protected static $factory;

    /**
     * The component resolver callback.
     *
     * @var (\Closure(string, array): Component)|null
     */
    protected static $componentsResolver;

    /**
     * The cache of blade view names, keyed by contents.
     *
     * @var array<string, string>
     */
    protected static $bladeViewCache = [];

    /**
     * The cache of public property names, keyed by class.
     *
     * @var array
     */
    protected static $propertyCache = [];

    /**
     * The cache of public method names, keyed by class.
     *
     * @var array
     */
    protected static $methodCache = [];

    /**
     * The cache of constructor parameters, keyed by class.
     *
     * @var array<class-string, array<int, string>>
     */
    protected static $constructorParametersCache = [];

    /**
     * The cache of constructor resolution plans, keyed by class.
     *
     * @var array<class-string, array{params: array<string, bool>, allowDirect: bool}|false>
     */
    protected static $constructorPlanCache = [];

    /**
     * The cache of public method zero-parameter flags, keyed by class.
     *
     * @var array<class-string, array<string, bool>>
     */
    protected static $methodParameterCache = [];

    /**
     * The cache of whether a component overrides createVariableFromMethod().
     *
     * @var array<class-string, bool>
     */
    protected static $customCreateVariableMethodCache = [];

    /**
     * The cache of whether a component overrides extractPublicProperties() or extractPublicMethods().
     *
     * @var array<class-string, bool>
     */
    protected static $customDataExtractorCache = [];

    /**
     * The cache of ignored parameter names.
     *
     * @var array
     */
    protected static $ignoredParameterNames = [];

    /**
     * The cache of blade view names for raw templates, keyed by template.
     *
     * @var array<string, string>
     */
    protected static $rawTemplateViewCache = [];

    /**
     * Get the view / view contents that represent the component.
     *
     * @return \Illuminate\Contracts\View\View|\Illuminate\Contracts\Support\Htmlable|\Illuminate\View\RawTemplate|\Closure|string
     */
    abstract public function render();

    /**
     * Resolve the component instance with the given data.
     *
     * @param  array  $data
     * @return static
     */
    public static function resolve($data)
    {
        if (static::$componentsResolver) {
            return call_user_func(static::$componentsResolver, static::class, $data);
        }

        if (! isset(static::$constructorPlanCache[static::class])) {
            static::compileConstructorPlan();
        }

        $plan = static::$constructorPlanCache[static::class];

        if ($plan === false) {
            $parameters = static::extractConstructorParameters();

            $dataKeys = array_keys($data);

            if (empty(array_diff($parameters, $dataKeys))) {
                return new static(...array_intersect_key($data, array_flip($parameters)));
            }

            return Container::getInstance()->make(static::class, $data);
        }

        if ($plan['params'] === []) {
            return new static;
        }

        $args = [];
        $allProvided = true;

        foreach ($plan['params'] as $name => $mustProvide) {
            if (array_key_exists($name, $data)) {
                $args[$name] = $data[$name];
            } else {
                $allProvided = false;

                if ($mustProvide) {
                    return Container::getInstance()->make(static::class, $data);
                }
            }
        }

        if ($allProvided) {
            return new static(...$args);
        }

        $container = Container::getInstance();

        if ($plan['allowDirect'] && $container->canInstantiateDirectly(static::class)) {
            return new static(...$args);
        }

        return $container->make(static::class, $data);
    }

    /**
     * Compile and cache the constructor resolution plan for the component.
     *
     * @return void
     */
    protected static function compileConstructorPlan()
    {
        $class = new ReflectionClass(static::class);

        if ($class->getMethod('extractConstructorParameters')->getDeclaringClass()->getName() !== self::class) {
            static::$constructorPlanCache[static::class] = false;

            return;
        }

        $constructor = $class->getConstructor();

        if (! $constructor) {
            static::$constructorParametersCache[static::class] = [];
            static::$constructorPlanCache[static::class] = ['params' => [], 'allowDirect' => true];

            return;
        }

        $names = [];
        $params = [];

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            $names[] = $name;

            $type = $parameter->getType();

            $params[$name] = ! $parameter->isDefaultValueAvailable() ||
                $parameter->isVariadic() ||
                $parameter->isPassedByReference() ||
                $parameter->getAttributes() !== [] ||
                Util::getParameterClassName($parameter) !== null ||
                $type instanceof ReflectionUnionType ||
                $type instanceof ReflectionIntersectionType;
        }

        $allowDirect = $class->isInstantiable() &&
            $class->getAttributes() === [] &&
            ! $class->implementsInterface(SelfBuilding::class) &&
            $constructor->isPublic();

        static::$constructorParametersCache[static::class] = $names;
        static::$constructorPlanCache[static::class] = [
            'params' => $params,
            'allowDirect' => $allowDirect,
        ];
    }

    /**
     * Extract the constructor parameters for the component.
     *
     * @return array
     */
    protected static function extractConstructorParameters()
    {
        if (! isset(static::$constructorParametersCache[static::class])) {
            $class = new ReflectionClass(static::class);

            $constructor = $class->getConstructor();

            $names = [];

            if ($constructor) {
                foreach ($constructor->getParameters() as $parameter) {
                    $names[] = $parameter->getName();
                }
            }

            static::$constructorParametersCache[static::class] = $names;
        }

        return static::$constructorParametersCache[static::class];
    }

    /**
     * Resolve the Blade view or view file that should be used when rendering the component.
     *
     * @return \Illuminate\Contracts\View\View|\Illuminate\Contracts\Support\Htmlable|\Closure|string
     */
    public function resolveView()
    {
        $view = $this->render();

        if ($view instanceof ViewContract || $view instanceof Htmlable) {
            return $view;
        }

        if ($view instanceof RawTemplate) {
            return $this->createBladeViewFromRawTemplate($view);
        }

        if ($view instanceof Closure) {
            return function (array $data = []) use ($view) {
                $resolved = $view($data);

                if ($resolved instanceof ViewContract) {
                    return $resolved;
                }

                if ($resolved instanceof RawTemplate) {
                    return $this->createBladeViewFromRawTemplate($resolved);
                }

                return $this->extractBladeViewFromString($resolved);
            };
        }

        return $this->extractBladeViewFromString($view);
    }

    /**
     * Create a Blade view with the raw component string content.
     *
     * @param  string  $contents
     * @return string
     */
    protected function extractBladeViewFromString($contents)
    {
        $key = static::class.'::'.$contents;

        if (isset(static::$bladeViewCache[$key])) {
            return static::$bladeViewCache[$key];
        }

        if ($this->factory()->exists($contents)) {
            return static::$bladeViewCache[$key] = $contents;
        }

        return static::$bladeViewCache[$key] = $this->createBladeViewFromString($this->factory(), $contents);
    }

    /**
     * Create a Blade view from the given raw template.
     *
     * @return string
     */
    protected function createBladeViewFromRawTemplate(RawTemplate $template)
    {
        $key = static::class.'::'.$template->template;

        return static::$rawTemplateViewCache[$key] ??= $this->createBladeViewFromString(
            $this->factory(), $template->template
        );
    }

    /**
     * Create a Blade view with the raw component string content.
     *
     * @param  \Illuminate\Contracts\View\Factory  $factory
     * @param  string  $contents
     * @return string
     */
    protected function createBladeViewFromString($factory, $contents)
    {
        $factory->addNamespace(
            '__components',
            $directory = Container::getInstance()['config']->get('view.compiled')
        );

        $viewFile = $directory.'/'.hash('xxh128', $contents).'.blade.php';

        if (! is_file($viewFile) || filesize($viewFile) === 0) {
            if (! is_dir($directory)) {
                mkdir($directory, 0755, true);
            }

            (new Filesystem)->replace($viewFile, $contents);
        }

        return '__components::'.basename($viewFile, '.blade.php');
    }

    /**
     * Get the data that should be supplied to the view.
     *
     * @author Freek Van der Herten
     * @author Brent Roose
     *
     * @return array
     */
    public function data()
    {
        $this->attributes = $this->attributes ?: $this->newAttributeBag();

        $class = $this::class;

        if (! isset(static::$customDataExtractorCache[$class])) {
            $reflection = new ReflectionClass($this);

            static::$customDataExtractorCache[$class] =
                $reflection->getMethod('extractPublicProperties')->getDeclaringClass()->getName() !== self::class ||
                $reflection->getMethod('extractPublicMethods')->getDeclaringClass()->getName() !== self::class;
        }

        if (static::$customDataExtractorCache[$class]) {
            return array_merge($this->extractPublicProperties(), $this->extractPublicMethods());
        }

        if (! isset(static::$propertyCache[$class], static::$methodParameterCache[$class])) {
            $this->extractPublicProperties();
            $this->extractPublicMethods();
        }

        $data = [];

        foreach (static::$propertyCache[$class] as $property) {
            $data[$property] = $this->{$property};
        }

        $methodParameters = static::$methodParameterCache[$class];

        if ($methodParameters !== []) {
            if (static::$customCreateVariableMethodCache[$class]) {
                foreach ($methodParameters as $method => $_) {
                    $data[$method] = $this->createVariableFromMethod(new ReflectionMethod($this, $method));
                }
            } else {
                foreach ($methodParameters as $method => $hasNoParameters) {
                    $data[$method] = $hasNoParameters
                        ? $this->createInvokableVariable($method)
                        : $this->{$method}(...);
                }
            }
        }

        return $data;
    }

    /**
     * Extract the public properties for the component.
     *
     * @return array
     */
    protected function extractPublicProperties()
    {
        $class = $this::class;

        if (! isset(static::$propertyCache[$class])) {
            $reflection = new ReflectionClass($this);
            $properties = [];

            foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if (! $property->isStatic() && ! $this->shouldIgnore($name = $property->getName())) {
                    $properties[] = $name;
                }
            }

            static::$propertyCache[$class] = $properties;
        }

        $values = [];

        foreach (static::$propertyCache[$class] as $property) {
            $values[$property] = $this->{$property};
        }

        return $values;
    }

    /**
     * Extract the public methods for the component.
     *
     * @return array
     */
    protected function extractPublicMethods()
    {
        $class = $this::class;

        if (! isset(static::$methodCache[$class], static::$methodParameterCache[$class])) {
            $reflection = new ReflectionClass($this);
            $methods = [];
            $methodParameters = [];

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (! $this->shouldIgnore($name = $method->getName())) {
                    $methods[] = $name;
                    $methodParameters[$name] = $method->getNumberOfParameters() === 0;
                }
            }

            static::$methodCache[$class] = new Collection($methods);
            static::$methodParameterCache[$class] = $methodParameters;
            static::$customCreateVariableMethodCache[$class] = $reflection
                ->getMethod('createVariableFromMethod')
                ->getDeclaringClass()
                ->getName() !== self::class;
        }

        $methodParameters = static::$methodParameterCache[$class];

        if ($methodParameters === []) {
            return [];
        }

        $values = [];

        if (static::$customCreateVariableMethodCache[$class]) {
            foreach ($methodParameters as $method => $_) {
                $values[$method] = $this->createVariableFromMethod(new ReflectionMethod($this, $method));
            }

            return $values;
        }

        foreach ($methodParameters as $method => $hasNoParameters) {
            $values[$method] = $hasNoParameters
                ? $this->createInvokableVariable($method)
                : $this->{$method}(...);
        }

        return $values;
    }

    /**
     * Create a callable variable from the given method.
     *
     * @return mixed
     */
    protected function createVariableFromMethod(ReflectionMethod $method)
    {
        return $method->getNumberOfParameters() === 0
            ? $this->createInvokableVariable($method->getName())
            : Closure::fromCallable([$this, $method->getName()]);
    }

    /**
     * Create an invokable, toStringable variable for the given component method.
     *
     * @return \Illuminate\View\InvokableComponentVariable<mixed>
     */
    protected function createInvokableVariable(string $method)
    {
        return new InvokableComponentVariable($this->{$method}(...));
    }

    /**
     * Determine if the given property / method should be ignored.
     *
     * @param  string  $name
     * @return bool
     */
    protected function shouldIgnore($name)
    {
        return str_starts_with($name, '__') ||
               in_array($name, $this->ignoredMethods());
    }

    /**
     * Get the methods that should be ignored.
     *
     * @return array
     */
    protected function ignoredMethods()
    {
        return array_merge([
            'data',
            'render',
            'resolve',
            'resolveView',
            'shouldRender',
            'view',
            'withName',
            'withAttributes',
            'flushCache',
            'forgetFactory',
            'forgetComponentsResolver',
            'resolveComponentsUsing',
        ], $this->except);
    }

    /**
     * Set the component alias name.
     *
     * @param  string  $name
     * @return $this
     */
    public function withName($name)
    {
        $this->componentName = $name;

        return $this;
    }

    /**
     * Set the extra attributes that the component should make available.
     *
     * @return $this
     */
    public function withAttributes(array $attributes)
    {
        $this->attributes = $this->attributes ?: $this->newAttributeBag();

        $this->attributes->setAttributes($attributes);

        return $this;
    }

    /**
     * Get a new attribute bag instance.
     *
     * @return \Illuminate\View\ComponentAttributeBag
     */
    protected function newAttributeBag(array $attributes = [])
    {
        return new ComponentAttributeBag($attributes);
    }

    /**
     * Determine if the component should be rendered.
     *
     * @return bool
     */
    public function shouldRender()
    {
        return true;
    }

    /**
     * Get the evaluated view contents for the given view.
     *
     * @param  string|null  $view
     * @param  \Illuminate\Contracts\Support\Arrayable|array  $data
     * @param  array  $mergeData
     * @return \Illuminate\Contracts\View\View
     */
    public function view($view, $data = [], $mergeData = [])
    {
        return $this->factory()->make($view, $data, $mergeData);
    }

    /**
     * Get the view factory instance.
     *
     * @return \Illuminate\Contracts\View\Factory
     */
    protected function factory()
    {
        if (is_null(static::$factory)) {
            static::$factory = Container::getInstance()->make('view');
        }

        return static::$factory;
    }

    /**
     * Get the cached set of anonymous component constructor parameter names to exclude.
     *
     * @return array
     */
    public static function ignoredParameterNames()
    {
        if (! isset(static::$ignoredParameterNames[static::class])) {
            $constructor = (new ReflectionClass(
                static::class
            ))->getConstructor();

            if (! $constructor) {
                return static::$ignoredParameterNames[static::class] = [];
            }

            $names = [];

            foreach ($constructor->getParameters() as $parameter) {
                $names[] = $parameter->getName();
            }

            static::$ignoredParameterNames[static::class] = $names;
        }

        return static::$ignoredParameterNames[static::class];
    }

    /**
     * Flush the component's cached state.
     *
     * @return void
     */
    public static function flushCache()
    {
        static::$bladeViewCache = [];
        static::$rawTemplateViewCache = [];
        static::$constructorParametersCache = [];
        static::$constructorPlanCache = [];
        static::$methodCache = [];
        static::$methodParameterCache = [];
        static::$customCreateVariableMethodCache = [];
        static::$customDataExtractorCache = [];
        static::$propertyCache = [];
    }

    /**
     * Forget the component's factory instance.
     *
     * @return void
     */
    public static function forgetFactory()
    {
        static::$factory = null;
    }

    /**
     * Forget the component's resolver callback.
     *
     * @return void
     *
     * @internal
     */
    public static function forgetComponentsResolver()
    {
        static::$componentsResolver = null;
    }

    /**
     * Set the callback that should be used to resolve components within views.
     *
     * @param  \Closure(string $component, array $data): Component  $resolver
     * @return void
     *
     * @internal
     */
    public static function resolveComponentsUsing($resolver)
    {
        static::$componentsResolver = $resolver;
    }
}
