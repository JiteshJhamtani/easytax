<?php

namespace App\Http\Middleware;

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Models\Application;
use App\Models\Service;
use App\Services\ServicePreview;
use App\Services\ServiceRateCard;
use App\Services\SpecialistReview;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveServiceRateCard
{
    public function __construct(private ServiceRateCard $cards) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('slug');
        if (! is_string($slug) || ! str_starts_with($slug, ServiceRateCard::PREFIX)) {
            return $next($request);
        }

        $key = substr($slug, strlen(ServiceRateCard::PREFIX));
        if ($request->routeIs('services.draft.upload') && $request->boolean('correction')) {
            $case = Application::where('status', ApplicationStatus::DOCUMENTS_REQUIRED)
                ->where('payment_status', PaymentStatus::PAID)
                ->findOrFail($request->integer('application'));
            abort_unless((int) ($case->sub_agent_id ?? $case->agent_id) === $request->user()->id, 403);
            $card = $this->cards->snapshot($case->id);
        } else {
            if (isset(SpecialistReview::definitions()[$key])) {
                $id = array_search($key, SpecialistReview::enabled(), true);
                abort_if(! $id || $request->routeIs('services.quote'), 404);
                $published = [$id => ['slug' => $key, 'review' => true, 'schema' => app(ServicePreview::class)->schema($key)]];
            } else {
                $published = $this->cards->published($key);
            }
            $card = reset($published);
            abort_unless($card, 404);
            $service = Service::whereKey(array_key_first($published))->where('slug', $slug)->where('active', false)->firstOrFail();
            $request->attributes->set('catalog_service', $service);
        }
        abort_unless($card['slug'] === $key, 404);
        $request->attributes->set('rate_card', $card);

        $original = config('service_forms');
        config(["service_forms.$slug" => $card['schema']]);
        try {
            return $next($request);
        } finally {
            config(['service_forms' => $original]);
        }
    }
}
