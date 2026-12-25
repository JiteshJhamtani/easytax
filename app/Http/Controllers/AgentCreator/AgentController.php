<?php

namespace App\Http\Controllers\AgentCreator;

use App\Http\Controllers\Controller;
use App\Http\Requests\AgentCreator\StoreAgentRequest;
use App\Http\Requests\AgentCreator\UpdateAgentPasswordRequest;
use App\Services\AgentRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

class AgentController extends Controller
{
    public function __construct(
        private readonly AgentRegistrationService $registrationService
    ) {}

    public function index(): View
    {
        return view('agent_creator.dashboard');
    }

    public function store(StoreAgentRequest $request): RedirectResponse
    {
        $result = $this->registrationService->createDirectAgent($request->validated(), auth()->user());
        $agent = $result['agent'];

        if ($result['mail_error'] !== null) {
            return redirect()
                ->route('agent-creator.dashboard')
                ->with('warning', "Agent {$agent->name} ({$agent->agent_code}) was created, but sending the credentials email to {$agent->email} failed: {$result['mail_error']}");
        }

        return redirect()
            ->route('agent-creator.dashboard')
            ->with('success', "Agent {$agent->name} ({$agent->agent_code}) created! Login credentials have been emailed to {$agent->email}.");
    }

    public function updatePassword(UpdateAgentPasswordRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $result = $this->registrationService->updateAgentPassword(
                $validated['identifier'],
                $validated['new_password']
            );
        } catch (InvalidArgumentException $e) {
            return redirect()
                ->route('agent-creator.dashboard')
                ->withErrors(['identifier' => $e->getMessage()])
                ->withInput($request->only('identifier'));
        }

        $agent = $result['agent'];

        if ($result['mail_error'] !== null) {
            return redirect()
                ->route('agent-creator.dashboard')
                ->with('warning', "Password updated for agent {$agent->agent_code}, but sending the email failed: {$result['mail_error']}");
        }

        return redirect()
            ->route('agent-creator.dashboard')
            ->with('success', "Password updated for agent {$agent->agent_code}. Updated login credentials have been emailed to the agent.");
    }
}
