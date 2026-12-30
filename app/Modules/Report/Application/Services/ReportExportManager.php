<?php

namespace App\Modules\Report\Application\Services;

use App\Infrastructure\Localization\SupportedLocale;
use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Customer\Application\Contracts\ReportCustomerReader;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Report\Application\Data\InstitutionMonthlySalesOrderData;
use App\Modules\Report\Infrastructure\Models\ReportExport;
use App\Modules\Report\Jobs\GenerateReportExport;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

final readonly class ReportExportManager
{
    public function __construct(
        private ReportSearch $search,
        private ReportSearchExportGenerator $generator,
        private InstitutionMonthlySalesService $institutionSales,
        private InstitutionMonthlySalesExportGenerator $institutionSalesGenerator,
        private ReportOrderReader $orders,
        private ReportCustomerReader $customers,
        private AccessContextResolver $access,
    ) {}

    /** @param array<string, int|string|null> $criteria */
    public function queueSearch(User $user, array $criteria): ReportExport
    {
        $this->assertCanExport();
        $export = $this->createSearchExport($user, $criteria, 'queued');
        GenerateReportExport::dispatch($export->id);

        return $export;
    }

    /** @param array<string, int|string|null> $criteria */
    public function startSearch(User $user, array $criteria): ReportExport
    {
        $this->assertCanExport();
        $total = $this->search->count($criteria);
        $maxRows = max(1, (int) config('reporting.max_export_rows', 50000));

        if ($total > $maxRows) {
            $export = $this->createSearchExport($user, $criteria, 'failed');
            $export->update([
                'failure_reason_key' => 'search.page.exports.failure_reasons.too_many_rows',
                'failure_reason_parameters' => [],
            ]);

            return $export->refresh();
        }

        if ($total > max(0, (int) config('reporting.max_sync_export_rows', 2000))) {
            return $this->queueSearch($user, $criteria);
        }

        return $this->generateSearch($user, $criteria);
    }

    /** @param array<string, int|string|null> $criteria */
    public function generateSearch(User $user, array $criteria): ReportExport
    {
        $this->assertCanExport();
        $export = $this->createSearchExport($user, $criteria, 'generating');

        try {
            return $this->generator->generate($export);
        } catch (Throwable $exception) {
            report($exception);
            $export->update([
                'status' => 'failed',
                'failure_reason_key' => 'search.page.exports.failure_reasons.generation_failed',
                'failure_reason_parameters' => [],
            ]);
        }

        return $export->refresh();
    }

    public function retry(User $user, string $id): void
    {
        $export = ReportExport::query()->where('created_by', $user->id)->findOrFail($id);
        $this->assertCurrentAccess($export, 'retry');
        abort_unless($export->status === 'failed' && $export->expires_at->isFuture(), 422);
        $export->update([
            'status' => 'queued',
            'failure_reason' => null,
            'failure_reason_key' => null,
            'failure_reason_parameters' => null,
            'path' => null,
            'sha256' => null,
            'generated_at' => null,
        ]);
        GenerateReportExport::dispatch($export->id);
    }

    public function startInstitutionMonthlySales(User $user, string $month, ?int $institutionId = null, string $format = 'xlsx'): ReportExport
    {
        $context = $this->access->current();
        $context->authorize('institutions.sales.export');
        $this->assertCanExport();
        if (! in_array($format, ['xlsx', 'pdf'], true)) {
            throw new DomainException(__('institution_sales.errors.export_format'));
        }
        $context = $this->access->forUser($user);
        [$summary, $institutionName, $detailOrders, $customerNames] = $this->access->using(
            $context,
            function () use ($month, $institutionId): array {
                $summary = $this->institutionSales->summary($month, $institutionId);
                $institutionName = $institutionId === null
                    ? null
                    : data_get(collect($this->institutionSales->institutionOptions())->firstWhere('id', $institutionId), 'name');
                $detailOrders = $this->orders->institutionMonthlySalesExportOrders($summary->from, $summary->to, $institutionId);
                $customerNames = $this->customers->namesByIds(array_values(array_unique(array_map(
                    static fn (InstitutionMonthlySalesOrderData $order): int => $order->customerId,
                    $detailOrders,
                ))));

                return [$summary, $institutionName, $detailOrders, $customerNames];
            },
        );
        $export = ReportExport::query()->create([
            'created_by' => $user->id,
            'kind' => 'institution_sales',
            'format' => $format,
            'status' => 'generating',
            'criteria_snapshot' => [
                'month' => $summary->month,
                'institution_id' => $institutionId,
                'institution_name' => $institutionName,
                '_locale' => (SupportedLocale::fromCandidate(app()->getLocale()) ?? SupportedLocale::default())->value,
                '_access' => $context->toSnapshot(),
            ],
            'data_snapshot' => [...$summary->toArray(), '_authorization_manifest' => ['orders' => array_map(static fn (InstitutionMonthlySalesOrderData $order): int => $order->id, $detailOrders), 'customers' => array_map(static fn (InstitutionMonthlySalesOrderData $order): int => $order->customerId, $detailOrders)]],
            'expires_at' => now()->addHours(24),
        ]);

        try {
            return $this->institutionSalesGenerator->generate($export, $summary, $detailOrders, $customerNames);
        } catch (Throwable $exception) {
            report($exception);
            $export->update([
                'status' => 'failed',
                'failure_reason_key' => 'institution_sales.errors.generation_failed',
                'failure_reason_parameters' => [],
            ]);
        }

        return $export->refresh();
    }

    /** @return Collection<int, ReportExport> */
    public function recent(User $user): Collection
    {
        return ReportExport::query()
            ->where('created_by', $user->id)
            ->latest()
            ->limit(20)
            ->get();
    }

    /** @param array<string, int|string|null> $criteria */
    private function createSearchExport(User $user, array $criteria, string $status): ReportExport
    {
        $context = $this->access->forUser($user);
        $query = $this->access->using($context, fn (): array => $this->search->queryData($criteria)->toArray());
        $query['_locale'] = (SupportedLocale::fromCandidate(app()->getLocale()) ?? SupportedLocale::default())->value;
        $query['_access'] = $context->toSnapshot();

        return ReportExport::query()->create([
            'created_by' => $user->id,
            'kind' => 'search',
            'format' => 'xlsx',
            'status' => $status,
            'criteria_snapshot' => $query,
            'expires_at' => now()->addHours(24),
        ]);
    }

    public function presentFailure(ReportExport $export): ?string
    {
        return app(ReportExportFailurePresenter::class)->present($export);
    }

    public function assertCurrentAccess(ReportExport $export, string $operation = 'download'): void
    {
        $current = $this->access->current();
        $current->authorize('reports.export.'.$operation);
        abort_unless($current->userId === (int) $export->created_by, 403);
        $snapshot = $export->criteria_snapshot['_access'] ?? null;
        abort_unless(is_array($snapshot), 403);
        $this->access->fromSnapshot($snapshot);
        if ($export->kind === 'institution_sales') {
            $current->authorize('institutions.sales.export');
        } elseif ($export->kind === 'dashboard') {
            $current->authorize('dashboard.export');
        } else {
            $current->authorize('reports.query');
        }
        if ($operation === 'download') {
            $manifest = $export->data_snapshot['_authorization_manifest'] ?? null;
            abort_unless(is_array($manifest) && is_array($manifest['orders'] ?? null) && is_array($manifest['customers'] ?? null), 403);
            foreach (array_chunk($manifest['orders'], 1000) as $ids) {
                abort_unless(array_diff($ids, $this->orders->visibleOrderIds($ids)) === [], 403);
            }
            foreach (array_chunk($manifest['customers'], 1000) as $ids) {
                abort_unless(array_diff($ids, $this->customers->visibleCustomerIds($ids)) === [], 403);
            }
        }
    }

    public function canExportInstitutionMonthlySales(): bool
    {
        $context = $this->access->current();

        return $context->allows('institutions.sales.export')
            && $context->allows('reports.export.create')
            && $context->allows('reports.export.download')
            && ($context->isSuperAdmin()
                || $context->hasScope('direct.customers.view', 'organization_read')
                || $context->hasScope('offline.customers.view', 'organization_read')
                || $this->customers->hasScopedCustomers());
    }

    private function assertCanExport(): void
    {
        $this->access->current()->authorize('reports.export.create');
        $context = $this->access->current();
        abort_unless($context->isSuperAdmin() || $context->hasScope('direct.customers.view', 'organization_read') || $context->hasScope('offline.customers.view', 'organization_read') || $this->customers->hasScopedCustomers(), 403);
    }
}
