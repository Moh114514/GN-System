<?php

namespace App\Models;

use App\Infrastructure\Localization\SupportedLocale;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Services\PermissionCatalog;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Auth\Infrastructure\Notifications\InternalUserInvitationNotification;
use App\Modules\Auth\Infrastructure\Notifications\UserPasswordResetNotification;
use Database\Factories\UserFactory;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $dingtalk_mention_type
 * @property string|null $dingtalk_mention_value
 * @property string $preferred_locale
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property bool $is_super_admin
 * @property int $permission_version
 * @property string|null $system_role
 * @property UserRole $role
 * @property bool $is_active
 * @property int $session_version
 * @property string $invitation_status
 * @property Carbon|null $invitation_sent_at
 * @property Carbon|null $disabled_at
 * @property int|null $disabled_by
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name', 'email', 'dingtalk_mention_type', 'dingtalk_mention_value', 'password', 'preferred_locale', 'is_super_admin', 'role', 'is_active', 'invitation_status',
    'system_role', 'invitation_sent_at', 'disabled_at', 'disabled_by', 'remember_token', 'session_version',
])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    protected $attributes = [
        'is_active' => true,
        'session_version' => 1,
        'invitation_status' => 'accepted',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_super_admin' => 'boolean',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'session_version' => 'integer',
            'invitation_sent_at' => 'datetime',
            'disabled_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    private ?string $initialBusinessRole = null;

    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            $legacy = $user->getAttribute('role');
            $key = $legacy instanceof UserRole ? $legacy->value : (string) $legacy;
            if ($user->getAttribute('system_role') === null) {
                $user->system_role = (bool) $user->is_super_admin ? 'super_admin'
                    : (in_array($key, ['super_admin', 'operations_director'], true) ? $key : null);
            }
            $user->initialBusinessRole = $user->system_role === null ? ($key ?: 'customer_service') : null;
            $user->role = UserRole::from($user->system_role ?? $user->initialBusinessRole ?? 'customer_service');
            $user->is_super_admin = $user->system_role === 'super_admin';
        });
        static::created(function (self $user): void {
            if ($user->initialBusinessRole !== null) {
                $roleId = DB::table('business_roles')->where('key', $user->initialBusinessRole)->value('id');
                if ($roleId === null) {
                    throw new \DomainException('Business role is not initialized.');
                }
                DB::table('user_business_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId]);
            }
        });
        static::updating(function (self $user): void {
            if ($user->isDirty(['system_role', 'is_active', 'invitation_status'])) {
                $user->permission_version = (int) $user->getOriginal('permission_version') + 1;
            }
            // Legacy columns are projections only. They cannot grant an identity.
            $user->is_super_admin = $user->system_role === 'super_admin';
            $user->role = UserRole::from($user->system_role ?? $user->roleValue()->value);
        });
    }

    /** @return list<string> */
    public function businessRoleKeys(): array
    {
        return DB::table('user_business_roles as ur')->join('business_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $this->id)->where('r.is_active', true)->whereNull('r.deleted_at')
            ->orderBy('r.id')->pluck('r.key')->all();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeBusinessRole(Builder $query, string $key): Builder
    {
        return $query->whereExists(function ($roles) use ($key): void {
            $roles->selectRaw('1')->from('user_business_roles as ur')
                ->join('business_roles as r', 'r.id', '=', 'ur.role_id')
                ->whereColumn('ur.user_id', 'users.id')->where('r.key', $key)
                ->where('r.is_active', true)->whereNull('r.deleted_at');
        });
    }

    public function hasPermission(string $permission): bool
    {
        return app(AccessContextResolver::class)->forUser($this)->allows($permission);
    }

    public function roleValue(): UserRole
    {
        if ($this->system_role !== null) {
            return UserRole::from($this->system_role);
        }
        foreach ($this->businessRoleKeys() as $key) {
            if (($role = UserRole::tryFrom($key)) !== null) {
                return $role;
            }
        }

        return UserRole::CustomerService;
    }

    public function isSuperAdmin(): bool
    {
        return $this->system_role === 'super_admin';
    }

    public function isBdManager(): bool
    {
        return in_array('bd_manager', $this->businessRoleKeys(), true);
    }

    public function isOperationsDirector(): bool
    {
        return $this->system_role === 'operations_director';
    }

    public function isCustomerService(): bool
    {
        return in_array('customer_service', $this->businessRoleKeys(), true);
    }

    public function isDirectCustomerManager(): bool
    {
        return in_array('direct_customer_manager', $this->businessRoleKeys(), true);
    }

    public function canManageConfiguration(): bool
    {
        $context = app(AccessContextResolver::class)->forUser($this);
        foreach (array_keys(PermissionCatalog::all()) as $key) {
            if ((str_starts_with($key, 'config.') || str_starts_with($key, 'auth.')) && $context->allows($key)) {
                return true;
            }
        }

        return false;
    }

    /** @return HasMany<BusinessGroupMembership, $this> */
    public function businessGroupMemberships(): HasMany
    {
        return $this->hasMany(BusinessGroupMembership::class);
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    public function preferredLocale(): string
    {
        $locale = SupportedLocale::fromCandidate($this->preferred_locale);

        return $locale instanceof SupportedLocale
            ? $locale->value
            : SupportedLocale::default()->value;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify($this->invitation_status === 'accepted'
            ? new UserPasswordResetNotification($token)
            : new InternalUserInvitationNotification($token));
    }
}
