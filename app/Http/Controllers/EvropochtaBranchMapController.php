<?php

namespace App\Http\Controllers;

use App\Services\Shipping\EvropochtaCheckout;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Branch points for the map picker: coordinates, address and opening hours. */
class EvropochtaBranchMapController extends Controller
{
    public function __invoke(EvropochtaCheckout $checkout): JsonResponse
    {
        try {
            $branches = $checkout->destinations(['store_id_start' => config('services.evropochta.checkout_origin')]);
        } catch (RuntimeException) {
            return response()->json(['message' => 'Список отделений временно недоступен.'], 503);
        }

        $points = [];
        foreach ($branches as $id => $branch) {
            if (! isset($branch['lat'], $branch['lng'])) {
                continue;
            }
            $points[] = [
                'id' => (string) $id,
                'label' => $branch['label'],
                'lat' => $branch['lat'],
                'lng' => $branch['lng'],
                'hours' => $branch['hours'] ?? '',
                'schedule' => (object) ($branch['schedule'] ?? []),
                'heavy' => (bool) ($branch['heavy'] ?? false),
            ];
        }

        return response()->json(['points' => $points])->setPublic()->setMaxAge(3600);
    }
}
