<?php

namespace Illuminate\View;

use ArrayAccess;
use ArrayIterator;
use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Conditionable;
use Illuminate\Support\Traits\InteractsWithData;
use Illuminate\Support\Traits\Macroable;
use IteratorAggregate;
use JsonSerializable;
use Stringable;
use Traversable;

use function array_key_exists;
use function is_array;
use function is_bool;
use function is_int;
use function is_null;
use function is_string;

class ComponentAttributeBag implements Arrayable, ArrayAccess, IteratorAggregate, JsonSerializable, Htmlable, Stringable
{
    use Conditionable, InteractsWithData, Macroable;

    /**
     * The raw array of attributes.
     *
     * @var array
     */
    protected $attributes = [];

    /**
     * Create a new component attribute bag instance.
     */
    public function __construct(array $attributes = [])
    {
        $this->setAttributes($attributes);
    }

    /**
     * Get all the attribute values.
     *
     * @param  mixed  $keys
     * @return array
     */
    public function all($keys = null)
    {
        if (is_null($keys)) {
            return $this->attributes;
        }

        return $this->only($keys)->toArray();
    }

    /**
     * Get the first attribute's value.
     *
     * @param  mixed  $default
     * @return mixed
     */
    public function first($default = null)
    {
        if ($this::class === self::class) {
            if ($this->attributes === []) {
                return value($default);
            }

            return $this->attributes[array_key_first($this->attributes)] ?? value($default);
        }

        return $this->getIterator()->current() ?? value($default);
    }

    /**
     * Get a given attribute from the attribute array.
     *
     * @param  string  $key
     * @param  mixed  $default
     * @return mixed
     */
    public function get($key, $default = null)
    {
        return $this->attributes[$key] ?? value($default);
    }

    /**
     * Retrieve data from the instance.
     *
     * @param  string|null  $key
     * @param  mixed  $default
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    protected function data($key = null, $default = null)
    {
        if (is_null($key)) {
            return $this->attributes;
        }

        return $this->get($key, $default);
    }

    /**
     * Only include the given attribute from the attribute array.
     *
     * @param  mixed  $keys
     * @return static
     */
    public function only($keys)
    {
        if (is_null($keys)) {
            $values = $this->attributes;
        } elseif ($this->attributes === []) {
            $values = [];
        } elseif (is_string($keys)) {
            $values = array_key_exists($keys, $this->attributes)
                ? [$keys => $this->attributes[$keys]]
                : [];
        } else {
            $keys = Arr::wrap($keys);

            $values = Arr::only($this->attributes, $keys);
        }

        return new static($values);
    }

    /**
     * Exclude the given attribute from the attribute array.
     *
     * @param  mixed  $keys
     * @return static
     */
    public function except($keys)
    {
        if (is_null($keys)) {
            $values = $this->attributes;
        } elseif ($this->attributes === []) {
            $values = [];
        } elseif (is_string($keys)) {
            $values = $this->attributes;

            if (array_key_exists($keys, $values)) {
                unset($values[$keys]);
            } elseif (str_contains($keys, '.')) {
                $values = Arr::except($values, [$keys]);
            }
        } elseif (is_array($keys)) {
            if ($keys === []) {
                $values = $this->attributes;
            } else {
                $values = $this->attributes;
                $dotted = [];

                foreach ($keys as $key) {
                    if ((is_string($key) || is_int($key)) && array_key_exists($key, $values)) {
                        unset($values[$key]);
                    } elseif (is_string($key) && str_contains($key, '.')) {
                        $dotted[] = $key;
                    }
                }

                if ($dotted !== []) {
                    $values = Arr::except($values, $dotted);
                }
            }
        } else {
            $keys = Arr::wrap($keys);

            $values = Arr::except($this->attributes, $keys);
        }

        return new static($values);
    }

