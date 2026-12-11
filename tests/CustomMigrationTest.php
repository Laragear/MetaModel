<?php

namespace Tests;

use BadMethodCallException;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Database\Schema\ColumnDefinition;
use InvalidArgumentException;
use Laragear\MetaModel\CustomMigration;
use Laragear\MetaModel\HasCustomization;
use Mockery as m;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

class CustomMigrationTest extends TestCase
{
    /** @var \Illuminate\Database\Schema\Builder&MockInterface */
    protected Builder $schema;

    /** @var \Illuminate\Container\Container&MockInterface */
    protected Container $container;

    /** @var \Illuminate\Database\Eloquent\Model&MockInterface */
    protected MockInterface $model;

    protected function setUp(): void
    {
        $this->schema = m::mock(Builder::class);
        $this->schema->expects('setConnection')->zeroOrMoreTimes()->andReturnSelf();

        $this->container = Container::setInstance(m::mock(Container::class));
        $this->container->expects('make')->withArgs(function (string $class) {
            return $class === Builder::class;
        })->zeroOrMoreTimes()->andReturn($this->schema);

        $this->model = m::mock(Model::class);
        $this->model->expects('getTable')->zeroOrMoreTimes()->andReturn('test_table');
        $this->model->expects('getConnectionName')->zeroOrMoreTimes()->andReturn('test_connection');
        $this->model->expects('getConnection')->zeroOrMoreTimes()->andReturn(m::mock(Connection::class));
    }

    protected function tearDown(): void
    {
        Container::setInstance();

        m::close();
    }

