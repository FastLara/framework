<?php

namespace Illuminate\Tests\Database;

use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for the direct-read fast path in
 * HasAttributes::originalIsEquivalent(). The optimization reads existing
 * keys straight out of the attribute / original arrays instead of going
 * through Arr::get(); behavior must remain byte-for-byte identical.
 */
class DatabaseEloquentOriginalIsEquivalentFastPathRegressionTest extends TestCase
{
    private function model(array $attributes, array $original, array $casts = []): OriginalEquivalenceTestModel
    {
        $model = new OriginalEquivalenceTestModel;
        $model->setRawAttributes($attributes, false);

        $originalProperty = new \ReflectionProperty(Model::class, 'original');
        $originalProperty->setValue($model, $original);

        if ($casts !== []) {
            $model->mergeCasts($casts);
        }

        return $model;
    }

    public function testUnchangedScalarValuesAreEquivalent()
    {
        $model = $this->model(['name' => 'taylor', 'age' => 1], ['name' => 'taylor', 'age' => 1]);

        $this->assertTrue($model->originalIsEquivalent('name'));
        $this->assertTrue($model->originalIsEquivalent('age'));
        $this->assertSame([], $model->getDirty());
        $this->assertFalse($model->isDirty());
    }

    public function testNullOriginalValueIsReadDirectly()
    {
        // key exists in original with a null value; Arr::get used to return null
        $model = $this->model(['name' => 'taylor'], ['name' => null]);

        $this->assertFalse($model->originalIsEquivalent('name'));
        $this->assertTrue($model->isDirty('name'));
    }

    public function testNullAttributeIsNeverEquivalentWhenChanged()
    {
        $model = $this->model(['name' => null], ['name' => 'taylor']);

        $this->assertFalse($model->originalIsEquivalent('name'));
    }

    public function testNullAttributeAndNullOriginalAreEquivalent()
    {
        $model = $this->model(['name' => null], ['name' => null]);

        $this->assertTrue($model->originalIsEquivalent('name'));
    }

    public function testMissingOriginalKeyIsNotEquivalent()
    {
        $model = $this->model(['name' => 'taylor'], []);

        $this->assertFalse($model->originalIsEquivalent('name'));
        $this->assertTrue($model->originalIsEquivalent('name') === false);
    }

    public function testMissingAttributeKeyIsNotEquivalent()
    {
        $model = $this->model([], ['name' => 'taylor']);

        $this->assertFalse($model->originalIsEquivalent('name'));
    }

    public function testDottedLiteralKeysAreMatchedDirectly()
    {
        // flat key containing a dot must match itself, not be traversed as nested
        $model = $this->model(['a.b' => 'x'], ['a.b' => 'x']);

        $this->assertTrue($model->originalIsEquivalent('a.b'));
    }

    public function testDottedKeyFallsBackToArrGetTraversalWhenLiteralKeyAbsent()
    {
        $model = $this->model(['n' => ['k' => 'v']], ['n.k' => 'v']);

        $this->assertTrue($model->originalIsEquivalent('n.k'));
    }

    public function testNestedArrayValuesAreComparedByStrictIdentityFirst()
    {
        $model = $this->model(['n' => ['k' => 'v']], ['n' => ['k' => 'v']]);

        // attribute === original short-circuits to true
        $this->assertTrue($model->originalIsEquivalent('n'));
    }

    public function testNumericStringEquivalenceForPrimitiveCasts()
    {
        $model = $this->model(['age' => '01'], ['age' => '1'], ['age' => 'integer']);

        // integer cast on both sides => equivalent
        $this->assertTrue($model->originalIsEquivalent('age'));
    }

    public function testGetDirtyReportsOnlyChangedKeys()
    {
        $model = $this->model(
            ['a' => '1', 'b' => 'x', 'c' => null, 'd' => 'same'],
            ['a' => '1', 'b' => 'y', 'c' => 'was', 'd' => 'same'],
        );

        $dirty = $model->getDirty();

        $this->assertSame(['b' => 'x', 'c' => null], $dirty);
        $this->assertTrue($model->isDirty('b'));
        $this->assertTrue($model->isDirty('c'));
        $this->assertFalse($model->isDirty('a'));
        $this->assertFalse($model->isDirty('d'));
    }
}

class OriginalEquivalenceTestModel extends Model
{
    protected $table = 'test';

    public $timestamps = false;
}
