<?php

namespace Illuminate\Validation;

use Closure;
use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Contracts\Validation\InvokableRule;
use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Contracts\Validation\Rule as RuleContract;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\ArrayRule;
use Illuminate\Validation\Rules\Date;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\StringRule;
use Illuminate\Validation\Rules\Unique;

use function array_key_exists;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function strlen;

class ValidationRuleParser
{
    /**
     * Bounded cache of parsed plain ASCII string rules.
     *
     * @var array<string, array{0: string, 1: array<int, string>}>
     */
    private static array $parsedStringRuleCache = [];

    /**
     * The data being validated.
     *
     * @var array
     */
    public $data;

    /**
     * The implicit attributes.
     *
     * @var array
     */
    public $implicitAttributes = [];

    /**
     * Create a new validation rule parser.
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Parse the human-friendly rules into a full rules array for the validator.
     *
     * @param  array  $rules
     * @return \stdClass
     */
    public function explode($rules)
    {
        $this->implicitAttributes = [];

        $rules = $this->explodeRules($rules);

        return (object) [
            'rules' => $rules,
            'implicitAttributes' => $this->implicitAttributes,
        ];
    }

    /**
     * Explode the rules into an array of explicit rules.
     *
     * @param  array  $rules
     * @return array
     */
    protected function explodeRules($rules)
    {
        foreach ($rules as $key => $rule) {
            if (str_contains($key, '*')) {
                $rules = $this->explodeWildcardRules($rules, $key, [$rule]);

                unset($rules[$key]);
            } else {
                $rules[$key] = $this->explodeExplicitRule($rule, $key);
            }
        }

        return $rules;
    }

    /**
     * Explode the explicit rule into an array if necessary.
     *
     * @param  mixed  $rule
     * @param  string  $attribute
     * @return array
     */
    protected function explodeExplicitRule($rule, $attribute)
    {
        if (is_string($rule)) {
            return explode('|', $rule);
        }

        if (is_object($rule)) {
            if ($rule instanceof ArrayRule || $rule instanceof Date || $rule instanceof Numeric || $rule instanceof StringRule) {
                return explode('|', (string) $rule);
            }

            return Arr::wrap($this->prepareRule($rule, $attribute));
        }

        $rules = [];

        foreach ($rule as $value) {
            if ($value instanceof ArrayRule || $value instanceof Date || $value instanceof Numeric || $value instanceof StringRule) {
                $rules = array_merge($rules, explode('|', (string) $value));
            } else {
                $rules[] = $this->prepareRule($value, $attribute);
            }
        }

        return $rules;
    }

    /**
     * Prepare the given rule for the Validator.
     *
     * @param  mixed  $rule
     * @param  string  $attribute
     * @return mixed
     */
    protected function prepareRule($rule, $attribute)
    {
        if ($rule instanceof Closure) {
            $rule = new ClosureValidationRule($rule);
        }

        if ($rule instanceof InvokableRule || $rule instanceof ValidationRule) {
            $rule = InvokableValidationRule::make($rule);
        }

        if (! is_object($rule) ||
            $rule instanceof RuleContract ||
            $rule instanceof ParameterizedRule ||
            ($rule instanceof Exists && $rule->queryConditions()) ||
            ($rule instanceof Unique && $rule->queryConditions())) {
            return $rule;
        }

        if ($rule instanceof CompilableRules) {
            return $rule->compile(
                $attribute, $this->data[$attribute] ?? null, Arr::dot($this->data), $this->data
            )->rules[$attribute];
        }

        return (string) $rule;
    }

