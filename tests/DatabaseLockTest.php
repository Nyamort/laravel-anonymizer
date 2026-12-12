<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Nyamort\LaravelAnonymizer\Tests\Fixtures\User;

if (in_array(getenv('ANONYMIZER_TEST_DRIVER'), ['pgsql', 'mysql'], true)) {
    it('locks the row against a second connection before running strategies', function () {
        $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
        config()->set('database.connections.writer', config('database.connections.testing'));
        $writer = DB::connection('writer');
        $mysql = $writer->getDriverName() === 'mysql';
        $writer->statement($mysql ? 'SET innodb_lock_wait_timeout = 1' : "SET lock_timeout = '500ms'");

        $error = null;
        config()->set('anonymizer.strategies.mask', function () use ($writer, $user, &$error) {
            try {
                $writer->table('users')->where('id', $user->id)->update(['name' => 'Concurrent edit']);
            } catch (QueryException $exception) {
                $error = $exception->errorInfo;
            }

            return '[anonymous]';
        });

        expect($user->delete())->toBeTrue();
        expect($mysql ? $error[1] : $error[0])->toBe($mysql ? 1205 : '55P03');
        expect($writer->table('users')->where('id', $user->id)->value('name'))->toBe('[anonymous]');
    });
}
