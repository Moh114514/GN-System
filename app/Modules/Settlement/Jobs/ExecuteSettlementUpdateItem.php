<?php

namespace App\Modules\Settlement\Jobs;

use App\Modules\Settlement\Application\Services\SettlementUpdateOperationExecutor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ExecuteSettlementUpdateItem implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public function __construct(public int $itemId) {}

    public function handle(SettlementUpdateOperationExecutor $executor): void
    {
        $executor->execute($this->itemId);
    }

    public function failed(Throwable $exception): void
    {
        app(SettlementUpdateOperationExecutor::class)->recordQueueFailure($this->itemId, $exception);
    }
}
