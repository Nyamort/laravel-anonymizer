<?php

namespace Nyamort\LaravelAnonymizer\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class ContactOwner extends MarkedUser
{
    /** @var list<string> */
    public array $targets = ['contacts'];

    protected function anonymizationRelations(): array
    {
        return $this->targets;
    }

    /** @return HasMany<Contact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class, 'user_id');
    }

    /** @return HasMany<NestedContact, $this> */
    public function nestedContacts(): HasMany
    {
        return $this->hasMany(NestedContact::class, 'user_id');
    }

    /** @return HasOne<Contact, $this> */
    public function firstContact(): HasOne
    {
        return $this->hasOne(Contact::class, 'user_id')->oldest('id')->withDefault();
    }

    /** @return MorphMany<Contact, $this> */
    public function channels(): MorphMany
    {
        return $this->morphMany(Contact::class, 'owner');
    }

    /** @return MorphOne<Contact, $this> */
    public function firstChannel(): MorphOne
    {
        return $this->morphOne(Contact::class, 'owner')->oldest('id');
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id');
    }
}
