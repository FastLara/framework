<?php

namespace Illuminate\Database\Eloquent\Concerns;

use Illuminate\Container\Container;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\Processors\MySqlProcessor;
use Illuminate\Database\Query\Processors\SQLiteProcessor;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Env;
use ReflectionClass;
use ReflectionMethod;

use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

trait LoadsJoinedRelations
{
    /**
     * Eager loads specified without an application-supplied constraint.
     *
     * @var array<string, \Closure>
     */
    private array $joinableEagerLoads = [];

    /**
     * Verified literal relationship declarations and their related classes.
     *
     * @var array<string, class-string<Model>|false>
     */
    private static array $joinableRelationClasses = [];

    private function hydrationMode(): mixed
    {
        $container = Container::getInstance();
        $mode = $container->bound('config')
            ? $container->make('config')->get('database.eloquent_hydration')
            : null;

        return $mode ?? Env::get('FASTLARA_HYDRATION', 'object');
    }

    private function usesScalarHydration(): bool
    {
        return $this->hydrationMode() === 'scalar';
    }

    /**
     * Fold an ordinary page count into an already eligible joined read.
     * Empty pages and ambiguous results retain the original pagination path.
     *
     * @param  mixed  $perPage
     * @param  array|string  $columns
     * @param  mixed  $page
     * @return array{\Illuminate\Database\Eloquent\Collection, int}|null
     */
    private function getJoinedPage($perPage, $columns, $page): ?array
    {
        if ($this::class !== Builder::class || ! is_int($perPage) || $perPage < 1 ||
            ! is_int($page) || $page < 1 || count($this->eagerLoad) !== 1 ||
            $columns !== ['*'] || $this->query::class !== QueryBuilder::class ||
            $this->scopes !== [] || $this->afterQueryCallbacks !== [] || $this->onCloneCallbacks !== [] ||
            ! $this->model instanceof Model ||
            ! (self::$joinableRelationClasses[$this->model::class.'.'.array_key_first($this->eagerLoad)] ?? false)) {
            return null;
        }

        $name = array_key_first($this->eagerLoad);

        if (($this->joinableEagerLoads[$name] ?? null) !== $this->eagerLoad[$name]) {
            return null;
        }

        $candidate = clone $this;
        $candidate->forPage($page, $perPage);
        $relation = null;
        $total = null;
        $models = $candidate->getJoinedModels($columns, $relation, true, $total);

        if ($models === null || $total === null) {
            return null;
        }

        $this->forPage($page, $perPage);

        return [$this->model->newCollection($models), $total];
    }

