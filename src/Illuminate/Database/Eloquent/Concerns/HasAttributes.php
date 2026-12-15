<?php

namespace Illuminate\Database\Eloquent\Concerns;

use BackedEnum;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException as BrickMathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\Castable;
use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Database\Eloquent\InvalidCastException;
use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\RelationBatch;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Grammars\MariaDbGrammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Exceptions\MathException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionReference;
use RuntimeException;
use Stringable;
use ValueError;

use function array_key_exists;
use function call_user_func;
use function constant;
use function count;
use function dirname;
use function func_get_args;
use function Illuminate\Support\enum_value;
use function in_array;
use function is_array;
use function is_bool;
use function is_callable;
use function is_float;
use function is_int;
use function is_null;
use function is_object;
use function is_scalar;
use function is_string;
use function sprintf;
use function strlen;

trait HasAttributes
{
    /**
     * The model's attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [];

    /**
     * The model attribute's original state.
     *
     * @var array<string, mixed>
     */
    protected $original = [];

    /**
     * The changed model attributes.
     *
     * @var array<string, mixed>
     */
    protected $changes = [];

    /**
     * The previous state of the changed model attributes.
     *
     * @var array<string, mixed>
     */
    protected $previous = [];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [];

    /**
     * The attributes that have been cast using custom classes.
     *
     * @var array
     */
    protected $classCastCache = [];

    /**
     * The attributes that have been cast using "Attribute" return type mutators.
     *
     * @var array
     */
    protected $attributeCastCache = [];

    /**
     * The built-in, primitive cast types supported by Eloquent.
     *
     * @var string[]
     */
    protected static $primitiveCastTypes = [
        'array',
        'bool',
        'boolean',
        'collection',
        'custom_datetime',
        'date',
        'datetime',
        'decimal',
        'double',
        'encrypted',
        'encrypted:array',
        'encrypted:collection',
        'encrypted:json',
        'encrypted:object',
        'float',
        'hashed',
        'immutable_date',
        'immutable_datetime',
        'immutable_custom_datetime',
        'int',
        'integer',
        'json',
        'json:unicode',
        'object',
        'real',
        'string',
        'timestamp',
    ];

    /**
     * The storage format of the model's date columns.
     *
     * @var string|null
     */
    protected $dateFormat;

    /**
     * The accessors to append to the model's array form.
     *
     * @var array
     */
    protected $appends = [];

    /**
     * Indicates whether attributes are snake cased on arrays.
     *
     * @var bool
     */
    public static $snakeAttributes = true;

    /**
     * The cache of the mutated attributes for each class.
     *
     * @var array
     */
    protected static $mutatorCache = [];

    /**
     * The cache of the "Attribute" return type marked mutated attributes for each class.
     *
     * @var array
     */
    protected static $attributeMutatorCache = [];

    /**
     * The cache of the "Attribute" return type marked mutated, gettable attributes for each class.
     *
     * @var array
     */
    protected static $getAttributeMutatorCache = [];

    /**
     * The cache of the "Attribute" return type marked mutated, settable attributes for each class.
     *
     * @var array
     */
    protected static $setAttributeMutatorCache = [];

    /**
     * The cache of the converted cast types.
     *
     * @var array
     */
    protected static $castTypeCache = [];

    /**
     * The encrypter instance that is used to encrypt attributes.
     *
     * @var \Illuminate\Contracts\Encryption\Encrypter|null
     */
    public static $encrypter;

    /**
     * Initialize the trait.
     *
     * @return void
     */
    protected function initializeHasAttributes()
    {
        $this->casts = $this->ensureCastsAreStringValues(
            array_merge($this->casts, $this->casts()),
        );

        if (self::class === Model::class && $this->hasCachedNullClassAttributes(
            __FUNCTION__, [DateFormat::class.'@format', Table::class.'@', Appends::class.'@columns'], ['mergeAppends'],
        )) {
            $this->dateFormat ??= null;

            return;
        }

        $this->dateFormat ??= static::resolveClassAttribute(DateFormat::class, 'format')
            ?? static::resolveClassAttribute(Table::class)->dateFormat
            ?? null;

        $this->mergeAppends(static::resolveClassAttribute(Appends::class, 'columns') ?? []);
    }

    /**
     * Convert the model's attributes to an array.
     *
     * @return array<string, mixed>
     */
    public function attributesToArray()
    {
        if (($attributes = $this->trySerializeScalarAttributes()) !== null) {
            return $attributes;
        }

        // If an attribute is a date, we will cast it to a string after converting it
        // to a DateTime / Carbon instance. This is so we will get some consistent
        // formatting while accessing attributes vs. arraying / JSONing a model.
        $attributes = $this->addDateAttributesToArray(
            $attributes = $this->getArrayableAttributes()
        );

        if ($this->casts === [] && $this->appends === [] &&
            (static::$mutatorCache[static::class] ?? null) === [] &&
            $this->usesStandardSimpleAttributeSerialization()) {
            if (! $this->getIncrementing()) {
                return $attributes;
            }

            $key = $this->getKeyName();
            $type = $this->getKeyType();

            if (is_string($key) && ! is_numeric($key)) {
                if (! array_key_exists($key, $attributes)) {
                    return $attributes;
                }

                if (($type === 'int' || $type === 'integer') &&
                    (is_int($attributes[$key]) || is_string($attributes[$key])) &&
                    (static::$castTypeCache[$type] ?? null) === $type &&
                    in_array($type, static::$primitiveCastTypes, true)) {
                    if (! is_int($attributes[$key])) {
                        $attributes[$key] = (int) $attributes[$key];
                    }

                    return $attributes;
                }
            }
        }

        $attributes = $this->addMutatedAttributesToArray(
            $attributes, $mutatedAttributes = $this->getMutatedAttributes()
        );

        // Next we will handle any casts that have been setup for this model and cast
        // the values to their appropriate type. If the attribute has a mutator we
        // will not perform the cast on those attributes to avoid any confusion.
        $attributes = $this->addCastAttributesToArray(
            $attributes, $mutatedAttributes
        );

        // Here we will grab all of the appended, calculated attributes to this model
        // as these attributes are not really in the attributes array, but are run
        // when we need to array or JSON the model for convenience to the coder.
        foreach ($this->getArrayableAppends() as $key) {
            $attributes[$key] = $this->mutateAttributeForArray($key, $this->getAttributeFromArray($key));
        }

        return $attributes;
    }

