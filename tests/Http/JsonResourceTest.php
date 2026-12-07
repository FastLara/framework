<?php

namespace Illuminate\Tests\Http;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MergeValue;
use Illuminate\Http\Resources\MissingValue;
use PHPUnit\Framework\TestCase;

class JsonResourceTest extends TestCase
{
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

    public function testJsonResourceNullAttributes()
    {
        $model = new class extends Model {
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
}
