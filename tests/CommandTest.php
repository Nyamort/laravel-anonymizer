<?php

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Nyamort\LaravelAnonymizer\Jobs\AnonymizeRecord;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\MarkedUser;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\Subscriber;

function createRetentionUser(string $email, string $created = '2021-05-01', string $updated = '2021-05-02'): MarkedUser
{
    return MarkedUser::forceCreate([
        'name' => 'Private Name',
        'email' => $email,
        'note' => 'Private note',
        'created_at' => $created,
        'updated_at' => $updated,
    ]);
}

beforeEach(function () {
    $this->arguments = ['model' => MarkedUser::class, '--before' => '2022-01-01', '--chunk' => '2'];
});

it('processes eligible records across chunks with a strict cutoff and normal model scopes', function () {
    $rows = collect(range(1, 5))->map(fn ($id) => createRetentionUser("old$id@example.test"));
    $boundary = createRetentionUser('boundary@example.test', '2022-01-01');
    $new = createRetentionUser('new@example.test', '2022-01-02');
    $deleted = createRetentionUser('deleted@example.test');
    DB::table('users')->where('id', $deleted->id)->update(['deleted_at' => now()]);

    $result = Artisan::call('anonymizer:run', $this->arguments + ['--force' => true]);
    expect($result)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('Processed 5 records')
        ->and($boundary->fresh()->name)->toBe('Private Name')
        ->and($new->fresh()->isAnonymized())->toBeFalse()
        ->and($deleted->fresh()->isAnonymized())->toBeFalse();

    foreach ($rows as $row) {
        expect($row->fresh()->isAnonymized())->toBeTrue()
            ->and($row->fresh()->name)->toBe('[anonymous]')
            ->and($row->fresh()->trashed())->toBeFalse();
    }

    $email = $rows->first()->fresh()->email;
    expect(Artisan::call('anonymizer:run', $this->arguments + ['--force' => true]))->toBe(Command::SUCCESS);
    expect($rows->first()->fresh()->email)->toBe($email);
});

it('respects a custom eligibility column and handles empty queries', function () {
    $user = createRetentionUser('active@example.test', updated: '2022-08-03');
    $result = Artisan::call('anonymizer:run', $this->arguments + ['--column' => 'updated_at', '--force' => true]);
    expect($result)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('No matching records')
        ->and($user->fresh()->isAnonymized())->toBeFalse();
});

it('groups scope disjunctions and processes string keys in bounded pages', function () {
    $schema = Schema::connection('testing');
    $schema->create('subscribers', function (Blueprint $table): void {
        $table->string('reference')->primary();
        $table->string('team');
        $table->string('detail');
        $table->timestamps();
    });
    $this->beforeApplicationDestroyed(fn () => $schema->drop('subscribers'));
    foreach (['blue', 'green', 'red', 'blue'] as $index => $team) {
        Subscriber::create([
            'reference' => 'key-'.$index,
            'team' => $team,
            'detail' => 'private',
            'created_at' => $index === 3 ? '2024-01-01' : '2020-01-01',
        ]);
    }

    $result = Artisan::call('anonymizer:run', [
        'model' => Subscriber::class, '--before' => '2022-01-01', '--chunk' => '1', '--force' => true,
    ]);

    expect($result)->toBe(Command::SUCCESS)
        ->and(DB::table('subscribers')->orderBy('reference')->pluck('detail')->all())
        ->toBe(['[anonymous]', '[anonymous]', 'private', 'private']);
});

it('previews counts only, without writes, personal data or jobs', function () {
    Queue::fake();
    $user = createRetentionUser('private@example.test');
    $result = Artisan::call('anonymizer:run', $this->arguments + ['--dry-run' => true]);

    expect($result)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('5 planned replacements')
        ->not->toContain('Private Name', 'private@example.test', '[anonymous]', 'Private note')
        ->and($user->fresh()->isAnonymized())->toBeFalse();
    Queue::assertNothingPushed();
});

it('cancels writes and dispatch unless the operator confirms', function (bool $queue) {
    Queue::fake();
    $user = createRetentionUser('private@example.test');
    $this->artisan('anonymizer:run', $this->arguments + ['--queue' => $queue])
        ->expectsConfirmation($queue ? 'Dispatch anonymization jobs?' : 'Anonymize these records now?', 'no')
        ->assertExitCode(Command::FAILURE);

    expect($user->fresh()->isAnonymized())->toBeFalse();
    Queue::assertNothingPushed();
})->with([true, false]);

