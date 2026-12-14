<?php

namespace App\Modules\Customer;

use App\Modules\Customer\Application\Contracts\AgentCustomerPortfolioReader;
use App\Modules\Customer\Application\Contracts\ConfigurationHistoryGateway;
use App\Modules\Customer\Application\Contracts\CustomerImportGateway;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Customer\Application\Contracts\CustomerTreatmentCompletionGateway;
use App\Modules\Customer\Application\Contracts\DirectCustomerOwnershipReader;
use App\Modules\Customer\Application\Contracts\ReminderCustomerReader;
use App\Modules\Customer\Application\Contracts\ReportCustomerReader;
use App\Modules\Customer\Application\Services\DatabaseAgentCustomerPortfolioReader;
use App\Modules\Customer\Application\Services\DatabaseConfigurationHistoryGateway;
use App\Modules\Customer\Application\Services\DatabaseCustomerImportGateway;
use App\Modules\Customer\Application\Services\DatabaseCustomerOrderReferenceReader;
use App\Modules\Customer\Application\Services\DatabaseCustomerTreatmentCompletionGateway;
use App\Modules\Customer\Application\Services\DatabaseDirectCustomerOwnershipReader;
use App\Modules\Customer\Application\Services\DatabaseReminderCustomerReader;
use App\Modules\Customer\Application\Services\DatabaseReportCustomerReader;
use App\Modules\Customer\Presentation\Livewire\CustomerDetail;
use App\Modules\Customer\Presentation\Livewire\CustomerForm;
use App\Modules\Customer\Presentation\Livewire\CustomerList;
use App\Modules\Customer\Presentation\Livewire\CustomerOverview;
use App\Modules\Customer\Presentation\Livewire\CustomerSourceList;
use App\Modules\Customer\Presentation\Livewire\CustomerStatusConfiguration;
use App\Modules\Customer\Presentation\Livewire\DirectCustomerChannelConfiguration;
use App\Modules\Customer\Presentation\Livewire\DirectCustomerForm;
use App\Modules\Customer\Presentation\Livewire\DirectCustomerList;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class CustomerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CustomerImportGateway::class, DatabaseCustomerImportGateway::class);
        $this->app->bind(CustomerOrderReferenceReader::class, DatabaseCustomerOrderReferenceReader::class);
        $this->app->bind(DirectCustomerOwnershipReader::class, DatabaseDirectCustomerOwnershipReader::class);
        $this->app->bind(CustomerTreatmentCompletionGateway::class, DatabaseCustomerTreatmentCompletionGateway::class);
        $this->app->bind(AgentCustomerPortfolioReader::class, DatabaseAgentCustomerPortfolioReader::class);
        $this->app->bind(ReminderCustomerReader::class, DatabaseReminderCustomerReader::class);
        $this->app->bind(ReportCustomerReader::class, DatabaseReportCustomerReader::class);
        $this->app->bind(ConfigurationHistoryGateway::class, DatabaseConfigurationHistoryGateway::class);
    }

    public function boot(): void
    {
        Livewire::component('customer-overview', CustomerOverview::class);
        Livewire::component('customer-source-list', CustomerSourceList::class);
        Livewire::component('direct-customer-list', DirectCustomerList::class);
        Livewire::component('direct-customer-form', DirectCustomerForm::class);
        Livewire::component('direct-customer-channel-configuration', DirectCustomerChannelConfiguration::class);

        Route::middleware(['web', 'auth', 'verified', 'super-admin.2fa'])->group(function (): void {
            Route::get('/customers', CustomerList::class)->name('customers.index')->middleware('permission:offline.customers.view');
            Route::get('/customers/all', CustomerSourceList::class)->name('customers.all')->middleware('permission:direct.customers.view,offline.customers.view');
            Route::get('/customers/create', CustomerForm::class)->name('customers.create')->middleware('permission:offline.customers.create');
            Route::get('/customers/{customer}', CustomerDetail::class)->whereNumber('customer')->name('customers.show')->middleware('permission:direct.customers.view,offline.customers.view');
            Route::get('/customers/{customer}/edit', CustomerForm::class)->whereNumber('customer')->name('customers.edit')->middleware('permission:offline.customers.update');
            Route::get('/direct-customers', DirectCustomerList::class)->name('direct-customers.index')->middleware('permission:direct.customers.view');
            Route::get('/direct-customers/create', DirectCustomerForm::class)->name('direct-customers.create')->middleware('permission:direct.customers.create');
            Route::get('/direct-customers/{customer}', CustomerDetail::class)->whereNumber('customer')->name('direct-customers.show')->middleware('permission:direct.customers.view,offline.customers.view');
            Route::get('/direct-customers/{customer}/edit', DirectCustomerForm::class)->whereNumber('customer')->name('direct-customers.edit')->middleware('permission:direct.customers.update');
            Route::middleware('configuration.access')->get('/admin/customer-statuses', CustomerStatusConfiguration::class)
                ->name('customer-statuses.index')->middleware('permission:config.customer_status.manage');
        });
    }
}
