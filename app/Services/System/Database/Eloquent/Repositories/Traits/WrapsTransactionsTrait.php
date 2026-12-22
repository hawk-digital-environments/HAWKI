<?php

declare(strict_types=1);

namespace App\Services\System\Database\Eloquent\Repositories\Traits;

use Illuminate\Database\DatabaseManager;

/**
 * The transaction seam of a slice: services wrap the work of one use case in
 * {@see transaction()} and register what should happen once it committed
 * through {@see afterCommit()}.
 */
trait WrapsTransactionsTrait
{
    /**
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     *
     * @return TReturn
     */
    public function transaction(callable $callback): mixed
    {
        return $this->databaseManager()->transaction($callback);
    }

    public function afterCommit(callable $callback): void
    {
        $this->databaseManager()->afterCommit($callback);
    }

    abstract private function databaseManager(): DatabaseManager;
}
