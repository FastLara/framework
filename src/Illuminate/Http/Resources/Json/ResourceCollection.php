<?php

namespace Illuminate\Http\Resources\Json;

use Countable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\CollectsResources;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;
use IteratorAggregate;
use ReflectionMethod;

use function count;
use function is_null;

class ResourceCollection extends JsonResource implements Countable, IteratorAggregate
{
    use CollectsResources;

    /**
     * Cached check for collection classes using stock resolution and filtering methods.
     *
     * @var array<class-string, bool>
     */
    private static array $standardCollectionResolution = [];

    /**
     * Cached check for item resource classes using stock resolve/filter/removeMissingValues methods.
     *
     * @var array<class-string, bool>
     */
    private static array $standardItemResolution = [];

    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects;

    /**
     * The mapped collection instance.
     *
     * @var \Illuminate\Support\Collection|null
     */
    public $collection;

    /**
     * Indicates if all existing request query parameters should be added to pagination links.
     *
     * @var bool
     */
    protected $preserveAllQueryParameters = false;

    /**
     * The query parameters that should be added to the pagination links.
     *
     * @var array|null
     */
    protected $queryParameters;

    /**
     * Create a new resource instance.
     *
     * @param  mixed  $resource
     */
    public function __construct($resource)
    {
        parent::__construct($resource);

        $this->resource = $this->collectResource($resource);
    }

    /**
     * Indicate that all current query parameters should be appended to pagination links.
     *
     * @return $this
     */
    public function preserveQuery()
    {
        $this->preserveAllQueryParameters = true;

        return $this;
    }

    /**
     * Specify the query string parameters that should be present on pagination links.
     *
     * @return $this
     */
    public function withQuery(array $query)
    {
        $this->preserveAllQueryParameters = false;

        $this->queryParameters = $query;

        return $this;
    }

    /**
     * Return the count of items in the resource collection.
     */
    public function count(): int
    {
        return $this->collection->count();
    }

    /**
     * Resolve the resource collection to an array.
     *
     * @param  \Illuminate\Http\Request|null  $request
     * @return array
     */
    #[\Override]
    public function resolve($request = null)
    {
        if ($this->collection instanceof Collection &&
            $this->collection::class === Collection::class &&
            ! property_exists($this, 'attributes') &&
            $this->usesStandardCollectionResolution()) {
            $items = $this->collection->all();

            if ($items === []) {
                return [];
            }

            if (reset($items) instanceof JsonResource) {
                $collectionPreservesKeys = $this->shouldPreserveKeys();
                $canSkipOuterFilter = true;

                foreach ($items as $item) {
                    if (! $item instanceof JsonResource ||
                        ! self::itemUsesStandardResolution($item::class) ||
                        (! $collectionPreservesKeys && $item->shouldPreserveKeys())) {
                        $canSkipOuterFilter = false;

                        break;
                    }
                }

                if ($canSkipOuterFilter) {
                    $request = $request ?: $this->resolveRequestFromContainer();
                    $resolved = [];
                    $numericKeys = true;

                    foreach ($items as $key => $item) {
                        $resolved[$key] = $item->resolve($request);
                        $numericKeys = $numericKeys && is_numeric($key);
                    }

                    if ($numericKeys && ! array_is_list($resolved) && ! $collectionPreservesKeys) {
                        return array_values($resolved);
                    }

                    return $resolved;
                }
            }
        }

        return parent::resolve($request);
    }

    /**
     * Determine whether this collection uses stock resolution and filtering methods.
     */
    private function usesStandardCollectionResolution(): bool
    {
        $class = static::class;

        if (isset(self::$standardCollectionResolution[$class])) {
            return self::$standardCollectionResolution[$class];
        }

        $usesStandard =
            (new ReflectionMethod($class, 'toArray'))->getDeclaringClass()->getName() === self::class &&
            (new ReflectionMethod($class, 'toAttributes'))->getDeclaringClass()->getName() === JsonResource::class &&
            (new ReflectionMethod($class, 'resolveResourceData'))->getDeclaringClass()->getName() === JsonResource::class &&
            (new ReflectionMethod($class, 'filter'))->getDeclaringClass()->getName() === JsonResource::class &&
            (new ReflectionMethod($class, 'mergeData'))->getDeclaringClass()->getName() === JsonResource::class &&
            (new ReflectionMethod($class, 'removeMissingValues'))->getDeclaringClass()->getName() === JsonResource::class;

        if (count(self::$standardCollectionResolution) < 256) {
            self::$standardCollectionResolution[$class] = $usesStandard;
        }

        return $usesStandard;
    }

    /**
     * Determine whether an item resource class filters its own resolved output with stock methods.
     *
     * @param  class-string<\Illuminate\Http\Resources\Json\JsonResource>  $class
     */
    private static function itemUsesStandardResolution(string $class): bool
    {
        if (isset(self::$standardItemResolution[$class])) {
            return self::$standardItemResolution[$class];
        }

        $usesStandard =
            (new ReflectionMethod($class, 'resolve'))->getDeclaringClass()->getName() === JsonResource::class &&
            (new ReflectionMethod($class, 'filter'))->getDeclaringClass()->getName() === JsonResource::class &&
            (new ReflectionMethod($class, 'mergeData'))->getDeclaringClass()->getName() === JsonResource::class &&
            (new ReflectionMethod($class, 'removeMissingValues'))->getDeclaringClass()->getName() === JsonResource::class;

        if (count(self::$standardItemResolution) < 256) {
            self::$standardItemResolution[$class] = $usesStandard;
        }

        return $usesStandard;
    }

    /**
     * Transform the resource into a JSON array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|\Illuminate\Contracts\Support\Arrayable|\JsonSerializable
     */
    #[\Override]
    public function toArray(Request $request)
    {
        if ($this->collection instanceof Collection && $this->collection::class === Collection::class) {
            $items = $this->collection->all();

            if ($items === []) {
                return [];
            }

            $results = [];

            if (reset($items) instanceof JsonResource) {
                foreach ($items as $key => $item) {
                    $results[$key] = $item->resolve($request);
                }
            } else {
                foreach ($items as $key => $item) {
                    $results[$key] = $item->toArray($request);
                }
            }

            return $results;
        }

        if ($this->collection->first() instanceof JsonResource) {
            return $this->collection->map->resolve($request)->all();
        }

        return $this->collection->map->toArray($request)->all();
    }

    /**
     * Create an HTTP response that represents the object.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function toResponse($request)
    {
        if ($this->resource instanceof AbstractPaginator || $this->resource instanceof AbstractCursorPaginator) {
            return $this->preparePaginatedResponse($request);
        }

        return parent::toResponse($request);
    }

    /**
     * Create a paginate-aware HTTP response.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    protected function preparePaginatedResponse($request)
    {
        if ($this->preserveAllQueryParameters) {
            $this->resource->appends($request->query());
        } elseif (! is_null($this->queryParameters)) {
            $this->resource->appends($this->queryParameters);
        }

        return (new PaginatedResourceResponse($this))->toResponse($request);
    }
}
