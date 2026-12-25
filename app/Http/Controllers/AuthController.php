<?php

namespace App\Http\Controllers;

use App\Models\Lab;
use App\Models\LabSession;
use App\Models\User;
use App\Support\LocalUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(Request $request): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect('/users/youraccount/personaldetails');
        }

        return view('auth.login', [
            'returnUrl' => LocalUrl::path($request->query('returnurl'), ''),
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email', ''))),
        ]);

        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials)) {
            return back()
                ->withInput($request->only('email', 'returnurl'))
                ->withErrors(['email' => __('academy.auth.invalid_credentials')]);
        }

        $request->session()->regenerate();
        $userId = (int) Auth::id();
        $sessionLocale = (string) $request->session()->get('locale', '');
        if (in_array($sessionLocale, ['en', 'id'], true)) {
            Cache::forget("secdevlab_pending_locale:{$userId}");
            Cache::forever("secdevlab_user_locale:{$userId}", $sessionLocale);
            LabSession::where('user_id', $userId)
                ->get()
                ->each(static fn (LabSession $s) => $s->setUiLocale($sessionLocale, false));
        }

        return $this->redirectAfterLogin($request);
    }

    public function showRegister(Request $request): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect('/users/youraccount/personaldetails');
        }

        return view('auth.register', [
            'returnUrl' => LocalUrl::path($request->query('returnurl'), ''),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email', ''))),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:191', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
        ]);
        // Public registration is strictly locked to standard learner role
        $user->role = User::ROLE_USER;
        $user->save();

        Auth::login($user);
        $request->session()->regenerate();
        $sessionLocale = (string) $request->session()->get('locale', '');
        if (in_array($sessionLocale, ['en', 'id'], true)) {
            Cache::forget("secdevlab_pending_locale:{$user->id}");
            Cache::forever("secdevlab_user_locale:{$user->id}", $sessionLocale);
        }

        return $this->redirectAfterLogin($request);
    }

    public function logout(Request $request): RedirectResponse
    {
        $savedLocale = (string) $request->session()->get('locale', $request->cookie('secdevlab_locale', ''));

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if (in_array($savedLocale, ['en', 'id'], true)) {
            $request->session()->put('locale', $savedLocale);
        }
        $request->session()->save();

        return redirect('/users');
    }

    public function account(): View
    {
        /** @var User $user */
        $user = Auth::user();
        $solvedSessions = $user->labSessions()
            ->with('lab')
            ->where('solved', true)
            ->orderByDesc('solved_at')
            ->get();

        return view('auth.account', [
            'user' => $user,
            'summary' => $user->progressSummary(),
            'solvedSessions' => $solvedSessions,
            'totalLabs' => Lab::count(),
        ]);
    }

    private function redirectAfterLogin(Request $request): RedirectResponse
    {
        $target = LocalUrl::path($request->input('returnurl'), '');
        if (Auth::user()->needsOnboarding()) {
            return redirect('/onboarding'.(in_array($target, ['', '/onboarding'], true) ? '' : '?returnurl='.urlencode($target)));
        }

        return redirect($target ?: '/web-security/dashboard');
    }
}
