<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enum\TenantStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenancy\TenantProvisioner;
use App\Support\TenantHandle;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class RegisteredUserController extends Controller
{
    public function __construct(private readonly TenantProvisioner $provisioner) {}

    /**
     * Display the registration view.
     */
    public function create(Request $request): Factory|View
    {
        return view('auth.register', ['signupChallenge' => app(\App\Services\Auth\SignupFormProtection::class)->issue($request)]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(\App\Http\Requests\Auth\RegisterAccountRequest $request): RedirectResponse
    {
        $user = \Illuminate\Support\Facades\DB::connection('landlord')->transaction(function () use ($request): User {
            $user = User::query()->create([
                'first_name' => $request->string('first_name')->toString(),
                'last_name' => $request->string('last_name')->toString(),
                'email' => $request->string('email')->toString(),
                'password' => Hash::make($request->string('password')->toString()),
                'status' => User::STATUS_ACTIVE,
            ]);
            $user->forceFill(['pending_signup' => $request->safe()->only(['organization_name', 'slug', 'plan']) + [
                'signup_currency' => app(\App\Services\Pricing\VisitorCurrency::class)->forVisitor($request),
            ]])->save();

            return $user;
        });
        $request->session()->forget('signup_form_nonce');
        Auth::login($user);
        $request->session()->regenerate();
        $retryAfter = app(\App\Services\Auth\SignupVerificationEmails::class)->send($user);

        return redirect()->route('verification.notice')->with('verification_retry_after', $retryAfter);
    }

    public function complete(Request $request): Factory|View|RedirectResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }
        if (! $request->user()->pending_signup) {
            return redirect()->route('workspaces.index');
        }
        if ($request->isMethod('get')) {
            return view('auth.complete-signup');
        }

        return \Illuminate\Support\Facades\DB::connection('landlord')->transaction(function () use ($request): RedirectResponse {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->hasVerifiedEmail() && $user->status === User::STATUS_ACTIVE, 403);
            if (! $user->pending_signup) {
                return redirect()->route('workspaces.index');
            }
            $input = new Request($user->pending_signup + ['email' => $user->email]);
            $response = $this->provision($input, $user);
            $user->forceFill(['pending_signup' => null])->save();

            return $response;
        });
    }

    private function provision(Request $request, User $user): RedirectResponse
    {
        /** @var Package $package */
        $package = Package::where('slug', $request->input('plan'))->firstOrFail();

        // Enterprise is priced per organisation by us, never bought at signup:
        // the organisation starts on Free until we agree a price.
        if ($package->isNegotiated()) {
            $package = Package::query()->where('is_free', true)->orderBy('sort_order')->firstOrFail();
        }

        \Illuminate\Support\Facades\Validator::make($request->all(), ['slug' => TenantHandle::rules()])->validate();

        // Create tenant (organization)
        $tenant = Tenant::query()->create([
            'name' => $request->string('organization_name')->toString(),
            'slug' => $request->string('slug')->toString(),
            'email' => $request->string('email')->toString(),
            'status' => TenantStatusEnum::DEACTIVATED,
            'isolation_mode' => 'shared',
            'db_driver' => 'pgsql',
            // The free plan is granted here because nothing downstream will grant
            // it: a free signup never reaches the payment callback that assigns a
            // package on the paid path.
            'package_id' => $package->isFree() ? $package->id : null,
            // Settled in USD when the visitor signs up from outside Ghana, and kept
            // so; a Ghana visitor's region stays open until evidence of Ghana exists.
            'pricing_region' => $request->input('signup_currency') === 'USD' ? \App\Services\Pricing\GhanaEligibility::REGION_INTERNATIONAL : null,
        ]);

        // Provision tenant database and run migrations
        $this->provisioner->provision($tenant);

        \Illuminate\Support\Facades\DB::connection('landlord')->transaction(function () use ($tenant, &$user): void {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($user->status, [null, User::STATUS_ACTIVE], true), 403);
            $role = \App\Models\Role::query()->where('name', 'Org Superadmin')->whereNull('tenant_id')->firstOrFail();
            $user->forceFill(['tenant_id' => $tenant->id])->save();
            $user->allTenants()->attach($tenant->id, ['accepted_at' => now()]);
            app(\App\Services\Tenancy\OrganisationMemberships::class)->inTenant($lockedTenant, [$user], fn () => $user->assignRole($role));
            $lockedTenant->forceFill(['status' => TenantStatusEnum::ACTIVE])->save();
            $tenant->setRawAttributes($lockedTenant->getAttributes(), true);
        });
        \Illuminate\Support\Facades\DB::connection('landlord')->afterCommit(function () use ($user, $tenant): void {
            event(new Registered($user));
            app(\App\Services\Platform\SignupAlerts::class)->signedUp($tenant);
        });

        // Login and set active tenant in session
        Auth::login($user);

        session(['active_tenant_id' => $tenant->id]);

        if ($package->isFree()) {
            return redirect()->route('tenant.onboarding.wizard', ['subdomain' => $tenant->slug]);
        }

        return redirect()->route('billing.confirm', [
            'plan' => $package->slug,
            'interval' => 'month',
        ]);
    }
}
