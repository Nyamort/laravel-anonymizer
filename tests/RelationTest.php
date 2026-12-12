<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Nyamort\LaravelAnonymizer\Exceptions\InvalidAnonymizationRelation;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\Contact;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\ContactOwner;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\User;

beforeEach(function () {
    $schema = Schema::connection('testing');
    $schema->create('contacts', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->unsignedBigInteger('parent_id')->nullable();
        $table->nullableMorphs('owner');
        $table->string('detail');
        $table->timestamp('anonymized_at')->nullable();
        $table->timestamps();
    });
    $this->beforeApplicationDestroyed(fn () => $schema->drop('contacts'));
    $this->owner = ContactOwner::create(['name' => 'Jane', 'email' => 'jane@example.com']);
});

it('processes the owned rows without deleting them or reusing a stale relation cache', function () {
    $first = $this->owner->contacts()->create(['detail' => 'first']);
    $this->owner->load('contacts');
    $second = $this->owner->contacts()->create(['detail' => 'second']);
    $other = Contact::create(['detail' => 'other', 'user_id' => $this->owner->id + 1]);

    expect($this->owner->deleteQuietly())->toBeTrue();
    expect($this->owner->relationLoaded('contacts'))->toBeFalse()
        ->and($this->owner->trashed())->toBeTrue()
        ->and($first->fresh()->detail)->toBe(hash('sha256', 'first'))
        ->and($second->fresh()->detail)->toBe(hash('sha256', 'second'))
        ->and($other->fresh()->detail)->toBe('other')
        ->and(Contact::count())->toBe(3);
});

it('previews related replacements with position-based paths without writing', function () {
    $first = $this->owner->contacts()->create(['detail' => 'first']);
    $this->owner->load('contacts');
    $preview = $this->owner->previewAnonymization();

    expect($preview['contacts.0.detail'])->toBe(hash('sha256', 'first'))
        ->and($first->fresh()->detail)->toBe('first')
        ->and($this->owner->relationLoaded('contacts'))->toBeTrue()
        ->and($this->owner->contacts->first()->detail)->toBe('first')
        ->and($this->owner->isAnonymized())->toBeFalse();

    $this->owner->anonymize(false);
    expect($first->fresh()->detail)->toBe('first');
});

it('honours single-record relations and does not create default rows', function () {
    $this->owner->targets = ['firstContact'];
    expect($this->owner->previewAnonymization())->not->toHaveKey('firstContact.detail');
    expect(Contact::count())->toBe(0);
    $first = $this->owner->contacts()->create(['detail' => 'first']);
    $second = $this->owner->contacts()->create(['detail' => 'second']);

    $this->owner->anonymize();
    expect($first->fresh()->detail)->toBe(hash('sha256', 'first'))
        ->and($second->fresh()->detail)->toBe('second');
});

it('processes multiple pages of children without omissions or repeated hashing', function () {
    Contact::insert(array_fill(0, 105, ['detail' => 'same', 'user_id' => $this->owner->id]));

    $preview = $this->owner->previewAnonymization();
    expect($preview['contacts.104.detail'])->toBe(hash('sha256', 'same'));
    $this->owner->anonymize();
    expect(Contact::where('detail', hash('sha256', 'same'))->count())->toBe(105);
});

it('checks child markers independently so that a later child can be processed', function () {
    $owner = new class extends ContactOwner
    {
        public function contacts(): HasMany
        {
            $contact = new class extends Contact
            {
                protected function anonymizedAtColumn(): ?string
                {
                    return 'anonymized_at';
                }
            };

            return $this->hasMany($contact::class, 'user_id');
        }
    };
    $owner = $owner->newQuery()->findOrFail($this->owner->id);
    $first = $owner->contacts()->create(['detail' => 'first']);
    $owner->anonymize();
    $second = $owner->contacts()->create(['detail' => 'second']);
    expect($owner->previewAnonymization())->toBe(['contacts.1.detail' => hash('sha256', 'second')]);

    $owner->anonymize();
    expect($first->fresh()->detail)->toBe(hash('sha256', 'first'))
        ->and($second->fresh()->detail)->toBe(hash('sha256', 'second'));
});

it('honours the type and key of polymorphic relations', function (string $target) {
    $this->owner->targets = [$target];
    $first = $this->owner->channels()->create(['detail' => 'first']);
    $second = $this->owner->channels()->create(['detail' => 'second']);
    $other = Contact::create(['owner_type' => User::class, 'owner_id' => $this->owner->id, 'detail' => 'other']);

    $this->owner->anonymize();
    expect($first->fresh()->detail)->toBe(hash('sha256', 'first'))
        ->and($second->fresh()->detail)->toBe($target === 'channels' ? hash('sha256', 'second') : 'second')
        ->and($other->fresh()->detail)->toBe('other');
})->with(['firstChannel', 'channels']);

