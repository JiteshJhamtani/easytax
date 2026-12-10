<?php

namespace App\Http\Controllers\AgentCreator;

use App\Http\Controllers\Controller;
use App\Http\Requests\AgentCreator\StoreAgentRequest;
use App\Models\User;
use App\Services\AgentRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AgentController extends Controller
{
    public function __construct(
        private readonly AgentRegistrationService $registrationService
    ) {}

    public function index(): View
    {
        $createdAgents = User::query()
            ->where('created_by', auth()->id())
            ->where(DB::raw('UPPER(role)'), 'AGENT')
            ->select(['id', 'name', 'email', 'mobile_number', 'whatsapp_no', 'agent_code', 'is_active', 'created_at'])
            ->latest('id')
            ->paginate(15);

        return view('agent_creator.dashboard', compact('createdAgents'));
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
}
