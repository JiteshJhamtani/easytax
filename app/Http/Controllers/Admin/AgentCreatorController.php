<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AgentRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AgentCreatorController extends Controller implements HasMiddleware
{
    public function __construct(
        private readonly AgentRegistrationService $registrationService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(function ($request, $next) {
                $user = auth()->user();
                if (! $user || ! $user->isAdmin() || strtoupper((string) $user->role) === 'SUB-ADMIN') {
                    abort(403, 'Only main Administrators are authorized to manage Agent Creators.');
                }

                return $next($request);
            }),
        ];
    }

    public function index(): View
    {
        $creators = User::query()
            ->where(DB::raw('UPPER(role)'), 'AGENT_CREATOR')
            ->withCount('createdAgents')
            ->latest('id')
            ->paginate(20);

        $defaultTestEmail = (string) config('mail.from.address');

        return view('admin.agent_creators.index', compact('creators', 'defaultTestEmail'));
    }

    public function create(): View
    {
        return view('admin.agent_creators.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
        ]);

        User::forceCreate([
            'name' => trim($data['name']),
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => 'AGENT_CREATOR',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        return redirect()
            ->route('admin.agent-creators.index')
            ->with('success', 'Agent Creator account created successfully.');
    }

    public function edit(User $agentCreator): View
    {
        abort_unless($agentCreator->isAgentCreator(), 404);

        return view('admin.agent_creators.edit', ['creator' => $agentCreator]);
    }

    public function update(Request $request, User $agentCreator): RedirectResponse
    {
        abort_unless($agentCreator->isAgentCreator(), 404);

        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$agentCreator->id],
            'password' => ['nullable', 'string', 'min:6'],
        ]);

        $agentCreator->name = trim($data['name']);
        $agentCreator->email = $data['email'];

        if (! empty($data['password'])) {
            $agentCreator->password = $data['password'];
        }

        $agentCreator->save();

        return redirect()
            ->route('admin.agent-creators.index')
            ->with('success', 'Agent Creator updated successfully.');
    }

    public function toggleStatus(User $agentCreator): RedirectResponse
    {
        abort_unless($agentCreator->isAgentCreator(), 404);

        $agentCreator->is_active = ! $agentCreator->is_active;
        $agentCreator->save();

        return back()->with('success', 'Agent Creator status updated.');
    }

    public function destroy(User $agentCreator): RedirectResponse
    {
        abort_unless($agentCreator->isAgentCreator(), 404);

        $agentCreator->delete();

        return back()->with('success', 'Agent Creator removed.');
    }

    public function testEmail(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'test_email' => ['required', 'email', 'max:255'],
        ]);

        $error = $this->registrationService->sendTestEmail($validated['test_email']);

        if ($error !== null) {
            return redirect()
                ->route('admin.agent-creators.index')
                ->with('error', "SMTP Test Failed for {$validated['test_email']}: {$error}");
        }

        return redirect()
            ->route('admin.agent-creators.index')
            ->with('success', "Test email sent successfully to {$validated['test_email']}!");
    }
}
