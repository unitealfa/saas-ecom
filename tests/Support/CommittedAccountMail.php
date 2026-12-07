<?php

namespace Tests\Support;

use Illuminate\Database\DatabaseTransactionsManager;
use PHPUnit\Metadata\Api\Groups;

trait CommittedAccountMail
{
    protected array $connectionsToTransact = [];

    protected function setUpTraits()
    {
        $committed = $this->requiresCommittedAccountMail();
        if ($committed && (! app()->environment('testing')
            || ! preg_match('/^aydra_test_[a-f0-9]{12}_central_/', (string) config('database.connections.mysql.database')))) {
            throw new \LogicException('Committed account mail tests require an isolated test database.');
        }
        $this->connectionsToTransact = $committed ? [] : [config('database.default')];

        if ($committed) {
            config(['queue.account_mail_connection' => 'sync']);
        }

        $traits = parent::setUpTraits();
        if ($committed) {
            $transactions = new DatabaseTransactionsManager;
            app()->instance('db.transactions', $transactions);
            app('db')->connection()->setTransactionManager($transactions);
        }

        return $traits;
    }

    protected function requiresCommittedAccountMail(): bool
    {
        return in_array('committed-account-mail', (new Groups)->groups(static::class, $this->name()), true);
    }
}
