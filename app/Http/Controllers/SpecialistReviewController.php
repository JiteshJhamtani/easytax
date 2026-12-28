<?php

namespace App\Http\Controllers;

use App\Http\Requests\SpecialistOfferRequest;
use App\Models\Application;
use App\Services\SpecialistReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SpecialistReviewController extends Controller
{
    public function index(Request $request): View
    {
        $admin = $request->routeIs('admin.*');
        abort_unless($admin ? in_array(strtoupper($request->user()->role), ['ADMIN', 'SUPER_ADMIN'], true) : $request->user()->isAgent(), 403);
        $reviews = DB::table('specialist_reviews as r')->join('applications as a', 'a.id', '=', 'r.application_id')
            ->whereNull('a.deleted_at')->where('a.status', 'DRAFT')->whereNotIn('r.status', ['declined', 'accepted'])
            ->when(! $admin, fn ($query) => $query->where(fn ($own) => $own->where('r.owner_id', $request->user()->id)
                ->orWhere('r.next_agent_id', $request->user()->id)))
            ->select('r.*')->orderByDesc('r.updated_at')->orderByDesc('r.application_id')->paginate(15);
        $cases = Application::with('service')->findMany($reviews->pluck('application_id'))->keyBy('id');
        foreach ($reviews as $review) {
            $review->offer = json_decode($review->offer ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $review->expired = $review->expires_at && now()->gte($review->expires_at);
        }

        return view('components.form.specialist-reviews', compact('reviews', 'cases', 'admin'));
    }

    public function update(SpecialistOfferRequest $request, Application $application, SpecialistReview $reviews): RedirectResponse
    {
        $reviews->decide($application, $request->user(), $request->validated());
        if ($request->input('action') === 'accept') {
            return to_route('agent.applications.show', $application)->with('success', 'Quote accepted. Use Pay Now to complete the application.');
        }

        return back()->with('success', 'Review updated.');
    }
}
