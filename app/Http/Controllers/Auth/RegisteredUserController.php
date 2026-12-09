<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterAgentRequest;
use App\Services\AgentRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function __construct(
        private readonly AgentRegistrationService $registrationService
    ) {}

    public function create(): View
    {
        return view('auth.register');
    }

    public function store(RegisterAgentRequest $request): RedirectResponse
    {
        $this->registrationService->submitRequest($request->validated());

        return redirect()
            ->route('login')
            ->with('status', 'Registration submitted! Once the admin approves your request, your login password will be sent to your email.');
    }
}
