<?php

namespace Nyamort\LaravelAnonymizer\Tests\Fixtures;

class CustomUser extends User
{
    /** @var array<string, string> */
    protected array $anonymize = [
        'name' => UppercaseStrategy::class,
        'email' => UppercaseStrategy::class,
        'note' => UppercaseStrategy::class,
        'meta' => UppercaseStrategy::class,
    ];
}
