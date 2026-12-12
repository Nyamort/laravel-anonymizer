<?php

namespace Nyamort\LaravelAnonymizer\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Nyamort\LaravelAnonymizer\Concerns\Anonymize;
use ReflectionClass;

/** @internal Only scalar selection criteria travel to the worker. */
final readonly class AnonymizationSelection
{
    /** @var class-string<Model> */
    public string $modelClass;

    public string $column;

    private ?string $connection;

    public static function fromInput(mixed $modelClass, mixed $before, mixed $column): self
    {
        if (! is_string($modelClass) || ! is_string($before) || ($column !== null && ! is_string($column))) {
            throw new InvalidArgumentException('Provide a model class and a cutoff using --before=YYYY-MM-DD.');
        }

        return new self($modelClass, $before, $column);
    }

    private function __construct(string $modelClass, public string $before, ?string $column)
    {
        if (! is_subclass_of($modelClass, Model::class)
            || ! (new ReflectionClass($modelClass))->isInstantiable()
            || ! in_array(Anonymize::class, class_uses_recursive($modelClass), true)) {
            throw new InvalidArgumentException('Choose an Eloquent model that uses the Anonymize trait.');
        }

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $before, $date)
            || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new InvalidArgumentException('Provide a valid exclusive cutoff using --before=YYYY-MM-DD.');
        }

        $this->modelClass = $modelClass;
        $model = new $modelClass;
        $this->connection = $model->getConnection()->getName();
        $column ??= $model->getCreatedAtColumn();

        if (! is_string($column) || ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column)) {
            throw new InvalidArgumentException('Provide a single date column using --column.');
        }

        $schema = $model->getConnection()->getSchemaBuilder();
        $type = strtolower($schema->getColumnType($model->getTable(), $column));
        if (! in_array($type, ['date', 'datetime', 'datetime2', 'datetimeoffset', 'smalldatetime', 'timestamp', 'timestamptz'], true)) {
            throw new InvalidArgumentException('The cutoff column must store dates or timestamps.');
        }

        $this->column = $column;
    }

    /** @return Builder<Model> */
    public function query(): Builder
    {
        $model = (new $this->modelClass)->setConnection($this->connection);

        return ModelQuery::grouped($model->newQuery())
            ->withoutEagerLoads()
            ->reorder()
            ->select($model->qualifyColumn('*'))
            ->where($model->qualifyColumn($this->column), '<', $this->before);
    }

    public function process(int|string $key): bool
    {
        $query = $this->query();

        return $query->getModel()->getConnection()->transaction(function () use ($query, $key): bool {
            // Re-evaluate the cutoff and all global scopes under the same lock as the write.
            $model = $query->whereKey($key)->lockForUpdate()->first();
            if ($model === null) {
                return false;
            }

            if (! method_exists($model, 'runAnonymization')) {
                throw new InvalidArgumentException('The selected model must still use the Anonymize trait.');
            }

            $model->runAnonymization(new AnonymizationRun);

            return true;
        });
    }
}
