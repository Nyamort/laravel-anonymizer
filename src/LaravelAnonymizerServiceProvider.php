<?php

namespace Nyamort\LaravelAnonymizer;

use Illuminate\Console\Command;
use Nyamort\LaravelAnonymizer\Commands\AnonymizeCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class LaravelAnonymizerServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-anonymizer')
            ->hasConfigFile();

        if ($this->app->runningInConsole() && class_exists(Command::class)) {
            $package->hasCommand(AnonymizeCommand::class);
        }
    }

    public function packageRegistered(): void
    {
        $this->app->bind(StrategyRegistry::class);
        $this->app->bind(LaravelAnonymizer::class);
    }
}
