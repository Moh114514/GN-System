<?php

namespace App\Modules\Auth\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Agent\Application\Contracts\AgentBusinessGroupAssignmentGateway;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final readonly class BusinessGroupAssignmentDiagnostics
{
    public function __construct(
        private BusinessClock $clock,
        private AgentBusinessGroupAssignmentGateway $agents,
    ) {}

    /** @return array{business_date: string, future: array<string, int>, anomalies: array<string, int>} */
    public function scan(): array
    {
        if (! app()->runningInConsole() || Auth::check()) {
            throw new AuthorizationException('Assignment diagnostics require an unattended console.');
        }

        return DB::transaction(function (): array {
            // Only the outermost transaction can set the snapshot for both modules.
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }

            $date = $this->clock->now()->toDateString();
            $memberships = $this->membershipCounts($date);
            $roles = $this->roleCounts($date);
            $inactiveIds = DB::table('business_groups')->where('is_active', false)->pluck('id')->all();
            $agents = $this->agents->assignmentDiagnostics($date, array_values(array_map('intval', $inactiveIds)));

            return [
                'business_date' => $date,
                'future' => [
                    'memberships' => (int) $memberships->future,
                    'roles' => (int) $roles->future,
                    'agent_assignments' => $agents['future'],
                ],
                'anomalies' => [
                    'invalid_membership_periods' => (int) $memberships->invalid,
                    'invalid_role_periods' => (int) $roles->invalid,
                    'invalid_agent_assignment_periods' => $agents['invalid'],
                    'overlapping_memberships' => (int) $memberships->overlapping,
                    'overlapping_roles' => (int) $roles->overlapping,
                    'overlapping_group_bd_roles' => (int) $roles->overlapping_bd,
                    'overlapping_agent_assignments' => $agents['overlapping'],
                    'roles_outside_membership' => (int) $roles->outside_membership,
                    'roles_with_cancelled_membership' => (int) $roles->cancelled_parent,
                    'inactive_group_memberships' => (int) $memberships->inactive_group,
                    'inactive_group_roles' => (int) $roles->inactive_group,
                    'inactive_group_agent_assignments' => $agents['inactive_group'],
                ],
            ];
        });
    }

    // Count each later conflicting row once. A running maximum, unlike lag(), covers nested periods.
    private function membershipCounts(string $date): object
    {
        return DB::selectOne(<<<'SQL'
            SELECT count(*) FILTER (WHERE effective_from > ?) AS future,
                   count(*) FILTER (WHERE ends_on < effective_from) AS invalid,
                   count(*) FILTER (WHERE ends_on >= effective_from AND effective_from <= previous_end) AS overlapping,
                   count(*) FILTER (WHERE NOT g.is_active AND ends_on >= ?) AS inactive_group
            FROM (
                SELECT business_group_id, effective_from, coalesce(effective_until, 'infinity'::date) AS ends_on,
                       max(coalesce(effective_until, 'infinity'::date)) OVER (
                           PARTITION BY user_id ORDER BY effective_from, id
                           ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
                       ) AS previous_end
                FROM business_group_memberships
                WHERE cancelled_at IS NULL
            ) AS m
            JOIN business_groups g ON g.id = m.business_group_id
            SQL, [$date, $date]);
    }

    private function roleCounts(string $date): object
    {
        return DB::selectOne(<<<'SQL'
            SELECT count(*) FILTER (WHERE r.effective_from > ?) AS future,
                   count(*) FILTER (WHERE r.ends_on < r.effective_from) AS invalid,
                   count(*) FILTER (WHERE r.ends_on >= r.effective_from AND r.effective_from <= r.previous_end) AS overlapping,
                   count(*) FILTER (WHERE r.role_key = 'bd_manager' AND r.ends_on >= r.effective_from
                                    AND r.effective_from <= r.previous_bd_end) AS overlapping_bd,
                   count(*) FILTER (WHERE m.cancelled_at IS NULL AND (r.effective_from < m.effective_from
                                    OR r.ends_on > m.effective_until)) AS outside_membership,
                   count(*) FILTER (WHERE m.cancelled_at IS NOT NULL) AS cancelled_parent,
                   count(*) FILTER (WHERE NOT g.is_active AND r.ends_on >= ?) AS inactive_group
            FROM (
                SELECT membership_id, business_group_id, role_key, effective_from,
                       coalesce(effective_until, 'infinity'::date) AS ends_on,
                       max(coalesce(effective_until, 'infinity'::date)) OVER (
                           PARTITION BY membership_id, role_key ORDER BY effective_from, id
                           ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
                       ) AS previous_end,
                       max(coalesce(effective_until, 'infinity'::date)) FILTER (WHERE role_key = 'bd_manager') OVER (
                           PARTITION BY business_group_id ORDER BY effective_from, id
                           ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
                       ) AS previous_bd_end
                FROM business_group_membership_roles
                WHERE cancelled_at IS NULL
            ) AS r
            JOIN business_group_memberships m ON m.id = r.membership_id AND m.business_group_id = r.business_group_id
            JOIN business_groups g ON g.id = r.business_group_id
            SQL, [$date, $date]);
    }
}
