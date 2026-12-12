<?php

namespace Nyamort\LaravelAnonymizer\Benchmarks;

use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Nyamort\LaravelAnonymizer\Concerns\Anonymize;
use Nyamort\LaravelAnonymizer\LaravelAnonymizerServiceProvider;
use RuntimeException;

require dirname(__DIR__).'/vendor/autoload.php';

final class BenchmarkUser extends Model
{
    use Anonymize;
    use SoftDeletes;

    protected $casts = ['meta' => 'array'];

    /** @return array<string, string> */
    protected function anonymizationRules(): array
    {
        return [
            'name' => 'mask',
            'email' => 'email',
            'note' => 'hash',
            'meta.device.ip' => 'null',
        ];
    }
}

function seed(int $size): void
{
    $connection = (new BenchmarkUser)->getConnection();
    $schema = $connection->getSchemaBuilder();
    $schema->dropIfExists('benchmark_users');
    $schema->create('benchmark_users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('note');
        $table->json('meta');
        $table->timestamps();
        $table->softDeletes();
    });

    $rows = [];
    for ($i = 1; $i <= $size; $i++) {
        $rows[] = [
            'name' => "Sample $i",
            'email' => "sample$i@example.test",
            'note' => 'Sample note',
            'meta' => '{"device":{"ip":"192.0.2.1","kind":"web"}}',
            'created_at' => '2020-01-01 00:00:00',
        ];

        if (count($rows) === 100 || $i === $size) {
            $connection->table('benchmark_users')->insert($rows);
            $rows = [];
        }
    }
}

function verifyResults(int $size, bool $deleted): void
{
    $connection = (new BenchmarkUser)->getConnection();
    $query = $connection->table('benchmark_users')
        ->where('name', '[anonymous]')
        ->where('email', 'like', 'anonymous+%@example.test')
        ->where('note', hash('sha256', 'Sample note'))
        ->where('meta', '{"device":{"ip":null,"kind":"web"}}');
    $deleted ? $query->whereNotNull('deleted_at') : $query->whereNull('deleted_at');

    if ($query->count() !== $size) {
        throw new RuntimeException('Anonymized rows failed verification.');
    }
}

$sizes = array_slice($argv ?? [], 1) ?: [10_000, 100_000];
$app = new Application(dirname(__DIR__));
$app->instance('config', new Repository([
    'database' => [
        'default' => 'benchmark',
        'connections' => ['benchmark' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ],
]));
$app->register(DatabaseServiceProvider::class);
$app->register(LaravelAnonymizerServiceProvider::class);
$app->boot();
$artisan = new Artisan($app, $app['events'], $app->version());
$chunk = 100;

printf("PHP %s, Laravel %s, SQLite in memory, chunks of %d\n", PHP_VERSION, $app->version(), $chunk);
printf("%-16s %9s %10s %12s %14s\n", 'Operation', 'Rows', 'Seconds', 'Rows/s', 'PHP peak MiB');

foreach ($sizes as $argument) {
    $size = filter_var($argument, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($size === false) {
        fwrite(STDERR, "Pass positive row counts, e.g. composer benchmark -- 10000 100000\n");
        exit(2);
    }

    foreach (['Artisan', 'Soft delete'] as $operation) {
        seed($size);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $start = hrtime(true);
        if ($operation === 'Artisan') {
            $status = $artisan->call('anonymizer:run', [
                'model' => BenchmarkUser::class,
                '--before' => '2021-01-01',
                '--chunk' => $chunk,
                '--force' => true,
                '--quiet' => true,
            ]);
            if ($status !== 0) {
                throw new RuntimeException('The Artisan run failed.');
            }
        } elseif (BenchmarkUser::anonymizeAndDeleteQuery(BenchmarkUser::query(), $chunk) !== $size) {
            throw new RuntimeException('The batch processed an unexpected number of rows.');
        }

        $seconds = (hrtime(true) - $start) / 1e9;
        $peak = memory_get_peak_usage(true) / 1048576;
        verifyResults($size, $operation === 'Soft delete');
        printf("%-16s %9d %10.3f %12.0f %14.1f\n", $operation, $size, $seconds, $size / $seconds, $peak);
    }
}
