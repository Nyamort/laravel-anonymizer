<?php

namespace Nyamort\LaravelAnonymizer\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use Nyamort\LaravelAnonymizer\Concerns\Anonymize;
use Nyamort\LaravelAnonymizer\Exceptions\InvalidAnonymizationRelation;

/** @internal State belongs to a single root operation, including all its descendants. */
final class AnonymizationRun
{
    /** @var array<string, true> */
    private array $visited = [];

    public function __construct(
        public readonly bool $force = false,
        public readonly bool $preview = false,
    ) {}

    public function enter(Model $model): bool
    {
        if (! $this->preview && $model->getConnection()->transactionLevel() === 0) {
            throw new LogicException('Anonymization writes require an active model transaction.');
        }

        if (! $model->exists) {
            return true;
        }

        $key = $model->getRawOriginal($model->getKeyName());
        if ($key === null) {
            throw new InvalidAnonymizationRelation('Anonymization requires the primary key of every selected model.');
        }

        $id = $model->getTable().':'.$key;
        if (isset($this->visited[$id])) {
            return false;
        }

        $this->visited[$id] = true;

        return true;
    }

    /**
     * @param  list<string>  $relations
     * @return array<string, mixed>
     */
    public function related(Model $parent, array $relations): array
    {
        $preview = [];
        if (! $parent->exists) {
            return $preview;
        }

        foreach ($relations as $name) {
            foreach ($this->children($parent, $name) as $prefix => $child) {
                if (! method_exists($child, 'runAnonymization')) {
                    throw new InvalidAnonymizationRelation("Related model [$name] must use the Anonymize trait.");
                }

                foreach ($child->runAnonymization($this) as $path => $value) {
                    $preview["$prefix.$path"] = $value;
                }
            }

            $parent->unsetRelation($name);
        }

        return $preview;
    }

    /** @return iterable<string, Model> */
    private function children(Model $parent, mixed $name): iterable
    {
        if (! is_string($name) || ! method_exists($parent, $name) || ! is_callable([$parent, $name])
            || method_exists(Model::class, $name) || method_exists(Anonymize::class, $name)
            || method_exists(SoftDeletes::class, $name)) {
            throw new InvalidAnonymizationRelation('Declare public relationship methods in anonymizationRelations().');
        }

        $relation = $parent->{$name}();
        if (! $relation instanceof HasOneOrMany || $relation->getParent() !== $parent) {
            throw new InvalidAnonymizationRelation("Relation [$name] must be hasOne, hasMany, morphOne or morphMany.");
        }

        $related = $relation->getRelated();
        if (! in_array(Anonymize::class, class_uses_recursive($related), true)) {
            throw new InvalidAnonymizationRelation("Related model [$name] must use the Anonymize trait.");
        }

        if ($related->getConnection() !== $parent->getConnection()) {
            throw new InvalidAnonymizationRelation("Relation [$name] must use the parent's database connection.");
        }

        if ($parent->isDirty($relation->getLocalKeyName())) {
            throw new InvalidAnonymizationRelation("Save the local key of [$name] before anonymizing its children.");
        }

        if ($relation->getParentKey() === null) {
            return;
        }

        // A scope or an ungrouped orWhere() must never broaden ownership.
        $query = ModelQuery::grouped($relation->getQuery())
            ->select($related->qualifyColumn('*'))
            ->where($relation->getQualifiedForeignKeyName(), $relation->getParentKey());
        if ($relation instanceof MorphOneOrMany) {
            $query->where($relation->getQualifiedMorphType(), $relation->getMorphClass());
        }

        if (! $this->preview) {
            $query->lockForUpdate();
        }

        if ($relation instanceof HasOne || $relation instanceof MorphOne) {
            if (($child = $query->first()) !== null) {
                yield $name => $child;
            }

            return;
        }

        $children = $query->reorder()->lazyById(100, $related->getQualifiedKeyName(), $related->getKeyName());
        foreach ($children as $index => $child) {
            yield "$name.$index" => $child;
        }
    }
}
