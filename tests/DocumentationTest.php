<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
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

    $schema = Schema::connection('testing');
    $schema->create('contacts', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('detail');
        $table->timestamps();
    });
    $this->beforeApplicationDestroyed(fn () => $schema->drop('contacts'));
    $owner = DocumentationContactOwner::findOrFail($profile->id);
    $contact = new DocumentationContact;
    $contact->detail = 'private';
    $owner->contacts()->save($contact);
    expect($owner->previewAnonymization()['contacts.0.detail'])->toBe('[anonymous]');
    $owner->anonymize();
    expect($contact->fresh()->detail)->toBe('[anonymous]');
});
