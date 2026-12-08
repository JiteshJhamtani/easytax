<?php

namespace App\Services;

use App\Mail\AgentApprovalRequestMail;
use App\Mail\AgentApprovedMail;
use App\Mail\AgentRejectedMail;
use App\Models\AgentRequest;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class AgentRegistrationService
{
    /**
     * Create a pending agent registration request and notify admins by email.
     *
     * @param  array{name: string, email: string, password: string}  $data
     */
    public function submitRequest(array $data): AgentRequest
    {
        $plainToken = Str::random(64);
        $expiresAt = now()->addDays(7);

        $agentRequest = AgentRequest::create([
            'name' => $data['name'],
            'email' => Str::lower($data['email']),
            'password' => Hash::make($data['password']),
            'status' => AgentRequest::STATUS_PENDING,
            'token_hash' => hash('sha256', $plainToken),
            'token_expires_at' => $expiresAt,
        ]);

        $reviewUrl = URL::temporarySignedRoute(
            'admin.agent-requests.review',
            $expiresAt,
            [
                'agentRequest' => $agentRequest->id,
                'token' => $plainToken,
            ]
        );

        $recipients = $this->resolveAdminRecipients();

        foreach ($recipients as $recipientEmail) {
            try {
                Mail::to($recipientEmail)->send(new AgentApprovalRequestMail($agentRequest, $reviewUrl));
            } catch (Throwable $e) {
                Log::error("Failed sending agent approval email to {$recipientEmail} for request #{$agentRequest->id}: ".$e->getMessage());
            }
        }

        return $agentRequest;
    }

    /**
     * Approve a pending agent request, create the active agent user, and email the agent.
     */
    public function approve(AgentRequest $agentRequest, User $reviewer): User
    {
        $agent = DB::transaction(function () use ($agentRequest, $reviewer): User {
            $locked = AgentRequest::whereKey($agentRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isPending()) {
                throw new InvalidArgumentException('This registration request has already been processed.');
            }

            if (User::where('email', $locked->email)->exists()) {
                throw new InvalidArgumentException('A user account with this email address already exists.');
            }

            $agent = User::forceCreate([
                'agent_code' => AgentCodeService::generate(),
                'name' => $locked->name,
                'email' => $locked->email,
                'password' => $locked->password,
                'role' => 'agent',
                'is_active' => true,
                'email_verified_at' => now(),
            ]);

            $locked->update([
                'status' => AgentRequest::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'approved_user_id' => $agent->id,
                'token_hash' => null,
                'token_expires_at' => null,
            ]);

            return $agent;
        });

        try {
            Mail::to($agent->email)->send(new AgentApprovedMail($agent));
        } catch (Throwable $e) {
            Log::error("Failed sending agent approval confirmation email to {$agent->email} for user #{$agent->id}: ".$e->getMessage());
        }

        return $agent;
    }

    /**
     * Reject a pending agent request and optionally notify the applicant.
     */
    public function reject(AgentRequest $agentRequest, User $reviewer, ?string $reason = null): AgentRequest
    {
        $updated = DB::transaction(function () use ($agentRequest, $reviewer, $reason): AgentRequest {
            $locked = AgentRequest::whereKey($agentRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isPending()) {
                throw new InvalidArgumentException('This registration request has already been processed.');
            }

            $locked->update([
                'status' => AgentRequest::STATUS_REJECTED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'rejection_reason' => $reason ? trim($reason) : null,
                'token_hash' => null,
                'token_expires_at' => null,
            ]);

            return $locked->fresh();
        });

        try {
            Mail::to($updated->email)->send(new AgentRejectedMail($updated));
        } catch (Throwable $e) {
            Log::error("Failed sending agent rejection email to {$updated->email} for request #{$updated->id}: ".$e->getMessage());
        }

        return $updated;
    }

    public function hasValidReviewToken(AgentRequest $agentRequest, ?string $plainToken): bool
    {
        if (empty($plainToken) || empty($agentRequest->token_hash)) {
            return false;
        }

        if ($agentRequest->token_expires_at && $agentRequest->token_expires_at->isPast()) {
            return false;
        }

        return hash_equals($agentRequest->token_hash, hash('sha256', $plainToken));
    }

    /**
     * Resolve email addresses that should receive agent approval notifications.
     *
     * @return array<int, string>
     */
    public function resolveAdminRecipients(): array
    {
        $adminEmails = User::query()
            ->where('is_active', true)
            ->whereIn(DB::raw('UPPER(role)'), ['ADMIN', 'SUPER_ADMIN'])
            ->pluck('email')
            ->filter(fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL))
            ->map(fn ($email) => Str::lower(trim($email)))
            ->all();

        $configuredEmail = Setting::get('agent_approval_admin_email');
        if (is_string($configuredEmail) && filter_var(trim($configuredEmail), FILTER_VALIDATE_EMAIL)) {
            $adminEmails[] = Str::lower(trim($configuredEmail));
        }

        $recipients = array_values(array_unique($adminEmails));

        if (empty($recipients)) {
            $fallback = config('mail.from.address');
            if (is_string($fallback) && filter_var($fallback, FILTER_VALIDATE_EMAIL) && $fallback !== 'hello@example.com') {
                $recipients[] = Str::lower(trim($fallback));
            }
        }

        return $recipients;
    }
}
