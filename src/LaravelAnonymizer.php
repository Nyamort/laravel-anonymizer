<?php

namespace Nyamort\LaravelAnonymizer;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Nyamort\LaravelAnonymizer\Contracts\AnonymizationStrategy;
use Nyamort\LaravelAnonymizer\Exceptions\InvalidAnonymizationRule;
use Nyamort\LaravelAnonymizer\Strategies\KeepStrategy;
use Nyamort\LaravelAnonymizer\Support\AttributePath;
use ReflectionFunction;
use Throwable;

class LaravelAnonymizer
{
    public function __construct(private StrategyRegistry $strategies) {}

    /**
     * @param  array<array-key, mixed>  $rules
     */
    public function anonymize(Model $model, array $rules): Model
    {
        $attributes = $model->getAttributes();

        try {
            [$values] = $this->evaluate($model, $rules);

            foreach ($values as $attribute => $value) {
                $model->setAttribute($attribute, $value);
            }
        } catch (Throwable $exception) {
            $model->setRawAttributes($attributes);

            throw $exception;
        }

        return $model;
    }

    /**
     * @param  array<array-key, mixed>  $rules
     * @return array<string, mixed> Replacements indexed by concrete paths.
     */
    public function preview(Model $model, array $rules): array
    {
        [, $replacements] = $this->evaluate(clone $model, $rules);

        return $replacements;
    }

    /**
     * @param  array<array-key, mixed>  $rules
     * @return list<array{AttributePath, callable}>
     */
    private function prepareRules(array $rules): array
    {
        $strategies = [];
        $paths = [];
        foreach ($rules as $name => $rule) {
            if (! is_string($name)) {
                throw new InvalidAnonymizationRule('Anonymization rules must use non-empty attribute names.');
            }

            $path = new AttributePath($name);
            foreach ($paths[$path->column] ?? [] as $existing) {
                if ($path->overlaps($existing)) {
                    throw new InvalidAnonymizationRule("Overlapping anonymization paths [$existing->name] and [$name].");
                }
            }
            $paths[$path->column][] = $path;

            try {
                $strategies[] = [$path, $this->prepareStrategy($this->strategies->resolve($rule))];
            } catch (InvalidArgumentException $exception) {
                throw new InvalidAnonymizationRule("Invalid rule for [$name]. ".$exception->getMessage(), previous: $exception);
            }
        }

        return $strategies;
    }

    /**
     * @param  array<array-key, mixed>  $rules
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function evaluate(Model $model, array $rules): array
    {
        $values = $replacements = [];
        foreach ($this->prepareRules($rules) as [$path, $strategy]) {
            if ($strategy instanceof KeepStrategy) {
                continue;
            }

            $column = $path->column;
            if ($path->segments === []) {
                $values[$column] = $replacements[$column] = $this->invokeStrategy($strategy, $model, $column);

                continue;
            }

            $current = $values[$column] ?? $model->getAttribute($column);
            $updated = $path->transform($current, function (mixed $value, string $key) use ($strategy, $model, &$replacements) {
                return $replacements[$key] = $strategy($value, $model);
            });

            if ($updated !== $current) {
                $values[$column] = $updated;
            }
        }

        return [$values, $replacements];
    }

    protected function invokeStrategy(callable $strategy, Model $model, string $attribute): mixed
    {
        return $strategy($model->getAttribute($attribute), $model);
    }

    private function prepareStrategy(callable $strategy): callable
    {
        if ($strategy instanceof AnonymizationStrategy) {
            return $strategy;
        }

        $reflection = new ReflectionFunction(Closure::fromCallable($strategy));

        if ($reflection->getNumberOfRequiredParameters() > 2) {
            throw new InvalidArgumentException('Anonymization callables may require at most two arguments: value and model.');
        }

        $parameters = $reflection->isVariadic() ? 2 : $reflection->getNumberOfParameters();
        if ($reflection->isInternal() && $reflection->getNumberOfRequiredParameters() <= 1) {
            // Optional parameters of native functions such as trim() are not models.
            $parameters = min($parameters, 1);
        }

        return match ($parameters) {
            0 => fn () => $strategy(),
            1 => fn (mixed $value) => $strategy($value),
            default => $strategy,
        };
    }
}
