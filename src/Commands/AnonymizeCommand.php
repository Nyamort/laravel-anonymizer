<?php

namespace Nyamort\LaravelAnonymizer\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nyamort\LaravelAnonymizer\Jobs\AnonymizeRecord;
use Nyamort\LaravelAnonymizer\Support\AnonymizationSelection;
use Throwable;

final class AnonymizeCommand extends Command
{
    protected $signature = 'anonymizer:run
        {model : Fully qualified Eloquent model class}
        {--before= : Select rows strictly before this date (YYYY-MM-DD)}
        {--column= : Date column, defaults to the model creation timestamp}
        {--chunk=100 : Maximum number of rows to read at a time}
        {--dry-run : Count planned replacements without saving or dispatching}
        {--queue : Dispatch one job per eligible record}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Anonymize older Eloquent records and their declared relations without deleting them';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $queue = (bool) $this->option('queue');
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($chunk === false || ($dryRun && $queue)) {
            $this->error('Use a positive --chunk and choose at most one of --dry-run or --queue.');

            return self::INVALID;
        }

        try {
            $selection = new AnonymizationSelection(
                (string) $this->argument('model'),
                (string) $this->option('before'),
                $this->option('column')
            );
            $query = $selection->query();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            $this->info('No matching records.');

            return self::SUCCESS;
        }

        $matches = Str::plural('record', $total);
        $this->line("Found $total $matches in $selection->modelClass with $selection->column before $selection->before.");
        if (! $dryRun && ! $this->option('force')
            && ! $this->confirm($queue ? 'Dispatch anonymization jobs?' : 'Anonymize these records now?')) {
            $this->warn('Cancelled. No changes were made.');

            return self::FAILURE;
        }

        $model = $query->getModel();
        $key = $model->getKeyName();
        $qualified = $model->getQualifiedKeyName();
        $progress = $this->output->createProgressBar($total);
        $progress->start();
        $processed = $skipped = $replacements = 0;

        try {
            if ($dryRun) {
                foreach ($query->lazyById($chunk, $qualified, $key) as $record) {
                    if (! method_exists($record, 'previewAnonymization')) {
                        throw new InvalidArgumentException('This model cannot be previewed.');
                    }

                    $replacements += count($record->previewAnonymization());
                    $processed++;
                    $progress->advance();
                }
            } else {
                $keys = $query->select($qualified)->toBase()->lazyById($chunk, $qualified, $key);
                foreach ($keys as $row) {
                    if ($queue) {
                        app(Dispatcher::class)->dispatch(new AnonymizeRecord($selection, $row->{$key}));
                        $processed++;
                    } elseif ($selection->process($row->{$key})) {
                        $processed++;
                    } else {
                        $skipped++;
                    }
                    $progress->advance();
                }
            }
        } catch (Throwable $exception) {
            $this->newLine();
            $this->error("Stopped after $processed ".Str::plural('record', $processed).'. Failure in '.$exception::class.'.');

            return self::FAILURE;
        }

        $progress->finish();
        $this->newLine();
        $records = Str::plural('record', $processed);
        $this->info(match (true) {
            $dryRun => "Dry run completed for $processed $records with $replacements planned ".Str::plural('replacement', $replacements).'. No changes were made.',
            $queue => "Dispatched $processed anonymization ".Str::plural('job', $processed).'.',
            default => "Processed $processed $records. Skipped $skipped that no longer matched.",
        });

        return self::SUCCESS;
    }
}