it('rejects invalid filters and options before writing or dispatching', function (array $invalid) {
    Queue::fake();
    $user = createRetentionUser('private@example.test');
    $result = Artisan::call('anonymizer:run', $invalid + $this->arguments + ['--force' => true]);
    expect($result)->toBe(Command::INVALID)
        ->and($user->fresh()->isAnonymized())->toBeFalse();
    Queue::assertNothingPushed();
})->with([
    'missing cutoff' => [['--before' => '']],
    'invalid date' => [['--before' => '2023-02-29']],
    'relative date' => [['--before' => 'yesterday']],
    'missing model' => [['model' => 'MissingModel']],
    'abstract model' => [['model' => Model::class]],
    'unrelated model' => [['model' => AuthUser::class]],
    'non-date column' => [['--column' => 'email']],
    'unknown column' => [['--column' => 'missing']],
    'expression' => [['--column' => 'date(created_at)']],
    'zero chunk' => [['--chunk' => '0']],
    'fractional chunk' => [['--chunk' => '1.5']],
    'ambiguous mode' => [['--dry-run' => true, '--queue' => true]],
]);

it('requires a cutoff even when confirmation is skipped', function () {
    $user = createRetentionUser('private@example.test');
    $result = Artisan::call('anonymizer:run', ['model' => MarkedUser::class, '--force' => true]);
    expect($result)->toBe(Command::INVALID)
        ->and(Artisan::output())->toContain('--before=YYYY-MM-DD')
        ->and($user->fresh()->isAnonymized())->toBeFalse();
});

it('rechecks eligibility and soft deletion when a queued job is handled', function () {
    Queue::fake();
    $changed = createRetentionUser('changed@example.test');
    $deleted = createRetentionUser('deleted@example.test');
    $selected = createRetentionUser('selected@example.test');
    createRetentionUser('new@example.test', '2024-01-01');

    $result = Artisan::call('anonymizer:run', $this->arguments + ['--queue' => true, '--force' => true]);
    expect($result)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('Dispatched 3 anonymization jobs')
        ->and($selected->fresh()->isAnonymized())->toBeFalse();
    Queue::assertPushed(AnonymizeRecord::class, 3);

    DB::table('users')->where('id', $changed->id)->update(['created_at' => '2024-01-01']);
    DB::table('users')->where('id', $deleted->id)->update(['deleted_at' => now()]);
    foreach (Queue::pushed(AnonymizeRecord::class) as $job) {
        $serialized = serialize($job);
        expect($serialized)->not->toContain('Private Name', '@example.test', 'Private note');
        expect(unserialize($serialized)->handle())->toBe($job->key === $selected->id);
    }
    expect($changed->fresh()->isAnonymized())->toBeFalse()
        ->and($deleted->fresh()->isAnonymized())->toBeFalse()
        ->and($selected->fresh()->isAnonymized())->toBeTrue();
});

it('runs an encrypted job through a real database queue', function () {
    $schema = Schema::connection('testing');
    $schema->create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    $this->beforeApplicationDestroyed(fn () => $schema->drop('jobs'));
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('queue.default', 'anonymizer-test');
    config()->set('queue.connections.anonymizer-test', [
        'driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default',
    ]);
    $user = createRetentionUser('private@example.test');
    expect(Artisan::call('anonymizer:run', $this->arguments + ['--force' => true, '--queue' => true]))
        ->toBe(Command::SUCCESS);
    $payload = json_decode(DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
    expect($payload['data']['command'])->not->toContain(MarkedUser::class, '2022-01-01', 'private@example.test');
    expect($user->fresh()->isAnonymized())->toBeFalse();

    Queue::connection('anonymizer-test')->pop()->fire();
    expect($user->fresh()->isAnonymized())->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('stops at a failed record and reports no private values', function () {
    $first = createRetentionUser('first@example.test');
    $failed = createRetentionUser('failed@example.test');
    $last = createRetentionUser('last@example.test');
    config()->set('anonymizer.strategies.mask', function ($value, $user) use ($failed) {
        if ($user->is($failed)) {
            throw new RuntimeException($user->email);
        }

        return '[anonymous]';
    });
    $result = Artisan::call('anonymizer:run', $this->arguments + ['--force' => true]);

    expect($result)->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('Stopped after 1 record.')->not->toContain('failed@example.test')
        ->and($first->fresh()->isAnonymized())->toBeTrue()
        ->and($failed->fresh()->isAnonymized())->toBeFalse()
        ->and($last->fresh()->isAnonymized())->toBeFalse();
});