    public function test_creates_columns_bypasses_callback(): void
    {
        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('createCall')->once();

        $this->schema->expects('create')->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
            static::assertSame('test_table', $table);
            $closure($blueprint);

            return true;
        });

        CustomMigration::make(fn() => true, $this->model)->with(fn($table) => $table->createCall())->up();
    }

    public function test_can_run_up_twice_with_morph_on_same_instance(): void
    {
        $this->expectNotToPerformAssertions();

        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('createCall')->twice();
        $blueprint->expects('morphs')->with('foo', null)->twice();

        $this->schema->expects('create')->twice()
            ->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
                $closure($blueprint);

                return true;
            });

        $migration = CustomMigration::make(function (Blueprint $table) {
            $table->createCall();
            $this->createMorph($table, 'foo');
        }, $this->model);

        $migration->up();
        $migration->up();
    }

    public function test_make_without_model_guesses_it_from_create_caller(): void
    {
        $migration = CreateCallerModel::migration();

        $this->assertSame('create_caller_models', $migration->table);
    }

    public function test_morphs_throws_if_called_twice(): void
    {
        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('morphs')->with('foo', null)->once();

        $exception = null;

        $this->schema->expects('create')->once()->withArgs(
            function (string $table, Closure $closure) use ($blueprint, &$exception): bool {
                try {
                    $closure($blueprint);
                } catch (Throwable $e) {
                    $exception = $e;
                }

                return true;
            },
        );

        $migration = CustomMigration::make(function ($table) {
            $this->createMorph($table, 'foo');
            $this->createMorph($table, 'foo');
        }, $this->model);

        $migration->up();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Using multiple customizable morph calls is unsupported.');

        throw $exception;
    }

    public function test_morph_nullable_throws_if_called_twice(): void
    {
        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('nullableMorphs')->with('foo', null)->once();

        $exception = null;

        $this->schema->expects('create')->once()->withArgs(
            function (string $table, Closure $closure) use ($blueprint, &$exception): bool {
                try {
                    $closure($blueprint);
                } catch (Throwable $e) {
                    $exception = $e;
                }

                return true;
            },
        );

        $migration = CustomMigration::make(function ($table) {
            $this->createNullableMorph($table, 'foo');
            $this->createNullableMorph($table, 'foo');
        }, $this->model);

        $migration->up();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Using multiple customizable morph calls is unsupported.');

        throw $exception;
    }

    public static function providesMigrationCallbacks(): array
    {
        return [
            ['migration' => function (Blueprint $table) {
                $table->createCall();

                $this->createMorph($table, 'foo');
                $this->morphCalled = false;
                $this->createNullableMorph($table, 'bar');
            }, 'index' => null],
            ['migration' => function (Blueprint $table) {
                $table->createCall();

                $this->createMorph($table, 'foo', 'custom_index');
                $this->morphCalled = false;
                $this->createNullableMorph($table, 'bar', 'custom_index');
            }, 'index' => 'custom_index'],
        ];
    }

    #[Test]
    #[DataProvider('providesMigrationCallbacks')]
    public function morphs_default_from_builder(Closure $migration, ?string $index): void
    {
        $this->expectNotToPerformAssertions();

        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('createCall')->once();
        $blueprint->expects('morphs')->with('foo', $index)->once();
        $blueprint->expects('nullableMorphs')->with('bar', $index)->once();

        $this->schema->expects('create')->once()
            ->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
                $closure($blueprint);

                return true;
            });

        CustomMigration::make($migration, $this->model)->up();
    }

    #[Test]
    #[DataProvider('providesMigrationCallbacks')]
    public function morphs_to_numeric(Closure $migration, ?string $index): void
    {
        $this->expectNotToPerformAssertions();

        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('createCall')->times(3);
        $blueprint->expects('numericMorphs')->with('foo', $index)->twice();
        $blueprint->expects('nullableNumericMorphs')->with('bar', $index)->twice();
        $blueprint->expects('numericMorphs')->with('foo', 'test_index')->once();
        $blueprint->expects('nullableNumericMorphs')->with('bar', 'test_index')->once();

        $this->schema->expects('create')->times(3)
            ->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
                $closure($blueprint);

                return true;
            });

        CustomMigration::make($migration, $this->model)->morphNumeric->up();
        CustomMigration::make($migration, $this->model)->morph('numeric')->up();
        CustomMigration::make($migration, $this->model)->morph('numeric', 'test_index')->up();
    }

    #[Test]
    #[DataProvider('providesMigrationCallbacks')]
    public function morphs_to_uuid(Closure $migration, ?string $index): void
    {
        $this->expectNotToPerformAssertions();

        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('createCall')->times(3);
        $blueprint->expects('uuidMorphs')->with('foo', $index)->twice();
        $blueprint->expects('nullableUuidMorphs')->with('bar', $index)->twice();
        $blueprint->expects('uuidMorphs')->with('foo', 'test_index')->once();
        $blueprint->expects('nullableUuidMorphs')->with('bar', 'test_index')->once();

        $this->schema->expects('create')->times(3)
            ->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
                $closure($blueprint);

                return true;
            });

        CustomMigration::make($migration, $this->model)->morphUuid->up();
        CustomMigration::make($migration, $this->model)->morph('uuid')->up();
        CustomMigration::make($migration, $this->model)->morph('uuid', 'test_index')->up();
    }

    #[Test]
    #[DataProvider('providesMigrationCallbacks')]
    public function morphs_to_ulid(Closure $migration, ?string $index): void
    {
        $this->expectNotToPerformAssertions();

        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('createCall')->times(3);
        $blueprint->expects('ulidMorphs')->with('foo', $index)->twice();
        $blueprint->expects('nullableUlidMorphs')->with('bar', $index)->twice();
        $blueprint->expects('ulidMorphs')->with('foo', 'test_index')->once();
        $blueprint->expects('nullableUlidMorphs')->with('bar', 'test_index')->once();

        $this->schema->expects('create')->times(3)
            ->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
                $closure($blueprint);

                return true;
            });

        CustomMigration::make($migration, $this->model)->morphUlid->up();
        CustomMigration::make($migration, $this->model)->morph('ulid')->up();
        CustomMigration::make($migration, $this->model)->morph('ulid', 'test_index')->up();
    }

    #[Test]
    #[DataProvider('providesMigrationCallbacks')]
    public function morphs_to_string(Closure $migration, ?string $index): void
    {
        $this->expectNotToPerformAssertions();

        $column = m::mock(ColumnDefinition::class);
        $column->expects('nullable')->with(false)->times(6);
        $column->expects('nullable')->with(true)->times(6);

        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('createCall')->times(3);
        $blueprint->expects('string')->with('foo_type')->times(3)->andReturn($column);
        $blueprint->expects('string')->with('foo_id')->times(3)->andReturn($column);
        $blueprint->expects('string')->with('bar_type')->times(3)->andReturn($column);
        $blueprint->expects('string')->with('bar_id')->times(3)->andReturn($column);
        $blueprint->expects('index')->with(['foo_type', 'foo_id'], $index)->twice();
        $blueprint->expects('index')->with(['bar_type', 'bar_id'], $index)->twice();
        $blueprint->expects('index')->with(['foo_type', 'foo_id'], 'test_index')->once();
        $blueprint->expects('index')->with(['bar_type', 'bar_id'], 'test_index')->once();

        $this->schema->expects('create')->times(3)
            ->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
                $closure($blueprint);

                return true;
            });

        CustomMigration::make($migration, $this->model)->morphString->up();
        CustomMigration::make($migration, $this->model)->morph('string')->up();
        CustomMigration::make($migration, $this->model)->morph('string', 'test_index')->up();
    }

    public function test_morph_throws_with_unknown_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The morph type [foo] is not supported.');

        CustomMigration::make(fn() => true, $this->model)->morph('foo');
    }

    public function test_calls_after_up(): void
    {
        $this->expectNotToPerformAssertions();

        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('firstCall')->once();
        $blueprint->expects('secondCall')->once();
        $blueprint->expects('thirdCall')->once();

        $this->schema->expects('create')->once();
        $this->schema->expects('table')->times(3)
            ->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
                $closure($blueprint);

                return true;
            });

        CustomMigration::make(fn() => true, $this->model)
            ->afterUp(fn($table) => $table->firstCall())
            ->afterUp(fn($table) => $table->secondCall(), fn($table) => $table->thirdCall())
            ->up();
    }

    public function test_drops_table_automatically(): void
    {
        $this->expectNotToPerformAssertions();

        $this->schema->expects('dropIfExists')->with('test_table')->once();

        CustomMigration::make(fn() => true, $this->model)->down();
    }

    public function test_calls_before_down(): void
    {
        $this->expectNotToPerformAssertions();

        $blueprint = m::mock(Blueprint::class);
        $blueprint->expects('firstCall')->once();
        $blueprint->expects('secondCall')->once();
        $blueprint->expects('thirdCall')->once();

        $this->schema->expects('table')->times(3)
            ->withArgs(function (string $table, Closure $closure) use ($blueprint): bool {
                $closure($blueprint);

                return true;
            });

        $this->schema->expects('dropIfExists')->with('test_table')->once();

        CustomMigration::make(fn() => true, $this->model)
            ->beforeDown(fn($table) => $table->firstCall())
            ->beforeDown(fn($table) => $table->secondCall(), fn($table) => $table->thirdCall())
            ->down();
    }

}

class CreateCallerModel extends Model
{
    public static function migration(): CustomMigration
    {
        return CustomMigration::create(fn() => true);
    }
}
