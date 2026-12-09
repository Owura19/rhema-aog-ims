<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Payroll\PayrollPermissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function index()
    {
        // Staff only: any role other than Member, or no role yet (so an admin can fix it).
        // Member-only logins (app/portal) are managed from each member's profile.
        $users = User::with('roles')
            ->where(fn ($q) => $q->whereDoesntHave('roles')
                ->orWhereHas('roles', fn ($r) => $r->where('name', '!=', 'Member')))
            ->orderBy('name')
            ->paginate(20);

        return view('users.index', compact('users'));
    }

    public function create()
    {
        $roles = Role::orderBy('name')->get();
        return view('users.create', compact('roles'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|max:255|unique:users,email',
            'phone'    => 'nullable|string|max:20',
            'role'     => ['required', Rule::exists('roles', 'name'), $this->notAPayrollRole()],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user = User::create([
            'name'      => $validated['name'],
            'email'     => $validated['email'],
            'phone'     => $validated['phone'] ?? null,
            'password'  => $validated['password'], // hashed by the model cast
            'is_active' => true,
        ]);

        $user->assignRole($validated['role']);

        return redirect()->route('users.index')
            ->with('success', "Staff account for {$user->name} created successfully.");
    }

    public function edit(User $user)
    {
        $roles = Role::orderBy('name')->get();
        return view('users.edit', compact('user', 'roles'));
    }

    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            // Accounts that sign in with a phone (app activation) may have no email.
            'email'    => ['nullable', Rule::requiredIf($user->login_phone === null), 'email', 'max:255',
                           Rule::unique('users', 'email')->ignore($user->id)],
            'phone'    => 'nullable|string|max:20',
            'role'     => ['required', Rule::exists('roles', 'name'), $this->notAPayrollRole()],
            'password' => ['nullable', 'confirmed', Password::min(8)],
        ]);

        $user->name  = $validated['name'];
        $user->email = $validated['email'] ?? null;
        $user->phone = $validated['phone'] ?? null;

        // Only update password if a new one was entered
        if (!empty($validated['password'])) {
            $user->password = $validated['password']; // hashed by the model cast
        }

        $user->save();

        // Sync to a single role (matches how the dashboards read one role)
        $user->syncRoles([$validated['role']]);

        return redirect()->route('users.index')
            ->with('success', "{$user->name}'s account updated successfully.");
    }

    public function toggleActive(User $user)
    {
        // Guard: an admin cannot deactivate their own account
        if ($user->id === auth()->id()) {
            return redirect()->route('users.index')
                ->with('error', "You cannot deactivate your own account.");
        }

        $user->is_active = !$user->is_active;
        $user->save();

        $state = $user->is_active ? 'activated' : 'deactivated';

        return redirect()->route('users.index')
            ->with('success', "{$user->name}'s account has been {$state}.");
    }

    public function destroy(User $user)
    {
        // Guard: an admin cannot delete their own account
        if ($user->id === auth()->id()) {
            return redirect()->route('users.index')
                ->with('error', "You cannot delete your own account.");
        }

        $name = $user->name;
        $user->delete();

        return redirect()->route('users.index')
            ->with('success', "{$name}'s account has been deleted.");
    }

    /**
     * Payroll is Super Admin only. This screen only ever picks a role (never single permissions), and it
     * refuses any other role that holds a payroll permission, so those can't be handed out by accident.
     * Only `php artisan payroll:grant {email}` gives them to someone who is not a Super Admin.
     */
    private function notAPayrollRole(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if ($value === 'Super Admin') {
                return;
            }

            $role = Role::where('name', $value)->first();
            if ($role && $role->permissions()->whereIn('name', PayrollPermissions::ALL)->exists()) {
                $fail('That role carries payroll permissions and cannot be assigned here.');
            }
        };
    }
}
