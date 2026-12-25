<?php

namespace App\Http\Controllers;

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
        return Inertia::render('Login', ['demo' => app()->isLocal()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate(
            ['email' => 'required|email', 'password' => 'required|string'],
            ['email.*' => 'Masukkan alamat email yang sah.', 'password.*' => 'Masukkan kata laluan.'],
        );

        if (! Auth::attempt($credentials)) {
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