    /**
     * Filter the attributes, returning a bag of attributes that pass the filter.
     *
     * @param  callable  $callback
     * @return static
     */
    public function filter($callback)
    {
        return new static(array_filter($this->attributes, $callback, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Return a bag of attributes that have keys starting with the given value / pattern.
     *
     * @param  string|string[]  $needles
     * @return static
     */
    public function whereStartsWith($needles)
    {
        if ($this::class !== self::class) {
            return $this->filter(function ($value, $key) use ($needles) {
                return Str::startsWith($key, $needles);
            });
        }

        if ($this->attributes === []) {
            return new static([]);
        }

        if (is_string($needles)) {
            if ($needles === '') {
                return new static([]);
            }

            $filtered = [];

            foreach ($this->attributes as $key => $value) {
                if (str_starts_with((string) $key, $needles)) {
                    $filtered[$key] = $value;
                }
            }

            return new static($filtered);
        }

        $filtered = [];

        foreach ($this->attributes as $key => $value) {
            if (Str::startsWith($key, $needles)) {
                $filtered[$key] = $value;
            }
        }

        return new static($filtered);
    }

    /**
     * Return a bag of attributes with keys that do not start with the given value / pattern.
     *
     * @param  string|string[]  $needles
     * @return static
     */
    public function whereDoesntStartWith($needles)
    {
        if ($this::class !== self::class) {
            return $this->filter(function ($value, $key) use ($needles) {
                return ! Str::startsWith($key, $needles);
            });
        }

        if ($this->attributes === []) {
            return new static([]);
        }

        if (is_string($needles)) {
            if ($needles === '') {
                return new static($this->attributes);
            }

            $filtered = [];

            foreach ($this->attributes as $key => $value) {
                if (! str_starts_with((string) $key, $needles)) {
                    $filtered[$key] = $value;
                }
            }

            return new static($filtered);
        }

        $filtered = [];

        foreach ($this->attributes as $key => $value) {
            if (! Str::startsWith($key, $needles)) {
                $filtered[$key] = $value;
            }
        }

        return new static($filtered);
    }

    /**
     * Return a bag of attributes that have keys starting with the given value / pattern.
     *
     * @param  string|string[]  $needles
     * @return static
     */
    public function thatStartWith($needles)
    {
        return $this->whereStartsWith($needles);
    }

    /**
     * Only include the given attribute from the attribute array.
     *
     * @param  mixed  $keys
     * @return static
     */
    public function onlyProps($keys)
    {
        return $this->only(static::extractPropNames($keys));
    }

    /**
     * Exclude the given attribute from the attribute array.
     *
     * @param  mixed  $keys
     * @return static
     */
    public function exceptProps($keys)
    {
        return $this->except(static::extractPropNames($keys));
    }

    /**
     * Conditionally merge classes into the attribute bag.
     *
     * @param  mixed  $classList
     * @return static
     */
    public function class($classList)
    {
        if (is_string($classList)) {
            return $this->merge(['class' => $classList]);
        }

        return $this->merge(['class' => Arr::toCssClasses(is_array($classList) ? $classList : Arr::wrap($classList))]);
    }

    /**
     * Conditionally merge styles into the attribute bag.
     *
     * @param  mixed  $styleList
     * @return static
     */
    public function style($styleList)
    {
        if (is_string($styleList)) {
            return $this->merge(['style' => rtrim($styleList, ';').';']);
        }

        return $this->merge(['style' => Arr::toCssStyles(is_array($styleList) ? $styleList : Arr::wrap($styleList))]);
    }

    /**
     * Merge additional attributes / values into the attribute bag.
     *
     * @param  bool  $escape
     * @return static
     */
    public function merge(array $attributeDefaults = [], $escape = true)
    {
        if ($this->attributes === [] && $attributeDefaults === []) {
            return new static([]);
        }

        $isStock = $this::class === self::class;
        $merged = [];

        foreach ($attributeDefaults as $value) {
            if ($value instanceof AppendableAttributeValue) {
                return $this->mergeWithAppendableDefaults($attributeDefaults, $escape);
            }
        }

        foreach ($attributeDefaults as $key => $value) {
            if ($isStock && is_string($value)) {
                $resolved = $escape ? e($value) : $value;
            } elseif ($isStock
                ? ($escape && $value !== null && ! is_bool($value) && ! $value instanceof Htmlable && ! $value instanceof Closure)
                : $this->shouldEscapeAttributeValue($escape, $value)
            ) {
                $resolved = e($value);
            } else {
                $resolved = $value;
            }

            if (is_int($key)) {
                $merged[] = $resolved;
            } else {
                $merged[$key] = $resolved;
            }
        }

        if ($this->attributes === []) {
            return new static($merged);
        }

        $extraClass = array_key_exists('class', $this->attributes) && ! array_key_exists('class', $merged);
        $extraStyle = array_key_exists('style', $this->attributes) && ! array_key_exists('style', $merged);

        if (! ($extraClass && $extraStyle)) {
            if ($extraClass) {
                $v = $this->attributes['class'];
                $merged['class'] = $v ? (string) $v : '';
            } elseif ($extraStyle) {
                $merged['style'] = rtrim((string) $this->attributes['style'], ';').';';
            }

            foreach ($this->attributes as $key => $value) {
                if (($extraClass && $key === 'class') || ($extraStyle && $key === 'style')) {
                    continue;
                }

                if ($key === 'class' || $key === 'style') {
                    $defaultsValue = $merged[$key];

                    if ($key === 'style') {
                        $value = rtrim((string) $value, ';').';';

                        if (is_string($defaultsValue) && $defaultsValue !== '') {
                            $defaultsValue = rtrim($defaultsValue, ';').';';
                        }
                    }

                    if ($defaultsValue) {
                        $merged[$key] = $value
                            ? ((string) $defaultsValue === (string) $value ? (string) $defaultsValue : $defaultsValue.' '.$value)
                            : (string) $defaultsValue;
                    } else {
                        $merged[$key] = $value ? (string) $value : '';
                    }
                } elseif (is_int($key)) {
                    $merged[] = $value;
                } else {
                    $merged[$key] = $value;
                }
            }

            return new static($merged);
        }

        $appendable = [];
        $nonAppendable = [];

        foreach ($this->attributes as $key => $value) {
            if ($key === 'class' || $key === 'style') {
                $defaultsValue = $merged[$key] ?? '';

                if ($key === 'style') {
                    $value = rtrim((string) $value, ';').';';

                    if (is_string($defaultsValue) && $defaultsValue !== '') {
                        $defaultsValue = rtrim($defaultsValue, ';').';';
                    }
                }

                if ($defaultsValue) {
                    $combined = $value
                        ? ((string) $defaultsValue === (string) $value ? (string) $defaultsValue : $defaultsValue.' '.$value)
                        : (string) $defaultsValue;
                } else {
                    $combined = $value ? (string) $value : '';
                }

                if (array_key_exists($key, $merged)) {
                    $merged[$key] = $combined;
                } else {
                    $appendable[$key] = $combined;
                }
            } elseif (is_int($key)) {
                $nonAppendable[] = $value;
            } elseif (array_key_exists($key, $merged)) {
                $merged[$key] = $value;
            } else {
                $nonAppendable[$key] = $value;
            }
        }

        foreach ($appendable as $key => $value) {
            $merged[$key] = $value;
        }

        foreach ($nonAppendable as $key => $value) {
            if (is_int($key)) {
                $merged[] = $value;
            } else {
                $merged[$key] = $value;
            }
        }

        return new static($merged);
    }

    private function mergeWithAppendableDefaults(array $defaults, $escape)
    {
        // Hooks receive escaped defaults, first for matching attributes and
        // then for all defaults, in the original iteration order.
        $defaults = array_map(fn ($value) => ! $value instanceof AppendableAttributeValue &&
            $this->shouldEscapeAttributeValue($escape, $value) ? e($value) : $value, $defaults);

        $appendable = $other = [];

        foreach ($this->attributes as $key => $value) {
            if (($defaults[$key] ?? null) instanceof AppendableAttributeValue) {
                $default = $this->resolveAppendableAttributeDefault($defaults, $key, $escape);
            } elseif ($key === 'class' || $key === 'style') {
                $default = $defaults[$key] ?? '';
            } else {
                $other[$key] = $value;

                continue;
            }

            if ($key === 'style') {
                $value = Str::finish($value, ';');

                if (is_string($default) && $default !== '') {
                    $default = Str::finish($default, ';');
                }
            }

            $appendable[$key] = implode(' ', array_unique(array_filter([$default, $value])));
        }

        foreach ($defaults as $key => $value) {
            if ($value instanceof AppendableAttributeValue) {
                $defaults[$key] = $this->resolveAppendableAttributeDefault($defaults, $key, $escape);
            }
        }

        return new static(array_merge($defaults, $appendable, $other));
    }

    /**
     * Determine if the specific attribute value should be escaped.
     *
     * @param  bool  $escape
     * @param  mixed  $value
     * @return bool
     */
    protected function shouldEscapeAttributeValue($escape, $value)
    {
        if (! $escape) {
            return false;
        }

        if (is_null($value) || is_bool($value)) {
            return false;
        }

        if ($value instanceof Htmlable || $value instanceof Closure) {
            return false;
        }

        return true;
    }

    /**
     * Create a new appendable attribute value.
     *
     * @param  mixed  $value
     * @return \Illuminate\View\AppendableAttributeValue
     */
    public function prepends($value)
    {
        return new AppendableAttributeValue($value);
    }

    /**
     * Resolve an appendable attribute value default value.
     *
     * @param  array  $attributeDefaults
     * @param  string  $key
     * @param  bool  $escape
     * @return mixed
     */
    protected function resolveAppendableAttributeDefault($attributeDefaults, $key, $escape)
    {
        if ($this->shouldEscapeAttributeValue($escape, $value = $attributeDefaults[$key]->value)) {
            $value = e($value);
        }

        return $value;
    }

    /**
     * Determine if the attribute bag is empty.
     *
     * @return bool
     */
    public function isEmpty()
    {
        return $this->attributes === [] || trim((string) $this) === '';
    }

    /**
     * Determine if the attribute bag is not empty.
     *
     * @return bool
     */
    public function isNotEmpty()
    {
        return ! $this->isEmpty();
    }

    /**
     * Get all of the raw attributes.
     *
     * @return array
     */
    public function getAttributes()
    {
        return $this->attributes;
    }

    /**
     * Set the underlying attributes.
     *
     * @return void
     */
    public function setAttributes(array $attributes)
    {
        if (isset($attributes['attributes']) &&
            $attributes['attributes'] instanceof self) {
            $parentBag = $attributes['attributes'];

            unset($attributes['attributes']);

            $attributes = $parentBag->merge($attributes, escape: false)->getAttributes();
        }

        $this->attributes = $attributes;
    }

    /**
     * Extract "prop" names from given keys.
     *
     * @return array
     */
    public static function extractPropNames(array $keys)
    {
        $props = [];

        foreach ($keys as $key => $default) {
            $key = is_numeric($key) ? $default : $key;

            $props[] = $key;
            $props[] = is_string($key) && ctype_lower($key) ? $key : Str::kebab($key);
        }

        return $props;
    }

    /**
     * Get content as a string of HTML.
     *
     * @return string
     */
    public function toHtml()
    {
        return (string) $this;
    }

    /**
     * Merge additional attributes / values into the attribute bag.
     *
     * @return \Illuminate\Support\HtmlString
     */
    public function __invoke(array $attributeDefaults = [])
    {
        return new HtmlString((string) $this->merge($attributeDefaults));
    }

    /**
     * Determine if the given offset exists.
     *
     * @param  string  $offset
     */
    public function offsetExists($offset): bool
    {
        return isset($this->attributes[$offset]);
    }

    /**
     * Get the value at the given offset.
     *
     * @param  string  $offset
     */
    public function offsetGet($offset): mixed
    {
        return $this->get($offset);
    }

    /**
     * Set the value at a given offset.
     *
     * @param  string  $offset
     * @param  mixed  $value
     */
    public function offsetSet($offset, $value): void
    {
        $this->attributes[$offset] = $value;
    }

    /**
     * Remove the value at the given offset.
     *
     * @param  string  $offset
     */
    public function offsetUnset($offset): void
    {
        unset($this->attributes[$offset]);
    }

    /**
     * Get an iterator for the items.
     *
     * @return \ArrayIterator
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->attributes);
    }

    /**
     * Convert the object into a JSON serializable form.
     */
    public function jsonSerialize(): mixed
    {
        return $this->attributes;
    }

    /**
     * Get all the attribute values.
     *
     * @return array
     */
    public function toArray()
    {
        return $this->all();
    }

    /**
     * Implode the attributes into a single HTML ready string.
     *
     * @return string
     */
    public function __toString()
    {
        if ($this->attributes === []) {
            return '';
        }

        $string = '';

        foreach ($this->attributes as $key => $value) {
            if ($value === false || is_null($value)) {
                continue;
            }

            if ($value === true) {
                $value = $key === 'x-data' || str_starts_with($key, 'wire:') ? '' : $key;
            }

            $string .= ' '.$key.'="'.str_replace('"', '\\"', trim($value)).'"';
        }

        return trim($string);
    }
}
