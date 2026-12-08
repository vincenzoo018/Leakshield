<?php

namespace App\Http\Controllers\LeakShield;

use App\Contracts\AuditTrailServiceInterface;
use App\Contracts\UserServiceInterface;
use App\Models\Department;
use App\Models\LeakShield\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Rules\PhilippineMobileNumber;
use App\Services\LeakShield\AuditLogger;
use App\Services\LeakShield\DemoAccounts;
use App\Support\EmailAddress;
use App\Support\PhilippineMobile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administrator: LeakShield's user accounts and roles. Accounts are TrackNGo accounts (the same sign-in); here the
 * Administrator creates Data Protection Officer and Security Analyst accounts, switches them between those two roles,
 * resets their passwords and activates / deactivates them. Every change goes to both audit trails.
 */
class UserController extends LeakShieldController
{
    public function __construct(
        protected UserServiceInterface $users,
        protected AuditTrailServiceInterface $trail,
        protected AuditLogger $audit,
    ) {}

    /** @return string[] the roles managed here */
    private function leakShieldRoles(): array
    {
        return [config('leakshield.roles.dpo'), config('leakshield.roles.analyst')];
    }

    public function index(): Response
    {
        $roles = [...$this->leakShieldRoles(), config('leakshield.roles.admin')];
        $people = User::with(['role', 'department'])->whereHas('role', fn ($q) => $q->whereIn('role_name', $roles))
            ->orderBy('first_name')->get();
        $demo = DemoAccounts::status();
        $lastSeen = AuditLog::whereIn('user_id', $people->pluck('id'))->selectRaw('user_id, MAX(created_at) as last_at')->groupBy('user_id')->pluck('last_at', 'user_id');

        return Inertia::render('leakshield/users/Index', [
            'users' => $people->map(fn (User $u) => [
                'id'             => $u->id,
                'name'           => $u->name,
                'email'          => $u->email,
                'role'           => $u->role?->role_name,
                'department'     => $u->department?->department_name,
                'is_active'      => (bool) $u->is_active,
                'demo_password'  => (bool) ($demo[$u->id] ?? false),
                'manageable'     => in_array($u->role?->role_name, $this->leakShieldRoles(), true),
                'last_activity'  => isset($lastSeen[$u->id]) ? \Illuminate\Support\Carbon::parse($lastSeen[$u->id])->toIso8601String() : null,
            ])->values(),
            'roles'       => Role::whereIn('role_name', $this->leakShieldRoles())->orderBy('role_id')->get(['role_id', 'role_name'])
                ->map(fn ($r) => ['value' => (string) $r->role_id, 'label' => $r->role_name])->values(),
            'departments' => Department::where('is_active', true)->orderBy('department_name')->get(['department_id', 'department_name'])
                ->map(fn ($d) => ['value' => (string) $d->department_id, 'label' => $d->department_name])->values(),
            'permissions' => config('leakshield.permissions'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge([
            'mobile_number' => PhilippineMobile::normalizeInput($request->input('mobile_number')),
            'email'         => EmailAddress::normalizeInput($request->input('email')),
        ]);
        $data = $request->validate([
            'first_name'    => 'required|string|max:60',
            'last_name'     => 'required|string|max:60',
            'email'         => 'required|string|' . EmailAddress::RULE . '|max:100|unique:users,email',
            'mobile_number' => PhilippineMobileNumber::forAccount(null),
            'department_id' => 'required|exists:departments,department_id',
            'role_id'       => ['required', 'integer', fn ($attr, $value, $fail) => $this->isLeakShieldRole((int) $value) ?: $fail('Choose Data Protection Officer or Security Analyst.')],
            'password'      => ['required', 'confirmed', Password::defaults()],
        ], PhilippineMobileNumber::accountMessages());

        $user = $this->users->createUser($data + ['is_active' => true], $request->user(), $request->ip());
        $user->load('role');
        $this->audit->log('user_created', "{$user->role?->role_name} account created for {$user->name} ({$user->email})");

        return back()->with('success', "{$user->name} can now sign in as {$user->role?->role_name}.");
    }

    public function updateRole(Request $request, int $id): RedirectResponse
    {
        $user = $this->managed($id);
        $data = $request->validate([
            'role_id' => ['required', 'integer', fn ($attr, $value, $fail) => $this->isLeakShieldRole((int) $value) ?: $fail('Choose Data Protection Officer or Security Analyst.')],
        ]);
        $from = $user->role?->role_name;
        $this->users->overrideRole($user->id, ['role_id' => (int) $data['role_id']], $request->user(), $request->ip());
        $user->refresh()->load('role');
        $this->audit->log('user_role_changed', "{$user->name}: {$from} → {$user->role?->role_name}");

        return back()->with('success', "{$user->name} is now {$user->role?->role_name}.");
    }

    public function toggleActive(Request $request, int $id): RedirectResponse
    {
        $user = $this->managed($id);
        $user->update(['is_active' => !$user->is_active]);
        $state = $user->is_active ? 'activated' : 'deactivated';
        $this->trail->logUserAction('Update User', "Admin {$state} {$user->name} ({$user->email}) from LeakShield", $request->user(), $request->ip());
        $this->audit->log('user_status_changed', "{$user->name} ({$user->role?->role_name}) {$state}");

        return back()->with('success', "{$user->name} {$state}." . ($user->is_active ? '' : ' They are signed out on their next request.'));
    }

    public function resetPassword(Request $request, int $id): RedirectResponse
    {
        $user = $this->managed($id);
        $data = $request->validate(['password' => ['required', 'confirmed', Password::defaults()]]);
        $user->update(['password' => Hash::make($data['password'])]);
        $this->trail->logUserAction('Update User', "Admin reset the password of {$user->name} ({$user->email}) from LeakShield", $request->user(), $request->ip());
        $this->audit->log('password_changed', "Password of {$user->name} ({$user->role?->role_name}) reset by the Administrator");

        return back()->with('success', "New password set for {$user->name}.");
    }

    /** Only DPO and Security Analyst accounts are managed here (Administrator accounts: User Accounts) */
    private function managed(int $id): User
    {
        $user = User::with('role')->findOrFail($id);
        if (!in_array($user->role?->role_name, $this->leakShieldRoles(), true)) {
            throw ValidationException::withMessages(['user' => 'Only Data Protection Officer and Security Analyst accounts are managed in LeakShield.']);
        }

        return $user;
    }

    private function isLeakShieldRole(int $roleId): bool
    {
        return in_array(Role::whereKey($roleId)->value('role_name'), $this->leakShieldRoles(), true);
    }
}
