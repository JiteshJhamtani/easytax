<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Service;
use App\Models\User;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

class ServiceCoupon
{
    private function connection(): Connection
    {
        return config('database.connections.master_connection.database') === DB::connection()->getDatabaseName()
            ? DB::connection()
            : DB::connection('master_connection');
    }

    public function resolve(string $code, Service $service, User $user): stdClass
    {
        return $this->eligibleCoupon($this->connection(), $code, $service, $user, false);
    }

    /**
     * Hold the coupon row lock until the application and its documents are saved.
     * The coupon connection can be different from the application connection.
     *
     * @param  Closure(stdClass): Application  $save
     */
    public function saveWithCoupon(string $code, Service $service, User $user, Closure $save): Application
    {
        $db = $this->connection();

        return $db->transaction(function () use ($db, $code, $service, $user, $save): Application {
            $coupon = $this->eligibleCoupon($db, $code, $service, $user, true);
            $db->table('coupons')->where('id', $coupon->id)->increment('total_used');

            return $save($coupon);
        });
    }

    private function eligibleCoupon(Connection $db, string $code, Service $service, User $user, bool $lock): stdClass
    {
        $coupon = $db->table('coupons')->where('code', strtoupper(trim($code)))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $coupon || ! $coupon->is_active) {
            $this->reject('This promo code is invalid or disabled.');
        }
        if ($coupon->expires_at && now()->greaterThan($coupon->expires_at)) {
            $this->reject('This promo code has expired.');
        }
        $services = json_decode($coupon->target_services ?? '[]', true);
        if (($coupon->service_id && $coupon->service_id != $service->id) || ($services && ! in_array($service->id, $services))) {
            $this->reject('This promo code is not valid for the selected service.');
        }
        $agents = json_decode($coupon->target_agents ?? '[]', true);
        if ($agents || $coupon->agent_id) {
            $agentId = $db === DB::connection() ? $user->id : $db->table('users')->where('email', $user->email)->value('id');
            if (! $agentId || ($agents && ! in_array($agentId, $agents)) || ($coupon->agent_id && $coupon->agent_id != $agentId)) {
                $this->reject('This promo code is not assigned to your account.');
            }
        }
        if ($coupon->global_max_uses && $coupon->total_used >= $coupon->global_max_uses) {
            $this->reject('This promo code has reached its maximum usage limit.');
        }
        $uses = Application::where('coupon_id', $coupon->id)
            ->where('agent_id', $user->isSubAgent() ? $user->effectiveParentId() : $user->id)
            ->where('sub_agent_id', $user->isSubAgent() ? $user->id : null)
            ->whereNotIn('status', ['DRAFT', 'CANCELLED'])->count();
        if ($coupon->max_uses_per_agent && $uses >= $coupon->max_uses_per_agent) {
            $this->reject('You have already used this promo code the maximum allowed times.');
        }

        return $coupon;
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['applied_coupon' => $message]);
    }
}
