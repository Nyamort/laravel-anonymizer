<?php

namespace Nyamort\LaravelAnonymizer\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Nyamort\LaravelAnonymizer\Exceptions\AnonymizationSaveFailed;
use Nyamort\LaravelAnonymizer\Exceptions\DeletionCancelled;
use Nyamort\LaravelAnonymizer\LaravelAnonymizer;

/**
 * @mixin Model
 */
trait Anonymize
{
    use ManagesAnonymizationTransactions;

    /**
     * @return array<string, mixed>
     */
    protected function anonymizationRules(): array
    {
        return get_object_vars($this)['anonymize'] ?? [];
    }

    public function anonymize(bool $save = true): void
    {
        if (! $save) {
            app(LaravelAnonymizer::class)->anonymize($this, $this->anonymizationRules());

            return;
        }

        $this->anonymizationTransaction($this->persistAnonymization(...));
    }

    private function persistAnonymization(): void
    {
        $this->anonymize(false);

        if (! $this->saveQuietly()) {
            throw new AnonymizationSaveFailed('The model refused to save its anonymized attributes.');
        }

        if (isset(get_object_vars($this)['previous'])) {
            $this->previous = [];
        }
    }

    public function delete(): ?bool
    {
        return $this->anonymizeAndDelete();
    }

    public function anonymizeAndDelete(): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        $softDelete = method_exists($this, 'isForceDeleting') && ! $this->isForceDeleting();

        try {
            return $this->anonymizationTransaction(function () use ($softDelete): ?bool {
                if ($softDelete) {
                    $this->persistAnonymization();
                }

                $deleted = parent::delete();

                if ($deleted === false) {
                    throw new DeletionCancelled;
                }

                return $deleted;
            }, refresh: $softDelete);
        } catch (DeletionCancelled) {
            return false;
        }
    }

    /**
     * Each model is deleted in its own transaction. Vetoed models are skipped.
     *
     * @param  Builder<static>  $query
     */
    public static function anonymizeAndDeleteQuery(Builder $query, int $chunkSize = 100): int
    {
        if ($chunkSize < 1 || $query->getModel()::class !== static::class) {
            throw new InvalidArgumentException('Use a query for this model and a positive chunk size.');
        }

        if ($query->getQuery()->limit !== null || $query->getQuery()->offset !== null) {
            throw new InvalidArgumentException('Batch deletion requires an unpaginated query. Filter by primary keys instead of using limit or offset.');
        }

        $batch = (clone $query)->reorder();
        $conditions = $batch->getQuery();

        // Apply the ID cursor to the entire predicate, including ungrouped ORs.
        if ($conditions->wheres !== []) {
            $batch->setQuery($conditions->cloneWithout(['wheres'])
                ->cloneWithoutBindings(['where'])
                ->addNestedWhereQuery($conditions));
        }

        $deleted = 0;
        $batch->chunkById($chunkSize, function (Collection $models) use (&$deleted): void {
            foreach ($models as $model) {
                if ($model->getKey() === null) {
                    throw new InvalidArgumentException('Batch deletion requires the primary key.');
                }

                if ($model->anonymizeAndDelete()) {
                    $deleted++;
                }
            }
        });

        return $deleted;
    }
}
