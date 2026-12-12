<?php

namespace Nyamort\LaravelAnonymizer\Tests\Fixtures;

class MarkedUser extends User
{
    protected $table = 'users';

    protected function anonymizedAtColumn(): ?string
    {
        return 'anonymized_at';
    }
}
