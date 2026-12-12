<?php

namespace Nyamort\LaravelAnonymizer\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Nyamort\LaravelAnonymizer\LaravelAnonymizerServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'Nyamort\\LaravelAnonymizer\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );
    }

    protected function tearDown(): void
    {
        $connections = $this->app['db']->getConnections();

        try {
            parent::tearDown();
        } finally {
            // Drop this test's tables first, then release every PDO handle, including the competing writer.
            foreach ($connections as $connection) {
                $connection->disconnect();
            }
        }
    }

    protected function getPackageProviders($app)
    {
        return [
            LaravelAnonymizerServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        $driver = getenv('ANONYMIZER_TEST_DRIVER') ?: 'sqlite';
        $external = in_array($driver, ['mysql', 'pgsql'], true);
        config()->set('database.default', 'testing');
        config()->set('database.connections.testing', $external ? [
            'driver' => $driver,
            'host' => '127.0.0.1',
            'port' => getenv('ANONYMIZER_TEST_PORT') ?: ($driver === 'pgsql' ? 5432 : 3306),
            'database' => 'anonymizer_test',
            'username' => 'tester',
            'password' => getenv('ANONYMIZER_TEST_PASSWORD'),
            'prefix' => 'test_'.bin2hex(random_bytes(6)).'_',
        ] : [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $schema = Schema::connection('testing');
        collect(['users', 'custom_users'])
            ->each(function (string $table) use ($external, $schema): void {
                $schema->create($table, function (Blueprint $table): void {
                    $table->id();
                    $table->string('name');
                    $table->string('email')->unique();
                    $table->text('note')->nullable();
                    $table->json('meta')->nullable();
                    $table->string('phone')->nullable();
                    $table->timestamp('anonymized_at')->nullable();
                    $table->timestamps();
                    $table->softDeletes();
                });

                if ($external) {
                    $this->beforeApplicationDestroyed(fn () => $schema->drop($table));
                }
            });
    }
}
