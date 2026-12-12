<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Nyamort\LaravelAnonymizer\Exceptions\AnonymizationSaveFailed;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\HardDeleteUser;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\User;

it('uses current database values when a second writer changes an apparently anonymous attribute', function (bool $delete) {
    $user = User::create(['name' => '[anonymous]', 'email' => 'jane@example.com', 'note' => 'old', 'meta' => []]);
    User::findOrFail($user->id)->update(['name' => 'Jane', 'note' => 'new', 'meta' => ['city' => 'Paris']]);

    $delete ? $user->delete() : $user->anonymize();

    $stored = User::withTrashed()->findOrFail($user->id);
    expect($stored->name)->toBe('[anonymous]')
        ->and($stored->meta)->toBe([])
        ->and($stored->note)->toBe(hash('sha256', 'new'))
        ->and($stored->trashed())->toBe($delete);
})->with([true, false]);

it('honours unsaved changes while refreshing the persisted attributes', function () {
    $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com', 'note' => 'old']);
    $user->note = 'local edit';
    $user->anonymize();

    expect($user->fresh()->note)->toBe(hash('sha256', 'local edit'));
});

it('restores a dirty instance after a failed manual write', function () {
    User::create(['name' => 'Other', 'email' => 'occupied@example.com']);
    $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $user->update(['name' => 'Janet']);
    $user->name = 'Local';
    $attributes = $user->getAttributes();
    $original = $user->getRawOriginal();
    $changes = $user->getChanges();
    $previous = method_exists($user, 'getPrevious') ? $user->getPrevious() : [];
    config()->set('anonymizer.strategies.email', fn () => 'occupied@example.com');

    expect(fn () => $user->anonymize())->toThrow(QueryException::class);
    expect($user->getAttributes())->toBe($attributes)
        ->and($user->getRawOriginal())->toBe($original)
        ->and($user->getChanges())->toBe($changes)
        ->and($user->isDirty('name'))->toBeTrue()
        ->and($user->fresh()->name)->toBe('Janet');

    if (method_exists($user, 'getPrevious')) {
        expect($user->getPrevious())->toBe($previous);
    }
});

it('aborts deletion when the model refuses the anonymization save', function () {
    $user = new class extends User
    {
        protected $table = 'users';

        public function saveQuietly(array $options = []): bool
        {
            return false;
        }
    };
    $user->fill(['name' => 'Jane', 'email' => 'jane@example.com'])->save();

    expect(fn () => $user->delete())->toThrow(AnonymizationSaveFailed::class);
    expect($user->name)->toBe('Jane')
        ->and($user->fresh()->trashed())->toBeFalse();
});

it('fails without writing when the original row disappeared', function () {
    $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    DB::table('users')->where('id', $user->id)->delete();

    expect(fn () => $user->anonymize())->toThrow(ModelNotFoundException::class);
    expect($user->name)->toBe('Jane');
});

it('can soft delete the same instance after a force delete observer throws', function () {
    $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    User::deleted(function (User $model): void {
        if ($model->isForceDeleting()) {
            throw new RuntimeException('Force deletion refused');
        }
    });

    expect(fn () => $user->forceDelete())->toThrow(RuntimeException::class, 'Force deletion refused');
    expect($user->isForceDeleting())->toBeFalse()
        ->and($user->exists)->toBeTrue()
        ->and($user->delete())->toBeTrue()
        ->and(User::onlyTrashed()->findOrFail($user->id)->name)->toBe('[anonymous]');
});

it('removes previous values before observers see the saved model', function (bool $delete) {
    $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $seen = null;
    User::deleting(function (User $model) use (&$seen): void {
        $seen = method_exists($model, 'getPrevious') ? $model->getPrevious() : [];
    });

    $delete ? $user->delete() : $user->anonymize();

    if (method_exists($user, 'getPrevious')) {
        expect($user->getPrevious())->toBe([]);
    }

    expect($user->getRawOriginal('name'))->toBe('[anonymous]')
        ->and($seen)->toBe($delete ? [] : null);
})->with([true, false]);

it('reloads a partial selection before evaluating a batch', function () {
    $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com', 'note' => 'secret']);

    expect(User::anonymizeAndDeleteQuery(User::select('id')))->toBe(1);
    expect($user->fresh()->note)->toBe(hash('sha256', 'secret'));
});

