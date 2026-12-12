<?php

namespace Nyamort\LaravelAnonymizer\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Nyamort\LaravelAnonymizer\Support\AnonymizationSelection;

final readonly class AnonymizeRecord implements ShouldBeEncrypted, ShouldQueue
{
    public function __construct(
        public AnonymizationSelection $selection,
        public int|string $key,
    ) {}

    public function handle(): bool
    {
        return $this->selection->process($this->key);
    }
}
