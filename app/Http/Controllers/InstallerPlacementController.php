<?php

namespace App\Http\Controllers;

use App\Models\InstallerPlacement;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Counts what an installer placement on product cards brings: list impressions and profile visits. */
class InstallerPlacementController extends Controller
{
    /** The installer list was opened on a product card: one impression per listed placement. */
    public function impressions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'placements' => 'required|array|max:20',
            'placements.*' => 'integer',
            'product_id' => 'nullable|integer',
        ]);
        $productId = $this->productId($validated['product_id'] ?? null);

        InstallerPlacement::query()->live()->whereIn('id', $validated['placements'])->get()
            ->each(fn (InstallerPlacement $placement) => $placement->record(InstallerPlacement::EVENT_IMPRESSION, $productId));

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    /** «Профиль» on the card: counted, then the installer's public profile. */
    public function profile(Request $request, InstallerPlacement $placement): RedirectResponse
    {
        $profile = $placement->installerProfile;
        abort_unless($profile && $profile->is_published && $profile->status === 'active' && $profile->slug, 404);

        $placement->record(InstallerPlacement::EVENT_PROFILE, $this->productId($request->query('product')));

        return redirect()->route('installers.show', $profile->slug)->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function productId(mixed $id): ?int
    {
        $id = (int) $id;

        return $id > 0 && Product::query()->whereKey($id)->exists() ? $id : null;
    }
}
