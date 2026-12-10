<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MountainClans\LaravelPolymorphicModel\Exceptions\PolymorphicModelPropertyIsNotExistsException;
use MountainClans\LaravelPolymorphicModel\Tests\Models\AnotherChildTestModel;
use MountainClans\LaravelPolymorphicModel\Tests\Models\BaseTestModel;
use MountainClans\LaravelPolymorphicModel\Tests\Models\ChildTestModel;
use MountainClans\LaravelPolymorphicModel\Tests\Models\WrongTypedBaseTestModel;

beforeEach(function () {
    Schema::create('test_models', function (Blueprint $table) {
        $table->id();
        $table->string('type')->nullable();
        $table->string('name')->nullable();
    });
});

afterEach(function () {
    Schema::dropIfExists('test_models');
});

it('throws if method allowedTypes() is not defined', function () {
    expect(function () {
        $model = new WrongTypedBaseTestModel;
        $model->name = 'wrong typed model';
        $model->save();

        // todo проверить, выброс ошибок действительно должен проявляться впервые при refresh?
        $model = $model->refresh();
    })
        ->toThrow(PolymorphicModelPropertyIsNotExistsException::class);
});

it('creates correct instance from builder for child', function () {
    $model = BaseTestModel::create([
        'type' => BaseTestModel::TYPE_CHILD,
        'name' => 'test',
    ]);
    $modelId = $model->id;
    $child = $model->refresh();

    expect($child)->toBeInstanceOf(ChildTestModel::class)
        ->and($child->type)->toBe(BaseTestModel::TYPE_CHILD)
        ->and($child->id)->toBe($modelId)
        ->and($child->name)->toBe('test');
});

it('creates correct instance from builder for another child', function () {
    $model = BaseTestModel::create([
        'type' => BaseTestModel::TYPE_ANOTHER_CHILD,
        'name' => 'another',
    ]);
    $modelId = $model->id;
    $another = $model->refresh();

    expect($another)->toBeInstanceOf(AnotherChildTestModel::class)
        ->and($another->type)->toBe(BaseTestModel::TYPE_ANOTHER_CHILD)
        ->and($another->id)->toBe($modelId)
        ->and($another->name)->toBe('another');
});

it('scopeWithSubclasses returns all allowed types', function () {
    BaseTestModel::query()->create(['type' => BaseTestModel::TYPE_DEFAULT, 'name' => 'base']);
    BaseTestModel::query()->create(['type' => BaseTestModel::TYPE_CHILD, 'name' => 'child']);
    BaseTestModel::query()->create(['type' => BaseTestModel::TYPE_ANOTHER_CHILD, 'name' => 'another']);

    $models = BaseTestModel::query()->withSubclasses()->get();
    expect($models)->toHaveCount(3);
});

it('scopeWithoutSubclasses returns only base', function () {
    BaseTestModel::query()->create(['type' => BaseTestModel::TYPE_DEFAULT, 'name' => 'base']);
    BaseTestModel::query()->create(['type' => BaseTestModel::TYPE_CHILD, 'name' => 'child']);
    BaseTestModel::query()->create(['type' => BaseTestModel::TYPE_ANOTHER_CHILD, 'name' => 'another']);

    $models = BaseTestModel::query()->withoutSubclasses()->get();
    expect($models)
        ->toHaveCount(1)
        ->and($models->first()->type)->toBe(BaseTestModel::TYPE_DEFAULT);
});

it('refresh returns correct instance for child', function () {
    $child = BaseTestModel::query()->create(['type' => BaseTestModel::TYPE_CHILD, 'name' => 'child']);
    $another = BaseTestModel::query()->create(['type' => BaseTestModel::TYPE_ANOTHER_CHILD, 'name' => 'another']);

    $childModel = BaseTestModel::find($child->id);
    expect($childModel)
        ->toBeInstanceOf(ChildTestModel::class)
        ->and($childModel->id)->toBe($child->id);

    $anotherModel = BaseTestModel::find($another->id);
    expect($anotherModel)
        ->toBeInstanceOf(AnotherChildTestModel::class)
        ->and($anotherModel->id)->toBe($another->id);
});

it('bootPolymorphicModel sets type on saving', function () {
    $model = new BaseTestModel(['name' => 'test']);
    $model->save();

    expect($model->type)->toBe(BaseTestModel::TYPE_DEFAULT);
});

it('keeps the type condition unambiguous when a joined table has its own type column', function () {
    Schema::create('test_owners', function (Blueprint $table) {
        $table->id();
        $table->string('type')->nullable();
    });
    Schema::table('test_models', function (Blueprint $table) {
        $table->unsignedBigInteger('owner_id')->nullable();
    });

    $ownerId = DB::table('test_owners')->insertGetId(['type' => 'owner']);
    $child = ChildTestModel::create(['name' => 'child']);
    DB::table('test_models')->where('id', $child->id)->update(['owner_id' => $ownerId]);
    AnotherChildTestModel::create(['name' => 'another']);

    $joined = fn (string $class) => $class::query()
        ->join('test_owners', 'test_owners.id', '=', 'test_models.owner_id')
        ->select('test_models.*')
        ->get()
        ->modelKeys();

    expect($joined(BaseTestModel::class))->toBe([$child->id])
        ->and($joined(ChildTestModel::class))->toBe([$child->id])
        ->and($joined(AnotherChildTestModel::class))->toBe([]);

    Schema::dropIfExists('test_owners');
});

it('keeps working when the query renames its table', function () {
    $child = ChildTestModel::create(['name' => 'child']);
    AnotherChildTestModel::create(['name' => 'another']);

    expect(ChildTestModel::query()->from('test_models as aliased')->get()->modelKeys())->toBe([$child->id])
        ->and(ChildTestModel::query()->fromSub(DB::table('test_models'), 'sub')->get()->modelKeys())->toBe([$child->id])
        ->and(ChildTestModel::query()->update(['name' => 'renamed']))->toBe(1)
        ->and(ChildTestModel::query()->delete())->toBe(1);
});

it('still adds its own type condition next to a table-qualified one', function () {
    BaseTestModel::create(['type' => BaseTestModel::TYPE_ANOTHER_CHILD, 'name' => 'another']);

    expect(ChildTestModel::query()->where('test_models.type', BaseTestModel::TYPE_ANOTHER_CHILD)->count())->toBe(0);
});
