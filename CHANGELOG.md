# Changelog

All notable changes to this package are documented here.

## Unreleased

- Recheck batch filters under the row lock before soft or permanent deletion. Skip stale candidates and qualify the primary key when a query includes joins.
- Added a reproducible in-memory benchmark for Artisan runs and batch soft deletion, including full-row verification and a small CI sample.
- Added `anonymizer:run` for date-filtered batches with progress, confirmation, count-only previews and optional encrypted queue jobs. Workers recheck eligibility before each write.
- Anonymize explicitly owned one-to-one, one-to-many and polymorphic relations in the root transaction. Preview their replacements, keep ownership filters intact and process cycles once.
- Target individual array-cast JSON fields with dot paths, indices and wildcards. Invalid or overlapping rules now report their paths.
- Preview replacements on a copy with `previewAnonymization()` and leave explicit `keep` rules unchanged.
- Opt into idempotent saves and deletes using a dedicated nullable timestamp returned by `anonymizedAtColumn()`.
- Reload and lock persisted rows before applying rules, preserve pending local edits and restore model state when saving fails.
- Clear previous values after a successful anonymization and reset force deletion mode when a deletion fails.
- Group batch predicates before cursor pagination, reject missing keys and reload partially selected rows.
- Test row locks on MySQL and PostgreSQL, fix Windows and Laravel 12 compatibility jobs and raise PHPStan to level 8.
- Added Laravel 13 support.
- Added transactional instance deletion, including quiet deletes, with rollback when deletion is refused or fails.
- Added explicit anonymizeAndDelete() and chunked anonymizeAndDeleteQuery() operations.
- Added anonymizationRules() methods while preserving the existing $anonymize property.
- Added a validated strategy registry that preserves built-in aliases when custom aliases are configured.
- Removed Faker integration, its direct Composer dependency, and its strategy argument.
- Added LiteralValue for explicit literal replacements and HMAC for keyed pseudonymization.
- Evaluate rules before applying their results and restore attributes on strategy or assignment failure.
- Resolve services with the current application configuration instead of retaining singleton state.
- Fixed static analysis configuration and added pull-request checks, PHP 8.5 coverage, and production smoke tests.
- Rewrote and verified the usage examples.

### Behavior changes

- Invalid rules now throw InvalidArgumentException instead of being stored as literal attribute values. Use LiteralValue or a closure for literal replacements.
- Instance deleteQuietly() now anonymizes; forceDelete() and models without SoftDeletes skip anonymization.
- Rules see the attributes from before the current anonymization call.
- Direct constructor callers should resolve LaravelAnonymizer through the container, which now supplies the strategy registry.
- Models implementing their own delete() method must explicitly integrate anonymizeAndDelete().
- Strategies now receive only the current value and model. Callables may require at most two arguments; phone generation uses PHP directly.
