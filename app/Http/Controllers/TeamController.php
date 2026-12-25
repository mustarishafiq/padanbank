<?php

namespace App\Http\Controllers;

use App\Actions\Team;
use App\Jobs\RefreshSuggestionsJob;
use App\Models\Company;
use App\Models\User;
use App\Support\Money;
use App\Support\Role;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class TeamController extends Controller
{
    private const PASSWORD_MESSAGES = ['password.*' => 'The password needs at least 10 characters.', 'password.confirmed' => 'The two passwords are not the same.'];

    public function __construct(private readonly Team $team) {}

    public function index(): Response
    {
        $users = $this->members()->with('membership')->orderBy('name')->get()->sortByDesc('active')->values();

        return Inertia::render('Team', [
            'users' => $users->map(fn (User $u) => [...$u->only('id', 'name', 'email', 'active'), 'role' => $u->role->value, 'waiting' => $u->must_change_password]),
            'roles' => array_map(fn (Role $r) => ['key' => $r->value, 'label' => $r->label()], Role::cases()),
            'approvers' => $users->filter(fn (User $u) => $u->active && $u->role->canApprove())->count(),
            'limit_sen' => Company::approvalLimit(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:60', 'email' => 'required|email|max:200',
            'role' => ['required', Rule::enum(Role::class)], 'password' => ['required', 'string', 'max:72', Password::min(10)],
        ], [
            'name.*' => 'Enter a name of up to 60 characters.', 'email.*' => 'Enter a valid email address.',
            'role.*' => 'Choose a role.', ...self::PASSWORD_MESSAGES,
        ]);
        if ($this->members()->where('email', $data['email'])->exists()) {
            throw ValidationException::withMessages(['email' => 'This person is already in this company.']);
        }
        $user = $this->team->add($data['name'], $data['email'], Role::from($data['role']), $data['password'], $request->user());

        return back()->with('notice', $user->wasRecentlyCreated
            ? "{$user->name} was added. They must change the temporary password when they first sign in."
            : "{$user->name} already has an account, so their password stays the same. This company is now in their list.");
    }

    public function update(Request $request, int $user): RedirectResponse
    {
        $user = $this->members()->findOrFail($user);
        $data = $request->validate(['role' => ['required', Rule::enum(Role::class)], 'active' => 'required|boolean'], ['role.*' => 'Choose a role.']);
        $this->team->change($user, Role::from($data['role']), $request->boolean('active'), $request->user());

        return back()->with('notice', "{$user->name}'s account was updated.");
    }

    public function resetPassword(Request $request, int $user): RedirectResponse
    {
        $user = $this->members()->findOrFail($user);
        $data = $request->validate(['password' => ['required', 'string', 'max:72', Password::min(10)]], self::PASSWORD_MESSAGES);
        $this->team->resetPassword($user, $data['password'], $request->user());

        return back()->with('notice', "{$user->name}'s password was reset.");
    }

    public function limit(Request $request): RedirectResponse
    {
        $data = $request->validate(['limit' => 'required|string|max:20'], ['limit.*' => 'Enter an amount, for example 5,000.00.']);
        try {
            $sen = Money::parse($data['limit']);
        } catch (InvalidArgumentException) {
            $sen = 0;
        }
        if ($sen < 1) {
            throw ValidationException::withMessages(['limit' => 'Enter an amount above zero, for example 5,000.00.']);
        }
        $this->team->setLimit($sen, $request->user());
        RefreshSuggestionsJob::dispatch(); // split payments are judged by the limit

        return back()->with('notice', 'Payments of '.Money::format($sen).' or more now need two people.');
    }

    /** Only people in the current company. Anyone else's id answers 404. */
    private function members(): Builder
    {
        return User::whereHas('memberships', fn ($m) => $m->where('company_id', Tenant::id()));
    }

    public function editPassword(Request $request): Response
    {
        return Inertia::render('Password', ['forced' => $request->user()->must_change_password]);
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['current' => 'required|current_password', 'password' => ['required', 'string', 'max:72', 'confirmed', 'different:current', Password::min(10)]],
            ['current.*' => 'Your current password is not right.', 'password.different' => 'Choose a password that differs from the current one.', ...self::PASSWORD_MESSAGES],
        );
        $request->user()->update(['password' => $data['password'], 'must_change_password' => false]);
        $request->session()->regenerate();

        return redirect('/')->with('notice', 'Password changed.');
    }
}
