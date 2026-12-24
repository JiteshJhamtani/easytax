<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ItrLookupController extends Controller
{
    private const STATE_SLUGS = [
        'andhra pradesh' => 'andhra_pradesh',
        'arunachal pradesh' => 'arunachal_pradesh',
        'assam' => 'assam',
        'bihar' => 'bihar',
        'chhattisgarh' => 'chhattisgarh',
        'goa' => 'goa',
        'gujarat' => 'gujarat',
        'haryana' => 'haryana',
        'himachal pradesh' => 'himachal_pradesh',
        'jharkhand' => 'jharkhand',
        'karnataka' => 'karnataka',
        'kerala' => 'kerala',
        'madhya pradesh' => 'madhya_pradesh',
        'maharashtra' => 'maharashtra',
        'manipur' => 'manipur',
        'meghalaya' => 'meghalaya',
        'mizoram' => 'mizoram',
        'nagaland' => 'nagaland',
        'odisha' => 'odisha',
        'orissa' => 'odisha',
        'punjab' => 'punjab',
        'rajasthan' => 'rajasthan',
        'sikkim' => 'sikkim',
        'tamil nadu' => 'tamil_nadu',
        'telangana' => 'telangana',
        'tripura' => 'tripura',
        'uttar pradesh' => 'uttar_pradesh',
        'uttarakhand' => 'uttarakhand',
        'west bengal' => 'west_bengal',
        'delhi' => 'delhi',
        'new delhi' => 'delhi',
        'jammu and kashmir' => 'jammu_kashmir',
        'jammu & kashmir' => 'jammu_kashmir',
        'ladakh' => 'ladakh',
        'puducherry' => 'puducherry',
        'pondicherry' => 'puducherry',
        'chandigarh' => 'chandigarh',
        'andaman and nicobar islands' => 'andaman_nicobar',
        'dadra and nagar haveli and daman and diu' => 'dadra_nagar_haveli_daman_diu',
        'dadra and nagar haveli' => 'dadra_nagar_haveli_daman_diu',
        'daman and diu' => 'dadra_nagar_haveli_daman_diu',
        'lakshadweep' => 'lakshadweep',
    ];

    private function lookup(string $key, string $url, callable $parse): JsonResponse
    {
        $cached = Cache::get($key);
        if (! empty($cached['found'])) {
            return response()->json($cached);
        }

        try {
            $response = Http::withUserAgent('EasyTax/1.0 (India postal and bank code lookup)')->acceptJson()->connectTimeout(3)->timeout(5)
                ->retry(2, 250, static function (\Exception $exception): bool {
                    return $exception instanceof ConnectionException
                        || ($exception instanceof RequestException && $exception->response->serverError());
                }, throw: false)
                ->get($url);
            $payload = $response->json();
            $result = $response->ok() && is_array($payload) ? $parse($payload) : ['found' => false];
        } catch (ConnectionException) {
            $result = ['found' => false];
        }

        if ($result['found']) {
            Cache::put($key, $result, now()->addDay());
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function pincode(string $pincode): JsonResponse
    {
        if (! preg_match('/^[1-9][0-9]{5}$/', $pincode)) {
            return response()->json(['found' => false], 422);
        }

        return $this->lookup("itr_lookup_pincode_{$pincode}", "https://api.postalpincode.in/pincode/{$pincode}", static function (array $payload): array {
            $entry = $payload[0] ?? null;
            $office = is_array($entry) && ($entry['Status'] ?? '') === 'Success'
                ? ($entry['PostOffice'][0] ?? null)
                : null;

            if (! is_array($office)) {
                return ['found' => false];
            }

            $stateName = trim((string) ($office['State'] ?? ''));
            $cityName = trim((string) ($office['District'] ?? $office['Block'] ?? $office['Name'] ?? ''));

            return [
                'found' => $cityName !== '' || $stateName !== '',
                'city' => $cityName,
                'state' => $stateName,
                'state_slug' => self::STATE_SLUGS[strtolower($stateName)] ?? '',
                'country' => 'India',
            ];
        });
    }

    public function ifsc(string $ifsc): JsonResponse
    {
        $code = strtoupper(trim($ifsc));
        if (! preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $code)) {
            return response()->json(['found' => false], 422);
        }

        return $this->lookup("itr_lookup_ifsc_{$code}", "https://ifsc.razorpay.com/{$code}", static function (array $data): array {
            if (empty($data['BANK'])) {
                return ['found' => false];
            }

            $bank = trim((string) $data['BANK']);
            $branch = trim((string) ($data['BRANCH'] ?? ''));

            return [
                'found' => true,
                'bank_name' => $bank,
                'branch' => $branch,
                'display' => $branch !== '' ? "{$bank} ({$branch})" : $bank,
            ];
        });
    }
}
