<?php

namespace Nyamort\LaravelAnonymizer\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Nyamort\LaravelAnonymizer\Concerns\Anonymize;

class Contact extends Model
{
    use Anonymize;

    protected $table = 'contacts';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function anonymizationRules(): array
    {
        return ['detail' => 'hash'];
    }
}