    /**
     * Join verified, unconstrained belongs-to relations on simple
     * ordered reads. The original query is never modified.
     *
     * @param  array|string  $columns
     * @return array<int, \Illuminate\Database\Eloquent\Model>|null
     */
    private function getJoinedModels($columns, ?Relation &$relation, bool $withTotal = false, ?int &$total = null): ?array
    {
        $name = array_key_first($this->eagerLoad);

        if (($this->joinableEagerLoads[$name] ?? null) !== $this->eagerLoad[$name] ||
            $columns !== ['*'] || $this->scopes !== [] || $this->pendingAttributes !== [] ||
            ! $this->model instanceof Model) {
            return null;
        }

        $model = $this->model;
        $relatedClass = self::$joinableRelationClasses[$model::class.'.'.$name] ?? false;

        if ($relatedClass === false || ! $this->usesScalarHydration() ||
            ! $this->canJoinModel($model) || $this->query::class !== QueryBuilder::class ||
            ! $this->query->canUseJoinedHydration() ||
            ! Model::canInitializeScalarModel($relatedClass) ||
            ($relatedClass::getAllGlobalScopes()[$relatedClass] ?? []) !== []) {
            return null;
        }

        $connection = $this->query->getConnection();
        $resolver = Model::getConnectionResolver();
        $table = $model->getTable();
        $key = $model->getKeyName();
        $orders = $this->query->orders;

        $standardGrammar = match ($connection::class) {
            MySqlConnection::class => [MySqlGrammar::class, MySqlProcessor::class],
            SQLiteConnection::class => [SQLiteGrammar::class, SQLiteProcessor::class],
            default => null,
        };

        if ($resolver === null || ! in_array($resolver::class, [DatabaseManager::class, ConnectionResolver::class], true) ||
            $standardGrammar === null || ! $connection->canSelectJoinedRows() || $this->query->from !== $table ||
            ! $this->isJoinIdentifier($table) || ! $this->isJoinIdentifier($key) ||
            ! is_array($orders) || count($orders) !== 1 ||
            ! in_array($orders[0]['column'] ?? null, [$key, $table.'.'.$key], true) ||
            ! in_array($orders[0]['direction'] ?? null, ['asc', 'desc'], true)) {
            return null;
        }

        if ($standardGrammar !== [$this->query->grammar::class, $this->query->processor::class] ||
            $standardGrammar !== [$connection->getQueryGrammar()::class, $connection->getPostProcessor()::class]) {
            return null;
        }

        $relation = $this->getRelation($name);

        if (! $relation instanceof BelongsTo || ! $relation->canUseJoinedHydration()) {
            return null;
        }

        $relatedBuilder = $relation->getQuery();
        $related = $relation->getRelated();
        $relatedQuery = $relatedBuilder->getQuery();
        $relatedTable = $related->getTable();
        $foreignKey = $relation->getForeignKeyName();
        $ownerKey = $relation->getOwnerKeyName();

        if ($related::class !== $relatedClass ||
            $relatedBuilder::class !== Builder::class || ! $this->canJoinModel($related) ||
            $relatedBuilder->scopes !== [] || $relatedBuilder->eagerLoad !== [] ||
            $relatedBuilder->pendingAttributes !== [] || $relatedBuilder->afterQueryCallbacks !== [] ||
            $relatedQuery::class !== QueryBuilder::class || ! $relatedQuery->canUseJoinedHydration() ||
            $relatedQuery->getConnection() !== $connection ||
            $standardGrammar !== [$relatedQuery->grammar::class, $relatedQuery->processor::class] ||
            $relatedQuery->from !== $relatedTable || ! empty($relatedQuery->orders) ||
            $relatedQuery->limit !== null || $relatedQuery->offset !== null ||
            $ownerKey !== $related->getKeyName() || ! $this->isJoinIdentifier($relatedTable) ||
            ! $this->isJoinIdentifier($foreignKey) || ! $this->isJoinIdentifier($ownerKey)) {
            return null;
        }

        // Apply pagination to the parent rows before joining so even a
        // non-unique owner key cannot silently change the selected page.
        // Both supported grammars use the same SELECT syntax here. All
        // interpolated identifiers and the direction were validated above.
        $grammar = $this->query->grammar;
        $parent = $grammar->wrapTable('__lf_parent');
        $child = $grammar->wrapTable('__lf_related');
        $sql = "select {$parent}.*, 1 as __lf_join_marker, {$child}.*";

        if ($withTotal) {
            $sql .= ', (select count(*) from '.$grammar->wrapTable($table).') as '.$grammar->wrap('__lf_page_total');
        }

        $sql .= ' from ('.$this->query->toSql().") as {$parent}"
            .' left join '.$grammar->wrapTable($relatedTable)." as {$child}"
            .' on '.$grammar->wrap('__lf_parent.'.$foreignKey).' = '.$grammar->wrap('__lf_related.'.$ownerKey)
            .' order by '.$grammar->wrap('__lf_parent.'.$key).' '.$orders[0]['direction'];

        try {
            $result = $connection->selectWithColumnNames($sql, reusePrepared: $connection->wantsPreparedJoins());
        } catch (QueryException) {
            return null;
        }

        if ($result === null) {
            return null;
        }

        $rows = $this->splitJoinedRows($result, $key, $foreignKey, $ownerKey, $withTotal, $total);

        if ($rows === null) {
            return null;
        }

        [$parents, $children, $parentColumns, $relatedColumns, $foreignIndex, $relatedOffset] = $rows;

        if ($parents === []) {
            return [];
        }

        $parentBuilder = $model->relationResolver($model::class, 'hydrate') === null
            ? $model->newQuery()
            : null;

        if ($parentBuilder !== null && $parentBuilder::class === Builder::class) {
            $models = $parentBuilder->hydrateJoinedRows($parents, $parentColumns, 0)->all();
        } else {
            $attributes = array_map(
                static fn ($row) => array_combine($parentColumns, array_slice($row, 0, count($parentColumns))),
                $parents,
            );

            $models = ($parentBuilder ?? $model)->hydrate($attributes)->all();
        }

        $relatedModels = $relatedBuilder->hydrateJoinedRows(array_values($children), $relatedColumns, $relatedOffset);

        // The positional result has already validated integer keys and
        // uniqueness. For stock models, attach the shared related instances
        // directly instead of rebuilding their dictionary through accessors.
        $modelForeignCast = $model->getCasts()[$foreignKey] ?? null;
        $relatedOwnerCast = $related->getCasts()[$ownerKey] ?? null;

        if ($relatedModels::class === Collection::class &&
            strtolower(str_replace(['_', '-', ' '], '', $foreignKey)) !== 'usefactory' &&
            strtolower(str_replace(['_', '-', ' '], '', $ownerKey)) !== 'usefactory' &&
            ($modelForeignCast === null || in_array($modelForeignCast, ['int', 'integer'], true)) &&
            ($relatedOwnerCast === null || in_array($relatedOwnerCast, ['int', 'integer'], true)) &&
            ! $model instanceof ShouldBroadcast && ! $related instanceof ShouldBroadcast &&
            ! property_exists($model, $foreignKey) && ! property_exists($related, $ownerKey) &&
            ! in_array($foreignKey, [$model::CREATED_AT, $model::UPDATED_AT], true) &&
            ! in_array($ownerKey, [$related::CREATED_AT, $related::UPDATED_AT], true)) {
            $dictionary = array_combine(array_keys($children), $relatedModels->all());

            foreach ($models as $index => $hydrated) {
                $id = $parents[$index][$foreignIndex];
                $hydrated->setRelation($name, $id === null ? null : ($dictionary[$id] ?? null));
            }

            return $models;
        }

        return $relation->match($relation->initRelation($models, $name), $relatedModels, $name);
    }

