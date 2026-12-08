<?php

namespace App\Models;

use App\Enums\ClientType;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser, MustVerifyEmailContract
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'first_name',
        'last_name',
        'email',
        'password',

        'role',
        'is_crm_user',
        'can_manage_b2b_orders',
        'client_type',

        'phone',
        'phone_verified_at',
        'job_title',
        'department',
        'telegram_username',
        'avatar',
        'is_active',

        'b2b_approved',
        'company_name',
        'company_inn',
        'b2b_comment',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'telegram_private_chat_id',
        'telegram_private_username',
        'telegram_private_linked_at',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'telegram_private_linked_at' => 'datetime',
        'password' => 'hashed',
        'is_active' => 'boolean',
        'is_crm_user' => 'boolean',
        'can_manage_b2b_orders' => 'boolean',
        'b2b_approved' => 'boolean',
        'client_type' => ClientType::class,
    ];

    public const ROLES = [
        'admin' => 'Администратор',
        'manager' => 'Менеджер',
        'supplier' => 'Поставщик',
        'installer' => 'Монтажник',
        'client' => 'Клиент',
    ];

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->service_key && ($user->is_active || $user->role !== 'client' || $user->is_crm_user || $user->can_manage_b2b_orders)) {
                throw new \DomainException('Служебной учётной записи запрещены вход и роли сотрудника.');
            }
            $fullName = trim(implode(' ', array_filter([
                trim((string) $user->first_name),
                trim((string) $user->last_name),
            ])));

            if ($fullName !== '') {
                $user->name = $fullName;
            }

        });
    }

    public function isAdmin(): bool
    {
        return ! $this->service_key && $this->role === 'admin';
    }

    public function hasPersonalTelegram(): bool
    {
        return $this->telegram_private_linked_at !== null
            && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $this->telegram_private_chat_id) === 1;
    }

    public function isSupplier(): bool
    {
        return $this->role === 'supplier';
    }

    public function isInstaller(): bool
    {
        return $this->role === 'installer';
    }

    public function isClient(): bool
    {
        return $this->role === 'client';
    }

    public function isB2B(): bool
    {
        if ($this->client_type !== ClientType::Retail && $this->b2b_approved) {
            return true;
        }

        return $this->activeB2bClient() !== null;
    }

    public function isRetailClient(): bool
    {
        return $this->client_type === ClientType::Retail;
    }

    public function isWholesaleClient(): bool
    {
        return $this->client_type === ClientType::Wholesale;
    }

    public function isInstallerClient(): bool
    {
        return $this->client_type === ClientType::Installer;
    }

    public function getClientTypeLabelAttribute(): string
    {
        return $this->client_type?->label() ?? ClientType::Retail->label();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return match ($panel->getId()) {
            'admin' => $this->isManager(),
            'supplier' => $this->isSupplier() && $this->suppliers()->where('is_active', true)->exists(),
            default => false,
        };
    }

    public function isManager(): bool
    {
        return ! $this->service_key && in_array($this->role, ['admin', 'manager', 'sales_manager']);
    }

    public function isOperationalManager(): bool
    {
        return in_array($this->role, ['manager', 'sales_manager'], true);
    }

    public function canManageB2bOrders(): bool
    {
        return $this->isAdmin() || ($this->isManager() && $this->can_manage_b2b_orders);
    }

    public function crmSignatureName(): string
    {
        $profileName = trim(implode(' ', array_filter([
            trim((string) $this->last_name),
            trim((string) $this->first_name),
        ])));

        return $profileName !== '' ? $profileName : trim((string) $this->name);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function managedCommercialDocuments(): HasMany
    {
        return $this->hasMany(CommercialDocument::class, 'manager_id');
    }

    public function managedOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'manager_id');
    }

    public function b2bOrders(): HasMany
    {
        return $this->hasMany(B2bOrder::class, 'created_by');
    }

    public function managedB2bOrders(): HasMany
    {
        return $this->hasMany(B2bOrder::class, 'assigned_manager_id');
    }

    public function assignedMailThreads(): HasMany
    {
        return $this->hasMany(CrmMailThread::class, 'assigned_user_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function supplierProfile(): HasOne
    {
        return $this->hasOne(SupplierProfile::class);
    }

    public function suppliers(): BelongsToMany
    {
        return $this->belongsToMany(Supplier::class)->withTimestamps();
    }

    public function installerProfile(): HasOne
    {
        return $this->hasOne(InstallerProfile::class);
    }

    public function b2bClient(): HasOne
    {
        return $this->hasOne(B2bClient::class);
    }

    public function b2bMembership(): HasOne
    {
        return $this->hasOne(B2bClientMember::class)
            ->where('is_active', true);
    }

    public function activeB2bClient(array $with = []): ?B2bClient
    {
        $owned = $this->b2bClient()->where('status', 'approved')->with($with)->first();
        if ($owned) {
            return $owned;
        }

        return B2bClient::query()
            ->where('status', 'approved')
            ->whereHas('members', fn (Builder $query): Builder => $query
                ->where('user_id', $this->id)
                ->where('is_active', true))
            ->with($with)
            ->first();
    }

    public function b2bSavedCarts(): HasMany
    {
        return $this->hasMany(B2bSavedCart::class);
    }

    public function b2bSpecifications(): HasMany
    {
        return $this->hasMany(B2bSpecification::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'supplier_id');
    }

    public function installRequests(): HasMany
    {
        return $this->hasMany(InstallRequest::class, 'client_id');
    }

    public function assignedInstalls(): HasMany
    {
        return $this->hasMany(InstallRequest::class, 'installer_id');
    }

    public function messageThreads(): HasMany
    {
        return $this->hasMany(MessageThread::class, 'client_id');
    }

    public function scopeByRole($query, string $role)
    {
        return $query->where('role', $role);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeCrmStaff(Builder $query): Builder
    {
        return $query
            ->where('is_crm_user', true)
            ->where('is_active', true)
            ->whereIn('role', ['admin', 'manager', 'sales_manager']);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
