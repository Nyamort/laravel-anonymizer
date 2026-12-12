<?php

namespace Nyamort\LaravelAnonymizer\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Nyamort\LaravelAnonymizer\Concerns\Anonymize;

/**
 * @property string $reference
 * @property string $team
 * @property string $detail
 */
class Subscriber extends Model
{
    use Anonymize;

    protected $primaryKey = 'reference';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('visible', function (Builder $query): void {
            $query->where('team', 'blue')->orWhere('team', 'green');
        });
    }

    /** @return array<string, string> */
    protected function anonymizationRules(): array
    {
        return ['detail' => 'mask'];
    }
}
