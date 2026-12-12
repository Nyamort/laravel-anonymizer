<?php

namespace Nyamort\LaravelAnonymizer\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Nyamort\LaravelAnonymizer\Exceptions\AnonymizationSaveFailed;
use Nyamort\LaravelAnonymizer\Exceptions\DeletionCancelled;
use Nyamort\LaravelAnonymizer\Exceptions\InvalidAnonymizationRule;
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

    protected function anonymizedAtColumn(): ?string
    {
        return null;
    }

    public function isAnonymized(): bool
    {
        $column = $this->anonymizedAtColumn();

        return $column !== null && $this->getRawOriginal($column) !== null;
    }

    /** @return array<string, mixed> */
    public function previewAnonymization(bool $force = false): array
    {
        $copy = clone $this;
        $rules = $copy->pendingAnonymizationRules($force);

        return $rules === null ? [] : app(LaravelAnonymizer::class)->preview($copy, $rules);
    }

    public function anonymize(bool $save = true, bool $force = false): void
    {
        if (! $save) {
            if (($rules = $this->pendingAnonymizationRules($force)) !== null) {
                app(LaravelAnonymizer::class)->anonymize($this, $rules);
            }

            return;
        }

        $this->anonymizationTransaction(fn () => $this->persistAnonymization($force));
    }

    /** @return array<string, mixed>|null */
    private function pendingAnonymizationRules(bool $force): ?array
    {
        $rules = $this->anonymizationRules();
        $column = $this->anonymizedAtColumn();

        if ($column !== null) {
            $reserved = [$this->getKeyName(), $this->getCreatedAtColumn(), $this->getUpdatedAtColumn()];
            if (method_exists($this, 'getDeletedAtColumn')) {
                $reserved[] = $this->getDeletedAtColumn();
            }

            foreach (array_keys($rules) as $path) {
                $reserved[] = explode('.', (string) $path, 2)[0];
            }

            if ($column === '' || str_contains($column, '.') || in_array($column, $reserved, true)) {
                throw new InvalidAnonymizationRule('Use a dedicated timestamp column for the anonymization marker.');
            }
        }

        return ! $force && $this->isAnonymized() ? null : $rules;
    }

    private function persistAnonymization(bool $force = false): void
    {
        if (($rules = $this->pendingAnonymizationRules($force)) !== null) {
            app(LaravelAnonymizer::class)->anonymize($this, $rules);

            if (($column = $this->anonymizedAtColumn()) !== null) {
                $this->setAttribute($column, $this->freshTimestampString());
            }

            if (! $this->saveQuietly()) {
                throw new AnonymizationSaveFailed('The model refused to save its anonymized attributes.');
            }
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
