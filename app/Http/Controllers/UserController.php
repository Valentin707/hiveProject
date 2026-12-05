<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\User;
use App\Services\RevokeUserSessionsAndTokens;
use App\Services\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class UserController extends Controller
{
    public function __construct(private readonly RevokeUserSessionsAndTokens $credentialRevoker) {}

    public function index(): View
    {
        $users = User::query()
            ->with('applications')
            ->orderByDesc('created_at')
            ->orderBy('name')
            ->get();
        $applications = Application::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $activeApplications = $applications->where('is_active', true)->values();

        return view('users.index', compact('users', 'applications', 'activeApplications'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'confirmed', Password::min(12)],
            'role' => ['required', 'string', Rule::in([User::ROLE_ADMIN, User::ROLE_OPERATOR])],
            'application_ids' => ['sometimes', 'array'],
            'application_ids.*' => ['string', Rule::exists('applications', 'id')->where('is_active', true)],
        ]);

        $user = User::query()->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);
        $user->forceFill(['role' => $validated['role']])->save();
        $user->applications()->sync($validated['application_ids'] ?? []);
        SecurityLogger::log('admin.user_created', "Created {$user->role} account {$user->name}.", 'warning', $request->user(), [
            'target_user_id' => $user->getKey(),
            'email' => $user->email,
            'role' => $user->role,
            'application_ids' => $validated['application_ids'] ?? [],
        ]);

        return to_route('users.index')->with('status', 'Operator account created.');
    }

    public function updateApplications(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->role === User::ROLE_OPERATOR, 403);

        $validated = $request->validate([
            'application_ids' => ['sometimes', 'array'],
            'application_ids.*' => ['string', 'exists:applications,id'],
        ]);

        $existingApplicationIds = $user->applications()->pluck('applications.id')->all();
        $applicationIds = array_values(array_unique($validated['application_ids'] ?? []));
        $clearanceWasRevoked = array_diff($existingApplicationIds, $applicationIds) !== [];

        $user->applications()->sync($applicationIds);

        if ($clearanceWasRevoked) {
            $this->credentialRevoker->revoke($user);
        }

        SecurityLogger::log('admin.clearance_updated', "Updated application clearance for {$user->name}.", 'warning', $request->user(), [
            'target_user_id' => $user->getKey(),
            'application_ids' => $applicationIds,
        ]);

        return to_route('users.index')->with('status', 'Operator node clearance updated.');
    }

    public function updateRole(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is($request->user()), 403);

        $previousRole = $user->role;
        $user->forceFill([
            'role' => $previousRole === User::ROLE_ADMIN ? User::ROLE_OPERATOR : User::ROLE_ADMIN,
        ])->save();
        $this->credentialRevoker->revoke($user);
        SecurityLogger::log('admin.role_updated', "Changed {$user->name}'s access role.", 'warning', $request->user(), [
            'target_user_id' => $user->getKey(),
            'previous_role' => $previousRole,
            'role' => $user->role,
        ]);

        return to_route('users.index')->with('status', 'User access role updated.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is($request->user()), 403);
        $deletedUser = [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
        ];

        $this->credentialRevoker->revoke($user);
        $user->delete();
        SecurityLogger::log('admin.user_deleted', "Deleted account {$deletedUser['name']}.", 'warning', $request->user(), [
            'target_user_id' => $deletedUser['id'],
            'email' => $deletedUser['email'],
            'role' => $deletedUser['role'],
        ]);

        return to_route('users.index')->with('status', 'User account and connected OAuth sessions removed.');
    }
}
