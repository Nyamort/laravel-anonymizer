# Laravel Anonymizer

[![Latest Version on Packagist](https://img.shields.io/packagist/v/nyamort/laravel-anonymizer.svg?style=flat-square)](https://packagist.org/packages/nyamort/laravel-anonymizer)
[![Tests](https://img.shields.io/github/actions/workflow/status/nyamort/laravel-anonymizer/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/nyamort/laravel-anonymizer/actions/workflows/run-tests.yml)
[![Code style](https://img.shields.io/github/actions/workflow/status/nyamort/laravel-anonymizer/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/nyamort/laravel-anonymizer/actions/workflows/fix-php-code-style-issues.yml)

Replace Eloquent attributes using built-in or custom strategies. Models using the `Anonymize` and `SoftDeletes` traits anonymize their configured attributes when deleted, within a database transaction.

Requires PHP 8.4+ and Laravel 11, 12, or 13.

## Installation

```bash
composer require nyamort/laravel-anonymizer
php artisan vendor:publish --tag="anonymizer-config"
```

See [config/anonymizer.php](config/anonymizer.php) for the complete configuration. Built-in strategies are always available; the `strategies` configuration extends or overrides them.

## Model rules

Define rules in a method to use closures, strategy classes, or literal values:

```php
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Nyamort\LaravelAnonymizer\Concerns\Anonymize;

class DocumentationUser extends Model
{
    use Anonymize;
    use SoftDeletes;

    protected $table = 'users';

    protected $fillable = ['name', 'email', 'note', 'meta', 'phone'];

    protected $casts = ['meta' => 'array'];

    protected function anonymizationRules(): array
    {
        return [
            'name' => 'mask',
            'email' => 'email',
            'note' => 'hash',
            'meta' => fn () => [],
            'phone' => 'phone',
        ];
    }
}
```

The existing `protected array $anonymize` property is also supported for aliases and class names. Override `anonymizationRules()` to use closures or objects: PHP does not allow closures in property defaults.

Each rule reads the current value and the original, unmodified model attributes. All results are calculated before being applied. The service restores the model's attributes if evaluation or assignment throws.

```php
$user = DocumentationUser::create([
    'name' => 'Jane Doe',
    'email' => 'jane@example.com',
    'note' => 'Private note',
    'meta' => ['city' => 'Paris'],
    'phone' => '0612345678',
]);

$user->anonymize();      // Transform and save quietly.
$user->anonymize(false); // Transform in memory only.
```

Saving an existing model reloads its row inside a transaction, using `lockForUpdate()` on databases that support row locks. Rules see the latest stored attributes plus any pending local edits. As with a regular Eloquent save, other dirty attributes are persisted too. By default, calling anonymization again regenerates random values and hashes the current values again.

If a save fails, the transaction rolls back and the instance recovers its previous state, including unsaved edits. A save that returns `false` raises `AnonymizationSaveFailed`. A missing row raises `ModelNotFoundException`. After a successful write, the package clears Eloquent's `getPrevious()` history where available, before deletion observers run. In-memory transformations leave the original attributes available until saved.

## JSON paths and previews

With an Eloquent `array` cast, use dot paths to target individual keys. A `*` matches all keys or indices at one level. The remaining fields keep their values.

```php
class DocumentationProfile extends DocumentationUser
{
    protected function anonymizationRules(): array
    {
        return [
            'name' => 'mask',
            'email' => 'email',
            'meta.device.ip' => 'null',
            'meta.contacts.*.email' => 'mask',
            'meta.country' => 'keep',
        ];
    }

    protected function anonymizedAtColumn(): ?string
    {
        return 'anonymized_at';
    }
}
```

Missing paths and null parents are left alone. An existing null leaf is passed to the strategy. A non-array parent, an empty path segment or overlapping rules such as `meta` and `meta.device.ip` raise `InvalidAnonymizationRule`. Dots and asterisks have special meaning. Use a rule on the entire array for literal keys containing these characters.

```php
$profile = DocumentationProfile::findOrFail(1);
$preview = $profile->previewAnonymization();
// e.g. $preview['meta.contacts.0.email'] === '[anonymous]'
```

The preview evaluates strategies on a copy of the loaded model. It returns replacements indexed by concrete paths, omitting `keep` rules and untouched siblings. It does not save, run assignment mutators or check database constraints. Random values can differ on the actual run. Keep custom strategies free of side effects and treat preview values as sensitive.

## Making retries idempotent

The optional `anonymizedAtColumn()` override above requires a dedicated nullable timestamp column. Add it to the model's table before enabling the override.

```php
\Illuminate\Support\Facades\Schema::table('users', function (\Illuminate\Database\Schema\Blueprint $table) {
    $table->timestamp('anonymized_at')->nullable();
});
```

The marker is written with the transformed fields. Subsequent saved calls recheck it under the row lock, even on a stale instance. A marked record skips transformation and saving pending edits, and can still be soft deleted. Restoring it keeps the marker. In-memory calls and previews never set it.

```php
$profile->anonymize();
$profile->isAnonymized();       // true
$profile->previewAnonymization(); // []
$profile->anonymize();          // Already marked, no second write.
$profile->anonymize(force: true); // Explicitly transform the current values again.
```

Use this feature when anonymization is terminal. If your application accepts new personal data after anonymization, clear the marker when saving that data or explicitly reprocess the model. The marker records a prior write and does not inspect the current content. Without the override no schema change is needed and `isAnonymized()` returns false.

## Owned relations

List the relationship methods whose records should be anonymized. Each related model uses its own rules. For example, a user can own several contacts linked by `contacts.user_id`.

```php
class DocumentationContact extends \Illuminate\Database\Eloquent\Model
{
    use \Nyamort\LaravelAnonymizer\Concerns\Anonymize;

    protected $table = 'contacts';

    protected function anonymizationRules(): array
    {
        return ['detail' => 'mask'];
    }
}

class DocumentationContactOwner extends DocumentationUser
{
    public function contacts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DocumentationContact::class, 'user_id');
    }

    protected function anonymizationRelations(): array
    {
        return ['contacts'];
    }
}
```

Calling `anonymize()` or soft deleting the owner transforms the matching contacts without deleting them. Each root operation and its descendants share a database transaction. A failed strategy or vetoed deletion rolls back their writes together.

- Use public `hasOne`, `hasMany`, `morphOne` or `morphMany` relations on the same connection. Shared parents and many-to-many relations are rejected. Only declare records the model owns.
- The package queries each relation afresh, respects scopes, locks rows on supported databases and reads collections in primary-key order in groups of 100. Use unpaginated relations. Cycles and duplicate paths visit a stored row once per root.
- The owner drops its loaded relation cache after processing. Refresh any separate instances retained by the application. In-memory `anonymize(false)` changes only the current model.
- Previews read the declared relations and use keys such as `contacts.0.detail`. The index is a position, not a database ID. Single relations use keys such as `address.city`.
- Each model checks its own timestamp marker. A marked parent still visits children added later. Configure a marker on each model that should skip repeated transformations. Explicit `force: true` applies throughout the operation.

## Deletion

```php
$user = DocumentationUser::findOrFail(1);
$user->delete();             // Anonymize and soft delete atomically.
// Equivalent explicit operation: $user->anonymizeAndDelete().
// Quiet instance deletion also anonymizes: $user->deleteQuietly().
```

If a listener refuses deletion or an exception occurs during anonymization, deletion, or a synchronous deletion observer, the database transaction is rolled back and the instance's attributes, original values, changes, and existence state are restored. This also works inside an existing transaction on databases that support savepoints.

Permanent deletion (`forceDelete()` or a model without `SoftDeletes`) removes the row without first transforming its attributes. Restoring an anonymized model retains its anonymized values.

The trait implements `delete()`. If your model defines its own `delete()` method, integrate `anonymizeAndDelete()` explicitly.

### Batches

Query-builder deletes do not instantiate models and bypass the trait. Use the dedicated API to process a query in chunks:

```php
$deleted = DocumentationUser::anonymizeAndDeleteQuery(
    DocumentationUser::query()->where('name', 'Jane Doe'),
    chunkSize: 100,
);
```

Pass an unpaginated query for the same model that includes its primary key. Queries using unions are rejected. The batch groups filter conditions before adding the primary-key cursor, so a refused row in an `orWhere()` cannot block later rows. For joins, select the target model's own primary key.

Each candidate gets a separate transaction. The locking read checks the original filters and reloads the full row before any anonymization or deletion. A row that disappeared or no longer matches is skipped without invoking deletion observers. The result counts successful deletions only. A veto skips the row. An exception stops the batch while earlier commits remain in place.

Direct `Model::where(...)->delete()`, SQL deletes, and database cascades do not run the anonymizer. Only attributes declared in the model's rules are transformed.

## Running a retention policy with Artisan

Start by previewing the records that match your retention policy. The command keeps rows in place and applies the model's rules and declared relations.

```bash
php artisan anonymizer:run 'App\Models\User' --before=2024-01-01 --dry-run
php artisan anonymizer:run 'App\Models\User' --before=2024-01-01 --chunk=200
php artisan anonymizer:run 'App\Models\User' --before=2024-01-01 --column=last_seen_at --queue
```

By default, the command selects rows whose creation timestamp is strictly earlier than the given date. The cutoff is exclusive, interpreted by the database at the start of that date. Null timestamps and records hidden by the model's global scopes are excluded. Use `--column` to choose another date or timestamp. The command reads rows in primary-key order in groups of 100 by default and displays progress.

- `--dry-run` evaluates previews and reports counts without displaying attribute values, saving changes or dispatching jobs. Use it separately from `--queue`.
- Both writes and dispatch require confirmation. `--force` skips the prompt for unattended runs. It respects anonymization markers.
- Each root and its descendants share a transaction. The cutoff and global scopes are rechecked when locking a row. A synchronous error stops the run and earlier commits remain in place. The processed count includes eligible roots that already had markers.
- `--queue` dispatches one job per selected key through Laravel's default queue. Jobs request Laravel payload encryption and carry only the model class, connection name, key and cutoff criteria. Use an asynchronous queue connection and a running worker for background processing. The sync driver executes jobs immediately. The dispatch count tracks jobs sent to the queue.

Configure the worker with the same database and tenant context as the command. Use per-model markers to make retries safe for random or hashing strategies. A queued job skips a row that was deleted or became ineligible after dispatch.

## Built-in strategies

| Alias | Result |
| --- | --- |
| `keep` | Leave this field unchanged and omit it from the preview |
| `mask`, `string` | Configured `mask_string`, default `[anonymous]` |
| `email` | `anonymous+<uuid>@<email_domain>`, default domain `example.test` |
| `null` | `null`; the column must be nullable |
| `empty` | Empty string |
| `empty_array` | Empty array; use an appropriate Eloquent array/JSON cast |
| `uuid` | Random UUID |
| `random_string` | Random 32-character string |
| `phone` | Random numeric phone string, exactly 10 digits |
| `hash` | Unkeyed hash using `hash_algorithm`, default `sha256` |
| `hmac` | Keyed hash using `hash_algorithm` and `hmac_key` |

Choose strategies compatible with your column types, lengths, and uniqueness constraints. Random phone values are synthetic and should not be used for outbound communication.

### Hashing and pseudonymization

A deterministic hash of a predictable value can be recovered through dictionary enumeration and allows identical inputs to be linked. Hashing individual columns does not establish that an entire dataset is anonymous.

Use `hmac` when you need deterministic keyed pseudonymization. Set `ANONYMIZER_HMAC_KEY` to a dedicated secret in the application's environment. Missing or empty keys are rejected. Protect and manage this key separately from the data. HMAC still permits correlation of equal inputs and is not a guarantee of anonymization.

## Custom strategies

Implement the strategy contract with the current value and the model:

```php
class DocumentationUppercase implements \Nyamort\LaravelAnonymizer\Contracts\AnonymizationStrategy
{
    public function __invoke(
        mixed $value,
        \Illuminate\Database\Eloquent\Model $model,
    ): mixed {
        return is_string($value) ? strtoupper($value) : $value;
    }
}
```

Reference `DocumentationUppercase::class` directly in a model's rules or register an alias in `config/anonymizer.php`:

```php
return [
    'strategies' => [
        'uppercase' => DocumentationUppercase::class,
    ],
];
```

Custom classes are resolved through Laravel's container, including their constructor dependencies. Use class names in configuration so that `php artisan config:cache` works.

Rules also accept closures, invokable objects, callable arrays, and function/static method names. Callables receive up to two arguments, the current value and the model. Native functions such as `trim` receive only the value when their second parameter is optional. Callables that require more arguments are rejected before any strategy runs.

### Literal values and invalid rules

Wrap literal values explicitly to distinguish them from aliases and callable names:

```php
use Nyamort\LaravelAnonymizer\LiteralValue;

$rules = [
    'name' => new LiteralValue('removed'),
    'note' => new LiteralValue(null),
    'meta' => new LiteralValue([]),
];
```

Unknown aliases and non-callable rule definitions throw `InvalidArgumentException` before any rule is invoked. Unsupported callable signatures fail before replacement values are assigned. This is a change from the previous behavior, which silently stored the rule itself as the attribute value. Migrate literal rules to `LiteralValue` or a closure.

## Service API

```php
$anonymizer = app(\Nyamort\LaravelAnonymizer\LaravelAnonymizer::class);
$preview = $anonymizer->preview($user, ['meta.city' => 'mask']);
$anonymizer->anonymize($user, ['name' => 'mask']); // In memory only.
```

The facade `Nyamort\LaravelAnonymizer\Facades\LaravelAnonymizer` exposes both methods. Direct service calls use the supplied rules in memory, independently of any marker. Resolve the service through the container to use the current application's configuration.

## Development

```bash
composer install
composer test
composer analyse
composer format:check
```

The regression suite covers failed and refused deletions, nested transactions, quiet/permanent deletion, batches, custom aliases, literal values, casts, and README examples. Static analysis runs at PHPStan level 8.

Tests default to SQLite in memory. CI also runs the suite and a two-connection lock test on MySQL and PostgreSQL. To use a disposable local database, create `anonymizer_test` on `127.0.0.1`, grant the `tester` user access and set `ANONYMIZER_TEST_DRIVER` (`mysql` or `pgsql`), `ANONYMIZER_TEST_PASSWORD` and optionally `ANONYMIZER_TEST_PORT`. Each test uses randomly prefixed tables and drops them on teardown.

To verify a consumer installation without development dependencies:

```bash
composer install --working-dir=integration/production --no-dev
php integration/production/smoke.php
```

### Benchmarks

Run `composer benchmark` to measure both `anonymizer:run` and `anonymizeAndDeleteQuery()` on 10,000 and 100,000 synthetic rows. For a smaller sample, pass one or more row counts.

```bash
composer benchmark -- 250 1000
```

Each scenario uses an isolated SQLite database in memory, chunks of 100, a unique email column, a hash, a mask and a targeted JSON replacement. The timer excludes data generation and verification. Each run checks every row before reporting elapsed time, rows per second and peak allocated PHP memory. Native SQLite memory is excluded. Compare runs on the same machine and PHP version. CI checks the scenarios on 250 rows without imposing a timing threshold.

### Compatibility

CI checks PHP 8.4/8.5 with Laravel 11/12/13, lowest/latest dependencies, and Linux/Windows. Laravel 11 and minimum-dependency jobs allow Composer to install versions with known advisories solely inside isolated compatibility tests. It also checks production consumer installations, static analysis, and formatting on pushes and pull requests.

## Changelog and license

See [CHANGELOG.md](CHANGELOG.md). Licensed under the [MIT license](LICENSE.md).
