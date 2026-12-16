<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\Helper;
use App\Traits\HasUuid;
use App\Traits\SpatieActivityLogs;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Propaganistas\LaravelPhone\Casts\E164PhoneNumberCast;
use Spatie\Permission\Traits\HasRoles;

/**
 * Attributes that exist only as accessors, so static analysis can see them.
 *
 * @property-read string $name
 * @property-read string $gravatar
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Role> $roles
 * @property array{organization_name: string, slug: string, plan: string, signup_currency: string}|null $pending_signup
 * @property-read TenantMembership $pivot
 */
final class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;
    use HasRoles;
    use HasUuid;
    use Notifiable;
    use SpatieActivityLogs;
    // use BelongsToTenant;

    public const string STATUS_ACTIVE = 'active';

    public const string STATUS_INACTIVE = 'inactive';

    public const array STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_INACTIVE,
    ];

    /**
     * Single-use codes that stand in for the authenticator app, so losing a
     * phone is not the same as losing the account.
     */
    public const int RECOVERY_CODE_COUNT = 8;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $keyType = 'string';

    protected $attributes = ['security_version' => 0, 'pending_signup' => null];

    protected $fillable = [
        'uuid',
        'first_name',
        'last_name',
        'email',
        'password',
        'phone_no',
        'status',
        'last_login_at',
        'last_login_ip',
        'photo',
        'tenant_id',
        'two_factor_secret',
        'two_factor_confirmed_at',
        'two_factor_recovery_codes',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'security_version',
        'pending_signup',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'id' => 'string',
        'security_version' => 'integer',
        'pending_signup' => 'encrypted:array',
        'email_verified_at' => 'datetime',
        'last_login_at' => 'datetime',
        'phone_no' => E164PhoneNumberCast::class.':GH',
        'two_factor_confirmed_at' => 'datetime',
        // The secret itself is deliberately left as-is: it is already stored
        // plaintext for the accounts that enrolled before this, and encrypting
        // the column would lock every one of them out.
        'two_factor_recovery_codes' => 'encrypted:array',
    ];

    /** @var \Laravel\Sanctum\Contracts\HasAbilities|null */
    protected $accessToken = null;

    /**
     * The disk profile photos live on, matching Event::uploadDisk().
     *
     * Naming it here rather than at each call site is the point: the upload
     * helpers default to the local disk, and a deployed instance's filesystem
     * is rebuilt on every deploy, so a photo written there is gone by the next
     * one while users.photo still points at it.
     */
    public static function uploadDisk(): string
    {
        return config('app.env') === 'production' ? 's3' : 'public';
    }

    /**
     * Ids of users holding a role whose name contains the search text, for the
     * admin tables' search box.
     *
     * A whereHas('roles') cannot be used there: model_has_roles.model_id is a
     * string column and users.id an integer, and PostgreSQL refuses to compare
     * the two in a join.
     *
     * @return list<int>
     */
    public static function idsWithRoleNameLike(string $search): array
    {
        $roleIds = \Spatie\Permission\Models\Role::query()->where('name', 'ilike', "%{$search}%")->pluck('id');

        if ($roleIds->isEmpty()) {
            return [];
        }

        $user = new self;

        return DB::connection($user->getConnectionName())
            ->table((string) config('permission.table_names.model_has_roles'))
            ->where('model_type', $user->getMorphClass())
            ->whereIn('role_id', $roleIds)
            ->pluck('model_id')
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Issue a fresh set, replacing any that already exist.
     *
     * @return array<int, string> the plaintext codes, shown to the user once
     */
    public function generateTwoFactorRecoveryCodes(): array
    {
        $codes = collect(range(1, self::RECOVERY_CODE_COUNT))
            ->map(fn (): string => Str::random(10).'-'.Str::random(10))
            ->all();

        $this->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return $codes;
    }

    /**
     * Spend one code. Each works exactly once.
     */
    public function useTwoFactorRecoveryCode(string $code): bool
    {
        $codes = $this->two_factor_recovery_codes ?? [];

        $matched = null;
        foreach ($codes as $stored) {
            if (is_string($stored) && hash_equals($stored, $code)) {
                $matched = $stored;
                break;
            }
        }

        if ($matched === null) {
            return false;
        }

        $this->forceFill([
            'two_factor_recovery_codes' => array_values(
                array_filter($codes, fn (mixed $stored): bool => $stored !== $matched)
            ),
        ])->save();

        return true;
    }

    /** @return BelongsToMany<Tenant, $this, TenantMembership> */
    public function tenants(): BelongsToMany
    {
        return $this->allTenants()->wherePivot('status', 'active');
    }

    /** @return BelongsToMany<Tenant, $this, TenantMembership> */
    public function allTenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class)->using(TenantMembership::class)->withPivot(['status', 'accepted_at', 'suspended_at', 'revoked_at', 'changed_by'])->withTimestamps();
    }

    public function currentAccessToken(): ?\Laravel\Sanctum\Contracts\HasAbilities
    {
        return $this->accessToken;
    }

    public function displayName(): string
    {
        return $this->first_name.' '.$this->last_name;
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function lastLogin(): string
    {
        return $this->last_login_at ? Helper::getReadableDate($this->last_login_at) : '-';
    }

    public function isGlobalSuperAdmin(): bool
    {
        // Use the 'landlord' connection explicitly
        return DB::connection('landlord')->table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('model_has_roles.model_type', self::class)
            // Fix: The table uses 'model_id' and stores the INT ID of the user, not the UUID
            ->where('model_has_roles.model_id', (string) $this->id)
            ->where('roles.name', 'Superadmin')
            ->whereNull('model_has_roles.tenant_id')
            ->exists();
    }

    /**
     * Override getKey to return string for PostgreSQL polymorphic compatibility.
     * This ensures that when this model is used in model_has_roles/permissions (which use a string model_id),
     * PostgreSQL doesn't fail due to type mismatch.
     */
    public function getKey()
    {
        $key = parent::getKey();

        return is_null($key) ? $key : (string) $key;
    }

    public function getActivitylogOptions(): \Spatie\Activitylog\LogOptions
    {
        return \Spatie\Activitylog\LogOptions::defaults()
            ->useLogName('system')
            ->logOnly(['first_name', 'last_name', 'email', 'phone_no', 'status', 'photo'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** @return Attribute<string|null, string|null> */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => $value === null ? null : mb_strtolower(mb_trim($value)));
    }

    /**
     * Get the user's full name.
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn (): string => $this->first_name.' '.$this->last_name,
        );
    }

    /**
     * Get the user's avatar.
     */
    protected function gravatar(): Attribute
    {
        return Attribute::make(
            get: fn (): string => Helper::generateGravatar($this->email),
        );
    }
}