    /**
     * Define a set of rules that apply to each element in an array attribute.
     *
     * @param  array  $results
     * @param  string  $attribute
     * @param  string|array  $rules
     * @return array
     */
    protected function explodeWildcardRules($results, $attribute, $rules)
    {
        $prepared = null;

        if ($this::class === self::class && is_array($rules) && count($rules) === 1) {
            $rule = array_first($rules);

            if (is_string($rule) || (is_array($rule) && array_all($rule, fn ($value) => is_string($value)))) {
                $prepared = $this->explodeExplicitRule($rule, $attribute);
            }
        }

        if ($prepared !== null && ($expandedKeys = $this->expandSimpleWildcardKeys($attribute)) !== null) {
            foreach ($expandedKeys as $key) {
                $this->implicitAttributes[$attribute][] = $key;

                if (! isset($results[$key])) {
                    $results[$key] = $prepared;
                } else {
                    $this->mergeRulesForAttributeInto($results, $key, $rule);
                }
            }

            return $results;
        }

        $pattern = '/^'.str_replace('\*', '[^\.]*', preg_quote($attribute, '/')).'\z/';

        $data = ValidationData::initializeAndGatherData($attribute, $this->data);

        foreach ($data as $key => $value) {
            if (Str::startsWith($key, $attribute) || (bool) preg_match($pattern, $key)) {
                if ($prepared !== null && ! isset($results[$key])) {
                    $this->implicitAttributes[$attribute][] = $key;
                    $results[$key] = $prepared;

                    continue;
                }

                foreach ((array) $rules as $rule) {
                    if ($rule instanceof CompilableRules) {
                        $context = Arr::get($this->data, Str::beforeLast($key, '.'));

                        $compiled = $rule->compile($key, $value, $data, $context);

                        foreach ($compiled->implicitAttributes as $implicitAttribute => $implicitKeys) {
                            foreach ($implicitKeys as $implicitKey) {
                                $this->implicitAttributes[$implicitAttribute][] = $implicitKey;
                            }
                        }

                        $this->implicitAttributes[$attribute][] = $key;

                        foreach ($compiled->rules as $compiledAttribute => $compiledRules) {
                            $this->mergeRulesForAttributeInto($results, $compiledAttribute, $compiledRules);
                        }
                    } else {
                        $this->implicitAttributes[$attribute][] = $key;

                        $this->mergeRulesForAttributeInto($results, $key, $rule);
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Expand dot-separated wildcard paths directly over plain array data.
     *
     * @return list<int|string>|null
     */
    private function expandSimpleWildcardKeys(string $attribute): ?array
    {
        $segments = explode('.', $attribute);
        $lastWildcardIndex = -1;

        foreach ($segments as $index => $segment) {
            if ($segment === '') {
                return null;
            }

            if ($segment === '*') {
                $lastWildcardIndex = $index;
            } elseif (str_contains($segment, '*')) {
                return null;
            }
        }

        if ($lastWildcardIndex === -1) {
            return null;
        }

        $keys = [];

        return $this->collectSimpleWildcardKeys($segments, 0, $lastWildcardIndex, $this->data, '', $keys)
            ? $keys
            : null;
    }

    /**
     * Recursively collect expanded keys for simple wildcard segments.
     *
     * @param  list<string>  $segments
     * @param  list<int|string>  $keys
     */
    private function collectSimpleWildcardKeys(
        array $segments,
        int $index,
        int $lastWildcardIndex,
        mixed $node,
        string $prefix,
        array &$keys,
    ): bool {
        $count = count($segments);

        if ($index === $count) {
            $keys[] = $prefix;

            return true;
        }

        if (! is_array($node)) {
            if (is_object($node)) {
                return false;
            }

            if ($index > $lastWildcardIndex) {
                $suffix = implode('.', array_slice($segments, $index));
                $keys[] = $prefix === '' ? $suffix : $prefix.'.'.$suffix;
            }

            return true;
        }

        $segment = $segments[$index];

        if ($segment === '*') {
            if ($index === $lastWildcardIndex) {
                $tail = $index + 1 < $count
                    ? '.'.implode('.', array_slice($segments, $index + 1))
                    : '';

                foreach ($node as $key => $value) {
                    if (is_string($key) && str_contains($key, '.')) {
                        return false;
                    }

                    if ($tail !== '' && is_object($value)) {
                        return false;
                    }

                    $keys[] = $prefix === '' && $tail === ''
                        ? $key
                        : ($prefix === '' ? (string) $key : $prefix.'.'.$key).$tail;
                }

                return true;
            }

            foreach ($node as $key => $value) {
                if (is_string($key) && str_contains($key, '.')) {
                    return false;
                }

                $nextPrefix = $prefix === '' ? (string) $key : $prefix.'.'.$key;

                if (! $this->collectSimpleWildcardKeys($segments, $index + 1, $lastWildcardIndex, $value, $nextPrefix, $keys)) {
                    return false;
                }
            }

            return true;
        }

        if (! array_key_exists($segment, $node)) {
            if ($index > $lastWildcardIndex) {
                $suffix = implode('.', array_slice($segments, $index));
                $keys[] = $prefix === '' ? $suffix : $prefix.'.'.$suffix;
            }

            return true;
        }

        $nextPrefix = $prefix === '' ? $segment : $prefix.'.'.$segment;

        return $this->collectSimpleWildcardKeys($segments, $index + 1, $lastWildcardIndex, $node[$segment], $nextPrefix, $keys);
    }

    /**
     * Merge additional rules into a given attribute(s).
     *
     * @param  array  $results
     * @param  string|array  $attribute
     * @param  string|array  $rules
     * @return array
     */
    public function mergeRules($results, $attribute, $rules = [])
    {
        if (is_array($attribute)) {
            foreach ((array) $attribute as $innerAttribute => $innerRules) {
                $results = $this->mergeRulesForAttribute($results, $innerAttribute, $innerRules);
            }

            return $results;
        }

        return $this->mergeRulesForAttribute(
            $results, $attribute, $rules
        );
    }

    /**
     * Merge additional rules into a given attribute.
     *
     * @param  array  $results
     * @param  string  $attribute
     * @param  string|array  $rules
     * @return array
     */
    protected function mergeRulesForAttribute($results, $attribute, $rules)
    {
        $this->mergeRulesForAttributeInto($results, $attribute, $rules);

        return $results;
    }

    /**
     * Merge additional rules into a given attribute by reference.
     *
     * @param  array  $results
     * @param  string  $attribute
     * @param  string|array  $rules
     */
    private function mergeRulesForAttributeInto(&$results, $attribute, $rules): void
    {
        $merge = head($this->explodeRules([$rules]));

        $results[$attribute] = array_merge(
            isset($results[$attribute]) ? $this->explodeExplicitRule($results[$attribute], $attribute) : [], $merge
        );
    }

    /**
     * Extract the rule name and parameters from a rule.
     *
     * @param  array|string  $rule
     * @return array
     */
    public static function parse($rule)
    {
        if (is_string($rule) && static::class === self::class) {
            if (isset(self::$parsedStringRuleCache[$rule])) {
                return self::$parsedStringRuleCache[$rule];
            }

            $parsed = static::parseStringRule($rule);
            $parsed[0] = static::normalizeRule($parsed[0]);

            if (strlen($rule) <= 128 &&
                count(self::$parsedStringRuleCache) < 512 &&
                ! preg_match('/[^\x20-\x7E]/', $rule)) {
                self::$parsedStringRuleCache[$rule] = $parsed;
            }

            return $parsed;
        }

        if ($rule instanceof ParameterizedRule) {
            $rule = $rule->toArray();
        }

        if ($rule instanceof RuleContract || $rule instanceof CompilableRules) {
            return [$rule, []];
        }

        if (is_array($rule)) {
            $rule = static::parseArrayRule($rule);
        } else {
            $rule = static::parseStringRule($rule);
        }

        $rule[0] = static::normalizeRule($rule[0]);

        return $rule;
    }

    /**
     * Parse an array based rule.
     *
     * @return array
     */
    protected static function parseArrayRule(array $rule)
    {
        return [Str::studly(trim(Arr::get($rule, 0, ''))), array_slice($rule, 1)];
    }

    /**
     * Parse a string based rule.
     *
     * @param  string  $rule
     * @return array
     */
    protected static function parseStringRule($rule)
    {
        $parameters = [];

        // The format for specifying validation rules and parameters follows an
        // easy {rule}:{parameters} formatting convention. For instance the
        // rule "Max:3" states that the value may only be three letters.
        if (str_contains($rule, ':')) {
            [$rule, $parameter] = explode(':', $rule, 2);

            $parameters = static::parseParameters($rule, $parameter);
        }

        return [Str::studly(trim($rule)), $parameters];
    }

    /**
     * Parse a parameter list.
     *
     * @param  string  $rule
     * @param  string  $parameter
     * @return array
     */
    protected static function parseParameters($rule, $parameter)
    {
        return static::ruleIsRegex($rule) ? [$parameter] : str_getcsv($parameter, escape: '\\');
    }

    /**
     * Determine if the rule is a regular expression.
     *
     * @param  string  $rule
     * @return bool
     */
    protected static function ruleIsRegex($rule)
    {
        return in_array(strtolower($rule), ['regex', 'not_regex', 'notregex'], true);
    }

    /**
     * Normalizes a rule so that we can accept short types.
     *
     * @param  string  $rule
     * @return string
     */
    protected static function normalizeRule($rule)
    {
        return match ($rule) {
            'Int' => 'Integer',
            'Bool' => 'Boolean',
            default => $rule,
        };
    }

    /**
     * Expand the conditional rules in the given array of rules.
     *
     * @param  array  $rules
     * @return array
     */
    public static function filterConditionalRules($rules, array $data = [])
    {
        $filtered = [];

        foreach ($rules as $attribute => $attributeRules) {
            if (! is_array($attributeRules) &&
                ! $attributeRules instanceof ConditionalRules) {
                $filtered[$attribute] = $attributeRules;

                continue;
            }

            if ($attributeRules instanceof ConditionalRules) {
                $filtered[$attribute] = $attributeRules->passes($data)
                    ? array_filter($attributeRules->rules($data))
                    : array_filter($attributeRules->defaultRules($data));

                continue;
            }

            $hasConditional = false;

            foreach ($attributeRules as $rule) {
                if ($rule instanceof ConditionalRules) {
                    $hasConditional = true;

                    break;
                }
            }

            if (! $hasConditional) {
                $filtered[$attribute] = array_is_list($attributeRules)
                    ? $attributeRules
                    : array_values($attributeRules);

                continue;
            }

            $filtered[$attribute] = (new Collection($attributeRules))->map(function ($rule) use ($data) {
                if (! $rule instanceof ConditionalRules) {
                    return [$rule];
                }

                return $rule->passes($data) ? $rule->rules($data) : $rule->defaultRules($data);
            })->filter()->flatten(1)->values()->all();
        }

        return $filtered;
    }
}
