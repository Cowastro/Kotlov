<?php

namespace App\Http\Controllers;

use App\Models\PublicAiSelectionRun;
use App\Services\BoilerRoomKitBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BoilerRoomKitController extends Controller
{
    public function show(): View
    {
        return view('pages.boiler-room-kit', [
            'fuels' => BoilerRoomKitBuilder::FUELS,
            'hotWater' => BoilerRoomKitBuilder::HOT_WATER,
            'heating' => BoilerRoomKitBuilder::HEATING,
        ]);
    }

    public function build(Request $request, BoilerRoomKitBuilder $builder): JsonResponse
    {
        $data = $request->validate([
            'area' => ['required', 'integer', 'min:20', 'max:1500'],
            'floors' => ['required', 'integer', 'min:1', 'max:4'],
            'fuel' => ['required', Rule::in(array_keys(BoilerRoomKitBuilder::FUELS))],
            'hot_water' => ['required', Rule::in(array_keys(BoilerRoomKitBuilder::HOT_WATER))],
            'heating' => ['required', Rule::in(array_keys(BoilerRoomKitBuilder::HEATING))],
            'has_chimney' => ['nullable', 'boolean'],
            'page_url' => ['nullable', 'string', 'max:1500'],
        ], [
            'area.required' => 'Укажите площадь дома.',
            'area.min' => 'Площадь — от 20 м².',
            'area.max' => 'Для домов больше 1500 м² подбор делает инженер — оставьте заявку.',
        ]);
        $data['has_chimney'] = (bool) ($data['has_chimney'] ?? false);
        if ($data['fuel'] !== 'gas' && $data['hot_water'] === 'combi') {
            $data['hot_water'] = 'cylinder';
        }

        $kit = $builder->build($data);
        [$runId, $runToken] = $this->record($request, $data, $kit);

        return response()->json($kit + ['run_id' => $runId, 'run_token' => $runToken]);
    }

    /**
     * The kit is logged in the storefront selector journal, so «В корзину», «Перезвоните мне» and the admin
     * analytics work exactly as for the smart selector.
     *
     * @return array{0: ?int, 1: ?string}
     */
    private function record(Request $request, array $data, array $kit): array
    {
        $token = Str::random(48);
        $optimum = $kit['variants'][0] ?? null;
        try {
            $run = PublicAiSelectionRun::query()->create([
                'user_id' => $request->user()?->id,
                'session_hash' => hash('sha256', $token),
                'intent' => Str::limit($kit['intent'], 990, ''),
                'category' => $data['fuel'] === 'gas' ? 'gas_boiler' : 'boiler',
                'answers' => array_filter([
                    'kit' => $optimum ? Str::limit(collect($optimum['items'])->pluck('name')->implode(' + ').' = '.number_format((float) $optimum['equipment_total'], 2, '.', ' ').' BYN', 190, '') : null,
                ]),
                'result_product_ids' => collect($kit['variants'])->flatMap(fn (array $variant) => collect($variant['items'])->pluck('id'))->unique()->values()->all(),
                'result_count' => count($kit['variants']),
                'status' => $kit['variants'] === [] ? 'no_results' : 'completed',
                'current_step' => 'results',
                'recommended_at' => now(),
                'page_url' => $data['page_url'] ?? $request->headers->get('referer'),
            ]);

            return [$run->id, $token];
        } catch (\Throwable $exception) {
            Log::warning('Boiler room kit could not be stored', ['message' => $exception->getMessage()]);

            return [null, null];
        }
    }
}