    /**
     * Materialize each projected row only when its model is created.
     *
     * @param  list<list<mixed>>  $rows
     * @param  list<string>  $columns
     */
    private function hydrateJoinedRows(array $rows, array $columns, int $offset): Collection
    {
        $instance = $this->newModelInstance();
        $multiple = count($rows) > 1;

        if ($multiple && $this->usesScalarHydration() &&
            ($models = Model::hydrateScalarJoinedBatch($instance, $rows, $columns, $offset)) !== null) {
            return $instance->newCollection($models);
        }

        $length = count($columns);

        return $instance->newCollection(array_map(function ($row) use ($instance, $multiple, $columns, $offset, $length) {
            $model = $instance->newFromBuilder(array_combine($columns, array_slice($row, $offset, $length)));

            if ($multiple) {
                $model->preventsLazyLoading = Model::preventsLazyLoading();
            }

            return $model;
        }, $rows));
    }

    /**
     * Learn a relationship after its ordinary initialization. Only literal
     * belongs-to declarations can be invoked ahead of a later parent query.
     */
    private function rememberJoinableRelation(string $name, Relation $relation): void
    {
        if ($this::class !== Builder::class || ! $this->model instanceof Model) {
            return;
        }

        $class = $this->model::class;
        $key = $class.'.'.$name;

        if (! isset($this->joinableEagerLoads[$name]) ||
            $this->joinableEagerLoads[$name] !== ($this->eagerLoad[$name] ?? null) ||
            isset(self::$joinableRelationClasses[$key]) || count(self::$joinableRelationClasses) >= 256 ||
            ! $this->usesScalarHydration() || ! Model::canInitializeScalarModel($class)) {
            return;
        }

        if ($relation::class !== BelongsTo::class || ! $this->isLiteralBelongsToDeclaration($class, $name)) {
            self::$joinableRelationClasses[$key] = false;

            return;
        }

        $related = $relation->getRelated();

        if (! Model::canInitializeScalarModel($related::class)) {
            return;
        }

        $defaults = (new ReflectionClass($related))->getDefaultProperties();

        self::$joinableRelationClasses[$key] = ($defaults['with'] ?? []) === [] &&
            ($defaults['withCount'] ?? []) === [] && ($defaults['connection'] ?? null) === null
            ? $related::class : false;
    }

