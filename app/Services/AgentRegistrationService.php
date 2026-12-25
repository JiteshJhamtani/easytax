<?php

namespace App\Services;

use App\Mail\AgentApprovalRequestMail;
use App\Mail\AgentApprovedMail;
use App\Mail\AgentPasswordUpdatedMail;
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
     * Directly create an active agent account (by an Agent Creator), generate or set a password, and email credentials.
     *
     * @param  array{name: string, email: string, password?: string|null, mobile_number?: string|null, whatsapp_no?: string|null, address?: string|null}  $data
     * @return array{agent: User, mail_error: string|null}
     */
    public function createDirectAgent(array $data, User $creator): array
    {
        $plainPassword = ! empty($data['password'])
            ? $data['password']
            : Str::password(10, letters: true, numbers: true, symbols: false);

        $agent = DB::transaction(function () use ($data, $creator, $plainPassword): User {
            return User::forceCreate([
                'agent_code' => AgentCodeService::generate(),
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
                'mobile_number' => $data['mobile_number'] ?? null,
                'whatsapp_no' => $data['whatsapp_no'] ?? null,
                'address' => $data['address'] ?? null,
                'password' => Hash::make($plainPassword),
                'role' => 'agent',
                'is_active' => true,
                'created_by' => $creator->id,
                'email_verified_at' => now(),
            ]);
        });

        $mailError = null;
        try {
            Mail::to($agent->email)->send(new AgentApprovedMail($agent, $plainPassword));
        } catch (Throwable $e) {
            $mailError = $e->getMessage();
            Log::error("Failed sending agent credentials email to {$agent->email} for user #{$agent->id}: ".$mailError);
        }

        return [
            'agent' => $agent,
            'mail_error' => $mailError,
        ];
    }

    /**
     * Update an existing agent's password (matched by exact email or agent_code) and email the updated credentials.
     *
     * @return array{agent: User, mail_error: string|null}
     */
    public function updateAgentPassword(string $identifier, string $newPassword): array
    {
        $trimmed = trim($identifier);
        $lower = Str::lower($trimmed);
        $upper = Str::upper($trimmed);

        $agent = User::query()
            ->where(DB::raw('UPPER(role)'), 'AGENT')
            ->where(function ($query) use ($lower, $upper): void {
                $query->where(DB::raw('LOWER(email)'), $lower)
                    ->orWhere(DB::raw('UPPER(agent_code)'), $upper);
            })
            ->first();

        if (! $agent) {
            throw new InvalidArgumentException('No agent account found matching that Email or Agent User ID.');
        }

        $agent->password = Hash::make($newPassword);
        $agent->save();

        $mailError = null;
        try {
            Mail::to($agent->email)->send(new AgentPasswordUpdatedMail($agent, $newPassword));
        } catch (Throwable $e) {
            $mailError = $e->getMessage();
            Log::error("Failed sending updated password email to {$agent->email} for user #{$agent->id}: ".$mailError);
        }

        return [
            'agent' => $agent,
            'mail_error' => $mailError,
        ];
    }

    /**
     * Create a pending agent registration request and notify admins by email.
     *
     * @param  array{name: string, email: string, mobile_number?: string|null}  $data
     */
    public function submitRequest(array $data): AgentRequest
    {
        $plainToken = Str::random(64);
        $expiresAt = now()->addDays(7);

        $agentRequest = AgentRequest::create([
            'name' => $data['name'],
            'email' => Str::lower($data['email']),
            'mobile_number' => $data['mobile_number'] ?? null,
            'password' => null,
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
     * Approve a pending agent request, generate a password, create the active agent user, and email credentials.
     *
     * @return array{agent: User, mail_error: string|null}
     */
    public function approve(AgentRequest $agentRequest, User $reviewer): array
    {
        $plainPassword = Str::password(10, letters: true, numbers: true, symbols: false);

        $agent = DB::transaction(function () use ($agentRequest, $reviewer, $plainPassword): User {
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
                'mobile_number' => $locked->mobile_number,
                'password' => Hash::make($plainPassword),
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

        $mailError = null;
        try {
            Mail::to($agent->email)->send(new AgentApprovedMail($agent, $plainPassword));
        } catch (Throwable $e) {
            $mailError = $e->getMessage();
            Log::error("Failed sending agent credentials email to {$agent->email} for user #{$agent->id}: ".$mailError);
        }

        return [
            'agent' => $agent,
            'mail_error' => $mailError,
        ];
    }

    /**
     * Reject a pending agent request and optionally notify the applicant.
     *
     * @return array{request: AgentRequest, mail_error: string|null}
     */
    public function reject(AgentRequest $agentRequest, User $reviewer, ?string $reason = null): array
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

        $mailError = null;
        try {
            Mail::to($updated->email)->send(new AgentRejectedMail($updated));
        } catch (Throwable $e) {
            $mailError = $e->getMessage();
            Log::error("Failed sending agent rejection email to {$updated->email} for request #{$updated->id}: ".$mailError);
        }

        return [
            'request' => $updated,
            'mail_error' => $mailError,
        ];
    }

    /**
     * Send a test email to verify SMTP delivery and return an error message if it fails.
     */
    public function sendTestEmail(string $recipientEmail): ?string
    {
        try {
            Mail::raw(
                'This is a test email from EasyTax Agent Portal to confirm your SMTP settings are working.',
                function ($message) use ($recipientEmail): void {
                    $message->to($recipientEmail)
                        ->subject('EasyTax SMTP Test Email');
                }
            );

            return null;
        } catch (Throwable $e) {
            Log::error("SMTP test email failed for {$recipientEmail}: ".$e->getMessage());

            return $e->getMessage();
        }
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
        $recipients = [];

        $configuredEmail = Setting::get('agent_approval_admin_email');
        if (is_string($configuredEmail) && filter_var(trim($configuredEmail), FILTER_VALIDATE_EMAIL)) {
            $recipients[] = Str::lower(trim($configuredEmail));
        }

        $fromAddress = config('mail.from.address');
        if (is_string($fromAddress) && filter_var($fromAddress, FILTER_VALIDATE_EMAIL) && $fromAddress !== 'hello@example.com') {
            $recipients[] = Str::lower(trim($fromAddress));
        }

        $adminEmails = User::query()
            ->where('is_active', true)
            ->whereIn(DB::raw('UPPER(role)'), ['ADMIN', 'SUPER_ADMIN'])
            ->pluck('email')
            ->filter(fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL))
            ->map(fn ($email) => Str::lower(trim($email)))
            ->all();

        return array_values(array_unique(array_merge($recipients, $adminEmails)));
    }
}
