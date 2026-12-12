<?php

use Nyamort\LaravelAnonymizer\Contracts\AnonymizationStrategy;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\User;
use Symfony\Component\Process\Process;

it('compiles the PHP examples and checks their strategy contracts', function () {
    preg_match_all('/[~\x60]{3}php\\R(.*?)[~\x60]{3}/s', file_get_contents(__DIR__.'/../README.md'), $matches);

    expect($matches[1])->not->toBeEmpty();

    foreach ($matches[1] as $example) {
        $filename = tempnam(sys_get_temp_dir(), 'anonymizer-readme-');

        try {
            file_put_contents($filename, "<?php\n".$example);
            $process = new Process([PHP_BINARY, '-l', $filename]);
            $process->run();
            expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());

            if (str_contains($example, 'class Documentation')) {
                eval($example);
            }
        } finally {
            unlink($filename);
        }
    }

    $user = DocumentationUser::create([
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
        'note' => 'secret',
        'meta' => ['city' => 'Paris'],
        'phone' => '0612345678',
    ]);

    expect($user->delete())->toBeTrue();
    expect(User::withTrashed()->findOrFail($user->id)->name)->toBe('[anonymous]');
    expect(new DocumentationUppercase)->toBeInstanceOf(AnonymizationStrategy::class);

    $profile = DocumentationProfile::create([
        'name' => 'Jane',
        'email' => 'profile@example.com',
        'meta' => ['country' => 'FR', 'contacts' => [['email' => 'contact@example.com']]],
    ]);
    expect($profile->previewAnonymization()['meta.contacts.0.email'])->toBe('[anonymous]');
    $profile->anonymize();
    expect($profile->isAnonymized())->toBeTrue()
        ->and($profile->previewAnonymization())->toBe([])
        ->and($profile->fresh()->meta['country'])->toBe('FR');
});
