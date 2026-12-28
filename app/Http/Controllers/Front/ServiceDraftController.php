<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Http\Requests\UploadChunkRequest;
use App\Models\Service;
use App\Services\AgentFormDrafts;
use App\Services\ChunkedUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ServiceDraftController extends Controller
{
    public function upload(UploadChunkRequest $request, string $slug, AgentFormDrafts $drafts, ChunkedUpload $upload): JsonResponse
    {
        return response()->json($drafts->upload($request->user()->id, $slug, $request->validated(), $upload));
    }

    public function store(Request $request, string $slug, AgentFormDrafts $drafts): Response
    {
        $sections = config("service_forms.{$slug}.sections");
        abort_unless(is_array($sections) && ! in_array($slug, ['balance-sheet', 'project-report'], true)
            && ($request->attributes->has('rate_card') || Service::where('slug', $slug)->where('active', true)->exists()), 404);
        if (is_string($request->input('values'))) {
            $request->merge(['values' => json_decode($request->input('values'), true)]);
        }
        $data = $request->validate([
            'removed' => 'sometimes|array|max:100', 'removed.*' => 'string', 'documents' => 'sometimes|array',
            'draft_id' => 'required|uuid',
            'values' => 'present|array|max:400',
            'values.*' => 'nullable|string|max:5000',
        ]);

        $allowed = collect($sections)->pluck('fields')->collapse()
            ->reject(fn (array $field): bool => in_array($field['type'], ['file', 'password'], true)
                || str_contains(strtolower($field['name']), 'password'))
            ->pluck('name')->merge(['skip_history', 'primary_bank', 'call_agent_only', 'agent_notes', 'bank_account_type_2', 'bank_account_type_3', 'bank_account_type_4']);

        $values = collect($data['values'])->only($allowed)->all();
        abort_if(strlen(serialize($values)) > 30000, 422);
        $drafts->save($request->user()->id, $slug, $data['draft_id'], $values, $request->file('documents', []), $data['removed'] ?? []);

        return response()->noContent();
    }

    public function resume(Request $request, string $slug, AgentFormDrafts $drafts): RedirectResponse
    {
        $id = $request->validate(['draft_id' => 'required|uuid'])['draft_id'];
        $values = $drafts->read($request->user()->id, $slug, $id);

        return to_route('services.show', $slug)->withInput(['draft_id' => $id] + $values);
    }
}
