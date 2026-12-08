<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AgentRequest;
use App\Models\Setting;
use App\Services\AgentRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;
use InvalidArgumentException;

class AgentRequestController extends Controller implements HasMiddleware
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
                    abort(403, 'Only main Administrators are authorized to manage agent approval requests.');
                }

                return $next($request);
            }),
        ];
    }

    public function index(Request $request): View
    {
        $statusFilter = strtoupper((string) $request->query('status', AgentRequest::STATUS_PENDING));
        if (! in_array($statusFilter, [AgentRequest::STATUS_PENDING, AgentRequest::STATUS_APPROVED, AgentRequest::STATUS_REJECTED, 'ALL'], true)) {
            $statusFilter = AgentRequest::STATUS_PENDING;
        }

        $query = AgentRequest::query()
            ->with(['reviewer:id,name', 'approvedUser:id,name,agent_code'])
            ->latest('id');

        if ($statusFilter !== 'ALL') {
            $query->where('status', $statusFilter);
        }

        $requests = $query->paginate(20)->withQueryString();

        $counts = [
            'pending' => AgentRequest::where('status', AgentRequest::STATUS_PENDING)->count(),
            'approved' => AgentRequest::where('status', AgentRequest::STATUS_APPROVED)->count(),
            'rejected' => AgentRequest::where('status', AgentRequest::STATUS_REJECTED)->count(),
        ];

        $notificationRecipients = $this->registrationService->resolveAdminRecipients();
        $configuredApprovalEmail = Setting::get('agent_approval_admin_email', '');

        return view('admin.agent_requests.index', compact(
            'requests',
            'statusFilter',
            'counts',
            'notificationRecipients',
            'configuredApprovalEmail'
        ));
    }

    public function review(Request $request, AgentRequest $agentRequest): View
    {
        $agentRequest->loadMissing(['reviewer:id,name', 'approvedUser:id,name,agent_code']);

        if ($agentRequest->isPending()) {
            $token = (string) $request->query('token', '');
            if (! $this->registrationService->hasValidReviewToken($agentRequest, $token)) {
                abort(403, 'This approval link is invalid or has expired. Please review the request from the Agent Requests list.');
            }
        }

        return view('admin.agent_requests.review', compact('agentRequest'));
    }

    public function approve(AgentRequest $agentRequest): RedirectResponse
    {
        try {
            $agent = $this->registrationService->approve($agentRequest, auth()->user());
        } catch (InvalidArgumentException $e) {
            return redirect()
                ->route('admin.agent-requests.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.agent-requests.index')
            ->with('success', "Agent {$agent->name} ({$agent->agent_code}) approved and confirmation email sent to {$agent->email}.");
    }

    public function reject(Request $request, AgentRequest $agentRequest): RedirectResponse
    {
        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->registrationService->reject($agentRequest, auth()->user(), $validated['rejection_reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return redirect()
                ->route('admin.agent-requests.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.agent-requests.index')
            ->with('success', "Agent registration for {$agentRequest->email} has been rejected.");
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'agent_approval_admin_email' => ['nullable', 'email', 'max:255'],
        ]);

        Setting::set('agent_approval_admin_email', $validated['agent_approval_admin_email'] ?? '');

        return redirect()
            ->route('admin.agent-requests.index')
            ->with('success', 'Approval notification email setting updated.');
    }
}
