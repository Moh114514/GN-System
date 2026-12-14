<?php

namespace App\Modules\Auth\Application\Contracts;

interface BusinessGroupManagementGateway extends BusinessGroupReferenceReader
{
    /** @return array<int, array<string, mixed>> */
    public function memberships(?string $onDate = null): array;

    /** @return array<int, array<string, mixed>> */
    public function unassignedUsers(?string $onDate = null): array;

    /** @return array<int, array<string, mixed>> */
    public function memberCandidates(?string $onDate = null): array;

    /** @return array{id: int, code: string, name: string, is_active: bool} */
    public function create(string $code, string $name, int $actorId, ?string $ipAddress): array;

    /** @return array{id: int, code: string, name: string, is_active: bool} */
    public function updateName(int $businessGroupId, string $name, int $actorId, ?string $ipAddress): array;

    public function replaceBd(
        int $businessGroupId,
        int $newBdUserId,
        string $effectiveFrom,
        string $reason,
        int $actorId,
        ?string $ipAddress,
    ): void;

    /** @return array{bd_count: int, service_count: int, agent_count: int, future_memberships: list<array<string, mixed>>, future_assignments: list<array<string, mixed>>, blockers: list<array<string, mixed>>} */
    public function deactivationPreview(int $businessGroupId, int $actorId): array;

    public function deactivate(int $businessGroupId, string $reason, int $actorId, ?string $ipAddress, bool $confirmCancelFutureMemberships = false): void;

    public function updateMembershipPeriod(int $membershipId, string $effectiveFrom, ?string $effectiveUntil, string $reason, int $actorId, ?string $ipAddress): void;

    public function cancelMembership(int $membershipId, string $reason, int $actorId, ?string $ipAddress): void;

    public function transferMember(int $membershipId, int $targetGroupId, string $effectiveFrom, string $reason, int $actorId, ?string $ipAddress): void;

    public function assignMember(
        int $businessGroupId,
        int $userId,
        string $effectiveFrom,
        ?string $effectiveUntil,
        string $reason,
        int $actorId,
        ?string $ipAddress,
    ): void;

    public function endMembership(int $membershipId, string $effectiveUntil, string $reason, int $actorId, ?string $ipAddress): void;
}
