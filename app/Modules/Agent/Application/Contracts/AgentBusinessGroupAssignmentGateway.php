<?php

namespace App\Modules\Agent\Application\Contracts;

interface AgentBusinessGroupAssignmentGateway
{
    /** @return array<int, array{id: int, code: string, name: string, status: string}> */
    public function agents(): array;

    /** @return array<int, array<string, mixed>> */
    public function assignments(): array;

    /** @return array<int, array<string, mixed>> */
    public function unassignedAgents(?string $onDate = null): array;

    /**
     * Unattended console diagnostics only. Count each later overlapping assignment once.
     *
     * @param  list<int>  $inactiveGroupIds
     * @return array{future: int, invalid: int, overlapping: int, inactive_group: int}
     */
    public function assignmentDiagnostics(string $date, array $inactiveGroupIds): array;

    public function assign(
        int $agentId,
        int $businessGroupId,
        string $effectiveFrom,
        ?string $effectiveUntil,
        string $reason,
        int $actorId,
        ?string $ipAddress,
    ): void;

    /** @return list<array{id: int, agent_name: string, effective_from: string, effective_until: string|null}> */
    public function assignmentsEndingOnOrAfter(int $businessGroupId, string $date): array;

    public function cancelAssignment(int $assignmentId, string $reason, int $actorId, ?string $ipAddress): void;

    public function endAssignment(int $assignmentId, string $effectiveUntil, string $reason, int $actorId, ?string $ipAddress): void;
}
