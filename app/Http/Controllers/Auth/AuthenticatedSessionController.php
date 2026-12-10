<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        if (! $request->user()->is_active) {
            auth()->logout();

            return back()->with('error', 'Your account has been deactivated. Please contact administrator.');
        }

        $user = $request->user();
        $role = strtoupper($user->role);

        $intendedPath = (string) parse_url((string) session('url.intended', ''), PHP_URL_PATH);
        if (! $user->isAdmin() && str_starts_with($intendedPath, '/admin')) {
            session()->forget('url.intended');
        }

        // 1. Admins go to the main dashboard
        if ($user->isAdmin()) {
            return redirect()->intended(route('admin.dashboard', absolute: false));
        }
        // 2. Marketers go strictly to their Leads page
        elseif ($role === 'MARKETER') {
            return redirect()->intended(route('marketer.dashboard', absolute: false));
        } elseif ($role === 'TEAM') {
            return redirect()->intended(route('team.dashboard', absolute: false));
        } elseif ($role === 'AGENT_CREATOR') {
            session()->forget('url.intended');

            return redirect()->route('agent-creator.dashboard');
        }

        // 3. Agents go to the agent dashboard
        return redirect()->intended(route('agent.dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }

    public function crossServerLogin(Request $request)
    {
        if (! $request->has('token')) {
            return redirect()->route('login')->with('error', 'No authentication token provided.');
        }

        $secret = config('services.cross_server.secret');

        if (empty($secret)) {
            return redirect()->route('login')->with('error', 'Cross-server login is not configured.');
        }

        try {
            $encrypter = new Encrypter($secret, config('app.cipher'));
            $decrypted = $encrypter->decryptString($request->token);
            $payload = json_decode($decrypted, true);

            if (now()->timestamp > $payload['expires_at']) {
                return redirect()->route('login')->with('error', 'Login link expired for security. Please try again.');
            }

            $user = User::where('email', $payload['email'])
                ->whereIn('role', ['SUPER_ADMIN', 'ADMIN'])
                ->where('is_active', true)
                ->first();

            if (! $user) {
                return redirect()->route('login')->with('error', 'Admin account not found or is inactive on this server.');
            }

            Auth::login($user);
            $request->session()->regenerate();

            return redirect()->route('admin.dashboard')->with('success', 'Successfully switched portals!');

        } catch (\Exception $e) {
            return redirect()->route('login')->with('error', 'Invalid security token.');
        }
    }
}