    /**
     * Determine whether every cast in the map is a supported scalar or canonical datetime cast.
     */
    private static function hasSupportedScalarCasts(array $casts): bool
    {
        foreach ($casts as $key => $type) {
            if (! is_string($key) || is_numeric($key) || ! is_string($type) || ! match ($type) {
                'int', 'integer', 'real', 'float', 'double', 'string', 'bool', 'boolean', 'datetime', 'immutable_datetime' => true,
                default => false,
            }) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether any cached mutator name matches an attribute present in the array.
     *
     * @param  array<array-key, string>  $mutators
     * @param  array<string, mixed>  $attributes
     */
    private static function hasMutatedAttributeIn(array $mutators, array $attributes): bool
    {
        foreach ($mutators as $mutator) {
            if (array_key_exists($mutator, $attributes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether an attribute key matches any cached mutator name on the class.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $class
     * @param  array<array-key, string>  $mutators
     */
    private static function isCachedMutatedAttribute(string $class, array $mutators, string $key): bool
    {
        static $lookup = [];

        $map = $lookup[$class] ?? null;

        if ($map === null || $map[0] !== $mutators) {
            $normalized = [];

            foreach ($mutators as $mutator) {
                $normalized[strtolower(str_replace(['_', '-', ' '], '', $mutator))] = true;
            }

            $map = [$mutators, $normalized];

            if (count($lookup) < 256 || isset($lookup[$class])) {
                $lookup[$class] = $map;
            }
        }

        return isset($map[1][strtolower(str_replace(['_', '-', ' '], '', $key))]);
    }

    /**
     * Serialize plain scalar attributes directly, without building cast or
     * accessor lists. Check the live model and date context on every call.
     *
     * @param  array<string, mixed>|null  $batch
     * @return array<string, mixed>|null
     */
    private function trySerializeScalarAttributes(?array &$batch = null): ?array
    {
        if ($this->appends !== [] ||
            $this->classCastCache !== [] || $this->attributeCastCache !== [] ||
            ($batch === null && ! $this->usesStandardScalarSerialization())) {
            return null;
        }

        $class = static::class;

        if (! isset(static::$mutatorCache[$class])) {
            if (self::class !== Model::class || ! self::supportsScalarBatchHydration($class)) {
                return null;
            }

            static::cacheMutatedAttributes($this);
        }

        $attributes = $this->attributes;

        if ($this->visible !== []) {
            $attributes = array_intersect_key($attributes, array_flip($this->visible));
        }

        if ($this->hidden !== []) {
            $attributes = array_diff_key($attributes, array_flip($this->hidden));
        }

        if (($mutators = static::$mutatorCache[$class]) !== [] &&
            self::hasMutatedAttributeIn($mutators, $attributes)) {
            return null;
        }

        $defaultPrimitiveCasts = $batch !== null
            ? $batch['defaultPrimitiveCasts']
            : static::$primitiveCastTypes === self::$primitiveCastTypes;

        // Reuse only dates already validated in this batch. Check the live key,
        // casts and connection on every row, including rows of the same class.
        if ($batch !== null && $this->casts === [] && $this->timestamps &&
            $defaultPrimitiveCasts && $this->keyType === 'int' &&
            (static::$castTypeCache['int'] ?? 'int') === 'int' &&
            is_string($this->primaryKey) && ! is_numeric($this->primaryKey) &&
            is_int($attributes[$this->primaryKey] ?? null) &&
            is_string($created = static::CREATED_AT) && is_string($updated = static::UPDATED_AT) &&
            $created !== $updated && is_string($first = $attributes[$created] ?? null) &&
            is_string($last = $attributes[$updated] ?? null) &&
            isset($batch['dates'][$first], $batch['dates'][$last]) &&
            ($this->dateFormat === 'Y-m-d H:i:s' || (! $this->dateFormat &&
                ($this->connection === null || is_string($this->connection)) &&
                ($batch['formats'][$class."\0".($this->connection ?? '')] ?? null) === true)) &&
            ReflectionReference::fromArrayElement($attributes, $created) === null &&
            ReflectionReference::fromArrayElement($attributes, $updated) === null) {
            $attributes[$created] = $batch['dates'][$first];
            $attributes[$updated] = $batch['dates'][$last];

            return $attributes;
        }

        $scalarCasts = [];
        $dateCasts = [];

        if ($this->casts !== []) {
            $plan = $batch['castPlans'][$class] ?? null;

            if ($plan !== null && $plan[0] === $this->casts) {
                if ($plan[1] === false) {
                    return null;
                }

                [, $scalarCasts, $dateCasts] = $plan;
            } else {
                $valid = true;

                foreach ($this->casts as $castKey => $castType) {
                    if (! is_string($castKey) || is_numeric($castKey) || ! is_string($castType)) {
                        $valid = false;

                        break;
                    }

                    if ((isset(static::$castTypeCache[$castType]) && static::$castTypeCache[$castType] !== $castType) ||
                        (! $defaultPrimitiveCasts && ! in_array($castType, static::$primitiveCastTypes, true))) {
                        $valid = false;

                        break;
                    }

                    if ($castType === 'datetime' || $castType === 'immutable_datetime') {
                        $dateCasts[] = $castKey;
                    } elseif ($castType === 'int' || $castType === 'integer') {
                        $scalarCasts[$castKey] = 'i';
                    } elseif ($castType === 'bool' || $castType === 'boolean') {
                        $scalarCasts[$castKey] = 'b';
                    } elseif ($castType === 'string') {
                        $scalarCasts[$castKey] = 's';
                    } elseif ($castType === 'real' || $castType === 'float' || $castType === 'double') {
                        $scalarCasts[$castKey] = 'f';
                    } else {
                        $valid = false;

                        break;
                    }
                }

                if ($batch !== null && count($batch['castPlans']) < 256) {
                    $batch['castPlans'][$class] = $valid
                        ? [$this->casts, $scalarCasts, $dateCasts]
                        : [$this->casts, false, []];
                }

                if (! $valid) {
                    return null;
                }
            }
        }

        if ($batch === null) {
            $dates = $this->getDates();
        } elseif (! $this->timestamps) {
            $dates = [];
        } else {
            $dates = $batch['dateColumns'][$class] ?? null;

            if ($dates === null) {
                $dates = [static::CREATED_AT, static::UPDATED_AT];

                if (count($batch['dateColumns']) < 256) {
                    $batch['dateColumns'][$class] = $dates;
                }
            }
        }

        if ($dateCasts !== []) {
            foreach ($dateCasts as $castKey) {
                if (isset($attributes[$castKey]) && ! in_array($castKey, $dates, true)) {
                    $dates[] = $castKey;
                }
            }
        }

        if ($dates !== [] && ($attributes = $this->serializeCanonicalDateBatch($attributes, $dates, $batch)) === null) {
            return null;
        }

        foreach ($scalarCasts as $castKey => $kind) {
            if (! isset($attributes[$castKey])) {
                continue;
            }

            $value = $attributes[$castKey];

            if ($kind === 'i') {
                if (is_int($value)) {
                    continue;
                }

                if (! is_scalar($value)) {
                    return null;
                }

                $attributes[$castKey] = (int) $value;
            } elseif ($kind === 'b') {
                if (is_bool($value)) {
                    continue;
                }

                if (! is_scalar($value)) {
                    return null;
                }

                $attributes[$castKey] = (bool) $value;
            } elseif ($kind === 's') {
                if (is_string($value)) {
                    continue;
                }

                if (! is_scalar($value)) {
                    return null;
                }

                $attributes[$castKey] = (string) $value;
            } else {
                if (is_float($value)) {
                    continue;
                }

                if (is_int($value)) {
                    $attributes[$castKey] = (float) $value;
                } elseif (is_string($value)) {
                    $attributes[$castKey] = match ($value) {
                        'Infinity' => INF,
                        '-Infinity' => -INF,
                        'NaN' => NAN,
                        default => (float) $value,
                    };
                } else {
                    return null;
                }
            }
        }

        if (! $this->incrementing) {
            return $attributes;
        }

        $key = $this->primaryKey;

        if (! is_string($key) || is_numeric($key)) {
            return null;
        }

        if (array_key_exists($key, $this->casts) || ! array_key_exists($key, $attributes) || $attributes[$key] === null) {
            return $attributes;
        }

        $type = $this->keyType;

        if (($type !== 'int' && $type !== 'integer') ||
            (! is_int($attributes[$key]) && ! is_string($attributes[$key])) ||
            (isset(static::$castTypeCache[$type]) && static::$castTypeCache[$type] !== $type) ||
            (! $defaultPrimitiveCasts && ! in_array($type, static::$primitiveCastTypes, true))) {
            return null;
        }

        if (! is_int($attributes[$key])) {
            $attributes[$key] = (int) $attributes[$key];
        }

        return $attributes;
    }

    /**
     * Only the stock attribute, visibility, timestamp and recursion hooks
     * can participate in direct scalar serialization.
     */
    private function usesStandardScalarSerialization(): bool
    {
        static $standard = [];

        $class = static::class;

        if (isset($standard[$class])) {
            return $standard[$class];
        }

        $result = $this->usesStandardSimpleAttributeSerialization() &&
            $this->usesStandardBatchDateSerialization();

        if ($result) {
            foreach ([
                'toArray', 'attributesToArray', 'relationsToArray', 'getArrayableRelations',
                'getArrayableAttributes', 'getArrayableItems', 'getAttributes',
                'mergeAttributesFromCachedCasts', 'mergeAttributesFromClassCasts',
                'mergeAttributesFromAttributeCasts', 'getVisible', 'getHidden',
                'addDateAttributesToArray', 'getDates', 'usesTimestamps',
                'isIgnoringTimestamps', 'getCreatedAtColumn', 'getUpdatedAtColumn',
            ] as $method) {
                if ((new ReflectionMethod($class, $method))->getDeclaringClass()->getName() !== Model::class) {
                    $result = false;

                    break;
                }
            }
        }

        if ($result && PHP_VERSION_ID >= 80400) {
            $reflection = new ReflectionClass($class);

            foreach (['attributes', 'visible', 'hidden', 'casts', 'appends', 'classCastCache',
                'attributeCastCache', 'incrementing', 'primaryKey', 'keyType', 'timestamps', 'relations',
                'dateFormat', 'connection'] as $property) {
                if ($reflection->getProperty($property)->getHooks() !== []) {
                    $result = false;

                    break;
                }
            }
        }

        if (count($standard) < 256) {
            $standard[$class] = $result;
        }

        return $result;
    }

    /**
     * Determine whether the remaining serialization steps only cast the primary key.
     */
    private function usesStandardSimpleAttributeSerialization(): bool
    {
        if (! $this->usesStandardCastingMethods()) {
            return false;
        }

        static $standard = [];

        $class = static::class;

        if (isset($standard[$class])) {
            return $standard[$class];
        }

        $result = true;

        foreach (['getMutatedAttributes', 'cacheMutatedAttributes', 'addMutatedAttributesToArray', 'addCastAttributesToArray', 'getArrayableAppends', 'getAppends'] as $method) {
            if ((new ReflectionMethod($class, $method))->getDeclaringClass()->getName() !== self::class) {
                $result = false;

                break;
            }
        }

        if (count($standard) < 256) {
            $standard[$class] = $result;
        }

        return $result;
    }

    /**
     * Add the date attributes to the attributes array.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function addDateAttributesToArray(array $attributes)
    {
        $dates = $this->getDates();

        if (is_array($dates) && count($dates) > 1 &&
            ($serialized = $this->serializeCanonicalDateBatch($attributes, $dates)) !== null) {
            return $serialized;
        }

        foreach ($dates as $key) {
            if (is_null($key) || ! isset($attributes[$key])) {
                continue;
            }

            $attributes[$key] = $this->serializeDateAttribute($attributes[$key]);
        }

        return $attributes;
    }

    /**
     * Serialize a group of canonical timestamps using the same unchanged date context.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $batch
     * @return array<string, mixed>|null
     */
    private function serializeCanonicalDateBatch(array $attributes, array $dates, ?array &$batch = null): ?array
    {
        if ($batch === null && ! $this->usesStandardBatchDateSerialization()) {
            return null;
        }

        if ($batch === null && ! self::hasCanonicalDateContext()) {
            return null;
        }

        // The common created/updated pair often has the same already
        // serialized value. Reuse the batch's verified format and date.
        if ($batch !== null && count($dates) === 2 && isset($dates[0], $dates[1]) &&
            is_string($dates[0]) && is_string($dates[1]) && $dates[0] !== $dates[1] &&
            isset($attributes[$dates[0]], $attributes[$dates[1]]) &&
            is_string($attributes[$dates[0]]) && $attributes[$dates[0]] === $attributes[$dates[1]] &&
            ($serialized = $batch['dates'][$attributes[$dates[0]]] ?? null) !== null &&
            ($this->dateFormat === 'Y-m-d H:i:s' || (! $this->dateFormat &&
                ($this->connection === null || is_string($this->connection)) &&
                ($batch['formats'][static::class."\0".($this->connection ?? '')] ?? null) === true)) &&
            ReflectionReference::fromArrayElement($attributes, $dates[0]) === null &&
            ReflectionReference::fromArrayElement($attributes, $dates[1]) === null) {
            $attributes[$dates[0]] = $attributes[$dates[1]] = $serialized;

            return $attributes;
        }

        $serializedDates = [];
        $previousValue = null;
        $previousSerialized = null;

        foreach ($dates as $key) {
            if (is_null($key) || ! isset($attributes[$key])) {
                continue;
            }

            if (! is_string($key) || isset($serializedDates[$key]) ||
                ReflectionReference::fromArrayElement($attributes, $key) !== null) {
                return null;
            }

            $value = $attributes[$key];
            if ($value === $previousValue) {
                $serialized = $previousSerialized;
            } elseif ($batch !== null && is_string($value)) {
                $serialized = $batch['dates'][$value] ?? null;

                if ($serialized === null) {
                    $serialized = $this->canonicalDateString($value);

                    if ($serialized !== null && count($batch['dates']) < 256) {
                        $batch['dates'][$value] = $serialized;
                    }
                }
            } else {
                $serialized = $this->canonicalDateString($value);
            }

            if ($serialized === null) {
                return null;
            }

            $serializedDates[$key] = $serialized;
            $previousValue = $value;
            $previousSerialized = $serialized;
        }

        if ($serializedDates === []) {
            return $attributes;
        }

        if ($batch !== null && ! $this->dateFormat && ($this->connection === null || is_string($this->connection))) {
            $formatKey = static::class."\0".($this->connection ?? '');
            $canonicalFormat = $batch['formats'][$formatKey] ?? null;

            if ($canonicalFormat === null) {
                $canonicalFormat = $this->hasCanonicalDateFormat();

                if (count($batch['formats']) < 256) {
                    $batch['formats'][$formatKey] = $canonicalFormat;
                }
            }
        } else {
            $canonicalFormat = $this->hasCanonicalDateFormat();
        }

        if (! $canonicalFormat) {
            return null;
        }

        foreach ($serializedDates as $key => $serialized) {
            $attributes[$key] = $serialized;
        }

        return $attributes;
    }

    private static function hasCanonicalDateContext(): bool
    {
        $factory = Date::getResolvedDateFactory();

        return $factory !== null && $factory->usesDefaultHandler() &&
            date_default_timezone_get() === 'UTC' && Carbon::canSerializeDatabaseDates();
    }

    /**
     * Check the current format without invoking a custom connection or opening a new one.
     */
    private function hasCanonicalDateFormat(): bool
    {
        if ($this->dateFormat) {
            return $this->dateFormat === 'Y-m-d H:i:s';
        }

        $resolver = static::$resolver;

        if (($this->connection !== null && (! is_string($this->connection) || $this->connection === '')) ||
            ! is_object($resolver) ||
            ($resolver::class !== DatabaseManager::class && $resolver::class !== ConnectionResolver::class)) {
            return false;
        }

        static $standardEnumValue;

        $standardEnumValue ??= (new ReflectionFunction('Illuminate\Support\enum_value'))->getFileName() ===
            realpath(dirname(__DIR__, 3).'/Collections/functions.php');

        if (! $standardEnumValue) {
            return false;
        }

        $connectionName = $this->connection ?? $resolver->getDefaultConnection();

        if (! is_string($connectionName) || $connectionName === '') {
            return false;
        }

        $connection = $resolver::class === DatabaseManager::class
            ? ($resolver->getConnections()[$connectionName] ?? null)
            : ($resolver->hasConnection($connectionName) ? $resolver->connection($connectionName) : null);

        if (! is_object($connection) || ! in_array($connection::class, [
            MySqlConnection::class, MariaDbConnection::class, PostgresConnection::class, SQLiteConnection::class,
        ], true)) {
            return false;
        }

        $grammar = $connection->getQueryGrammar();

        return $grammar !== null && in_array($grammar::class, [
            MySqlGrammar::class, MariaDbGrammar::class, PostgresGrammar::class, SQLiteGrammar::class,
        ], true) && $grammar->getDateFormat() === 'Y-m-d H:i:s';
    }

    /**
     * Check that the format and connection are resolved using the stock model methods.
     */
    private function usesStandardBatchDateSerialization(): bool
    {
        if (self::class !== Model::class || ! $this->usesStandardDateSerialization()) {
            return false;
        }

        static $standard = [];

        $class = static::class;

        if (isset($standard[$class])) {
            return $standard[$class];
        }

        $result = true;

        foreach (['getDateFormat', 'getConnection', 'resolveConnection', 'getConnectionName'] as $method) {
            if ((new ReflectionMethod($class, $method))->getDeclaringClass()->getName() !== self::class) {
                $result = false;

                break;
            }
        }

        if (count($standard) < 256) {
            $standard[$class] = $result;
        }

        return $result;
    }

    /**
     * Validate and format a complete UTC timestamp without allocating a date object.
     *
     * @param  mixed  $value
     */
    private function canonicalDateString($value): ?string
    {
        if (is_string($value) && strlen($value) === 19 &&
            preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/', $value) &&
            ($year = (int) substr($value, 0, 4)) > 1 && $year < 9999 &&
            checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), $year)) {
            $value[10] = 'T';

            return $value.'.000000Z';
        }

        return null;
    }

    /**
     * Serialize canonical UTC database timestamps without allocating a date object.
     *
     * @param  mixed  $value
     * @return string
     */
    private function serializeDateAttribute($value)
    {
        if (($serialized = $this->canonicalDateString($value)) !== null && $this->usesStandardDateSerialization()) {
            $format = $this->getDateFormat();
            if ($format === 'Y-m-d H:i:s') {
                $factory = Date::getFacadeRoot();

                if ($factory instanceof DateFactory && $factory::class === DateFactory::class &&
                    $factory->usesDefaultHandler() && date_default_timezone_get() === 'UTC' &&
                    Carbon::canSerializeDatabaseDates()) {
                    return $serialized;
                }
            }

            return $this->serializeDate($this->asDateTimeFromFormat($format, $value));
        }

        return $this->serializeDate($this->asDateTime($value));
    }

    /**
     * Check whether a model uses the standard date conversion and serialization hooks.
     */
    private function usesStandardDateSerialization(): bool
    {
        static $standard = [];

        $class = static::class;

        if (isset($standard[$class])) {
            return $standard[$class];
        }

        $result = (new ReflectionMethod($class, 'asDateTime'))->getDeclaringClass()->getName() === self::class &&
            (new ReflectionMethod($class, 'isStandardDateFormat'))->getDeclaringClass()->getName() === self::class &&
            (new ReflectionMethod($class, 'serializeDate'))->getDeclaringClass()->getName() === self::class;

        if (count($standard) < 256) {
            $standard[$class] = $result;
        }

        return $result;
    }

    /**
     * Add the mutated attributes to the attributes array.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $mutatedAttributes
     * @return array<string, mixed>
     */
    protected function addMutatedAttributesToArray(array $attributes, array $mutatedAttributes)
    {
        foreach ($mutatedAttributes as $key) {
            // We want to spin through all the mutated attributes for this model and call
            // the mutator for the attribute. We cache off every mutated attributes so
            // we don't have to constantly check on attributes that actually change.
            if (! array_key_exists($key, $attributes)) {
                continue;
            }

            // Next, we will call the mutator for this attribute so that we can get these
            // mutated attribute's actual values. After we finish mutating each of the
            // attributes we will return this final array of the mutated attributes.
            $attributes[$key] = $this->mutateAttributeForArray(
                $key, $attributes[$key]
            );
        }

        return $attributes;
    }

    /**
     * Add the casted attributes to the attributes array.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $mutatedAttributes
     * @return array<string, mixed>
     */
    protected function addCastAttributesToArray(array $attributes, array $mutatedAttributes)
    {
        $standard = null;

        foreach ($this->getCasts() as $key => $value) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }

            // Native values need no conversion, even when they came from a
            // mutator. Recheck the live declaration after any earlier caster.
            if (($attributes[$key] === null || is_scalar($attributes[$key])) &&
                is_string($value) && is_string($key) && ! is_numeric($key) &&
                (static::$castTypeCache[$value] ?? null) === $value &&
                ($standard ??= $this->usesStandardCastingMethods()) &&
                (($this->casts[$key] ?? null) === $value ||
                    ($this->primaryKey === $key && $this->incrementing && $this->keyType === $value &&
                        ! array_key_exists($key, $this->casts))) &&
                in_array($value, static::$primitiveCastTypes, true)) {
                $raw = $attributes[$key];

                if ($raw === null || match ($value) {
                    'bool', 'boolean' => is_bool($raw),
                    'int', 'integer' => is_int($raw),
                    'string' => is_string($raw),
                    default => false,
                }) {
                    continue;
                }

                if (in_array($value, ['int', 'integer', 'bool', 'boolean', 'string'], true)) {
                    if (! in_array($key, $mutatedAttributes)) {
                        $attributes[$key] = match ($value) {
                            'bool', 'boolean' => (bool) $raw,
                            'string' => (string) $raw,
                            default => (int) $raw,
                        };
                    }

                    continue;
                }
            }

            if (in_array($key, $mutatedAttributes)) {
                continue;
            }

            // Here we will cast the attribute. Then, if the cast is a date or datetime cast
            // then we will serialize the date for the array. This will convert the dates
            // to strings based on the date format specified for these Eloquent models.
            $attributes[$key] = $this->castAttribute(
                $key, $attributes[$key]
            );

            // If the attribute cast was a date or a datetime, we will serialize the date as
            // a string. This allows the developers to customize how dates are serialized
            // into an array without affecting how they are persisted into the storage.
            if (isset($attributes[$key]) && in_array($value, ['date', 'datetime', 'immutable_date', 'immutable_datetime'])) {
                $attributes[$key] = $this->serializeDate($attributes[$key]);
            }

            if (isset($attributes[$key]) && ($this->isCustomDateTimeCast($value) ||
                $this->isImmutableCustomDateTimeCast($value))) {
                $attributes[$key] = $attributes[$key]->format(explode(':', $value, 2)[1]);
            }

            if (in_array($this->getCastType($key), static::$primitiveCastTypes, true)) {
                if ($attributes[$key] instanceof Arrayable) {
                    $attributes[$key] = $attributes[$key]->toArray();
                }

                continue;
            }

            if ($attributes[$key] instanceof DateTimeInterface &&
                $this->isClassCastable($key)) {
                $attributes[$key] = $this->serializeDate($attributes[$key]);
            }

            if (isset($attributes[$key]) && $this->isClassSerializable($key)) {
                $attributes[$key] = $this->serializeClassCastableAttribute($key, $attributes[$key]);
            }

            if ($this->isEnumCastable($key) && (! ($attributes[$key] ?? null) instanceof Arrayable)) {
                $attributes[$key] = isset($attributes[$key]) ? $this->getStorableEnumValue($this->castsForAttribute($key)[$key], $attributes[$key]) : null;
            }

            if ($attributes[$key] instanceof Arrayable) {
                $attributes[$key] = $attributes[$key]->toArray();
            }
        }

        return $attributes;
    }

    /**
     * Check whether casting uses the framework's standard methods.
     */
    private function usesStandardCastingMethods(): bool
    {
        if (! $this instanceof Model) {
            return false;
        }

        static $standard = [];

        $class = static::class;

        if (isset($standard[$class])) {
            return $standard[$class];
        }

        $result = $this->usesPlainCastMap();

        foreach ([
            'getCastType', 'castAttribute', 'fromFloat', 'hasCast', 'isEncryptedCastable',
            'isCustomDateTimeCast', 'isImmutableCustomDateTimeCast',
            'isClassSerializable', 'isClassCastable', 'isEnumCastable', 'parseCasterClass',
        ] as $method) {
            if ((new ReflectionMethod($class, $method))->getDeclaringClass()->getName() !== self::class) {
                $result = false;

                break;
            }
        }

        if (count($standard) < 256) {
            $standard[$class] = $result;
        }

        return $result;
    }

    /**
     * Get an attribute array of all arrayable attributes.
     *
     * @return array<string, mixed>
     */
    protected function getArrayableAttributes()
    {
        return $this->getArrayableItems($this->getAttributes());
    }

    /**
     * Get all of the appendable values that are arrayable.
     *
     * @return array
     */
    protected function getArrayableAppends()
    {
        $appends = $this->getAppends();

        if (! count($appends)) {
            return [];
        }

        return $this->getArrayableItems(
            array_combine($appends, $appends)
        );
    }

    /**
     * Get the model's relationships in array form.
     *
     * @return array
     */
    public function relationsToArray()
    {
        $attributes = [];

        foreach ($this->getArrayableRelations() as $key => $value) {
            // If the values implement the Arrayable interface we can just call this
            // toArray method on the instances which will convert both models and
            // collections to their proper array form and we'll set the values.
            $hasRelation = $value instanceof Arrayable || $value === null;

            if ($value instanceof Arrayable) {
                $relation = $value->toArray();
            }

            // If the value is null, we'll still go ahead and set it in this list of
            // attributes, since null is used to represent empty relationships if
            // it has a has one or belongs to type relationships on the models.
            elseif (is_null($value)) {
                $relation = $value;
            }

            // If the relationships snake-casing is enabled, we will snake case this
            // key so that the relation attribute is snake cased in this returned
            // array to the developers, making this consistent with attributes.
            if (static::$snakeAttributes) {
                $key = Str::snake($key);
            }

            // If the relation value has been set, we will set it on this attributes
            // list for returning. If it was not arrayable or null, we'll not set
            // the value on the array because it is some type of invalid value.
            if ($hasRelation) {
                $attributes[$key] = $relation;
            }

            unset($relation);
        }

        return $attributes;
    }

    /**
     * Get an attribute array of all arrayable relations.
     *
     * @return array
     */
    protected function getArrayableRelations()
    {
        return $this->getArrayableItems($this->relations);
    }

    /**
     * Get an attribute array of all arrayable values.
     *
     * @return array
     */
    protected function getArrayableItems(array $values)
    {
        if (count($this->getVisible()) > 0) {
            $values = array_intersect_key($values, array_flip($this->getVisible()));
        }

        if (count($this->getHidden()) > 0) {
            $values = array_diff_key($values, array_flip($this->getHidden()));
        }

        return $values;
    }

    /**
     * Determine whether an attribute exists on the model.
     *
     * @param  string  $key
     * @return bool
     */
    public function hasAttribute($key)
    {
        if (! $key) {
            return false;
        }

        return array_key_exists($key, $this->attributes) ||
            array_key_exists($key, $this->casts) ||
            $this->hasGetMutator($key) ||
            $this->hasAttributeMutator($key) ||
            $this->isClassCastable($key);
    }

    /**
     * Get an attribute from the model.
     *
     * @param  string  $key
     * @return mixed
     */
    public function getAttribute($key)
    {
        if (! $key) {
            return;
        }

        if (self::class === Model::class && is_string($key) && ! is_numeric($key) &&
            $this->classCastCache === [] && $this->attributeCastCache === [] &&
            array_key_exists($key, $this->attributes) && self::supportsScalarBatchHydration(static::class)) {
            if (! isset(static::$mutatorCache[static::class])) {
                static::cacheMutatedAttributes($this);
            }

            $mutators = static::$mutatorCache[static::class];

            if ($mutators === [] ||
                ($mutators === ['use_factory']
                    ? (($key[0] !== 'u' && $key[0] !== 'U') || strtolower(str_replace(['_', '-', ' '], '', $key)) !== 'usefactory')
                    : ! self::isCachedMutatedAttribute(static::class, $mutators, $key))) {
                $value = $this->attributes[$key];
                $defaultPrimitiveCasts = static::$primitiveCastTypes === self::$primitiveCastTypes;

                if (isset($this->casts[$key])) {
                    $castType = $this->casts[$key];

                    if (is_string($castType) &&
                        (! isset(static::$castTypeCache[$castType]) || static::$castTypeCache[$castType] === $castType)) {
                        if ($value === null) {
                            if ($defaultPrimitiveCasts
                                ? match ($castType) {
                                    'int', 'integer', 'real', 'float', 'double', 'string', 'bool', 'boolean',
                                    'datetime', 'immutable_datetime', 'date', 'immutable_date' => true,
                                    default => false,
                                }
                                : in_array($castType, static::$primitiveCastTypes, true)) {
                                return null;
                            }
                        } elseif ($castType === 'int' || $castType === 'integer') {
                            if (is_scalar($value) && ($defaultPrimitiveCasts || in_array($castType, static::$primitiveCastTypes, true))) {
                                return (int) $value;
                            }
                        } elseif ($castType === 'bool' || $castType === 'boolean') {
                            if (is_scalar($value) && ($defaultPrimitiveCasts || in_array($castType, static::$primitiveCastTypes, true))) {
                                return (bool) $value;
                            }
                        } elseif ($castType === 'string') {
                            if (is_scalar($value) && ($defaultPrimitiveCasts || in_array($castType, static::$primitiveCastTypes, true))) {
                                return (string) $value;
                            }
                        } elseif ($castType === 'real' || $castType === 'float' || $castType === 'double') {
                            if ($defaultPrimitiveCasts || in_array($castType, static::$primitiveCastTypes, true)) {
                                if (is_float($value) || is_int($value)) {
                                    return (float) $value;
                                }

                                if (is_string($value)) {
                                    return match ($value) {
                                        'Infinity' => INF,
                                        '-Infinity' => -INF,
                                        'NaN' => NAN,
                                        default => (float) $value,
                                    };
                                }
                            }
                        }
                    }
                } elseif ($this->incrementing && $key === $this->primaryKey) {
                    $type = $this->keyType;

                    if (($type === 'int' || $type === 'integer') &&
                        (! isset(static::$castTypeCache[$type]) || static::$castTypeCache[$type] === $type) &&
                        ($defaultPrimitiveCasts || in_array($type, static::$primitiveCastTypes, true)) &&
                        ($value === null || is_int($value) || is_string($value))) {
                        return $value === null ? null : (int) $value;
                    }
                } elseif ($value === null || ! $this->timestamps ||
                    ($key != static::CREATED_AT && $key != static::UPDATED_AT)) {
                    return $value;
                }
            }
        }

        // If the attribute exists in the attribute array or has a "get" mutator we will
        // get the attribute's value. Otherwise, we will proceed as if the developers
        // are asking for a relationship's value. This covers both types of values.
        if ($this->hasAttribute($key)) {
            return $this->getAttributeValue($key);
        }

        // Here we will determine if the model base class itself contains this given key
        // since we don't want to treat any of those methods as relationships because
        // they are all intended as helper methods and none of these are relations.
        if (method_exists(self::class, $key)) {
            return $this->throwMissingAttributeExceptionIfApplicable($key);
        }

        return $this->isRelation($key) || $this->relationLoaded($key)
            ? $this->getRelationValue($key)
            : $this->throwMissingAttributeExceptionIfApplicable($key);
    }

    /**
     * Either throw a missing attribute exception or return null depending on Eloquent's configuration.
     *
     * @param  string  $key
     * @return null
     *
     * @throws \Illuminate\Database\Eloquent\MissingAttributeException
     */
    protected function throwMissingAttributeExceptionIfApplicable($key)
    {
        if ($this->exists &&
            ! $this->wasRecentlyCreated &&
            static::preventsAccessingMissingAttributes()) {
            $exception = new MissingAttributeException($this, $key);

            if (isset(static::$missingAttributeViolationCallback)) {
                return call_user_func(static::$missingAttributeViolationCallback, $this, $key, $exception);
            }

            throw $exception;
        }

        return null;
    }

    /**
     * Get a plain attribute (not a relationship).
     *
     * @param  string  $key
     * @return mixed
     */
    public function getAttributeValue($key)
    {
        return $this->transformModelValue($key, $this->getAttributeFromArray($key));
    }

    /**
     * Get an attribute from the $attributes array.
     *
     * @param  string  $key
     * @return mixed
     */
    protected function getAttributeFromArray($key)
    {
        $this->mergeAttributeFromCachedCasts($key);

        return $this->attributes[$key] ?? null;
    }

    /**
     * Get a relationship.
     *
     * @param  string  $key
     * @return mixed
     */
    public function getRelationValue($key)
    {
        // If the key already exists in the relationships array, it just means the
        // relationship has already been loaded, so we'll just return it out of
        // here because there is no need to query within the relations twice.
        if ($this->relationLoaded($key)) {
            return $this->relations[$key];
        }

        if (! $this->isRelation($key)) {
            return;
        }

        if ($this->attemptToAutoloadRelation($key)) {
            return $this->relations[$key];
        }

        if ($this->preventsLazyLoading) {
            $this->handleLazyLoadingViolation($key);
        } elseif ($this instanceof Model && RelationBatch::load($this, $key)) {
            return $this->relations[$key];
        }

        // If the "attribute" exists as a method on the model, we will just assume
        // it is a relationship and will load and return results from the query
        // and hydrate the relationship's value on the "relationships" array.
        return $this->getRelationshipFromMethod($key);
    }

    /**
     * Determine if the given key is a relationship method on the model.
     *
     * @param  string  $key
     * @return bool
     */
    public function isRelation($key)
    {
        if ($this->hasAttributeMutator($key)) {
            return false;
        }

        return method_exists($this, $key) ||
               $this->relationResolver(static::class, $key);
    }

    /**
     * Handle a lazy loading violation.
     *
     * @param  string  $key
     * @return mixed
     *
     * @throws \Illuminate\Database\LazyLoadingViolationException
     */
    protected function handleLazyLoadingViolation($key)
    {
        $exception = new LazyLoadingViolationException($this, $key);

        if (isset(static::$lazyLoadingViolationCallback)) {
            return call_user_func(
                static::$lazyLoadingViolationCallback, $this, $key, $exception
            );
        }

        if (! $this->exists || $this->wasRecentlyCreated) {
            return;
        }

        throw $exception;
    }

    /**
     * Get a relationship value from a method.
     *
     * @param  string  $method
     * @return mixed
     *
     * @throws \LogicException
     */
    protected function getRelationshipFromMethod($method)
    {
        $relation = Relation::withConstraintsForNestedRelation(fn () => $this->$method());

        if (! $relation instanceof Relation) {
            if (is_null($relation)) {
                throw new LogicException(sprintf(
                    '%s::%s must return a relationship instance, but "null" was returned. Was the "return" keyword used?', static::class, $method
                ));
            }

            throw new LogicException(sprintf(
                '%s::%s must return a relationship instance.', static::class, $method
            ));
        }

        return tap($relation->getResults(), function ($results) use ($method): void {
            $this->setRelation($method, $results);
        });
    }

    /**
     * Determine if a get mutator exists for an attribute.
     *
     * @param  string  $key
     * @return bool
     */
    public function hasGetMutator($key)
    {
        return method_exists($this, 'get'.Str::studly($key).'Attribute');
    }

    /**
     * Determine if a "Attribute" return type marked mutator exists for an attribute.
     *
     * @param  string  $key
     * @return bool
     */
    public function hasAttributeMutator($key)
    {
        if (isset(static::$attributeMutatorCache[$this::class][$key])) {
            return static::$attributeMutatorCache[$this::class][$key];
        }

        if (! method_exists($this, $method = Str::camel($key))) {
            return static::$attributeMutatorCache[$this::class][$key] = false;
        }

        $returnType = (new ReflectionMethod($this, $method))->getReturnType();

        return static::$attributeMutatorCache[$this::class][$key] =
                    $returnType instanceof ReflectionNamedType &&
                    $returnType->getName() === Attribute::class;
    }

    /**
     * Determine if a "Attribute" return type marked get mutator exists for an attribute.
     *
     * @param  string  $key
     * @return bool
     */
    public function hasAttributeGetMutator($key)
    {
        if (isset(static::$getAttributeMutatorCache[$this::class][$key])) {
            return static::$getAttributeMutatorCache[$this::class][$key];
        }

        if (! $this->hasAttributeMutator($key)) {
            return static::$getAttributeMutatorCache[$this::class][$key] = false;
        }

        return static::$getAttributeMutatorCache[$this::class][$key] = is_callable($this->{Str::camel($key)}()->get);
    }

    /**
     * Determine if any get mutator exists for an attribute.
     *
     * @param  string  $key
     * @return bool
     */
    public function hasAnyGetMutator($key)
    {
        return $this->hasGetMutator($key) || $this->hasAttributeGetMutator($key);
    }

    /**
     * Get the value of an attribute using its mutator.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function mutateAttribute($key, $value)
    {
        $this->mergeAttributesFromCachedCasts();

        return $this->{'get'.Str::studly($key).'Attribute'}($value);
    }

    /**
     * Get the value of an "Attribute" return type marked attribute using its mutator.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function mutateAttributeMarkedAttribute($key, $value)
    {
        if (array_key_exists($key, $this->attributeCastCache)) {
            return $this->attributeCastCache[$key];
        }

        $this->mergeAttributesFromCachedCasts();

        $attribute = $this->{Str::camel($key)}();

        $value = call_user_func($attribute->get ?: function ($value) {
            return $value;
        }, $value, $this->attributes);

        if ($attribute->withCaching || (is_object($value) && $attribute->withObjectCaching)) {
            $this->attributeCastCache[$key] = $value;
        } else {
            unset($this->attributeCastCache[$key]);
        }

        return $value;
    }

    /**
     * Get the value of an attribute using its mutator for array conversion.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function mutateAttributeForArray($key, $value)
    {
        if ($this->isClassCastable($key)) {
            $value = $this->getClassCastableAttributeValue($key, $value);
        } elseif (isset(static::$getAttributeMutatorCache[$this::class][$key]) &&
                  static::$getAttributeMutatorCache[$this::class][$key] === true) {
            $value = $this->mutateAttributeMarkedAttribute($key, $value);

            $value = $value instanceof DateTimeInterface
                ? $this->serializeDate($value)
                : $value;
        } else {
            $value = $this->mutateAttribute($key, $value);
        }

        return $value instanceof Arrayable ? $value->toArray() : $value;
    }

    /**
     * Merge new casts with existing casts on the model.
     *
     * @param  array  $casts
     * @return $this
     */
    public function mergeCasts($casts)
    {
        $casts = $this->ensureCastsAreStringValues($casts);

        if ($this->casts === [] && $casts === []) {
            return $this;
        }

        if (is_array($casts) && $this->casts === $casts) {
            // Hydrated models commonly inherit the same cast map. Share it
            // until a model changes its casts, while preserving numeric-key merging.
            $stringKeys = true;

            foreach ($casts as $key => $cast) {
                if (is_int($key)) {
                    $stringKeys = false;

                    break;
                }
            }

            if ($stringKeys) {
                $this->casts = $casts;

                return $this;
            }
        }

        $this->casts = array_merge($this->casts, $casts);

        return $this;
    }

    /**
     * Ensure that the given casts are strings.
     *
     * @param  array  $casts
     * @return array
     *
     * @throws \InvalidArgumentException
     */
    protected function ensureCastsAreStringValues($casts)
    {
        foreach ($casts as $attribute => $cast) {
            if (is_object($cast)) {
                if (! $cast instanceof Stringable) {
                    throw new InvalidArgumentException(
                        "The cast object for the {$attribute} attribute must implement Stringable."
                    );
                }

                $casts[$attribute] = (string) $cast;
            } elseif (is_array($cast)) {
                if (count($cast) === 1) {
                    $casts[$attribute] = $cast[0];
                } else {
                    $castClass = array_shift($cast);

                    $casts[$attribute] = $castClass.':'.implode(',', $cast);
                }
            }
        }

        return $casts;
    }

    /**
     * Cast an attribute to a native PHP type.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function castAttribute($key, $value)
    {
        $castType = $this->getCastType($key);

        if (is_null($value) && in_array($castType, static::$primitiveCastTypes)) {
            return $value;
        }

        // If the key is one of the encrypted castable types, we'll first decrypt
        // the value and update the cast type so we may leverage the following
        // logic for casting this value to any additionally specified types.
        if ($this->isEncryptedCastable($key)) {
            $value = $this->fromEncryptedString($value);

            $castType = Str::after($castType, 'encrypted:');
        }

        switch ($castType) {
            case 'int':
            case 'integer':
                return (int) $value;
            case 'real':
            case 'float':
            case 'double':
                return $this->fromFloat($value);
            case 'decimal':
                return $this->asDecimal($value, explode(':', $this->getCasts()[$key], 2)[1]);
            case 'string':
                return (string) $value;
            case 'bool':
            case 'boolean':
                return (bool) $value;
            case 'object':
                return $this->fromJson($value, true);
            case 'array':
            case 'json':
            case 'json:unicode':
                return $this->fromJson($value);
            case 'collection':
                return new BaseCollection($this->fromJson($value));
            case 'date':
                return $this->asDate($value);
            case 'datetime':
            case 'custom_datetime':
                return $this->asDateTime($value);
            case 'immutable_date':
                return $this->asDate($value)->toImmutable();
            case 'immutable_custom_datetime':
            case 'immutable_datetime':
                return $this->asDateTime($value)->toImmutable();
            case 'timestamp':
                return $this->asTimestamp($value);
        }

        if ($this->isEnumCastable($key)) {
            return $this->getEnumCastableAttributeValue($key, $value);
        }

        if ($this->isClassCastable($key)) {
            return $this->getClassCastableAttributeValue($key, $value);
        }

        return $value;
    }

    /**
     * Cast the given attribute using a custom cast class.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function getClassCastableAttributeValue($key, $value)
    {
        $caster = $this->resolveCasterClass($key);

        $objectCachingDisabled = $caster->withoutObjectCaching ?? false;

        if (isset($this->classCastCache[$key]) && ! $objectCachingDisabled) {
            return $this->classCastCache[$key];
        } else {
            $value = $caster instanceof CastsInboundAttributes
                ? $value
                : $caster->get($this, $key, $value, $this->attributes);

            if ($caster instanceof CastsInboundAttributes ||
                ! is_object($value) ||
                $objectCachingDisabled) {
                unset($this->classCastCache[$key]);
            } else {
                $this->classCastCache[$key] = $value;
            }

            return $value;
        }
    }

    /**
     * Cast the given attribute to an enum.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function getEnumCastableAttributeValue($key, $value)
    {
        if (is_null($value)) {
            return;
        }

        $castType = $this->castsForAttribute($key)[$key];

        if ($value instanceof $castType) {
            return $value;
        }

        return $this->getEnumCaseFromValue($castType, $value);
    }

    /**
     * Get the type of cast for a model attribute.
     *
     * @param  string  $key
     * @return string
     */
    protected function getCastType($key)
    {
        $castType = $this->castsForAttribute($key)[$key];

        if (isset(static::$castTypeCache[$castType])) {
            return static::$castTypeCache[$castType];
        }

        if ($this->isCustomDateTimeCast($castType)) {
            $convertedCastType = 'custom_datetime';
        } elseif ($this->isImmutableCustomDateTimeCast($castType)) {
            $convertedCastType = 'immutable_custom_datetime';
        } elseif ($this->isDecimalCast($castType)) {
            $convertedCastType = 'decimal';
        } elseif (class_exists($castType)) {
            $convertedCastType = $castType;
        } else {
            $convertedCastType = trim(strtolower($castType));
        }

        return static::$castTypeCache[$castType] = $convertedCastType;
    }

    /**
     * Increment or decrement the given attribute using the custom cast class.
     *
     * @param  string  $method
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function deviateClassCastableAttribute($method, $key, $value)
    {
        return $this->resolveCasterClass($key)->{$method}(
            $this, $key, $value, $this->attributes
        );
    }

    /**
     * Serialize the given attribute using the custom cast class.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function serializeClassCastableAttribute($key, $value)
    {
        return $this->resolveCasterClass($key)->serialize(
            $this, $key, $value, $this->attributes
        );
    }

    /**
     * Compare two values for the given attribute using the custom cast class.
     *
     * @param  string  $key
     * @param  mixed  $original
     * @param  mixed  $value
     * @return bool
     */
    protected function compareClassCastableAttribute($key, $original, $value)
    {
        return $this->resolveCasterClass($key)->compare(
            $this, $key, $original, $value
        );
    }

    /**
     * Determine if the cast type is a custom date time cast.
     *
     * @param  string  $cast
     * @return bool
     */
    protected function isCustomDateTimeCast($cast)
    {
        return str_starts_with($cast, 'date:') ||
                str_starts_with($cast, 'datetime:');
    }

    /**
     * Determine if the cast type is an immutable custom date time cast.
     *
     * @param  string  $cast
     * @return bool
     */
    protected function isImmutableCustomDateTimeCast($cast)
    {
        return str_starts_with($cast, 'immutable_date:') ||
                str_starts_with($cast, 'immutable_datetime:');
    }

    /**
     * Determine if the cast type is a decimal cast.
     *
     * @param  string  $cast
     * @return bool
     */
    protected function isDecimalCast($cast)
    {
        return str_starts_with($cast, 'decimal:');
    }

    /**
     * Set a given attribute on the model.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    public function setAttribute($key, $value)
    {
        // First we will check for the presence of a mutator for the set operation
        // which simply lets the developers tweak the attribute as it is set on
        // this model, such as "json_encoding" a listing of data for storage.
        if ($this->hasSetMutator($key)) {
            return $this->setMutatedAttributeValue($key, $value);
        } elseif ($this->hasAttributeSetMutator($key)) {
            return $this->setAttributeMarkedMutatedAttributeValue($key, $value);
        }

        // If an attribute is listed as a "date", we'll convert it from a DateTime
        // instance into a form proper for storage on the database tables using
        // the connection grammar's date format. We will auto set the values.
        elseif (! is_null($value) && $this->isDateAttribute($key)) {
            $value = $this->fromDateTime($value);
        }

        if ($this->isEnumCastable($key)) {
            $this->setEnumCastableAttribute($key, $value);

            return $this;
        }

        if ($this->isClassCastable($key)) {
            $this->setClassCastableAttribute($key, $value);

            return $this;
        }

        if (! is_null($value) && $this->isJsonCastable($key)) {
            $value = $this->castAttributeAsJson($key, $value);
        }

        // If this attribute contains a JSON ->, we'll set the proper value in the
        // attribute's underlying array. This takes care of properly nesting an
        // attribute in the array's value in the case of deeply nested items.
        if (str_contains($key, '->')) {
            return $this->fillJsonAttribute($key, $value);
        }

        if (! is_null($value) && $this->isEncryptedCastable($key)) {
            $value = $this->castAttributeAsEncryptedString($key, $value);
        }

        if (! is_null($value) && $this->hasCast($key, 'hashed')) {
            $value = $this->castAttributeAsHashedString($key, $value);
        }

        $this->attributes[$key] = $value;

        unset($this->attributeCastCache[$key]);

        return $this;
    }

    /**
     * Determine if a set mutator exists for an attribute.
     *
     * @param  string  $key
     * @return bool
     */
    public function hasSetMutator($key)
    {
        return method_exists($this, 'set'.Str::studly($key).'Attribute');
    }

    /**
     * Determine if an "Attribute" return type marked set mutator exists for an attribute.
     *
     * @param  string  $key
     * @return bool
     */
    public function hasAttributeSetMutator($key)
    {
        $class = $this::class;

        if (isset(static::$setAttributeMutatorCache[$class][$key])) {
            return static::$setAttributeMutatorCache[$class][$key];
        }

        if (! method_exists($this, $method = Str::camel($key))) {
            return static::$setAttributeMutatorCache[$class][$key] = false;
        }

        $returnType = (new ReflectionMethod($this, $method))->getReturnType();

        return static::$setAttributeMutatorCache[$class][$key] =
                    $returnType instanceof ReflectionNamedType &&
                    $returnType->getName() === Attribute::class &&
                    is_callable($this->{$method}()->set);
    }

    /**
     * Set the value of an attribute using its mutator.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function setMutatedAttributeValue($key, $value)
    {
        $this->mergeAttributesFromCachedCasts();

        return $this->{'set'.Str::studly($key).'Attribute'}($value);
    }

    /**
     * Set the value of a "Attribute" return type marked attribute using its mutator.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function setAttributeMarkedMutatedAttributeValue($key, $value)
    {
        $this->mergeAttributesFromCachedCasts();

        $attribute = $this->{Str::camel($key)}();

        $callback = $attribute->set ?: function ($value) use ($key): void {
            $this->attributes[$key] = $value;
        };

        $this->attributes = array_merge(
            $this->attributes,
            $this->normalizeCastClassResponse(
                $key, $callback($value, $this->attributes)
            )
        );

        if ($attribute->withCaching || (is_object($value) && $attribute->withObjectCaching)) {
            $this->attributeCastCache[$key] = $value;
        } else {
            unset($this->attributeCastCache[$key]);
        }

        return $this;
    }

    /**
     * Determine if the given attribute is a date or date castable.
     *
     * @param  string  $key
     * @return bool
     */
    protected function isDateAttribute($key)
    {
        return in_array($key, $this->getDates(), true) ||
            $this->isDateCastable($key);
    }

    /**
     * Set a given JSON attribute on the model.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return $this
     */
    public function fillJsonAttribute($key, $value)
    {
        [$key, $path] = explode('->', $key, 2);

        $this->mergeAttributeFromCachedCasts($key);

        $value = $this->castAttributeAsJson($key, $this->getArrayAttributeWithValue(
            $path, $key, $value
        ));

        $this->attributes[$key] = match (true) {
            $this->isEncryptedCastable($key) => $this->castAttributeAsEncryptedString($key, $value),
            $this->isEncryptedClassCastable($key) => Crypt::encryptString($value),
            default => $value,
        };

        if ($this->isClassCastable($key)) {
            unset($this->classCastCache[$key]);
        }

        unset($this->attributeCastCache[$key]);

        return $this;
    }

    /**
     * Set the value of a class castable attribute.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return void
     */
    protected function setClassCastableAttribute($key, $value)
    {
        $caster = $this->resolveCasterClass($key);

        $this->attributes = array_replace(
            $this->attributes,
            $this->normalizeCastClassResponse($key, $caster->set(
                $this, $key, $value, $this->attributes
            ))
        );

        if ($caster instanceof CastsInboundAttributes ||
            ! is_object($value) ||
            ($caster->withoutObjectCaching ?? false)) {
            unset($this->classCastCache[$key]);
        } else {
            $this->classCastCache[$key] = $value;
        }
    }

    /**
     * Set the value of an enum castable attribute.
     *
     * @param  string  $key
     * @param  \UnitEnum|string|int|null  $value
     * @return void
     */
    protected function setEnumCastableAttribute($key, $value)
    {
        $enumClass = $this->getCasts()[$key];

        if (! isset($value)) {
            $this->attributes[$key] = null;
        } elseif (is_object($value)) {
            $this->attributes[$key] = $this->getStorableEnumValue($enumClass, $value);
        } else {
            $this->attributes[$key] = $this->getStorableEnumValue(
                $enumClass, $this->getEnumCaseFromValue($enumClass, $value)
            );
        }
    }

    /**
     * Get an enum case instance from a given class and value.
     *
     * @param  string  $enumClass
     * @param  string|int  $value
     * @return \UnitEnum
     */
    protected function getEnumCaseFromValue($enumClass, $value)
    {
        return is_subclass_of($enumClass, BackedEnum::class)
            ? $enumClass::from($value)
            : constant($enumClass.'::'.$value);
    }

    /**
     * Get the storable value from the given enum.
     *
     * @param  string  $expectedEnum
     * @param  \UnitEnum  $value
     * @return string|int
     *
     * @throws \ValueError
     */
    protected function getStorableEnumValue($expectedEnum, $value)
    {
        if (! $value instanceof $expectedEnum) {
            throw new ValueError(sprintf('Value [%s] is not of the expected enum type [%s].', var_export($value, true), $expectedEnum));
        }

        return enum_value($value);
    }

    /**
     * Get an array attribute with the given key and value set.
     *
     * @param  string  $path
     * @param  string  $key
     * @param  mixed  $value
     * @return array
     */
    protected function getArrayAttributeWithValue($path, $key, $value)
    {
        return tap($this->getArrayAttributeByKey($key), function (&$array) use ($path, $value): void {
            Arr::set($array, str_replace('->', '.', $path), $value);
        });
    }

    /**
     * Get an array attribute or return an empty array if it is not set.
     *
     * @param  string  $key
     * @return array
     */
    protected function getArrayAttributeByKey($key)
    {
        if (! isset($this->attributes[$key])) {
            return [];
        }

        return $this->fromJson(match (true) {
            $this->isEncryptedCastable($key) => $this->fromEncryptedString($this->attributes[$key]),
            $this->isEncryptedClassCastable($key) => Crypt::decryptString($this->attributes[$key]),
            default => $this->attributes[$key],
        });
    }

    /**
     * Cast the given attribute to JSON.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return string
     *
     * @throws \Illuminate\Database\Eloquent\JsonEncodingException
     */
    protected function castAttributeAsJson($key, $value)
    {
        $value = $this->asJson($value, $this->getJsonCastFlags($key));

        if ($value === false) {
            throw JsonEncodingException::forAttribute(
                $this, $key, json_last_error_msg()
            );
        }

        return $value;
    }

    /**
     * Get the JSON casting flags for the given attribute.
     *
     * @param  string  $key
     * @return int
     */
    protected function getJsonCastFlags($key)
    {
        $flags = 0;

        if ($this->hasCast($key, ['json:unicode'])) {
            $flags |= JSON_UNESCAPED_UNICODE;
        }

        return $flags;
    }

    /**
     * Encode the given value as JSON.
     *
     * @param  mixed  $value
     * @param  int  $flags
     * @return string
     */
    protected function asJson($value, $flags = 0)
    {
        return Json::encode($value, $flags);
    }

    /**
     * Decode the given JSON back into an array or object.
     *
     * @param  string|null  $value
     * @param  bool  $asObject
     * @return mixed
     */
    public function fromJson($value, $asObject = false)
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Json::decode($value, ! $asObject);
    }

    /**
     * Decrypt the given encrypted string.
     *
     * @param  string  $value
     * @return mixed
     */
    public function fromEncryptedString($value)
    {
        return static::currentEncrypter()->decrypt($value, false);
    }

    /**
     * Cast the given attribute to an encrypted string.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return string
     */
    protected function castAttributeAsEncryptedString($key, #[\SensitiveParameter] $value)
    {
        return static::currentEncrypter()->encrypt($value, false);
    }

    /**
     * Set the encrypter instance that will be used to encrypt attributes.
     *
     * @param  \Illuminate\Contracts\Encryption\Encrypter|null  $encrypter
     * @return void
     */
    public static function encryptUsing($encrypter)
    {
        static::$encrypter = $encrypter;
    }

    /**
     * Get the current encrypter being used by the model.
     *
     * @return \Illuminate\Contracts\Encryption\Encrypter
     */
    public static function currentEncrypter()
    {
        return static::$encrypter ?? Crypt::getFacadeRoot();
    }

    /**
     * Cast the given attribute to a hashed string.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return string|null
     *
     * @throws \RuntimeException
     */
    protected function castAttributeAsHashedString($key, #[\SensitiveParameter] $value)
    {
        if ($value === null) {
            return null;
        }

        if (! Hash::isHashed($value)) {
            return Hash::make($value);
        }

        /** @phpstan-ignore staticMethod.notFound */
        if (! Hash::verifyConfiguration($value)) {
            throw new RuntimeException("Could not verify the hashed value's configuration.");
        }

        return $value;
    }

    /**
     * Decode the given float.
     *
     * @param  mixed  $value
     * @return mixed
     */
    public function fromFloat($value)
    {
        return match ((string) $value) {
            'Infinity' => INF,
            '-Infinity' => -INF,
            'NaN' => NAN,
            default => (float) $value,
        };
    }

    /**
     * Return a decimal as string.
     *
     * @param  float|string  $value
     * @param  int  $decimals
     * @return string
     *
     * @throws \Illuminate\Support\Exceptions\MathException
     */
    protected function asDecimal($value, $decimals)
    {
        $value = (string) $value;

        if (preg_match('/e([+-]?\d+)$/i', $value, $matches) && abs((int) $matches[1]) > 1000) {
            throw new MathException('Unable to cast value to a decimal.');
        }

        try {
            return (string) BigDecimal::of($value)->toScale($decimals, RoundingMode::HalfUp);
        } catch (BrickMathException $e) {
            throw new MathException('Unable to cast value to a decimal.', previous: $e);
        }
    }

    /**
     * Return a timestamp as DateTime object with time set to 00:00:00.
     *
     * @param  mixed  $value
     * @return \Illuminate\Support\Carbon
     */
    protected function asDate($value)
    {
        return $this->asDateTime($value)->startOfDay();
    }

    /**
     * Return a timestamp as DateTime object.
     *
     * @param  mixed  $value
     * @return \Illuminate\Support\Carbon
     */
    protected function asDateTime($value)
    {
        // If this value is already a Carbon instance, we shall just return it as is.
        // This prevents us having to re-instantiate a Carbon instance when we know
        // it already is one, which wouldn't be fulfilled by the DateTime check.
        if ($value instanceof CarbonInterface) {
            return Date::instance($value);
        }

        // If the value is already a DateTime instance, we will just skip the rest of
        // these checks since they will be a waste of time, and hinder performance
        // when checking the field. We will just return the DateTime right away.
        if ($value instanceof DateTimeInterface) {
            return Date::parse(
                $value->format('Y-m-d H:i:s.u'), $value->getTimezone()
            );
        }

        // If this value is an integer, we will assume it is a UNIX timestamp's value
        // and format a Carbon object from this timestamp. This allows flexibility
        // when defining your date fields as they might be UNIX timestamps here.
        if (is_numeric($value)) {
            return Date::createFromTimestamp($value, date_default_timezone_get());
        }

        // If the value is in simply year, month, day format, we will instantiate the
        // Carbon instances from that format. Again, this provides for simple date
        // fields on the database, while still supporting Carbonized conversion.
        if ($this->isStandardDateFormat($value)) {
            return Date::instance(Carbon::createFromFormat('Y-m-d', $value)->startOfDay());
        }

        return $this->asDateTimeFromFormat($this->getDateFormat(), $value);
    }

    /**
     * @param  string  $format
     * @param  mixed  $value
     * @return \Illuminate\Support\Carbon
     */
    private function asDateTimeFromFormat($format, $value)
    {
        // Finally, we will just assume this date is in the format used by default on
        // the database connection and use that format to create the Carbon object
        // that is returned back out to the developers after we convert it here.
        try {
            $date = Date::createFromFormat($format, $value);
        } catch (InvalidArgumentException) {
            $date = false;
        }

        return $date ?: Date::parse($value);
    }

    /**
     * Determine if the given value is a standard date format.
     *
     * @param  string  $value
     * @return bool
     */
    protected function isStandardDateFormat($value)
    {
        return preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value);
    }

    /**
     * Convert a DateTime to a storable string.
     *
     * @param  mixed  $value
     * @return string|null
     */
    public function fromDateTime($value)
    {
        return empty($value) ? $value : $this->asDateTime($value)->format(
            $this->getDateFormat()
        );
    }

    /**
     * Return a timestamp as unix timestamp.
     *
     * @param  mixed  $value
     * @return int
     */
    protected function asTimestamp($value)
    {
        return $this->asDateTime($value)->getTimestamp();
    }

    /**
     * Prepare a date for array / JSON serialization.
     *
     * @return string
     */
    protected function serializeDate(DateTimeInterface $date)
    {
        if ($date::class === Carbon::class || $date::class === CarbonImmutable::class) {
            $year = (int) $date->rawFormat('Y');

            // Standard ISO dates can be formatted directly without parsing ISO tokens.
            // Leave boundary years to Carbon, including its expanded year formatting.
            if ($year > 1 && $year < 9999) {
                if ($date->getOffset() !== 0) {
                    $date = $date->avoidMutation()->utc();
                }

                // Copy the formatted value to release DateTime's oversized string buffer.
                return str_repeat($date->rawFormat('Y-m-d\TH:i:s.u\Z'), 1);
            }
        }

        return $date instanceof DateTimeImmutable ?
            CarbonImmutable::instance($date)->toJSON() :
            Carbon::instance($date)->toJSON();
    }

    /**
     * Get the attributes that should be converted to dates.
     *
     * @return array<int, string|null>
     */
    public function getDates()
    {
        return $this->usesTimestamps() ? [
            $this->getCreatedAtColumn(),
            $this->getUpdatedAtColumn(),
        ] : [];
    }

    /**
     * Get the format for database stored dates.
     *
     * @return string
     */
    public function getDateFormat()
    {
        return $this->dateFormat ?: $this->getConnection()->getQueryGrammar()->getDateFormat();
    }

    /**
     * Set the date format used by the model.
     *
     * @param  string  $format
     * @return $this
     */
    public function setDateFormat($format)
    {
        $this->dateFormat = $format;

        return $this;
    }

    /**
     * Determine whether an attribute should be cast to a native type.
     *
     * @param  string  $key
     * @param  array|string|null  $types
     * @return bool
     */
    public function hasCast($key, $types = null)
    {
        if ($this instanceof Model && is_string($key) && ! is_numeric($key) &&
            isset($this->primaryKey) && is_string($this->primaryKey) &&
            is_array($this->casts) && $this->usesStandardCastingMethods()) {
            $exists = array_key_exists($key, $this->casts) ||
                ($this->incrementing && $key === $this->primaryKey);
        } else {
            $exists = array_key_exists($key, $this->getCasts());
        }

        if ($exists) {
            return $types ? in_array($this->getCastType($key), (array) $types, true) : true;
        }

        return false;
    }

    /**
     * Read a single named cast without merging the implicit primary key into
     * the entire map. Numeric keys need array_merge's reindexing semantics.
     */
    private function castsForAttribute($key)
    {
        static $standard = [];

        $class = static::class;

        if (! isset($standard[$class]) && count($standard) < 256) {
            $standard[$class] = $this->usesPlainCastMap();
        }

        if (($standard[$class] ?? false) && is_string($key) && ! is_numeric($key) &&
            isset($this->primaryKey, $this->incrementing, $this->keyType, $this->casts) &&
            is_string($this->primaryKey) && is_array($this->casts) && $key !== $this->primaryKey) {
            return $this->casts;
        }

        return $this->getCasts();
    }

    private function usesPlainCastMap(): bool
    {
        if (! $this instanceof Model) {
            return false;
        }

        $reflection = new ReflectionClass($this);

        foreach (['getCasts', 'getIncrementing', 'getKeyName', 'getKeyType'] as $method) {
            if ($reflection->getMethod($method)->getDeclaringClass()->getName() !== Model::class) {
                return false;
            }
        }

        if (PHP_VERSION_ID >= 80400) {
            foreach (['casts', 'incrementing', 'primaryKey', 'keyType'] as $property) {
                if ($reflection->getProperty($property)->getHooks() !== []) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array
     */
    public function getCasts()
    {
        if ($this->getIncrementing()) {
            $keyCast = [$this->getKeyName() => $this->getKeyType()];

            return $this->casts === [] && is_string(array_key_first($keyCast))
                ? $keyCast
                : array_merge($keyCast, $this->casts);
        }

        return $this->casts;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, Stringable|string>
     */
    protected function casts()
    {
        return [];
    }

    /**
     * Merge the default values into the model's attributes.
     *
     * @return void
     */
    protected function mergeDefaultAttributes()
    {
        if (! (static::$classAttributes[static::class.'@defaults'] ??= in_array(HasDefaultAttributes::class, class_uses_recursive(static::class), true))) {
            return;
        }

        $this->attributes = array_merge($this->attributes, $this->defaults());
    }

    /**
     * Determine whether a value is Date / DateTime castable for inbound manipulation.
     *
     * @param  string  $key
     * @return bool
     */
    protected function isDateCastable($key)
    {
        return $this->hasCast($key, ['date', 'datetime', 'immutable_date', 'immutable_datetime']);
    }

    /**
     * Determine whether a value is Date / DateTime custom-castable for inbound manipulation.
     *
     * @param  string  $key
     * @return bool
     */
    protected function isDateCastableWithCustomFormat($key)
    {
        return $this->hasCast($key, ['custom_datetime', 'immutable_custom_datetime']);
    }

    /**
     * Determine whether a value is JSON castable for inbound manipulation.
     *
     * @param  string  $key
     * @return bool
     */
    protected function isJsonCastable($key)
    {
        return $this->hasCast($key, ['array', 'json', 'json:unicode', 'object', 'collection', 'encrypted:array', 'encrypted:collection', 'encrypted:json', 'encrypted:object']);
    }

    /**
     * Determine whether a value is an encrypted castable for inbound manipulation.
     *
     * @param  string  $key
     * @return bool
     */
    protected function isEncryptedCastable($key)
    {
        return $this->hasCast($key, ['encrypted', 'encrypted:array', 'encrypted:collection', 'encrypted:json', 'encrypted:object']);
    }

    /**
     * Determine whether a value is an encrypted class castable for inbound manipulation.
     *
     * @param  string  $key
     * @return bool
     */
    protected function isEncryptedClassCastable($key)
    {
        return $this->isClassCastable($key) &&
            Str::startsWith($this->getCasts()[$key], [AsEncryptedArrayObject::class, AsEncryptedCollection::class]);
    }

    /**
     * Determine if the given key is cast using a custom class.
     *
     * @param  string  $key
     * @return bool
     *
     * @throws \Illuminate\Database\Eloquent\InvalidCastException
     */
    protected function isClassCastable($key)
    {
        $casts = $this->castsForAttribute($key);

        if (! array_key_exists($key, $casts)) {
            return false;
        }

        $castType = $this->parseCasterClass($casts[$key]);

        if (in_array($castType, static::$primitiveCastTypes)) {
            return false;
        }

        if (class_exists($castType)) {
            return true;
        }

        throw new InvalidCastException($this->getModel(), $key, $castType);
    }

    /**
     * Determine if the given key is cast using an enum.
     *
     * @param  string  $key
     * @return bool
     */
    protected function isEnumCastable($key)
    {
        $casts = $this->castsForAttribute($key);

        if (! array_key_exists($key, $casts)) {
            return false;
        }

        $castType = $casts[$key];

        if (in_array($castType, static::$primitiveCastTypes)) {
            return false;
        }

        if (is_subclass_of($castType, Castable::class)) {
            return false;
        }

        return enum_exists($castType);
    }

    /**
     * Determine if the key is deviable using a custom class.
     *
     * @param  string  $key
     * @return bool
     *
     * @throws \Illuminate\Database\Eloquent\InvalidCastException
     */
    protected function isClassDeviable($key)
    {
        if (! $this->isClassCastable($key)) {
            return false;
        }

        $castType = $this->resolveCasterClass($key);

        return method_exists($castType::class, 'increment') && method_exists($castType::class, 'decrement');
    }

    /**
     * Determine if the key is serializable using a custom class.
     *
     * @param  string  $key
     * @return bool
     *
     * @throws \Illuminate\Database\Eloquent\InvalidCastException
     */
    protected function isClassSerializable($key)
    {
        return ! $this->isEnumCastable($key) &&
            $this->isClassCastable($key) &&
            method_exists($this->resolveCasterClass($key), 'serialize');
    }

    /**
     * Determine if the key is comparable using a custom class.
     *
     * @param  string  $key
     * @return bool
     */
    protected function isClassComparable($key)
    {
        return ! $this->isEnumCastable($key) &&
            $this->isClassCastable($key) &&
            method_exists($this->resolveCasterClass($key), 'compare');
    }

    /**
     * Resolve the custom caster class for a given key.
     *
     * @param  string  $key
     * @return mixed
     */
    protected function resolveCasterClass($key)
    {
        $castType = $this->castsForAttribute($key)[$key];

        $arguments = [];

        if (is_string($castType) && str_contains($castType, ':')) {
            $segments = explode(':', $castType, 2);

            $castType = $segments[0];
            $arguments = explode(',', $segments[1]);
        }

        if (is_subclass_of($castType, Castable::class)) {
            $castType = $castType::castUsing($arguments);
        }

        if (is_object($castType)) {
            return $castType;
        }

        return new $castType(...$arguments);
    }

    /**
     * Parse the given caster class, removing any arguments.
     *
     * @param  string  $class
     * @return string
     */
    protected function parseCasterClass($class)
    {
        return ! str_contains($class, ':')
            ? $class
            : explode(':', $class, 2)[0];
    }

    /**
     * Merge the cast class and attribute cast attributes back into the model.
     *
     * @return void
     */
    protected function mergeAttributesFromCachedCasts()
    {
        $this->mergeAttributesFromClassCasts();
        $this->mergeAttributesFromAttributeCasts();
    }

    /**
     * Merge the cast class and attribute cast attribute back into the model.
     *
     * @return void
     */
    protected function mergeAttributeFromCachedCasts(string $key)
    {
        $this->mergeAttributeFromClassCasts($key);
        $this->mergeAttributeFromAttributeCasts($key);
    }

    /**
     * Merge the cast class attributes back into the model.
     *
     * @return void
     */
    protected function mergeAttributesFromClassCasts()
    {
        foreach ($this->classCastCache as $key => $value) {
            $this->mergeAttributeFromClassCasts($key);
        }
    }

    /**
     * Merge the cast class attribute back into the model.
     */
    protected function mergeAttributeFromClassCasts(string $key): void
    {
        if (! isset($this->classCastCache[$key])) {
            return;
        }

        $value = $this->classCastCache[$key];

        $caster = $this->resolveCasterClass($key);

        $this->attributes = array_merge(
            $this->attributes,
            $caster instanceof CastsInboundAttributes
                ? [$key => $value]
                : $this->normalizeCastClassResponse($key, $caster->set($this, $key, $value, $this->attributes))
        );
    }

    /**
     * Merge the cast class attributes back into the model.
     *
     * @return void
     */
    protected function mergeAttributesFromAttributeCasts()
    {
        foreach ($this->attributeCastCache as $key => $value) {
            $this->mergeAttributeFromAttributeCasts($key);
        }
    }

    /**
     * Merge the cast class attribute back into the model.
     */
    protected function mergeAttributeFromAttributeCasts(string $key): void
    {
        if (! isset($this->attributeCastCache[$key])) {
            return;
        }

        $value = $this->attributeCastCache[$key];

        $attribute = $this->{Str::camel($key)}();

        if ($attribute->get && ! $attribute->set) {
            return;
        }

        $callback = $attribute->set ?: function ($value) use ($key): void {
            $this->attributes[$key] = $value;
        };

        $this->attributes = array_merge(
            $this->attributes,
            $this->normalizeCastClassResponse(
                $key, $callback($value, $this->attributes)
            )
        );
    }

    /**
     * Normalize the response from a custom class caster.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return array
     */
    protected function normalizeCastClassResponse($key, $value)
    {
        return is_array($value) ? $value : [$key => $value];
    }

    /**
     * Get all of the current attributes on the model.
     *
     * @return array<string, mixed>
     */
    public function getAttributes()
    {
        $this->mergeAttributesFromCachedCasts();

        return $this->attributes;
    }

    /**
     * Get all of the current attributes on the model for an insert operation.
     *
     * @return array
     */
    protected function getAttributesForInsert()
    {
        return $this->getAttributes();
    }

    /**
     * Set the array of model attributes. No checking is done.
     *
     * @param  bool  $sync
     * @return $this
     */
    public function setRawAttributes(array $attributes, $sync = false)
    {
        $this->attributes = $attributes;

        if ($sync) {
            $this->syncOriginal();
        }

        $this->classCastCache = [];
        $this->attributeCastCache = [];

        return $this;
    }

    /**
     * Get the model's original attribute values.
     *
     * @param  string|null  $key
     * @param  mixed  $default
     * @return ($key is null ? array<string, mixed> : mixed)
     */
    public function getOriginal($key = null, $default = null)
    {
        return (new static)->setRawAttributes(
            $this->original, sync: true
        )->getOriginalWithoutRewindingModel($key, $default);
    }

    /**
     * Get the model's original attribute values.
     *
     * @param  string|null  $key
     * @param  mixed  $default
     * @return ($key is null ? array<string, mixed> : mixed)
     */
    protected function getOriginalWithoutRewindingModel($key = null, $default = null)
    {
        if ($key) {
            return $this->transformModelValue(
                $key, Arr::get($this->original, $key, $default)
            );
        }

        return (new Collection($this->original))
            ->mapWithKeys(fn ($value, $key): array => [$key => $this->transformModelValue($key, $value)])
            ->all();
    }

    /**
     * Get the model's raw original attribute values.
     *
     * @param  string|null  $key
     * @param  mixed  $default
     * @return ($key is null ? array<string, mixed> : mixed)
     */
    public function getRawOriginal($key = null, $default = null)
    {
        return Arr::get($this->original, $key, $default);
    }

    /**
     * Get a subset of the model's attributes.
     *
     * @param  array<string>|mixed  $attributes
     * @return array<string, mixed>
     */
    public function only($attributes)
    {
        $results = [];

        foreach (is_array($attributes) ? $attributes : func_get_args() as $attribute) {
            $results[$attribute] = $this->getAttribute($attribute);
        }

        return $results;
    }

    /**
     * Get all attributes except the given ones.
     *
     * @param  array<string>|mixed  $attributes
     * @return array
     */
    public function except($attributes)
    {
        $attributes = is_array($attributes) ? $attributes : func_get_args();

        $results = [];

        foreach ($this->getAttributes() as $key => $value) {
            if (! in_array($key, $attributes)) {
                $results[$key] = $this->getAttribute($key);
            }
        }

        return $results;
    }

    /**
     * Sync the original attributes with the current.
     *
     * @return $this
     */
    public function syncOriginal()
    {
        $this->original = $this->getAttributes();

        return $this;
    }

    /**
     * Sync a single original attribute with its current value.
     *
     * @param  string  $attribute
     * @return $this
     */
    public function syncOriginalAttribute($attribute)
    {
        return $this->syncOriginalAttributes($attribute);
    }

    /**
     * Sync multiple original attribute with their current values.
     *
     * @param  array<string>|string  $attributes
     * @return $this
     */
    public function syncOriginalAttributes($attributes)
    {
        $attributes = is_array($attributes) ? $attributes : func_get_args();

        $modelAttributes = $this->getAttributes();

        foreach ($attributes as $attribute) {
            $this->original[$attribute] = $modelAttributes[$attribute];
        }

        return $this;
    }

    /**
     * Sync the changed attributes.
     *
     * @return $this
     */
    public function syncChanges()
    {
        $this->changes = $this->getDirty();
        $this->previous = array_intersect_key($this->getRawOriginal(), $this->changes);

        return $this;
    }

    /**
     * Determine if the model or any of the given attribute(s) have been modified.
     *
     * @param  array<string>|string|null  $attributes
     * @return bool
     */
    public function isDirty($attributes = null)
    {
        return $this->hasChanges(
            $this->getDirty(), is_array($attributes) ? $attributes : func_get_args()
        );
    }

    /**
     * Determine if the model or all the given attribute(s) have remained the same.
     *
     * @param  array<string>|string|null  $attributes
     * @return bool
     */
    public function isClean($attributes = null)
    {
        return ! $this->isDirty(...func_get_args());
    }

    /**
     * Discard attribute changes and reset the attributes to their original state.
     *
     * @return $this
     */
    public function discardChanges()
    {
        [$this->attributes, $this->changes, $this->previous] = [$this->original, [], []];

        $this->classCastCache = [];
        $this->attributeCastCache = [];

        return $this;
    }

    /**
     * Determine if the model or any of the given attribute(s) were changed when the model was last saved.
     *
     * @param  array<string>|string|null  $attributes
     * @return bool
     */
    public function wasChanged($attributes = null)
    {
        return $this->hasChanges(
            $this->getChanges(), is_array($attributes) ? $attributes : func_get_args()
        );
    }

    /**
     * Determine if any of the given attributes were changed when the model was last saved.
     *
     * @param  array<string>  $changes
     * @param  array<string>|string|null  $attributes
     * @return bool
     */
    protected function hasChanges($changes, $attributes = null)
    {
        // If no specific attributes were provided, we will just see if the dirty array
        // already contains any attributes. If it does we will just return that this
        // count is greater than zero. Else, we need to check specific attributes.
        if (empty($attributes)) {
            return count($changes) > 0;
        }

        // Here we will spin through every attribute and see if this is in the array of
        // dirty attributes. If it is, we will return true and if we make it through
        // all of the attributes for the entire array we will return false at end.
        foreach (Arr::wrap($attributes) as $attribute) {
            if (array_key_exists($attribute, $changes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the attributes that have been changed since the last sync.
     *
     * @return array<string, mixed>
     */
    public function getDirty()
    {
        $dirty = [];

        foreach ($this->getAttributes() as $key => $value) {
            if (! $this->originalIsEquivalent($key)) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    /**
     * Get the attributes that have been changed since the last sync for an update operation.
     *
     * @return array<string, mixed>
     */
    protected function getDirtyForUpdate()
    {
        return $this->getDirty();
    }

    /**
     * Get the attributes that were changed when the model was last saved.
     *
     * @return array<string, mixed>
     */
    public function getChanges()
    {
        return $this->changes;
    }

    /**
     * Get the attributes that were previously original before the model was last saved.
     *
     * @return array<string, mixed>
     */
    public function getPrevious()
    {
        return $this->previous;
    }

    /**
     * Determine if the new and old values for a given key are equivalent.
     *
     * @param  string  $key
     * @return bool
     */
    public function originalIsEquivalent($key)
    {
        if (! array_key_exists($key, $this->original)) {
            return false;
        }

        if (is_string($key) || is_int($key)) {
            $attribute = is_array($this->attributes) && array_key_exists($key, $this->attributes)
                ? $this->attributes[$key]
                : Arr::get($this->attributes, $key);
            $original = $this->original[$key];
        } else {
            $attribute = Arr::get($this->attributes, $key);
            $original = Arr::get($this->original, $key);
        }

        if ($attribute === $original) {
            return true;
        } elseif ($attribute === null) {
            return false;
        } elseif ($this->isDateAttribute($key) || $this->isDateCastableWithCustomFormat($key)) {
            return $this->fromDateTime($attribute) ===
                $this->fromDateTime($original);
        } elseif ($this->hasCast($key, ['object', 'collection'])) {
            return $this->fromJson($attribute) ===
                $this->fromJson($original);
        } elseif ($this->hasCast($key, ['real', 'float', 'double'])) {
            if ($original === null) {
                return false;
            }

            return abs($this->castAttribute($key, $attribute) - $this->castAttribute($key, $original)) < PHP_FLOAT_EPSILON * 4;
        } elseif ($this->isEncryptedCastable($key) && ! empty(static::currentEncrypter()->getPreviousKeys())) {
            return false;
        } elseif ($original !== null && $this->hasCast($key, ['encrypted:object', 'encrypted:collection'])) {
            return $this->fromJson($this->fromEncryptedString($attribute)) ===
                $this->fromJson($this->fromEncryptedString($original));
        } elseif ($this->hasCast($key, static::$primitiveCastTypes)) {
            return $this->castAttribute($key, $attribute) ===
                $this->castAttribute($key, $original);
        } elseif ($this->isClassCastable($key) && Str::startsWith($this->getCasts()[$key], [AsArrayObject::class, AsCollection::class])) {
            return $this->fromJson($attribute) === $this->fromJson($original);
        } elseif ($this->isClassCastable($key) && Str::startsWith($this->getCasts()[$key], [AsEnumArrayObject::class, AsEnumCollection::class])) {
            return $this->fromJson($attribute) === $this->fromJson($original);
        } elseif ($this->isClassCastable($key) && $original !== null && Str::startsWith($this->getCasts()[$key], [AsEncryptedArrayObject::class, AsEncryptedCollection::class])) {
            if (empty(static::currentEncrypter()->getPreviousKeys())) {
                return $this->fromEncryptedString($attribute) === $this->fromEncryptedString($original);
            }

            return false;
        } elseif ($this->isClassComparable($key)) {
            return $this->compareClassCastableAttribute($key, $original, $attribute);
        }

        return is_numeric($attribute) && is_numeric($original)
            && strcmp((string) $attribute, (string) $original) === 0;
    }

    /**
     * Transform a raw model value using mutators, casts, etc.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function transformModelValue($key, $value)
    {
        // If the attribute has a get mutator, we will call that then return what
        // it returns as the value, which is useful for transforming values on
        // retrieval from the model to a form that is more useful for usage.
        if ($this->hasGetMutator($key)) {
            return $this->mutateAttribute($key, $value);
        } elseif ($this->hasAttributeGetMutator($key)) {
            return $this->mutateAttributeMarkedAttribute($key, $value);
        }

        // If the attribute exists within the cast array, we will convert it to
        // an appropriate native PHP type dependent upon the associated value
        // given with the key in the pair. Dayle made this comment line up.
        if ($this->hasCast($key)) {
            if (static::preventsAccessingMissingAttributes() &&
                ! array_key_exists($key, $this->attributes) &&
                ($this->isEnumCastable($key) ||
                 in_array($this->getCastType($key), static::$primitiveCastTypes))) {
                $this->throwMissingAttributeExceptionIfApplicable($key);
            }

            return $this->castAttribute($key, $value);
        }

        // If the attribute is listed as a date, we will convert it to a DateTime
        // instance on retrieval, which makes it quite convenient to work with
        // date fields without having to create a mutator for each property.
        if ($value !== null
            && in_array($key, $this->getDates(), false)) {
            return $this->asDateTime($value);
        }

        return $value;
    }

    /**
     * Append attributes to query when building a query.
     *
     * @param  array<string>|string  $attributes
     * @return $this
     */
    public function append($attributes)
    {
        $this->appends = array_values(array_unique(
            array_merge($this->appends, is_string($attributes) ? func_get_args() : $attributes)
        ));

        return $this;
    }

    /**
     * Get the accessors that are being appended to model arrays.
     *
     * @return array
     */
    public function getAppends()
    {
        return $this->appends;
    }

    /**
     * Set the accessors to append to model arrays.
     *
     * @return $this
     */
    public function setAppends(array $appends)
    {
        $this->appends = $appends;

        return $this;
    }

    /**
     * Merge new appended attributes with existing appended attributes on the model.
     *
     * @param  array<string>  $appends
     * @return $this
     */
    public function mergeAppends(array $appends)
    {
        if ($appends === []) {
            return $this;
        }

        $this->appends = array_values(array_unique(array_merge($this->appends, $appends)));

        return $this;
    }

    /**
     * Return whether the accessor attribute has been appended.
     *
     * @param  string  $attribute
     * @return bool
     */
    public function hasAppended($attribute)
    {
        return in_array($attribute, $this->getAppends());
    }

    /**
     * Remove all appended properties from the model.
     *
     * @return $this
     */
    public function withoutAppends()
    {
        return $this->setAppends([]);
    }

    /**
     * Get the mutated attributes for a given instance.
     *
     * @return array
     */
    public function getMutatedAttributes()
    {
        if (! isset(static::$mutatorCache[static::class])) {
            static::cacheMutatedAttributes($this);
        }

        return static::$mutatorCache[static::class];
    }

    /**
     * Extract and cache all the mutated attributes of a class.
     *
     * @param  object|string  $classOrInstance
     * @return void
     */
    public static function cacheMutatedAttributes($classOrInstance)
    {
        $reflection = new ReflectionClass($classOrInstance);

        $class = $reflection->getName();

        static::$getAttributeMutatorCache[$class] = (new Collection($attributeMutatorMethods = static::getAttributeMarkedMutatorMethods($classOrInstance)))
            ->mapWithKeys(fn ($match): array => [lcfirst(static::$snakeAttributes ? Str::snake($match) : $match) => true])
            ->all();

        static::$mutatorCache[$class] = (new Collection(static::getMutatorMethods($class)))
            ->merge($attributeMutatorMethods)
            ->map(fn ($match) => lcfirst(static::$snakeAttributes ? Str::snake($match) : $match))
            ->all();
    }

    /**
     * Get all of the attribute mutator methods.
     *
     * @param  mixed  $class
     * @return array
     */
    protected static function getMutatorMethods($class)
    {
        preg_match_all('/(?<=^|;)get([^;]+?)Attribute(;|$)/', implode(';', get_class_methods($class)), $matches);

        return $matches[1];
    }

    /**
     * Get all of the "Attribute" return typed attribute mutator methods.
     *
     * @param  mixed  $class
     * @return array
     */
    protected static function getAttributeMarkedMutatorMethods($class)
    {
        $instance = is_object($class) ? $class : new $class;

        $mutators = [];

        foreach ((new ReflectionClass($instance))->getMethods() as $method) {
            $returnType = $method->getReturnType();

            if ($returnType instanceof ReflectionNamedType &&
                $returnType->getName() === Attribute::class &&
                is_callable($method->invoke($instance)->get)) {
                $mutators[] = $method->name;
            }
        }

        return $mutators;
    }
}
