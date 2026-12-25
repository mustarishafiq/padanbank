<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SessionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Login', ['demo' => app()->isLocal() ? User::whereIn('email', ['aina@contoh.test', 'badrul@contoh.test', 'citra@contoh.test'])->with('memberships')->orderBy('id')->get()
            ->map(fn (User $u) => [...$u->only('name', 'email'), 'role' => $u->memberships->sortBy('id')->first()?->role->label()]) : []]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate(
            ['email' => 'required|email', 'password' => 'required|string'],
            ['email.*' => 'Masukkan alamat email yang sah.', 'password.*' => 'Masukkan kata laluan.'],
        );

        if (! Auth::attempt([...$credentials, fn ($q) => $q->whereHas('memberships', fn ($m) => $m->where('active', true))])) {
            throw ValidationException::withMessages(['email' => 'Email atau kata laluan tak sepadan.']);
        }
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/masuk');
    }
}
