<?php

namespace App\Modules\Agent\Application\Contracts;

interface AgentReferenceReader
{
    /** Minimal rule input for an already accessible customer; does not grant agent profile access. */
    public function cooperationStatusForCustomer(int $customerId): ?string;

    /** @return array<int, array{id: int, code: string, name: string, cooperation_status: string}> */
    public function activeAgents(): array;

    /** @param array<int, int> $ids
     * @return array<int, array{id: int, code: string, name: string, cooperation_status: string}>
     */
    public function agentsByIds(array $ids): array;

    /** @return array<int, array{id: int, code: string, name: string, cooperation_status: string}> */
    public function matchingAgents(string $search): array;

    /** @return array{id: int, code: string, name: string, cooperation_status: string} */
    public function agentById(int $id): array;

    /** @return array{cooperation_status: string, cooperation_started_on: string|null, cooperation_ended_on: string|null} */
    public function orderEligibility(int $id): array;
}
