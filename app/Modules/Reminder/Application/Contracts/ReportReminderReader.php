<?php

namespace App\Modules\Reminder\Application\Contracts;

use Carbon\CarbonImmutable;

interface ReportReminderReader
{
    public function canReceiveNotification(int $reminderId, int $userId): bool;

    /**
     * @return array{
     *   overdue_customers: int,
     *   followup_completion_rate: float,
     * }
     */
    public function dashboard(CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * @return array{
     *   pending_reminders: int,
     *   today_tasks: array<int, array{
     *     customer_id: int,
     *     time: string,
     *     title: string,
     *     title_key: string|null,
     *     title_parameters: array<string, scalar>,
     *     tag: string,
     *     priority: int
     *   }>
     * }
     */
    public function overview(CarbonImmutable $now): array;

    /**
     * @param  list<int>  $ownerIds
     * @param  list<int>|null  $groupAgentIds
     * @return array{
     *   pending: int,
     *   overdue: int,
     *   owners: array<int, array{pending: int, overdue: int}>,
     *   external_owners: list<array{user_id: int, pending: int, overdue: int}>,
     *   unassigned: array{pending: int, overdue: int}
     * }
     */
    public function teamOverview(array $ownerIds, CarbonImmutable $now, ?array $groupAgentIds = null): array;
}