    /**
     * Recognize exactly: return $this->belongsTo(RelatedModel::class);
     * Anything involving user code, dynamic arguments or constraints falls back.
     */
    private function isLiteralBelongsToDeclaration(string $class, string $name): bool
    {
        if (! method_exists($class, $name)) {
            return false;
        }

        $method = new ReflectionMethod($class, $name);
        $file = $method->getFileName();

        if ($method->getDeclaringClass()->getName() !== $class ||
            $file === false || ! is_file($file) || ! is_readable($file)) {
            return false;
        }

        $lines = file($file);

        if ($lines === false) {
            return false;
        }

        $source = implode('', array_slice($lines, $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1));

        $tokens = array_values(array_filter(token_get_all('<?php '.$source), static function ($token) {
            return ! is_array($token) ||
                ! in_array($token[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
        }));

        $start = array_search('{', $tokens, true);

        if ($start === false) {
            return false;
        }

        $body = array_slice($tokens, $start);
        $target = $body[6] ?? null;

        if (count($body) !== 12 || ! is_array($target) ||
            ! in_array($target[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true) ||
            in_array(strtolower($target[1]), ['self', 'parent', 'static'], true)) {
            return false;
        }

        $body[6] = '@related';

        return array_map(static fn ($token) => is_array($token) ? $token[1] : $token, $body) ===
            ['{', 'return', '$this', '->', 'belongsTo', '(', '@related', '::', 'class', ')', ';', '}'];
    }

    private function canJoinModel(Model $model): bool
    {
        $keyCast = $model->getCasts()[$model->getKeyName()] ?? null;
        $mutators = $model->getMutatedAttributes();

        return Model::canUseScalarBatchHydration($model) && $model->getIncrementing() &&
            in_array($model->getKeyType(), ['int', 'integer'], true) &&
            ($keyCast === null || in_array($keyCast, ['int', 'integer'], true)) &&
            ($mutators === [] || $mutators === ['use_factory'] || $mutators === ['useFactory']);
    }

    /**
     * @param  mixed  $value
     */
    private function isJoinIdentifier($value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $value) === 1;
    }

    /**
     * Split positional columns in their original order and reject ambiguous
     * joins before hydrating any models.
     *
     * @param  array{list<string>, list<list<mixed>>}  $result
     * @return array{list<list<mixed>>, array<int, list<mixed>>, list<string>, list<string>, int, int}|null
     */
    private function splitJoinedRows(array $result, string $key, string $foreignKey, string $ownerKey, bool $withTotal = false, ?int &$total = null): ?array
    {
        [$columns, $rows] = $result;

        if ($withTotal) {
            $totalColumn = count($columns) - 1;

            if (($columns[$totalColumn] ?? null) !== '__lf_page_total' ||
                count(array_keys($columns, '__lf_page_total', true)) !== 1 || $rows === []) {
                return null;
            }

            $value = $rows[0][$totalColumn];

            if (! is_int($value) || $value < 1) {
                return null;
            }

            $total = $value;
            array_pop($columns);
        }

        $markers = array_keys($columns, '__lf_join_marker', true);

        if (count($markers) !== 1) {
            return null;
        }

        $marker = $markers[0];
        $parentColumns = array_slice($columns, 0, $marker);
        $relatedColumns = array_slice($columns, $marker + 1);

        if (! in_array($key, $parentColumns, true) || ! in_array($foreignKey, $parentColumns, true) ||
            ! in_array($ownerKey, $relatedColumns, true) ||
            count(array_unique($parentColumns)) !== count($parentColumns) ||
            count(array_unique($relatedColumns)) !== count($relatedColumns)) {
            return null;
        }

        $childRows = [];
        $seen = [];
        $keyIndex = array_search($key, $parentColumns, true);
        $foreignIndex = array_search($foreignKey, $parentColumns, true);
        $ownerIndex = $marker + 1 + array_search($ownerKey, $relatedColumns, true);

        foreach ($rows as $row) {
            if ($withTotal && $row[$totalColumn] !== $total) {
                return null;
            }

            $id = $row[$keyIndex];
            $childId = $row[$ownerIndex];

            if (! is_int($id) || isset($seen[$id]) ||
                ($row[$foreignIndex] !== null && ! is_int($row[$foreignIndex])) ||
                ($childId !== null && ! is_int($childId))) {
                return null;
            }

            $seen[$id] = true;
            if ($childId !== null) {
                $childRows[$childId] = $row;
            }
        }

        return [$rows, $childRows, $parentColumns, $relatedColumns, $foreignIndex, $marker + 1];
    }
}
