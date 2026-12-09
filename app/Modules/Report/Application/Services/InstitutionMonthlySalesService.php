<?php

namespace App\Modules\Report\Application\Services;

use App\Infrastructure\Time\BusinessClock;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Config\Application\Contracts\ReportConfigReader;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesRowData;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesSummaryData;
use Carbon\CarbonImmutable;
use DomainException;

final readonly class InstitutionMonthlySalesService
{
    public function __construct(
        private ReportOrderReader $orders,
        private ReportConfigReader $config,
        private BusinessClock $clock,
        private AccessContextResolver $access,
    ) {}

    public function currentMonth(): string
    {
        return $this->clock->now()->format('Y-m');
    }

    public function normalizeMonth(string $month): string
    {
        $month = trim($month);
        if (preg_match('/^(\d{4})-(\d{2})$/D', $month, $parts) !== 1
            || ! checkdate((int) $parts[2], 1, (int) $parts[1])) {
            throw new DomainException(__('institution_sales.errors.invalid_month'));
        }

        return $month;
    }

    public function summary(string $month, ?int $institutionId = null): InstitutionMonthlySalesSummaryData
    {
        $this->access->current()->authorize('institutions.sales.view');
        $month = $this->normalizeMonth($month);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01', (string) config('app.timezone'));
        $to = $from->endOfMonth();
        $activeInstitutions = $this->institutionOptions();
        $activeIds = array_column($activeInstitutions, 'id');
        $context = $this->access->current();
        $visibleIds = $context->isSuperAdmin() || $context->hasScope('institutions.sales.view', 'organization_read')
            ? null
            : $this->orders->visibleInstitutionIds();
        $aggregates = $this->orders->institutionMonthlySales($from, $to, $institutionId);
        $aggregateIds = array_values(array_unique(array_map(
            static fn ($row): int => $row->institutionId,
            $aggregates,
        )));
        $isVisible = static function (int $id) use ($visibleIds): bool {
            return $visibleIds === null || in_array($id, $visibleIds, true);
        };
        if ($institutionId !== null && (! $isVisible($institutionId)
            || (! in_array($institutionId, $activeIds, true) && ! in_array($institutionId, $aggregateIds, true)))) {
            throw new DomainException(__('institution_sales.errors.institution_unavailable'));
        }

        $institutionIds = $institutionId === null
            ? array_values(array_filter(
                array_unique([...$activeIds, ...$aggregateIds]),
                $isVisible,
            ))
            : [$institutionId];
        $names = $this->config->institutionNamesByIds($institutionIds);
        $aggregateByInstitution = [];
        foreach ($aggregates as $aggregate) {
            $aggregateByInstitution[$aggregate->institutionId] = $aggregate;
        }
        $rows = [];
        foreach ($institutionIds as $id) {
            $aggregate = $aggregateByInstitution[$id] ?? null;
            $name = $names[$id] ?? __('institution_sales.fallbacks.missing_institution');
            $rows[] = new InstitutionMonthlySalesRowData(
                institutionId: $id,
                institutionName: $name,
                customerCount: $aggregate === null ? 0 : $aggregate->customerCount,
                orderCount: $aggregate === null ? 0 : $aggregate->orderCount,
                amountKrw: $aggregate === null ? 0 : $aggregate->amountKrw,
            );
        }
        usort($rows, static function (InstitutionMonthlySalesRowData $left, InstitutionMonthlySalesRowData $right): int {
            return [mb_strtolower($left->institutionName), $left->institutionId]
                <=> [mb_strtolower($right->institutionName), $right->institutionId];
        });

        return new InstitutionMonthlySalesSummaryData(
            month: $month,
            from: $from,
            to: $to,
            rows: $rows,
            totalCustomers: array_sum(array_map(static fn (InstitutionMonthlySalesRowData $row): int => $row->customerCount, $rows)),
            totalOrders: array_sum(array_map(static fn (InstitutionMonthlySalesRowData $row): int => $row->orderCount, $rows)),
            totalAmountKrw: array_sum(array_map(static fn (InstitutionMonthlySalesRowData $row): int => $row->amountKrw, $rows)),
        );
    }

    /** @return list<array{id: int, name: string}> */
    public function institutionOptions(): array
    {
        $institutions = $this->config->activeInstitutions();
        $context = $this->access->current();
        if ($context->isSuperAdmin() || $context->hasScope('institutions.sales.view', 'organization_read')) {
            return array_values($institutions);
        }
        $visibleIds = $this->orders->visibleInstitutionIds();

        return array_values(array_filter(
            $institutions,
            static fn (array $institution): bool => in_array($institution['id'], $visibleIds, true),
        ));
    }
}
