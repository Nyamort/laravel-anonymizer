<?php

use Nyamort\LaravelAnonymizer\Exceptions\InvalidAnonymizationRule;
use Nyamort\LaravelAnonymizer\LaravelAnonymizer;
use Nyamort\LaravelAnonymizer\LiteralValue;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\User;

it('replaces nested keys and list items in one assignment while preserving siblings', function () {
    $user = new User(['name' => 'Jane', 'meta' => [
        'country' => 'FR',
        'device' => ['ip' => '192.0.2.1', 'type' => 'mobile'],
        'contacts' => [['name' => 'John', 'email' => 'one@example.com'], ['email' => 'two@example.com'], []],
    ]]);

    app(LaravelAnonymizer::class)->anonymize($user, [
        'meta.device.ip' => 'null',
        'meta.contacts.*.email' => 'hash',
        'meta.contacts.0.name' => fn ($name, $model) => $model->meta['device']['ip'].'-'.$name,
        'meta.country' => 'keep',
        'meta.missing.value' => 'mask',
    ]);

    expect($user->meta)->toBe([
        'country' => 'FR',
        'device' => ['ip' => null, 'type' => 'mobile'],
        'contacts' => [
            ['name' => '192.0.2.1-John', 'email' => hash('sha256', 'one@example.com')],
            ['email' => hash('sha256', 'two@example.com')],
            [],
        ],
    ]);
});

it('persists targeted changes during soft deletion and keeps unrelated JSON fields', function () {
    $user = new class extends User
    {
        protected $table = 'users';

        protected function anonymizationRules(): array
        {
            return ['meta.address.city' => 'mask', 'meta.details.*.secret' => 'null'];
        }
    };
    $user->fill(['name' => 'Jane', 'email' => 'jane@example.com', 'meta' => [
        'address' => ['city' => 'Paris', 'country' => 'FR'],
        'details' => [['secret' => 'value', 'code' => 3]],
    ]])->save();
    $user->delete();

    $stored = $user->fresh();
    expect($stored->meta['address']['city'])->toBe('[anonymous]')
        ->and($stored->meta['address']['country'])->toBe('FR')
        ->and($stored->meta['details'][0]['secret'])->toBeNull()
        ->and($stored->meta['details'][0]['code'])->toBe(3);
});

it('distinguishes existing null leaves from absent paths and null parents', function () {
    $user = new User(['meta' => ['a' => null, 'b' => null]]);
    $rules = [
        'meta.a' => new LiteralValue('replaced'),
        'meta.b.child' => 'mask',
        'meta.c' => 'mask',
    ];
    $service = app(LaravelAnonymizer::class);
    expect($service->preview($user, $rules))->toBe(['meta.a' => 'replaced']);
    $service->anonymize($user, $rules);
    expect($user->meta)->toBe(['a' => 'replaced', 'b' => null]);

    $user->meta = null;
    $service->anonymize($user, $rules);
    expect($user->meta)->toBeNull();
});

it('rejects invalid and overlapping paths before executing a strategy', function (array $rules) {
    $user = new User(['name' => 'Jane', 'meta' => ['city' => 'Paris']]);
    $called = false;
    $rules = ['name' => function () use (&$called) {
        $called = true;
    }] + $rules;

    expect(fn () => app(LaravelAnonymizer::class)->anonymize($user, $rules))->toThrow(InvalidAnonymizationRule::class);
    expect($called)->toBeFalse()
        ->and($user->name)->toBe('Jane')
        ->and($user->meta)->toBe(['city' => 'Paris']);
})->with([
    'empty segment' => [['meta..city' => 'mask']],
    'wildcard column' => [['*.city' => 'mask']],
    'root before child' => [['meta' => 'empty_array', 'meta.city' => 'mask']],
    'root after child' => [['meta.city' => 'mask', 'meta' => 'empty_array']],
    'conflicting wildcard' => [['meta.contacts.0.email' => 'mask', 'meta.contacts.*' => 'null']],
    'invalid callable' => [['meta.city' => fn ($a, $b, $c) => 'invalid']],
]);

it('reports the configured path when a JSON parent is not an array', function () {
    $user = new User(['name' => 'Jane', 'meta' => ['profile' => 'not an array']]);

    expect(fn () => app(LaravelAnonymizer::class)->anonymize($user, [
        'name' => 'mask',
        'meta.profile.name' => 'null',
    ]))->toThrow(InvalidAnonymizationRule::class, 'meta.profile.name');
    expect($user->name)->toBe('Jane');
});

it('previews only concrete targets on a copy without exposing unrelated keys', function () {
    $user = new User(['name' => 'Jane', 'meta' => ['contacts' => [['email' => 'jane@example.com', 'private' => 'secret']]]]);
    $preview = app(LaravelAnonymizer::class)->preview($user, [
        'meta.contacts.*.email' => function ($value, $copy) {
            $copy->name = 'changed';

            return null;
        },
        'name' => 'keep',
    ]);

    expect($preview)->toBe(['meta.contacts.0.email' => null])
        ->and($user->name)->toBe('Jane')
        ->and($user->meta['contacts'][0]['email'])->toBe('jane@example.com');
});
