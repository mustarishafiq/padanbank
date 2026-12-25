<?php

namespace App\Http\Controllers;

use App\Actions\Team;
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
    private const PASSWORD_MESSAGES = ['password.*' => 'Kata laluan mesti sekurang-kurangnya 10 aksara.', 'password.confirmed' => 'Dua kata laluan itu tak sama.'];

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
            'name.*' => 'Masukkan nama, tak lebih 60 aksara.', 'email.*' => 'Masukkan alamat email yang sah.',
            'role.*' => 'Pilih satu peranan.', ...self::PASSWORD_MESSAGES,
        ]);
        if ($this->members()->where('email', $data['email'])->exists()) {
            throw ValidationException::withMessages(['email' => 'Orang ini dah ada dalam syarikat ini.']);
        }
        $user = $this->team->add($data['name'], $data['email'], Role::from($data['role']), $data['password'], $request->user());

        return back()->with('notice', $user->wasRecentlyCreated
            ? "{$user->name} ditambah. Kata laluan sementara perlu ditukar semasa log masuk pertama."
            : "{$user->name} dah ada akaun, jadi kata laluan sedia ada kekal. Syarikat ini kini ada dalam senarainya.");
    }

    public function update(Request $request, int $user): RedirectResponse
    {
        $user = $this->members()->findOrFail($user);
        $data = $request->validate(['role' => ['required', Rule::enum(Role::class)], 'active' => 'required|boolean'], ['role.*' => 'Pilih satu peranan.']);
        $this->team->change($user, Role::from($data['role']), $request->boolean('active'), $request->user());

        return back()->with('notice', "Akaun {$user->name} dikemas kini.");
    }

    public function resetPassword(Request $request, int $user): RedirectResponse
    {
        $user = $this->members()->findOrFail($user);
        $data = $request->validate(['password' => ['required', 'string', 'max:72', Password::min(10)]], self::PASSWORD_MESSAGES);
        $this->team->resetPassword($user, $data['password'], $request->user());

        return back()->with('notice', "Kata laluan {$user->name} diset semula.");
    }

    public function limit(Request $request): RedirectResponse
    {
        $data = $request->validate(['limit' => 'required|string|max:20'], ['limit.*' => 'Masukkan jumlah, contohnya 5,000.00.']);
        try {
            $sen = Money::parse($data['limit']);
        } catch (InvalidArgumentException) {
            $sen = 0;
        }
        if ($sen < 1) {
            throw ValidationException::withMessages(['limit' => 'Masukkan jumlah melebihi sifar, contohnya 5,000.00.']);
        }
        $this->team->setLimit($sen, $request->user());

        return back()->with('notice', 'Bayaran '.Money::format($sen).' ke atas kini perlu dua orang.');
    }

    /** Hanya orang dalam syarikat semasa. Id orang lain dijawab 404. */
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
            ['current.*' => 'Kata laluan semasa tak betul.', 'password.different' => 'Pilih kata laluan yang lain daripada yang sekarang.', ...self::PASSWORD_MESSAGES],
        );
        $request->user()->update(['password' => $data['password'], 'must_change_password' => false]);
        $request->session()->regenerate();

        return redirect('/')->with('notice', 'Kata laluan ditukar.');
    }
}
