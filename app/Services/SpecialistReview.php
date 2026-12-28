<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Models\Application;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SpecialistReview
{
    /** @return array<string,array<string,mixed>> */
    public static function definitions(): array
    {
        return array_filter(config('service_previews'), fn (array $row): bool => $row['review']);
    }

    /** @return array<int,string> */
    public static function enabled(): array
    {
        if (! Schema::hasTable('specialist_reviews')) {
            return [];
        }

        return DB::table('service_rate_cards')->whereIn('slug', array_keys(self::definitions()))
            ->whereNotNull('service_id')->whereNull('published')->pluck('slug', 'service_id')->all();
    }

    /** @param array<string,mixed> $card */
    public static function open(Application $case, array $card): void
    {
        DB::table('specialist_reviews')->insert([
            'application_id' => $case->id, 'owner_id' => $case->sub_agent_id ?? $case->agent_id,
            'status' => 'requested', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('application_rate_snapshots')->insert([
            'application_id' => $case->id, 'created_at' => now(),
            'quote' => json_encode(['slug' => $card['slug'], 'schema' => $card['schema'], 'review' => true], JSON_THROW_ON_ERROR),
        ]);
    }

    /** @param array<string,mixed> $input */
    public function decide(Application $application, User $actor, array $input): void
    {
        DB::transaction(function () use ($application, $actor, $input): void {
            $case = Application::lockForUpdate()->findOrFail($application->id);
            $query = DB::table('specialist_reviews')->where('application_id', $case->id);
            $review = $query->lockForUpdate()->firstOrFail();
            abort_unless($actor->isAdmin() || in_array($actor->id, [$review->owner_id, $review->next_agent_id], true), 403);
            $owner = User::findOrFail($review->owner_id);
            $parents = $owner->isSubAgent() ? AgentLineageService::getAncestorIds($owner) : [];
            $action = $input['action'];
            $admin = in_array(strtoupper($actor->role), ['ADMIN', 'SUPER_ADMIN'], true);
            $expired = $review->expires_at && now()->gte($review->expires_at);
            $offer = json_decode($review->offer ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            abort_unless($case->status === ApplicationStatus::DRAFT && $case->payment_status === PaymentStatus::PENDING
                && ! $case->payment_reference && $review->status !== 'accepted'
                && $review->revision === (int) $input['revision'], 409);
            abort_if($owner->isSubAgent() ? end($parents) !== $case->agent_id || $owner->parent_id !== $case->agent_id : $case->agent_id !== $owner->id, 409);
            if ($action === 'offer') {
                abort_unless($admin, 403);
                abort_unless($review->status === 'requested' || $expired, 409);
                $fee = $this->paise($input['fee']);
                $commission = $this->paise($input['commission']);
                if ($fee - $commission < 100) {
                    throw ValidationException::withMessages(['commission' => 'Keep a minimum professional payment of ₹1.']);
                }
                $offer = [
                    'reason' => $input['scope'], 'charge_label' => $input['charges'],
                    'government' => $this->paise($input['government']), 'portal_tax' => $this->paise($input['portal_tax']),
                    'base' => $fee, 'base_commission' => $commission, 'minimum' => $fee - $commission,
                    'fee' => $fee, 'commission' => $commission, 'margins' => [], 'margin' => 0,
                    'parent_id' => $case->sub_agent_id ? $case->agent_id : null,
                    'parents' => $parents, 'approved_by' => $actor->id, 'approved_at' => now()->toIso8601String(),
                    'key' => 'specialist', 'version' => $review->revision + 1,
                ];
                $next = $parents[0] ?? null;
                $expires = now()->addDays((int) $input['valid_days']);
            } elseif ($action === 'decline') {
                abort_unless($admin || $actor->id === $owner->id || $actor->id === $review->next_agent_id, 403);
                $case->update(['status' => ApplicationStatus::CANCELLED]);
                $query->update(['status' => 'declined', 'next_agent_id' => null, 'revision' => $review->revision + 1, 'updated_at' => now()]);

                return;
            } else {
                abort_if($expired || ($offer['parents'] ?? null) !== $parents, 409);
                if ($action === 'accept') {
                    abort_unless($actor->id === $owner->id, 403);
                    abort_unless($review->status === 'offered' && $offer['payable'] === (int) $input['payable'], 409);
                    $this->accept($case, $offer);
                    $query->update(['status' => 'accepted', 'revision' => $review->revision + 1, 'updated_at' => now()]);

                    return;
                }
                abort_unless($review->status === 'team' && $actor->id === $review->next_agent_id, 403);
                $index = array_search($actor->id, $parents, true);
                abort_if($index === false, 409);
                $fee = $this->paise($input['fee']);
                $commission = $this->paise($input['commission']);
                $margin = $fee - $commission - ($offer['fee'] - $offer['commission']);
                if ($margin < 0) {
                    throw ValidationException::withMessages(['fee' => 'Your member’s net fee must cover your cost.']);
                }
                if ($margin > 0) {
                    $offer['margins'][] = ['agent_id' => $actor->id, 'tier_level' => count($parents) - $index, 'paise' => $margin];
                }
                $offer['margin'] += $margin;
                $offer['fee'] = $fee;
                $offer['commission'] = $commission;
                $next = $parents[$index + 1] ?? null;
                $expires = $review->expires_at;
            }
            $offer['total'] = $offer['fee'] + $offer['government'] + $offer['portal_tax'];
            $offer['payable'] = $offer['total'] - $offer['commission'];
            $query->update(['status' => $next ? 'team' : 'offered', 'next_agent_id' => $next, 'expires_at' => $expires,
                'offer' => json_encode($offer, JSON_THROW_ON_ERROR), 'revision' => $review->revision + 1, 'updated_at' => now()]);
        });
    }

    private function paise(string|float|int $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /** @param array<string,mixed> $offer */
    private function accept(Application $case, array $offer): void
    {
        $case->update([
            'amount' => $offer['base'] / 100, 'commission_amount' => $offer['base_commission'] / 100,
            'company_minimum_amount' => $offer['minimum'] / 100, 'expected_amount_paise' => $offer['payable'],
            'sub_agent_amount' => $case->sub_agent_id ? $offer['fee'] / 100 : null,
            'sub_agent_commission' => $case->sub_agent_id ? $offer['commission'] / 100 : null,
            'parent_margin' => $offer['margin'] / 100, 'parent_margin_status' => $offer['margin'] ? 'PENDING' : 'NONE',
        ]);
        $snapshot = app(ServiceRateCard::class)->snapshot($case->id);
        DB::table('application_rate_snapshots')->where('application_id', $case->id)->update([
            'quote' => json_encode($snapshot + $offer + ['accepted_at' => now()->toIso8601String()], JSON_THROW_ON_ERROR),
        ]);
    }
}
