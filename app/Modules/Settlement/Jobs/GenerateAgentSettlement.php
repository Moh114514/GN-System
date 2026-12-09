<?php

namespace App\Modules\Settlement\Jobs;

use App\Modules\Settlement\Application\Services\SettlementFailureRecorder;
use App\Modules\Settlement\Application\Services\SettlementGenerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateAgentSettlement implements ShouldQueue
{
    use Batchable, Queueable;

    public ?int $memberId = null;

    public ?string $runId = null;

    public ?int $agentId = null;

    /** @var array<string, mixed>|null */
    public ?array $authorization = null;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300];

    /** @param array<string, mixed>|null $authorization */
    public function __construct(?int $memberId = null, ?string $runId = null, ?int $agentId = null, ?array $authorization = null)
    {
        $this->authorization = $authorization;
        $this->memberId = $memberId;
        $this->runId = $runId;
        $this->agentId = $agentId;
    }

    public function handle(SettlementGenerator $generator): void
    {
        try {
            $this->generate($generator);
        } catch (AuthorizationException $exception) {
            if ($this->job !== null) {
                $this->fail($exception);

                return;
            }
            throw $exception;
        }
    }

    private function generate(SettlementGenerator $generator): void
    {
        if ($this->memberId !== null) {
            $generator->generateQueued((string) $this->memberId, null, $this->authorization);

            return;
        }

        if ($this->runId !== null && $this->agentId !== null) {
            $generator->generateQueued($this->runId, $this->agentId, $this->authorization);

            return;
        }

        throw new \UnexpectedValueException('结算任务缺少成员或运行批次定位信息。');
    }

    public function failed(Throwable $exception): void
    {
        $recorder = app(SettlementFailureRecorder::class);

        if ($this->memberId !== null) {
            $recorder->record((string) $this->memberId, $exception, authorization: $this->authorization, authorizationRequired: true);

            return;
        }

        if ($this->runId !== null && $this->agentId !== null) {
            $recorder->record($this->runId, $exception, $this->agentId, $this->authorization, true);
        }
    }
}
