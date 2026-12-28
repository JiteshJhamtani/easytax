<?php

namespace App\Http\Requests;

use App\Models\Service;
use App\Services\ChunkedUpload;
use Illuminate\Foundation\Http\FormRequest;

class UploadChunkRequest extends FormRequest
{
    public function authorize(): bool
    {
        $slug = $this->route('slug');

        return ! in_array($slug, ['balance-sheet', 'project-report'], true)
            && ($this->attributes->has('rate_card') || Service::where('slug', $slug)->where('active', true)->exists());
    }

    public function rules(): array
    {
        $base = [
            'draft_id' => 'required|uuid',
            'correction' => 'sometimes|boolean',
            'field' => 'required|string|regex:/^[a-zA-Z0-9_]+$/D|max:100',
            'action' => 'required|in:remove,upload',
        ];
        if ($this->input('action') === 'remove') {
            return $base;
        }

        return $base + [
            'transfer' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'index' => 'required|integer|min:0|max:11',
            'count' => 'required|integer|min:1|max:12',
            'filename' => ['required', 'string', 'max:240', 'not_regex:~[\\\\/\x00-\x1f]~'],
            'size' => 'required|integer|min:1|max:5242880',
            'offset' => 'required|integer|min:0|max:5242879',
            'sha256' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'chunk' => 'required|file|max:'.ChunkedUpload::MAX_PART_KIB,
        ];
    }
}
