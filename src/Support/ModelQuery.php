<?php

namespace Nyamort\LaravelAnonymizer\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** @internal */
final class ModelQuery
{
    /**
     * Keep OR predicates inside a single group before adding ownership or ID constraints.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    public static function grouped(Builder $query): Builder
    {
        $copy = (clone $query)->applyScopes()->withoutGlobalScopes();
        $conditions = $copy->getQuery();

        if ($conditions->limit !== null || $conditions->offset !== null || $conditions->unions) {
            throw new InvalidArgumentException('Anonymization requires an unpaginated query without unions.');
        }

        if ($conditions->wheres !== []) {
            $copy->setQuery($conditions->cloneWithout(['wheres'])
                ->cloneWithoutBindings(['where'])
                ->addNestedWhereQuery($conditions));
        }

        return $copy;
    }
}
