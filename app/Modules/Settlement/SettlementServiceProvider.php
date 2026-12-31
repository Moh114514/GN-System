<?php

namespace App\Modules\Settlement;

use App\Modules\Settlement\Application\Contracts\BdCommissionCorrectionGateway;
use App\Modules\Settlement\Application\Contracts\CommissionConfigurationGateway;
use App\Modules\Settlement\Application\Contracts\ConfigurationHistoryGateway;
use App\Modules\Settlement\Application\Contracts\DailyCommissionGateway;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Application\Contracts\DirectOrderCommissionGateway;
use App\Modules\Settlement\Application\Contracts\InstitutionUsageReader;
use App\Modules\Settlement\Application\Contracts\KrwCnyQuoteProvider;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use App\Modules\Settlement\Application\Contracts\PaidOrderCorrectionGateway;
use App\Modules\Settlement\Application\Contracts\ReportSettlementReader;
use App\Modules\Settlement\Application\Contracts\SettlementImportGateway;
use App\Modules\Settlement\Application\Services\ApiHzKrwCnyQuoteProvider;
use App\Modules\Settlement\Application\Services\BdQuarterlyCommissionService;
use App\Modules\Settlement\Application\Services\DatabaseCommissionConfigurationGateway;
use App\Modules\Settlement\Application\Services\DatabaseConfigurationHistoryGateway;
use App\Modules\Settlement\Application\Services\DatabaseDailyCommissionGateway;
use App\Modules\Settlement\Application\Services\DatabaseDirectCommissionConfigurationGateway;
use App\Modules\Settlement\Application\Services\DatabaseDirectOrderCommissionGateway;
use App\Modules\Settlement\Application\Services\DatabaseInstitutionUsageReader;
use App\Modules\Settlement\Application\Services\DatabaseOrderFinancialReader;
use App\Modules\Settlement\Application\Services\DatabasePaidOrderCorrectionGateway;
use App\Modules\Settlement\Application\Services\DatabaseReportSettlementReader;
use App\Modules\Settlement\Application\Services\DatabaseSettlementImportGateway;
use App\Modules\Settlement\Presentation\Http\BdQuarterlyCommissionDocumentController;
use App\Modules\Settlement\Presentation\Http\SettlementDocumentController;
use App\Modules\Settlement\Presentation\Http\SettlementLateExportController;
use App\Modules\Settlement\Presentation\Http\SettlementReconciliationExportController;
use App\Modules\Settlement\Presentation\Http\SettlementRunFailureController;
use App\Modules\Settlement\Presentation\Livewire\BdQuarterlyCommissionCenter;
use App\Modules\Settlement\Presentation\Livewire\DirectCustomerCommissionCenter;
use App\Modules\Settlement\Presentation\Livewire\DirectCustomerConfiguration;
use App\Modules\Settlement\Presentation\Livewire\SettlementCenter;
use App\Modules\Settlement\Presentation\Livewire\SettlementDetail;
use App\Modules\Settlement\Presentation\Livewire\SettlementHistory;
use App\Modules\Settlement\Presentation\Livewire\SettlementLateCenter;
use App\Modules\Settlement\Presentation\Livewire\SettlementLateDetail;
use App\Modules\Settlement\Presentation\Livewire\SettlementRunFailureDetail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use LogicException;

class SettlementServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SettlementImportGateway::class, DatabaseSettlementImportGateway::class);
        $this->app->bind(BdCommissionCorrectionGateway::class, BdQuarterlyCommissionService::class);
        $this->app->bind(DailyCommissionGateway::class, DatabaseDailyCommissionGateway::class);
        $this->app->bind(DirectCommissionConfigurationGateway::class, DatabaseDirectCommissionConfigurationGateway::class);
        $this->app->bind(DirectOrderCommissionGateway::class, DatabaseDirectOrderCommissionGateway::class);
        $this->app->bind(CommissionConfigurationGateway::class, DatabaseCommissionConfigurationGateway::class);
        $this->app->bind(ReportSettlementReader::class, DatabaseReportSettlementReader::class);
        $this->app->bind(InstitutionUsageReader::class, DatabaseInstitutionUsageReader::class);
        $this->app->bind(OrderFinancialReader::class, DatabaseOrderFinancialReader::class);
        $this->app->bind(PaidOrderCorrectionGateway::class, DatabasePaidOrderCorrectionGateway::class);
        $this->app->bind(ConfigurationHistoryGateway::class, DatabaseConfigurationHistoryGateway::class);
        $this->app->bind(KrwCnyQuoteProvider::class, function (): KrwCnyQuoteProvider {
            return match (config('services.settlement_exchange_rate.provider')) {
                'api_hz' => new ApiHzKrwCnyQuoteProvider,
                default => throw new LogicException('未支持的月结自动汇率报价 provider 配置。'),
            };
        });
    }

    public function boot(): void
    {
        Route::middleware(['web', 'auth', 'verified', 'super-admin.2fa'])->group(function (): void {
            Route::get('/settlements', SettlementCenter::class)->name('settlements.index')->middleware('permission:settlements.view');
            Route::get('/settlements/reconciliation/export', SettlementReconciliationExportController::class)->name('settlements.reconciliation.export')->middleware('permission:settlements.view');
            Route::get('/settlements/late', SettlementLateCenter::class)->name('settlements.late.index')->middleware('permission:settlements.view');
            Route::get('/settlements/late/export', SettlementLateExportController::class)->name('settlements.late.export')->middleware('permission:settlements.view');
            Route::get('/settlements/late/{lateCase}', SettlementLateDetail::class)->whereNumber('lateCase')->name('settlements.late.show')->middleware('permission:settlements.detail.view');
            Route::get('/settlements/{settlement}', SettlementDetail::class)->whereNumber('settlement')->name('settlements.show')->middleware('permission:settlements.detail.view');
            Route::get('/settlement-documents/{document}', [SettlementDocumentController::class, 'document'])
                ->whereNumber('document')->name('settlements.documents.download')->middleware('permission:settlements.documents.download');
        });
        Route::middleware(['web', 'auth', 'verified', 'super-admin.2fa'])->group(function (): void {
            Route::get('/bd-commissions', BdQuarterlyCommissionCenter::class)->name('bd-commissions.index')->middleware('permission:bd_commissions.view');
            Route::get('/bd-commissions/{period}/users/{bdUserId}/document/{format}', [BdQuarterlyCommissionDocumentController::class, 'download'])
                ->whereNumber('period')->whereNumber('bdUserId')->whereIn('format', ['xlsx', 'pdf'])
                ->name('bd-commissions.documents.download')->middleware('permission:bd_commissions.export');
        });
        Route::middleware(['web', 'auth', 'verified', 'configuration.access', 'super-admin.2fa'])->get(
            '/admin/configuration/direct-customer',
            DirectCustomerConfiguration::class,
        )->name('configuration.direct-customer')->middleware('permission:config.direct_commission_rates.manage,config.direct_channels.manage');
        Route::middleware(['web', 'auth', 'verified', 'super-admin.2fa'])->group(function (): void {
            Route::get('/direct-commissions', DirectCustomerCommissionCenter::class)->name('direct-commissions.index')->middleware('permission:direct.commissions.view');
        });
        Route::middleware(['web', 'auth', 'verified', 'super-admin.2fa'])->group(function (): void {
            Route::get('/settlements/history', SettlementHistory::class)->name('settlements.history')->middleware('permission:settlements.history.view');
            Route::get('/settlement-runs/{run}/archive', [SettlementDocumentController::class, 'archive'])
                ->whereUuid('run')->name('settlements.archive')->middleware('permission:settlements.archive.download');
            Route::get('/settlement-runs/{run}/failures', SettlementRunFailureDetail::class)
                ->whereUuid('run')->name('settlements.runs.failures')->middleware('permission:settlements.exceptions.view');
            Route::get('/settlement-runs/{run}/failures/download', [SettlementRunFailureController::class, 'download'])
                ->whereUuid('run')->name('settlements.runs.failures.download')->middleware('permission:settlements.exceptions.download');
        });
    }
}
