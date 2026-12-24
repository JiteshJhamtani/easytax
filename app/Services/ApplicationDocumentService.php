<?php

namespace App\Services;

use App\Models\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ApplicationDocumentService
{
    public function handleUploads(
        Application $application,
        Request $request,
        string $serviceSlug
    ): void {

        $schema = config("service_forms.$serviceSlug.documents");

        if (! $schema) {
            return;
        }

        foreach ($schema as $document) {
            $fieldName = $document['name'];
            $file = $request->file("documents.$fieldName") ?? $request->attributes->get('draft_uploads', [])[$fieldName] ?? null;

            if ($file) {
                // Handle case where a single field might allow multiple files
                $filesToUpload = is_array($file) ? $file : [$file];

                foreach ($filesToUpload as $f) {
                    $application
                        ->addMedia($f)
                        ->preservingOriginal()
                        ->usingFileName((string) Str::uuid().'.'.strtolower($f->getClientOriginalExtension()))
                        ->withCustomProperties([
                            'field_name' => $fieldName,
                            'label' => $document['label'],
                        ])
                        // Save it to a bucket named after the field (e.g., 'partner_pan_1')
                        // And explicitly force it to the 'private' security disk!
                        ->toMediaCollection($fieldName, 'private');
                }

                activity('application')
                    ->performedOn($application)
                    ->log("Uploaded document: {$document['label']}");
            }
        }
    }
}
