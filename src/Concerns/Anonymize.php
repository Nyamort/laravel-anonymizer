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
use Nyamort\LaravelAnonymizer\Support\AnonymizationRun;
use Nyamort\LaravelAnonymizer\Support\ModelQuery;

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

    /** @return list<string> */
    protected function anonymizationRelations(): array
    {
        return [];
    }

    public function isAnonymized(): bool
    {
        $column = $this->anonymizedAtColumn();

        return $column !== null && $this->getRawOriginal($column) !== null;
    }

    /** @return array<string, mixed> */
    public function previewAnonymization(bool $force = false): array
    {
        return (clone $this)->runAnonymization(new AnonymizationRun($force, preview: true));
    }

    public function anonymize(bool $save = true, bool $force = false): void
    {
        if (! $save) {
            if (($rules = $this->pendingAnonymizationRules($force)) !== null) {
                app(LaravelAnonymizer::class)->anonymize($this, $rules);
            }

            return;
        }

        $this->anonymizationTransaction(fn () => $this->runAnonymization(new AnonymizationRun($force)));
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

    /**
     * @internal Called on a locked model or a copy used for previews.
     *
     * @return array<string, mixed>
     */
    public function runAnonymization(AnonymizationRun $run): array
    {
        if (! $run->enter($this)) {
            return [];
        }

        $rules = $this->pendingAnonymizationRules($run->force);
        $related = $run->related($this, $this->anonymizationRelations());

        if ($run->preview) {
            $values = $rules === null ? [] : app(LaravelAnonymizer::class)->preview($this, $rules);

            return $values + $related;
        }

        if ($rules !== null) {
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

        return [];
    }

    public function delete(): ?bool
    {
        return $this->anonymizeAndDelete();
    }

    public function anonymizeAndDelete(): ?bool
    {
        return $this->deleteIfSelected(null);
    }

    /** @param Builder<static>|null $selection */
    private function deleteIfSelected(?Builder $selection): ?bool
    {
        if (! $this->exists) {
            return parent::delete();
        }

        $softDelete = method_exists($this, 'isForceDeleting') && ! $this->isForceDeleting();

        try {
            return $this->anonymizationTransaction(function () use ($softDelete): ?bool {
                if ($softDelete) {
                    $this->runAnonymization(new AnonymizationRun);
                }

                $deleted = parent::delete();

                if ($deleted === false) {
                    throw new DeletionCancelled;
                }

                return $deleted;
            }, refresh: $softDelete || $selection !== null, selection: $selection);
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

        $batch = ModelQuery::grouped($query)->reorder();
        $deleted = 0;
        $batch->chunkById($chunkSize, function (Collection $models) use ($batch, &$deleted): void {
            foreach ($models as $model) {
                if ($model->getKey() === null) {
                    throw new InvalidArgumentException('Batch deletion requires the primary key.');
                }

                if ($model->deleteIfSelected($batch)) {
                    $deleted++;
                }
            }
        }, $batch->getModel()->getQualifiedKeyName(), $batch->getModel()->getKeyName());

        return $deleted;
    }
}
