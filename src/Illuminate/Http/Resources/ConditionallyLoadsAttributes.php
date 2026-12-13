<?php

namespace Illuminate\Http\Resources;

use Closure;
use Illuminate\Http\Resources\Attributes\PreserveKeys;
use Illuminate\Support\Arr;
use Illuminate\Support\Stringable;
use ReflectionClass;
use ReflectionMethod;
use ReflectionReference;

trait ConditionallyLoadsAttributes
{
    /**
     * The cached preserve keys attribute values.
     *
     * @var array<class-string, bool>
     */
    protected static $cachedPreserveKeysAttributes = [];

    /**
     * Cached check for classes using stock filter/mergeData/removeMissingValues.
     *
     * @var array<class-string, bool>
     */
    private static array $standardFilterClasses = [];

    /**
     * Filter the given data, removing any optional values.
     *
     * @param  array  $data
     * @return array
     */
    protected function filter($data)
    {
        if (is_array($data) && $this->usesStandardFilterMethods()) {
            return $this->filterStandard($data);
        }

        return $this->filterLegacy($data);
    }

    /**
     * Filter the given data using the original multi-pass implementation.
     *
     * @param  array  $data
     * @return array
     */
    private function filterLegacy($data)
    {
        $index = -1;

        foreach ($data as $key => $value) {
            $index++;

            if (is_array($value)) {
                $data[$key] = $this->filter($value);

                continue;
            }

            if (is_numeric($key) && $value instanceof MergeValue) {
                if ($index === 0 && is_array($data) && count($data) >= 8 && array_is_list($data) &&
                    ! property_exists($this, 'preserveKeys') &&
                    ($merged = $this->mergePlainResourceList($data)) !== null) {
                    return $merged;
                }

                return $this->mergeData(
                    $data, $index, $this->filter($value->data),
                    array_is_list($value->data)
                );
            }

            if ($value instanceof self && is_null($value->resource)) {
                $data[$key] = null;
            }
        }

        return $this->removeMissingValues($data);
    }

    /**
     * Filter plain resource arrays in a single pass when stock methods are intact.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function filterStandard(array $data): array
    {
        $result = null;
        $numericKeys = true;
        $removedKeys = [];
        $mergedAssociative = false;
        $index = -1;

        foreach ($data as $key => $value) {
            $index++;

            if ($mergedAssociative && array_key_exists($key, $result)) {
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $numericKeys = $numericKeys && is_numeric($key);

                if ($result !== null) {
                    $result[$key] = $value;
                }

                continue;
            }

            if (is_array($value)) {
                $filteredValue = $this->filterStandard($value);
                $numericKeys = $numericKeys && is_numeric($key);

                if ($result !== null) {
                    $result[$key] = $filteredValue;
                } elseif ($filteredValue !== $value) {
                    $result = array_slice($data, 0, $index, true);
                    $result[$key] = $filteredValue;
                }

                continue;
            }

            if (is_numeric($key) && $value instanceof MergeValue) {
                if ($index === 0 && count($data) >= 8 && array_is_list($data) &&
                    ! property_exists($this, 'preserveKeys') &&
                    ($merged = $this->mergePlainResourceList($data)) !== null) {
                    return $merged;
                }

                if (is_array($value->data) && ! array_is_list($value->data)) {
                    $result ??= array_slice($data, 0, $index, true);
                    $mergedAssociative = true;

                    foreach ($this->filterStandard($value->data) as $mergeKey => $mergeValue) {
                        if (! array_key_exists($mergeKey, $result) && ! isset($removedKeys[$mergeKey])) {
                            $result[$mergeKey] = $mergeValue;
                            $numericKeys = $numericKeys && is_numeric($mergeKey);
                        }
                    }

                    continue;
                }

                if ($mergedAssociative) {
                    return $this->filterLegacy($data);
                }

                return $this->mergeData(
                    $data, $index, $this->filterStandard($value->data),
                    array_is_list($value->data)
                );
            }

            if ($value instanceof self) {
                if (is_null($value->resource)) {
                    $result ??= array_slice($data, 0, $index, true);
                    $result[$key] = null;
                    $numericKeys = $numericKeys && is_numeric($key);

                    continue;
                }

                if ($value->resource instanceof PotentiallyMissing && $value->isMissing()) {
                    $result ??= array_slice($data, 0, $index, true);
                    $removedKeys[$key] = true;

                    continue;
                }

                $numericKeys = $numericKeys && is_numeric($key);

                if ($result !== null) {
                    $result[$key] = $value;
                }

                continue;
            }

            if ($value instanceof PotentiallyMissing && $value->isMissing()) {
                $result ??= array_slice($data, 0, $index, true);
                $removedKeys[$key] = true;

                continue;
            }

            $numericKeys = $numericKeys && is_numeric($key);

            if ($result !== null) {
                $result[$key] = $value;
            }
        }

        $final = $result ?? $data;

        if (! $numericKeys || array_is_list($final)) {
            return $final;
        }

        return $this->shouldPreserveKeys() ? $final : array_values($final);
    }

    /**
     * Determine whether this class uses stock filter, mergeData, and removeMissingValues methods.
     */
    private function usesStandardFilterMethods(): bool
    {
        $class = static::class;

        if (isset(self::$standardFilterClasses[$class])) {
            return self::$standardFilterClasses[$class];
        }

        $usesStandard = true;

        foreach (['filter', 'mergeData', 'removeMissingValues'] as $method) {
            if ((new ReflectionMethod($class, $method))->getDeclaringClass()->getName() !== self::class) {
                $usesStandard = false;

                break;
            }
        }

        if (count(self::$standardFilterClasses) < 256) {
            self::$standardFilterClasses[$class] = $usesStandard;
        }

        return $usesStandard;
    }

