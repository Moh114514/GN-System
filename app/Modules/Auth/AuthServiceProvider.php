<?php

namespace App\Modules\Auth;

use App\Infrastructure\Localization\SupportedLocale;
use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupBdAttributionReader;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\BusinessGroupMembershipReader;
use App\Modules\Auth\Application\Contracts\BusinessGroupReferenceReader;
use App\Modules\Auth\Application\Contracts\InternalUserReferenceReader;
use App\Modules\Auth\Application\Contracts\PermissionChecker;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Contracts\ReportUserReader;
use App\Modules\Auth\Application\Contracts\UserManagementGateway;
use App\Modules\Auth\Application\Services\DatabaseAccessContextResolver;
use App\Modules\Auth\Application\Services\DatabaseBusinessGroupBdAttributionReader;
use App\Modules\Auth\Application\Services\DatabaseBusinessGroupManagementGateway;
use App\Modules\Auth\Application\Services\DatabaseBusinessGroupMembershipReader;
use App\Modules\Auth\Application\Services\DatabaseInternalUserReferenceReader;
use App\Modules\Auth\Application\Services\DatabasePermissionChecker;
use App\Modules\Auth\Application\Services\DatabasePermissionManagementGateway;
use App\Modules\Auth\Application\Services\DatabaseReportUserReader;
use App\Modules\Auth\Application\Services\DatabaseUserManagementGateway;
use App\Modules\Auth\Application\Services\UserImpersonationService;
use App\Modules\Auth\Console\BusinessGroupDiagnosticsCommand;
use App\Modules\Auth\Console\CreateAdminCommand;
use App\Modules\Auth\Console\DisableAdminCommand;
use App\Modules\Auth\Console\EnableAdminCommand;
use App\Modules\Auth\Console\ListAdminsCommand;
use App\Modules\Auth\Console\PermissionBaselineCommand;
use App\Modules\Auth\Console\ResetAdminPasswordCommand;
use App\Modules\Auth\Http\Middleware\EnsureConfigurationAccess;
use App\Modules\Auth\Http\Middleware\EnsurePermission;
use App\Modules\Auth\Http\Middleware\EnsureSuperAdmin;
use App\Modules\Auth\Http\Middleware\RequireTwoFactorForSuperAdmin;
use App\Modules\Auth\Presentation\Livewire\RolePermissions;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PermissionManagementGateway::class, DatabasePermissionManagementGateway::class);
        $this->app->bind(PermissionChecker::class, DatabasePermissionChecker::class);
        $this->app->bind(InternalUserReferenceReader::class, DatabaseInternalUserReferenceReader::class);
        $this->app->bind(BusinessGroupManagementGateway::class, DatabaseBusinessGroupManagementGateway::class);
        $this->app->bind(BusinessGroupBdAttributionReader::class, DatabaseBusinessGroupBdAttributionReader::class);
        $this->app->bind(BusinessGroupMembershipReader::class, DatabaseBusinessGroupMembershipReader::class);
        $this->app->scoped(AccessContextResolver::class, DatabaseAccessContextResolver::class);
        $this->app->bind(BusinessGroupReferenceReader::class, DatabaseBusinessGroupManagementGateway::class);
        $this->app->bind(ReportUserReader::class, DatabaseReportUserReader::class);
        $this->app->bind(UserManagementGateway::class, DatabaseUserManagementGateway::class);
    }

    public function boot(): void
    {
        Livewire::addPersistentMiddleware([
            EnsurePermission::class,
            EnsureConfigurationAccess::class,
            EnsureSuperAdmin::class,
            RequireTwoFactorForSuperAdmin::class,
        ]);
        Route::middleware(['web', 'auth', 'verified', 'super-admin.2fa', 'permission:auth.roles.view,auth.roles.manage,auth.roles.assign,auth.permissions.assign,auth.scopes.assign,auth.changes.view'])
            ->get('/admin/configuration/roles', RolePermissions::class)->name('configuration.roles');
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User && request()->hasSession()) {
                app(UserImpersonationService::class)->clear();
                $sessionLocale = SupportedLocale::fromCandidate(
                    request()->session()->get((string) config('localization.session_key', 'locale')),
                );

                if (
                    $sessionLocale !== null
                    && $sessionLocale !== SupportedLocale::default()
                    && $event->user->preferred_locale === SupportedLocale::default()->value
                ) {
                    $event->user->forceFill([
                        'preferred_locale' => $sessionLocale->value,
                    ])->save();
                }

                request()->session()->put('auth.session_version', $event->user->session_version);
            }
        });

        Event::listen(Logout::class, function (): void {
            app(UserImpersonationService::class)->clear();
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                BusinessGroupDiagnosticsCommand::class,
                CreateAdminCommand::class,
                ListAdminsCommand::class,
                PermissionBaselineCommand::class,
                DisableAdminCommand::class,
                EnableAdminCommand::class,
                ResetAdminPasswordCommand::class,
            ]);
        }
    }
}
