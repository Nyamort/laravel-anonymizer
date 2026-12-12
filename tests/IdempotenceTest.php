<?php

use Illuminate\Support\Facades\DB;
use Nyamort\LaravelAnonymizer\Exceptions\InvalidAnonymizationRule;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\MarkedUser;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\User;

it('previews replacements without mutating, writing or marking the instance', function () {
    $user = MarkedUser::create(['name' => 'Jane', 'email' => 'jane@example.com', 'note' => 'secret']);
    $user->name = 'Local';
    $attributes = $user->getAttributes();
    $original = $user->getRawOriginal();
    DB::enableQueryLog();
    $preview = $user->previewAnonymization();

    expect(DB::getQueryLog())->toBe([])
        ->and($preview['name'])->toBe('[anonymous]')
        ->and($preview['note'])->toBe(hash('sha256', 'secret'))
        ->and($preview['email'])->toEndWith('@example.test')
        ->and($user->getAttributes())->toBe($attributes)
        ->and($user->getRawOriginal())->toBe($original)
        ->and($user->isAnonymized())->toBeFalse();
});

it('rechecks the marker under lock across instances, deletion and restoration', function () {
    $user = MarkedUser::create(['name' => 'Jane', 'email' => 'jane@example.com', 'note' => 'secret']);
    $stale = $user->fresh();
    $user->anonymize();
    $email = $user->email;
    $marker = $user->anonymized_at;
    config()->set('anonymizer.strategies.email', fn () => throw new RuntimeException('Unexpected repeat'));

    $stale->anonymize();
    expect($marker)->not->toBeNull()
        ->and($stale->isAnonymized())->toBeTrue()
        ->and($stale->previewAnonymization())->toBe([])
        ->and($stale->email)->toBe($email)
        ->and($stale->delete())->toBeTrue()
        ->and($stale->restore())->toBeTrue()
        ->and($stale->fresh()->anonymized_at)->toBe($marker)
        ->and($stale->fresh()->note)->toBe(hash('sha256', 'secret'));
});

it('supports deliberate reprocessing and preserves the default behaviour without a marker', function () {
    $user = MarkedUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $user->anonymize();
    $user->update(['note' => 'changed']);
    expect($user->previewAnonymization(force: true)['note'])->toBe(hash('sha256', 'changed'));
    $user->anonymize(force: true);
    expect($user->fresh()->note)->toBe(hash('sha256', 'changed'));

    $plain = User::create(['name' => 'John', 'email' => 'john@example.com', 'note' => 'secret']);
    $plain->anonymize();
    $plain->anonymize();
    expect($plain->isAnonymized())->toBeFalse()
        ->and($plain->note)->toBe(hash('sha256', hash('sha256', 'secret')));
});

it('writes the marker only on a successful persisted transformation', function () {
    $user = MarkedUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $user->anonymize(false);
    expect($user->isAnonymized())->toBeFalse()
        ->and($user->fresh()->anonymized_at)->toBeNull();
    $user->refresh();
    MarkedUser::deleting(fn () => false);
    expect($user->delete())->toBeFalse()
        ->and($user->isAnonymized())->toBeFalse()
        ->and($user->fresh()->anonymized_at)->toBeNull()
        ->and($user->name)->toBe('Jane');
});

it('does not trust an unsaved marker or a column already used by the rules', function () {
    $user = MarkedUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $user->anonymized_at = now();
    $user->anonymize();
    expect($user->fresh()->name)->toBe('[anonymous]');

    $invalid = new class extends MarkedUser
    {
        protected function anonymizedAtColumn(): ?string
        {
            return 'email';
        }
    };
    $invalid->fill(['name' => 'John', 'email' => 'john@example.com'])->save();
    expect(fn () => $invalid->delete())->toThrow(InvalidAnonymizationRule::class, 'dedicated timestamp');
    expect($invalid->fresh()->trashed())->toBeFalse();
});