    /**
     * Determine whether numeric array keys should be preserved for this resource.
     */
    protected function shouldPreserveKeys(): bool
    {
        if (! array_key_exists(static::class, static::$cachedPreserveKeysAttributes)) {
            static::$cachedPreserveKeysAttributes[static::class] = (new ReflectionClass($this))->getAttributes(PreserveKeys::class) !== [];
        }

        if (static::$cachedPreserveKeysAttributes[static::class]) {
            return true;
        }

        return property_exists($this, 'preserveKeys') && $this->preserveKeys === true;
    }

    /**
     * Flatten plain numeric merge blocks without recursively copying the remaining list.
     */
    private function mergePlainResourceList(array $data): ?array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (ReflectionReference::fromArrayElement($data, $key) !== null) {
                return null;
            }

            if ($value instanceof MergeValue && $value::class === MergeValue::class &&
                is_array($value->data) && array_is_list($value->data)) {
                foreach ($value->data as $itemKey => $item) {
                    if ((! is_scalar($item) && $item !== null) ||
                        ReflectionReference::fromArrayElement($value->data, $itemKey) !== null) {
                        return null;
                    }

                    $result[] = $item;
                }
            } elseif (is_scalar($value) || $value === null) {
                $result[] = $value;
            } else {
                return null;
            }
        }

        return $this->usesStandardFilterMethods() ? $this->removeMissingValues($result) : null;
    }

    /**
     * Merge the given data in at the given index.
     *
     * @param  array  $data
     * @param  int  $index
     * @param  array  $merge
     * @param  bool  $numericKeys
     * @return array
     */
    protected function mergeData($data, $index, $merge, $numericKeys)
    {
        if ($numericKeys) {
            return $this->removeMissingValues(array_merge(
                array_slice($data, 0, $index, true), $merge,
                $this->filter(array_values(array_slice($data, $index + 1, null, true)))
            ));
        }

        return $this->removeMissingValues(array_slice($data, 0, $index, true) +
                $merge +
                $this->filter(array_slice($data, $index + 1, null, true)));
    }

    /**
     * Remove the missing values from the filtered data.
     *
     * @param  array  $data
     * @return array
     */
    protected function removeMissingValues($data)
    {
        $numericKeys = true;

        foreach ($data as $key => $value) {
            if (($value instanceof PotentiallyMissing && $value->isMissing()) ||
                ($value instanceof self &&
                $value->resource instanceof PotentiallyMissing &&
                $value->isMissing())) {
                unset($data[$key]);
            } else {
                $numericKeys = $numericKeys && is_numeric($key);
            }
        }

        if (! $numericKeys || array_is_list($data)) {
            return $data;
        }

        return $this->shouldPreserveKeys() ? $data : array_values($data);
    }

    /**
     * Retrieve a value if the given "condition" is truthy.
     *
     * @param  bool  $condition
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    protected function when($condition, $value, $default = new MissingValue)
    {
        if ($condition) {
            return $value instanceof Closure ? $value() : $value;
        }

        return func_num_args() === 3 ? ($default instanceof Closure ? $default() : $default) : $default;
    }

    /**
     * Retrieve a value if the given "condition" is falsy.
     *
     * @param  bool  $condition
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    public function unless($condition, $value, $default = new MissingValue)
    {
        $arguments = func_num_args() === 2 ? [$value] : [$value, $default];

        return $this->when(! $condition, ...$arguments);
    }

    /**
     * Merge a value into the array.
     *
     * @param  mixed  $value
     * @return \Illuminate\Http\Resources\MergeValue|mixed
     */
    protected function merge($value)
    {
        return $this->mergeWhen(true, $value);
    }

    /**
     * Merge a value if the given condition is truthy.
     *
     * @param  bool  $condition
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MergeValue|mixed
     */
    protected function mergeWhen($condition, $value, $default = new MissingValue)
    {
        if ($condition) {
            return new MergeValue($value instanceof Closure ? $value() : $value);
        }

        return func_num_args() === 3 ? new MergeValue($default instanceof Closure ? $default() : $default) : $default;
    }

    /**
     * Merge a value unless the given condition is truthy.
     *
     * @param  bool  $condition
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MergeValue|mixed
     */
    protected function mergeUnless($condition, $value, $default = new MissingValue)
    {
        $arguments = func_num_args() === 2 ? [$value] : [$value, $default];

        return $this->mergeWhen(! $condition, ...$arguments);
    }

    /**
     * Merge the given attributes.
     *
     * @param  array  $attributes
     * @return \Illuminate\Http\Resources\MergeValue
     */
    protected function attributes($attributes)
    {
        return new MergeValue(
            Arr::only($this->resource->toArray(), $attributes)
        );
    }

    /**
     * Retrieve an attribute if it exists on the resource.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    public function whenHas($attribute, $value = null, $default = new MissingValue)
    {
        if (! array_key_exists($attribute, $this->resource->getAttributes())) {
            return value($default);
        }

        return func_num_args() === 1
            ? $this->resource->{$attribute}
            : value($value, $this->resource->{$attribute});
    }

    /**
     * Retrieve a model attribute if it is null.
     *
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    protected function whenNull($value, $default = new MissingValue)
    {
        $arguments = func_num_args() === 1 ? [$value] : [$value, $default];

        return $this->when(is_null($value), ...$arguments);
    }

    /**
     * Retrieve a model attribute if it is not null.
     *
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    protected function whenNotNull($value, $default = new MissingValue)
    {
        $arguments = func_num_args() === 1 ? [$value] : [$value, $default];

        return $this->when(! is_null($value), ...$arguments);
    }

    /**
     * Retrieve an accessor when it has been appended.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    protected function whenAppended($attribute, $value = null, $default = new MissingValue)
    {
        if ($this->resource->hasAppended($attribute)) {
            return func_num_args() >= 2 ? value($value) : $this->resource->$attribute;
        }

        return func_num_args() === 3 ? value($default) : $default;
    }

    /**
     * Retrieve a relationship if it has been loaded.
     *
     * @param  string  $relationship
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    protected function whenLoaded($relationship, $value = null, $default = new MissingValue)
    {
        if (! $this->resource->relationLoaded($relationship)) {
            return value($default);
        }

        $loadedValue = $this->resource->{$relationship};

        if (func_num_args() === 1) {
            return $loadedValue;
        }

        if ($loadedValue === null) {
            return;
        }

        $value ??= value(...);

        return value($value, $loadedValue);
    }

    /**
     * Retrieve a relationship count if it exists.
     *
     * @param  string  $relationship
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    public function whenCounted($relationship, $value = null, $default = new MissingValue)
    {
        $attribute = (new Stringable($relationship))->snake()->finish('_count')->value();

        if (! array_key_exists($attribute, $this->resource->getAttributes())) {
            return value($default);
        }

        if (func_num_args() === 1) {
            return $this->resource->{$attribute};
        }

        if ($this->resource->{$attribute} === null) {
            return;
        }

        $value ??= value(...);

        return value($value, $this->resource->{$attribute});
    }

    /**
     * Retrieve a relationship aggregated value if it exists.
     *
     * @param  string  $relationship
     * @param  string  $column
     * @param  string  $aggregate
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    public function whenAggregated($relationship, $column, $aggregate, $value = null, $default = new MissingValue)
    {
        $attribute = (new Stringable($relationship))->snake()->append('_')->append($aggregate)->append('_')->finish($column)->value();

        if (! array_key_exists($attribute, $this->resource->getAttributes())) {
            return value($default);
        }

        if (func_num_args() === 3) {
            return $this->resource->{$attribute};
        }

        if ($this->resource->{$attribute} === null) {
            return;
        }

        $value ??= value(...);

        return value($value, $this->resource->{$attribute});
    }

    /**
     * Retrieve a relationship existence check if it exists.
     *
     * @param  string  $relationship
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    public function whenExistsLoaded($relationship, $value = null, $default = new MissingValue)
    {
        $attribute = (new Stringable($relationship))->snake()->finish('_exists')->value();

        if (! array_key_exists($attribute, $this->resource->getAttributes())) {
            return value($default);
        }

        if (func_num_args() === 1) {
            return $this->resource->{$attribute};
        }

        if ($this->resource->{$attribute} === null) {
            return;
        }

        return value($value, $this->resource->{$attribute});
    }

    /**
     * Execute a callback if the given pivot table has been loaded.
     *
     * @param  string  $table
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    protected function whenPivotLoaded($table, $value, $default = new MissingValue)
    {
        return $this->whenPivotLoadedAs('pivot', ...func_get_args());
    }

    /**
     * Execute a callback if the given pivot table with a custom accessor has been loaded.
     *
     * @param  string  $accessor
     * @param  string  $table
     * @param  mixed  $value
     * @param  mixed  $default
     * @return \Illuminate\Http\Resources\MissingValue|mixed
     */
    protected function whenPivotLoadedAs($accessor, $table, $value, $default = new MissingValue)
    {
        return $this->when(
            $this->hasPivotLoadedAs($accessor, $table),
            $value,
            $default,
        );
    }

    /**
     * Determine if the resource has the specified pivot table loaded.
     *
     * @param  string  $table
     * @return bool
     */
    protected function hasPivotLoaded($table)
    {
        return $this->hasPivotLoadedAs('pivot', $table);
    }

    /**
     * Determine if the resource has the specified pivot table loaded with a custom accessor.
     *
     * @param  string  $accessor
     * @param  string  $table
     * @return bool
     */
    protected function hasPivotLoadedAs($accessor, $table)
    {
        return isset($this->resource->$accessor) &&
            ($this->resource->$accessor instanceof $table ||
                $this->resource->$accessor->getTable() === $table);
    }

    /**
     * Transform the given value if it is present.
     *
     * @param  mixed  $value
     * @param  mixed  $default
     * @return mixed
     */
    protected function transform($value, callable $callback, $default = new MissingValue)
    {
        return transform(
            $value, $callback, $default
        );
    }
}