it('visits repeated and cyclic rows only once per root operation', function () {
    $this->owner->targets = ['nestedContacts', 'firstContact'];
    $first = $this->owner->contacts()->create(['detail' => 'first']);
    $second = Contact::create(['detail' => 'second', 'parent_id' => $first->id]);
    $first->update(['parent_id' => $second->id]);

    $preview = $this->owner->previewAnonymization();
    expect($preview['nestedContacts.0.children.0.detail'])->toBe(hash('sha256', 'second'))
        ->and($preview)->not->toHaveKey('firstContact.detail');
    $this->owner->anonymize();
    expect($first->fresh()->detail)->toBe(hash('sha256', 'first'))
        ->and($second->fresh()->detail)->toBe(hash('sha256', 'second'));
});

it('rolls back earlier child writes and restores the loaded collection when a child fails', function () {
    $first = $this->owner->contacts()->create(['detail' => 'first']);
    $this->owner->contacts()->create(['detail' => 'second']);
    $loaded = $this->owner->contacts;
    config()->set('anonymizer.strategies.hash', function ($value) {
        if ($value === 'second') {
            throw new RuntimeException('Child failed');
        }

        return 'changed';
    });

    expect(fn () => $this->owner->anonymize())->toThrow(RuntimeException::class, 'Child failed');
    expect($first->fresh()->detail)->toBe('first')
        ->and($this->owner->fresh()->name)->toBe('Jane')
        ->and($this->owner->isAnonymized())->toBeFalse()
        ->and($this->owner->contacts)->toBe($loaded);
});

it('rolls back all related changes when a listener vetoes deletion', function () {
    $contact = $this->owner->contacts()->create(['detail' => 'first']);
    ContactOwner::deleting(fn () => false);

    expect($this->owner->delete())->toBeFalse()
        ->and($contact->fresh()->detail)->toBe('first')
        ->and($this->owner->fresh()->name)->toBe('Jane');
});

it('does not visit related models during permanent deletion', function () {
    $contact = $this->owner->contacts()->create(['detail' => 'first']);
    expect($this->owner->forceDelete())->toBeTrue()
        ->and($contact->fresh()->detail)->toBe('first');
});

it('prevents an ungrouped OR from crossing an ownership boundary', function () {
    $model = new class extends ContactOwner
    {
        public function contacts(): HasMany
        {
            return parent::contacts()->where('detail', 'first')->orWhere('detail', 'other');
        }
    };
    $owner = $model->newQuery()->findOrFail($this->owner->id);
    $first = $owner->contacts()->create(['detail' => 'first']);
    $kept = Contact::create(['user_id' => $owner->id, 'detail' => 'excluded']);
    $other = Contact::create(['user_id' => $owner->id + 1, 'detail' => 'other']);

    $owner->anonymize();
    expect($first->fresh()->detail)->toBe(hash('sha256', 'first'))
        ->and($kept->fresh()->detail)->toBe('excluded')
        ->and($other->fresh()->detail)->toBe('other');
});

it('rejects invalid or shared relations and never invokes model operations by name', function (string $target) {
    $this->owner->targets = [$target];
    expect(fn () => $this->owner->anonymize())->toThrow(InvalidAnonymizationRelation::class);
    expect($this->owner->fresh()->name)->toBe('Jane')
        ->and($this->owner->fresh()->trashed())->toBeFalse();
})->with(['noSuchRelation', 'account', 'delete', 'forceDelete', 'anonymize']);

it('refuses cross-connection operations before writing', function () {
    config()->set('database.connections.other', config('database.connections.testing'));
    $model = new class extends ContactOwner
    {
        public function contacts(): HasMany
        {
            $relation = parent::contacts();
            $relation->getRelated()->setConnection('other');

            return $relation;
        }
    };
    $owner = $model->newQuery()->findOrFail($this->owner->id);
    expect(fn () => $owner->delete())->toThrow(InvalidAnonymizationRelation::class, 'connection');
    expect($owner->fresh()->name)->toBe('Jane');
});

it('requires explicit anonymization support on the related model', function () {
    $model = new class extends ContactOwner
    {
        public function contacts(): HasMany
        {
            $contact = new class extends Model
            {
                protected $table = 'contacts';
            };

            return $this->hasMany($contact::class, 'user_id');
        }
    };
    $owner = $model->newQuery()->findOrFail($this->owner->id);
    expect(fn () => $owner->delete())->toThrow(InvalidAnonymizationRelation::class, 'Anonymize trait');
    expect($owner->fresh()->name)->toBe('Jane');
});

it('does not follow a pending change to the ownership key', function () {
    $this->owner->id++;
    expect(fn () => $this->owner->anonymize())->toThrow(InvalidAnonymizationRelation::class, 'local key');
});
