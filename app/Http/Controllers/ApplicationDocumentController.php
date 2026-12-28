<?php

namespace App\Http\Controllers;

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Models\Application;
use App\Models\User;
use App\Notifications\DocumentCorrection;
use App\Services\ClientIdentity;
use App\Services\DraftAttachments;
use App\Services\FormSchema;
use App\Services\ServiceRateCard;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

class ApplicationDocumentController extends Controller
{
    private function reviewer(User $user, Application $case): bool
    {
        return $user->isActive() && (in_array(strtoupper($user->role), ['ADMIN', 'SUPER_ADMIN'], true)
            || (strtoupper($user->role) === 'TEAM' && (int) $case->assigned_to === $user->id));
    }

    private function owner(User $user, Application $case): bool
    {
        return $user->isAgent() && $user->isActive()
            && (! $user->isSubAgent() || $user->parentAgent?->isActive())
            && (int) ($case->sub_agent_id ?? $case->agent_id) === $user->id;
    }

    public function update(Request $request, Application $application, int $media): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate(['operation' => 'required|in:verify,request,replace', 'reason' => 'required_if:operation,request|nullable|string|max:500']);
        DB::transaction(function () use ($user, $data, $request, $application, $media): void {
            $case = Application::lockForUpdate()->findOrFail($application->id);
            $replacement = $data['operation'] === 'replace';
            abort_unless($replacement ? $this->owner($user, $case) : $this->reviewer($user, $case), 403);
            $file = $case->media()->lockForUpdate()->findOrFail($media);
            abort_unless($file->getCustomProperty('field_name') === $file->collection_name && ! $file->getCustomProperty('superseded_by'), 404);
            abort_if($case->payment_status !== PaymentStatus::PAID || in_array($case->status, [ApplicationStatus::CANCELLED, ApplicationStatus::REJECTED], true), 409);
            if ($data['operation'] === 'verify') {
                abort_unless(in_array($file->collection_name, ClientIdentity::KEYS, true) && ! $file->getCustomProperty('correction'), 422);
                $file->setCustomProperty('verified_by', $user->id)->setCustomProperty('verified_at', now()->toIso8601String())->save();
            } else {
                abort_if($case->status === ApplicationStatus::COMPLETED, 409);
                if ($replacement) {
                    abort_unless($case->status === ApplicationStatus::DOCUMENTS_REQUIRED && $file->getCustomProperty('correction'), 409);
                    $this->replace($case, $file, $request);
                    $remaining = $case->media()->get()->first(fn (Media $item): bool => filled($item->getCustomProperty('correction')) && ! $item->getCustomProperty('superseded_by'));
                    $case->update(['status' => $remaining ? ApplicationStatus::DOCUMENTS_REQUIRED : ApplicationStatus::UNDER_REVIEW, 'pending_reason' => $remaining?->getCustomProperty('correction')]);
                    $recipient = $case->assigned_to ?: $file->getCustomProperty('requested_by');
                    $route = $case->assigned_to ? 'team.applications.show' : 'admin.applications.show';
                    $message = 'Replacement uploaded for application #'.$case->id;
                } else {
                    $file->forgetCustomProperty('verified_by');
                    $file->setCustomProperty('requested_by', $user->id)->setCustomProperty('correction', $data['reason'])->save();
                    $case->update(['status' => ApplicationStatus::DOCUMENTS_REQUIRED, 'pending_reason' => $data['reason']]);
                    $recipient = $case->sub_agent_id ?? $case->agent_id;
                    $route = 'agent.applications.show';
                    $message = 'Document correction requested for application #'.$case->id;
                }
                User::find($recipient)?->notify(new DocumentCorrection($case->id, $message, $route));
            }
            activity('application')->performedOn($case)->causedBy($user)->withProperties(['media_id' => $file->id])->log('Document '.$data['operation']);
        });

        return back()->with('success', 'Document updated.');
    }

    private function replace(Application $case, Media $file, Request $request): void
    {
        $documents = config("service_forms.{$case->service->slug}.documents");
        if (str_starts_with($case->service->slug, ServiceRateCard::PREFIX)) {
            $documents = app(ServiceRateCard::class)->snapshot($case->id)['schema']['documents'];
        }
        $definition = collect($documents)->firstWhere('name', $file->collection_name);
        abort_unless($definition, 422);
        if ($request->filled('replacement_revision')) {
            $data = $request->validate(['draft_id' => 'required|uuid', 'replacement_revision' => 'required|string|size:32']);
            $id = 'correction:'.$data['draft_id'];
            $attachments = app(DraftAttachments::class);
            $saved = $attachments->restore($request->user()->id, $case->service->slug, $id, [$file->collection_name => $data['replacement_revision']]);
            $upload = $saved[$file->collection_name];
            if (is_array($upload)) {
                abort_unless(count($upload) === 1, 422);
                $upload = $upload[0];
            }
            DB::afterCommit(fn () => $attachments->forget($request->user()->id, $case->service->slug, $id));
        }
        $formats = implode(',', $definition['mimes']);
        $upload = validator(['replacement' => $upload ?? $request->file('replacement')], ['replacement' => ['required', 'file', 'max:'.FormSchema::maxKilobytes($definition), 'extensions:'.$formats, 'mimes:'.$formats]])->validate()['replacement'];
        $new = $case->addMedia($upload)->usingFileName(Str::uuid().'.'.$upload->getClientOriginalExtension())
            ->withCustomProperties(['label' => $file->getCustomProperty('label'), 'field_name' => $file->collection_name, 'replaces' => $file->id])
            ->toMediaCollection($file->collection_name, 'private');
        $file->setCustomProperty('superseded_by', $new->id)->save();
    }

    public function export(Request $request, Application $application, string $format): Response
    {
        $user = $request->user();
        abort_unless($this->reviewer($user, $application) || $this->owner($user, $application), 403);
        $files = $application->media->filter(fn (Media $file): bool => $file->getCustomProperty('field_name') === $file->collection_name && ! $file->getCustomProperty('superseded_by'));
        $name = 'Application-'.$application->id;
        $pdf = Pdf::loadView('components.form.application-summary', ['application' => $application, 'files' => $files])->output();
        if ($format === 'pdf') {
            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"', 'Cache-Control' => 'private, no-store']);
        }
        $path = tempnam(sys_get_temp_dir(), 'agent-');
        try {
            $zip = new ZipArchive;
            abort_unless($zip->open($path, ZipArchive::OVERWRITE) === true, 500);
            $zip->addFromString($name.'.pdf', $pdf);
            foreach ($files as $file) {
                abort_unless(is_file($file->getPath()), 404);
                $entry = Str::slug($file->getCustomProperty('label') ?: $file->collection_name).'-'.$file->id.'.'.pathinfo($file->file_name, PATHINFO_EXTENSION);
                $zip->addFile($file->getPath(), $entry);
            }
            abort_unless($zip->close(), 500);

            return response()->download($path, $name.'.zip', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
        } catch (\Throwable $error) {
            @unlink($path);
            throw $error;
        }
    }
}