it('rejects a missing primary key before any deletion observer runs', function () {
    $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    User::deleting(fn () => throw new RuntimeException('Unexpected observer'));

    expect(fn () => User::anonymizeAndDeleteQuery(User::select('name')))->toThrow(InvalidArgumentException::class, 'primary key');
    expect($user->fresh()->name)->toBe('Jane');
});

it('rechecks the full batch predicate before deleting a previously selected row', function (string $model) {
    $first = $model::create(['name' => 'Due', 'email' => 'first@example.test']);
    $second = $model::create(['name' => 'Due', 'email' => 'second@example.test']);
    $model::deleting(function ($current) use ($first, $second) {
        if ($current->is($first)) {
            DB::table('users')->where('id', $second->id)->update(['name' => 'Renewed']);
        }
    });

    $query = $model::where('name', 'Due')->orWhere('note', 'Due');
    $count = $model::anonymizeAndDeleteQuery($query, 2);

    expect($count)->toBe(1)
        ->and($model::findOrFail($second->id)->name)->toBe('Renewed');
})->with(['soft delete' => [User::class], 'hard delete' => [HardDeleteUser::class]]);

it('skips vanished or concurrently deleted rows and continues the rest of the batch', function () {
    $users = collect(range(1, 4))->map(fn (int $id) => User::create([
        'name' => 'Jane', 'email' => "user$id@example.test",
    ]));
    $seen = [];
    User::deleting(function (User $model) use ($users, &$seen): void {
        $seen[] = $model->id;
        if ($model->is($users[0])) {
            DB::table('users')->where('id', $users[1]->id)->delete();
            DB::table('users')->where('id', $users[2]->id)->update(['deleted_at' => now()]);
        }
    });

    expect(User::anonymizeAndDeleteQuery(User::query(), 3))->toBe(2)
        ->and($seen)->toBe([$users[0]->id, $users[3]->id])
        ->and($users[2]->fresh()->name)->toBe('Jane')
        ->and($users[3]->fresh()->name)->toBe('[anonymous]');
});

it('qualifies the cursor and rechecks joined filters with a partial projection', function () {
    $first = User::create(['name' => 'First', 'email' => 'first@example.test', 'note' => 'sensitive']);
    $second = User::create(['name' => 'Second', 'email' => 'second@example.test']);
    DB::table('custom_users')->insert([
        ['name' => 'Due', 'email' => $first->email],
        ['name' => 'Due', 'email' => $second->email],
    ]);
    User::deleting(function (User $model) use ($first, $second): void {
        if ($model->is($first)) {
            DB::table('custom_users')->where('email', $second->email)->update(['name' => 'Keep']);
        }
    });

    $query = User::join('custom_users', 'users.email', '=', 'custom_users.email')
        ->select('users.id')
        ->where('custom_users.name', 'Due');

    expect(User::anonymizeAndDeleteQuery($query, 2))->toBe(1)
        ->and($first->fresh()->note)->toBe(hash('sha256', 'sensitive'))
        ->and($second->fresh()->trashed())->toBeFalse();
});

it('advances past vetoed rows in a disjunction without changing the caller query', function () {
    $kept = User::create(['name' => 'Keep', 'email' => 'keep@example.com']);
    $selected = User::create(['name' => 'Selected', 'email' => 'selected@example.com']);
    $other = User::create(['name' => 'Other', 'email' => 'other@example.com']);
    $attempts = [];
    User::deleting(function (User $model) use ($kept, &$attempts) {
        if (in_array($model->id, $attempts, true)) {
            throw new RuntimeException('The cursor revisited a row');
        }

        $attempts[] = $model->id;

        return $model->is($kept) ? false : null;
    });
    $query = User::where('name', 'Keep')->orWhere('email', 'selected@example.com')->orderByDesc('email');
    $sql = $query->toSql();
    $bindings = $query->getBindings();

    expect(User::anonymizeAndDeleteQuery($query, 1))->toBe(1)
        ->and($attempts)->toBe([$kept->id, $selected->id])
        ->and($query->toSql())->toBe($sql)
        ->and($query->getBindings())->toBe($bindings)
        ->and($other->fresh()->trashed())->toBeFalse();
});
