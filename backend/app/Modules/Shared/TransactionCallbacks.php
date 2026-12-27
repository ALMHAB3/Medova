<?php

namespace App\Modules\Shared;

use Illuminate\Database\DatabaseTransactionsManager;

/**
 * Laravel runs these callbacks, such as pushing a queued job, inside commit() and rollBack(), when the
 * transaction has already ended. One that fails is reported: it must neither make saved work look failed,
 * nor hide the error that caused a rollback, nor stop the callbacks after it.
 */
final class TransactionCallbacks extends DatabaseTransactionsManager
{
    public function addCallback($callback)
    {
        // Without a transaction the callback runs now, as part of the work, and may fail normally.
        return parent::addCallback(
            $this->callbackApplicableTransactions()->isEmpty() ? $callback : fn () => rescue($callback)
        );
    }

    public function addCallbackForRollback($callback)
    {
        return parent::addCallbackForRollback(fn () => rescue($callback));
    }
}
