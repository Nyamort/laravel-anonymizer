<?php

namespace Nyamort\LaravelAnonymizer\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use Throwable;

/**
 * @internal
 *
 * @mixin Model
 */
trait ManagesAnonymizationTransactions
{
    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @param  Builder<static>|null  $selection
     * @return T|null
     */
    private function anonymizationTransaction(Closure $operation, bool $refresh = true, ?Builder $selection = null): mixed
    {
        $attributes = $this->getAttributes();
        $original = $this->getRawOriginal();
        $changes = $this->getChanges();
        $previous = get_object_vars($this)['previous'] ?? null;
        $exists = $this->exists;
        $created = $this->wasRecentlyCreated;
        $relations = $this->getRelations();

        try {
            return $this->getConnection()->transaction(function () use ($operation, $refresh, $selection) {
                if ($refresh && $this->exists && ! $this->lockAnonymizationRow($selection)) {
                    return null;
                }

                return $operation();
            });
        } catch (Throwable $exception) {
            $this->setRawAttributes($attributes);
            $this->original = $original;
            $this->changes = $changes;
            $this->exists = $exists;
            $this->wasRecentlyCreated = $created;
            $this->setRelations($relations);

            if ($previous !== null) {
                $this->previous = $previous;
            }

            // SoftDeletes resets this flag only when delete() returns normally.
            if (property_exists($this, 'forceDeleting') && $this->forceDeleting) {
                $this->forceDeleting = false;
            }

            throw $exception;
        }
    }

    /** @param Builder<static>|null $selection */
    private function lockAnonymizationRow(?Builder $selection): bool
    {
        $key = $this->getKeyForSelectQuery();
        if ($key === null) {
            throw new InvalidArgumentException('Anonymizing an existing model requires its primary key.');
        }

        // A batch candidate can change or disappear before its turn. Check the
        // complete predicate in the locking read, without firing retrieved twice.
        $query = $selection === null
            ? $this->setKeysForSelectQuery($this->newModelQuery())
            : (clone $selection)->select($this->qualifyColumn('*'))->whereKey($key);
        $row = $query->lockForUpdate()->toBase()->first();

        if ($row === null) {
            if ($selection !== null) {
                return false;
            }

            throw (new ModelNotFoundException)->setModel(static::class);
        }

        $dirty = $this->getDirty();
        $this->setRawAttributes((array) $row, true);
        $this->setRawAttributes(array_replace((array) $row, $dirty));

        return true;
    }
}
