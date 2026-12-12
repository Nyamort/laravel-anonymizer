<?php

namespace Nyamort\LaravelAnonymizer\Concerns;

use Closure;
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
     * @return T
     */
    private function anonymizationTransaction(Closure $operation, bool $refresh = true): mixed
    {
        $attributes = $this->getAttributes();
        $original = $this->getRawOriginal();
        $changes = $this->getChanges();
        $previous = get_object_vars($this)['previous'] ?? null;
        $exists = $this->exists;
        $created = $this->wasRecentlyCreated;
        $relations = $this->getRelations();

        try {
            return $this->getConnection()->transaction(function () use ($operation, $refresh) {
                if ($refresh && $this->exists) {
                    $this->lockAnonymizationRow();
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

    private function lockAnonymizationRow(): void
    {
        if ($this->getKeyForSelectQuery() === null) {
            throw new InvalidArgumentException('Anonymizing an existing model requires its primary key.');
        }

        // Refresh the baseline used for dirty checks without firing retrieved observers.
        $row = $this->setKeysForSelectQuery($this->newModelQuery())->lockForUpdate()->toBase()->first();

        if ($row === null) {
            throw (new ModelNotFoundException)->setModel(static::class);
        }

        $dirty = $this->getDirty();
        $this->setRawAttributes((array) $row, true);
        $this->setRawAttributes(array_replace((array) $row, $dirty));
    }
}
