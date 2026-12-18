<?php

namespace Illuminate\Tests\Http;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Attributes\PreserveKeys;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Resources\MergeValue;
use Illuminate\Http\Resources\MissingValue;
use PHPUnit\Framework\TestCase;

class JsonResourceTest extends TestCase
{
    public function testListMergeKeepsFilteredNestedAttributes()
    {
        $resource = new JsonResource([
            'nested' => ['omit' => new MissingValue, 'id' => 1],
            new MergeValue([2]),
        ]);

        $this->assertSame(['nested' => ['id' => 1], 0 => 2], $resource->resolve(Request::create('/')));
    }

    public function testPlainMergeBlocksPreserveOrderAndReferencedValues()
    {
        $data = [];
        $expected = [];

        for ($index = 0; $index < 20; $index++) {
            $data[] = new MergeValue([$index, $index + 1]);
            $expected[] = $index;
            $expected[] = $index + 1;
        }

        $request = Request::create('/');
        $this->assertSame($expected, (new JsonResource($data))->resolve($request));

        $referenced = 'original';
        $data[0] = new MergeValue([&$referenced, 1]);
        $resolved = (new JsonResource($data))->resolve($request);
        $resolved[0] = 'changed';

        $this->assertSame('changed', $referenced);
    }

    public function testMergeBlocksStillInvokeCustomMissingValueRemoval()
    {
        $data = array_fill(0, 20, new MergeValue([1, 2]));

        $resource = new class($data) extends JsonResource
        {
            public int $removals = 0;

            protected function removeMissingValues($data)
            {
                $this->removals++;

                return parent::removeMissingValues($data);
            }
        };

        $this->assertCount(40, $resource->resolve(Request::create('/')));
        $this->assertGreaterThan(1, $resource->removals);
    }

    public function testJsonResourceNullAttributes(): void
    {
        $model = new class extends Model
        {
        };

        $model->setAttribute('relation_sum_column', null);
        $model->setAttribute('relation_count', null);
        $model->setAttribute('relation_exists', null);

        $resource = new JsonResource($model);

        $this->assertNotInstanceOf(MissingValue::class, $resource->whenAggregated('relation', 'column', 'sum'));
        $this->assertNotInstanceOf(MissingValue::class, $resource->whenCounted('relation'));
        $this->assertNotInstanceOf(MissingValue::class, $resource->whenExistsLoaded('relation'));

        $this->assertNull($resource->whenAggregated('relation', 'column', 'sum'));
        $this->assertNull($resource->whenCounted('relation'));
        $this->assertNull($resource->whenExistsLoaded('relation'));
    }

    public function testJsonResourceToJsonSucceedsWithPriorErrors(): void
    {
        Container::getInstance()->instance('request', Request::create('/'));

        $resource = new JsonResource(['foo' => 'bar']);

        // Simulate a JSON error
        json_decode('{');
        $this->assertNotSame(JSON_ERROR_NONE, json_last_error());

        try {
            $this->assertSame('{"foo":"bar"}', $resource->toJson(JSON_THROW_ON_ERROR));
        } finally {
            Container::getInstance()->forgetInstance('request');
        }
    }

    public function testJsonResourceToPrettyPrint(): void
    {
        Container::getInstance()->instance('request', Request::create('/'));

        try {
            $resource = new JsonResource(['foo' => 'bar', 'bar' => 'foo', 'number' => 123]);

            $results = $resource->toPrettyJson();
            $expected = $resource->toJson(JSON_PRETTY_PRINT);

            $this->assertJsonStringEqualsJsonString($expected, $results);
            $this->assertSame($expected, $results);
            $this->assertStringContainsString("\n", $results);
            $this->assertStringContainsString('    ', $results);

            $results = $resource->toPrettyJson(JSON_NUMERIC_CHECK);
            $this->assertStringContainsString("\n", $results);
            $this->assertStringContainsString('    ', $results);
            $this->assertStringContainsString('"number": 123', $results);
        } finally {
            Container::getInstance()->forgetInstance('request');
        }
    }

