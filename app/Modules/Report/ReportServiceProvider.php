<?php

namespace App\Modules\Report;

use App\Modules\Report\Console\PurgeExpiredReportExportsCommand;
use App\Modules\Report\Presentation\Http\ReportExportController;
use App\Modules\Report\Presentation\Livewire\DirectTeamOverview;
use App\Modules\Report\Presentation\Livewire\GlobalSearchPage;
use App\Modules\Report\Presentation\Livewire\InstitutionMonthlySales;
use App\Modules\Report\Presentation\Livewire\InstitutionMonthlySalesDetail;
use App\Modules\Report\Presentation\Livewire\ReportSearchPage;
use App\Modules\Report\Presentation\Livewire\TeamOverview;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ReportServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PurgeExpiredReportExportsCommand::class]);
        }

        Route::middleware(['web', 'auth', 'verified', 'super-admin.2fa'])->group(function (): void {
            Route::get('/search', GlobalSearchPage::class)->name('global-search')->middleware('permission:search.global.use');
            Route::get('/reports/search', ReportSearchPage::class)->name('reports.search')->middleware('permission:reports.query');
            Route::get('/reports/institution-sales', InstitutionMonthlySales::class)
                ->name('reports.institution-sales')->middleware('permission:institutions.sales.view');
            Route::get('/reports/institution-sales/{institution}', InstitutionMonthlySalesDetail::class)
                ->whereNumber('institution')
                ->name('reports.institution-sales.show')->middleware('permission:institutions.sales.detail');
            Route::get('/team-overview', TeamOverview::class)->name('team-overview.index')->middleware('permission:offline.team.view');
            Route::get('/direct-team-overview', DirectTeamOverview::class)->name('direct-team-overview.index')->middleware('permission:direct.team.view');
            Route::get('/reports/exports/{export}', ReportExportController::class)
                ->name('reports.exports.download')->middleware('permission:reports.export.download');
        });
    }
}
