<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PreviewPriceRequest;
use App\Http\Requests\Admin\SaveServiceRatesRequest;
use App\Services\ServicePreview;
use App\Services\ServiceRateCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ServicePreviewController extends Controller
{
    public function show(ServicePreview $preview, ServiceRateCard $cards, string $slug): View
    {
        $editor = $cards->editor($slug);
        $definition = $cards->withRates($preview->definition($slug), $editor['rates']);

        return view('admin.services.preview', [
            'catalogue' => collect(config('service_previews'))->sortBy('name')->groupBy('group', preserveKeys: true),
            'slug' => $slug,
            'service' => $definition,
            'editor' => $editor,
            'canEdit' => in_array(strtoupper(auth()->user()->role), ['ADMIN', 'SUPER_ADMIN'], true),
            'previousRates' => (string) old('revision') === (string) $editor['revision'] ? old('rates', []) : [],
            'schema' => $preview->schema($slug),
            'initial' => $preview->resolve($definition, []),
        ]);
    }

    public function estimate(PreviewPriceRequest $request, ServicePreview $preview, ServiceRateCard $cards, string $slug): JsonResponse
    {
        $definition = $cards->withRates($preview->definition($slug), $cards->editor($slug)['rates']);

        return response()->json($preview->resolve($definition, $request->validated('answers', [])));
    }

    public function saveRates(SaveServiceRatesRequest $request, ServiceRateCard $cards, string $slug): RedirectResponse
    {
        $cards->save($slug, $request->user(), $request->validated());

        return to_route('admin.services.preview', $slug)->with('rates_message', match ($request->validated('operation')) {
            'publish' => 'Rates approved and published to the agent catalogue.',
            'withdraw' => 'Removed from the agent catalogue. Existing applications are unchanged.',
            'draft' => 'Draft saved. Published prices are unchanged.',
        });
    }
}
