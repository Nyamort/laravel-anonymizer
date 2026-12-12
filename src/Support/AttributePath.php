<?php

namespace Nyamort\LaravelAnonymizer\Support;

use Closure;
use Nyamort\LaravelAnonymizer\Exceptions\InvalidAnonymizationRule;

/** @internal */
final readonly class AttributePath
{
    public string $column;

    /** @var list<string> */
    public array $segments;

    public function __construct(public string $name)
    {
        $parts = explode('.', $name);

        if ($parts[0] === '*' || in_array('', $parts, true)) {
            throw new InvalidAnonymizationRule("Invalid anonymization path [$name]. Use a column and non-empty path segments.");
        }

        $this->column = array_shift($parts);
        $this->segments = $parts;
    }

    public function overlaps(self $other): bool
    {
        if ($this->column !== $other->column) {
            return false;
        }

        foreach ($this->segments as $index => $segment) {
            $candidate = $other->segments[$index] ?? '*';

            if ($segment !== '*' && $candidate !== '*' && $segment !== $candidate) {
                return false;
            }
        }

        return true;
    }

    /** @param Closure(mixed, string): mixed $replace */
    public function transform(mixed $value, Closure $replace): mixed
    {
        return $this->walk($value, $this->column, 0, $replace);
    }

    /** @param Closure(mixed, string): mixed $replace */
    private function walk(mixed $value, string $path, int $depth, Closure $replace): mixed
    {
        if (! isset($this->segments[$depth])) {
            return $replace($value, $path);
        }

        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw new InvalidAnonymizationRule("Path [$this->name] requires an array cast and nested arrays.");
        }

        $segment = $this->segments[$depth];
        $keys = $segment === '*' ? array_keys($value) : [$segment];

        foreach ($keys as $key) {
            if (array_key_exists($key, $value)) {
                $value[$key] = $this->walk($value[$key], "$path.$key", $depth + 1, $replace);
            }
        }

        return $value;
    }
}