    public function testSinglePassFilterPreservesAssociativeMergePrecedenceAndMissingBlocks(): void
    {
        $request = Request::create('/');

        // Earlier key and earlier MissingValue both block keys inside a later associative MergeValue,
        // and keys inside MergeValue win over duplicate keys appearing after it.
        $resource = new class(null) extends JsonResource
        {
            public function toArray(Request $request): array
            {
                return [
                    'first' => 'before',
                    'blocked' => new MissingValue,
                    $this->mergeWhen(true, [
                        'first' => 'from-merge',
                        'blocked' => 'should-stay-missing',
                        'merged' => 'from-merge',
                        'missing_in_merge' => new MissingValue,
                    ]),
                    'merged' => 'after-merge',
                    'missing_in_merge' => 'after-merge',
                    'null_nested' => new JsonResource(null),
                    'missing_nested' => new JsonResource(new MissingValue),
                ];
            }
        };

        $this->assertSame([
            'first' => 'before',
            'merged' => 'from-merge',
            'missing_in_merge' => 'after-merge',
            'null_nested' => null,
        ], $resource->resolve($request));
    }

    public function testSinglePassFilterFallsBackWhenListMergeFollowsAssociativeMerge(): void
    {
        $request = Request::create('/');

        $resource = new JsonResource([
            'a' => 1,
            0 => new MergeValue(['b' => 2]),
            1 => new MergeValue(['c', 'd']),
            'e' => 5,
        ]);

        $this->assertSame([
            'a' => 1,
            'b' => 2,
            0 => 'c',
            1 => 'd',
            2 => 5,
        ], $resource->resolve($request));
    }

    public function testResourceCollectionFastResolutionRespectsPreserveKeysAndCustomSubclasses(): void
    {
        $request = Request::create('/');

        // Non-sequential numeric keys re-index by default and stay intact with preserveKeys.
        $items = [
            10 => ['id' => 10, 'extra' => new MissingValue],
            20 => ['id' => 20, 'extra' => 'ok'],
        ];

        $this->assertSame([
            0 => ['id' => 10],
            1 => ['id' => 20, 'extra' => 'ok'],
        ], JsonResource::collection($items)->resolve($request));

        $this->assertSame([
            10 => ['id' => 10],
            20 => ['id' => 20, 'extra' => 'ok'],
        ], JsonResource::collection($items)->preserveKeys()->resolve($request));

        // Collection with preserveKeys=false collecting PreserveKeys items still re-indexes inner numeric keys.
        $preserveKeysItem = new #[PreserveKeys] class([5 => 'a', 9 => 'b']) extends JsonResource
        {
        };
        $nonPreservingCollection = new ResourceCollection([$preserveKeysItem]);

        $this->assertSame([
            [0 => 'a', 1 => 'b'],
        ], $nonPreservingCollection->resolve($request));

        // Custom item subclass overriding resolve() and jsonOptions() still runs through standard paths.
        $customCollection = new class([['id' => 1]]) extends ResourceCollection
        {
            public $collects = CustomOptionsJsonResourceStub::class;
        };

        $this->assertSame(JSON_PRETTY_PRINT, $customCollection->jsonOptions());
        $this->assertSame([['id' => 1, 'custom' => true]], $customCollection->resolve($request));

        // Default jsonOptions() skips instantiation and returns 0.
        $this->assertSame(0, JsonResource::collection([['id' => 1]])->jsonOptions());

        // Mixed collection with a custom-resolve item must not resolve earlier items twice on fallback.
        $resolveCalls = 0;
        $countingItem = new class(['id' => 1], $resolveCalls) extends JsonResource
        {
            public function __construct($resource, private int &$calls)
            {
                parent::__construct($resource);
            }

            public function toArray(Request $request): array
            {
                $this->calls++;

                return parent::toArray($request);
            }
        };
        $mixedCollection = new ResourceCollection([
            $countingItem,
            new CustomOptionsJsonResourceStub(['id' => 2]),
        ]);

        $this->assertSame([['id' => 1], ['id' => 2, 'custom' => true]], $mixedCollection->resolve($request));
        $this->assertSame(1, $resolveCalls);
    }
}

class CustomOptionsJsonResourceStub extends JsonResource
{
    public function resolve($request = null)
    {
        return array_merge(parent::resolve($request), ['custom' => true]);
    }

    public function jsonOptions()
    {
        return JSON_PRETTY_PRINT;
    }
}
