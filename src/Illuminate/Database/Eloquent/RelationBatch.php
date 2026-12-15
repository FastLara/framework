<?php

namespace Illuminate\Database\Eloquent;

use Illuminate\Database\Connection;
use WeakMap;
use WeakReference;

use function count;
use function is_string;

/**
 * Opt-in, first-access eager loading for explicitly configured relations.
 * Both indexes are weak so a retained model cannot keep its siblings alive.
 *
 * @internal
 */
final class RelationBatch
{
    /** @var WeakMap<Model, self>|null */
    private static ?WeakMap $groups = null;

    /** @var WeakMap<Model, bool> */
    private WeakMap $members;

    private function __construct(private array $relations, private WeakReference $connection)
    {
        $this->members = new WeakMap;
    }

    public static function register(array $models, array $relations, Connection $connection): void
    {
        self::$groups ??= new WeakMap;
        $batch = new self(array_unique(array_filter($relations, 'is_string')), WeakReference::create($connection));

        foreach ($models as $model) {
            if ($model instanceof Model && ! $model->preventsLazyLoading && ! $model->hasRelationAutoloadCallback()) {
                $batch->members[$model] = true;
                self::$groups[$model] = $batch;
            }
        }
    }

    public static function load(Model $model, $key): bool
    {
        $batch = self::$groups[$model] ?? null;

        if (! $batch || ($index = array_search($key, $batch->relations, true)) === false ||
            $model->hasRelationAutoloadCallback() || ! $model->exists || ! is_string($key) ||
            ! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $key) ||
            $batch->connection->get() !== $model->getConnection()) {
            return false;
        }

        // Consume once, including during recursive access from model events.
        unset($batch->relations[$index]);
        $missing = [];
        $connection = $model->getConnectionName();
        $table = $model->getTable();

        foreach ($batch->members as $member => $_) {
            if ((self::$groups[$member] ?? null) === $batch && $member::class === $model::class &&
                $member->exists && ! $member->preventsLazyLoading &&
                ! $member->relationLoaded($key) && ! $member->hasRelationAutoloadCallback() &&
                $member->getConnectionName() === $connection && $member->getTable() === $table) {
                $missing[] = $member;
            }
        }

        if (count($missing) < 2) {
            return false;
        }

        (new Collection($missing))->load($key);

        return $model->relationLoaded($key);
    }
}
