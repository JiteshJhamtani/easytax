<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Services\ServiceCoupon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CouponController extends Controller
{
    public function validateCoupon(Request $request, ServiceCoupon $coupons): JsonResponse
    {
        $input = $request->validate(['code' => 'required|string|max:255', 'service_slug' => 'required|string|max:255']);
        $service = Service::where('slug', $input['service_slug'])->where('active', true)->firstOrFail();
        try {
            $coupon = $coupons->resolve($input['code'], $service, $request->user());
        } catch (ValidationException $exception) {
            return response()->json(['valid' => false, 'message' => $exception->getMessage()]);
        }

        return response()->json(['valid' => true, 'code' => $coupon->code, 'bonus' => $coupon->bonus_amount]);
    }
}
