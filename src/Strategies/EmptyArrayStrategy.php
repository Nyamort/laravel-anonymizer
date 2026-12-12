<?php

namespace Nyamort\LaravelAnonymizer\Strategies;

use Illuminate\Database\Eloquent\Model;
use Nyamort\LaravelAnonymizer\Contracts\AnonymizationStrategy;

class EmptyArrayStrategy implements AnonymizationStrategy
{
    /** @return array{} */
    public function __invoke(mixed $value, Model $model): array
    {
        return [];
    }
}
