<?php

namespace App\Services;

use App\Models\Application;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class ClientIdentity
{
    public const KEYS = ['pan', 'aadhaar', 'pan_card', 'aadhaar_card', 'passport_photo'];

    public function matches(Application $application, User $agent, array $values): bool
    {
        $data = $application->form_data;

        return empty($data['_skip_history']) && (int) ($application->sub_agent_id ?? $application->agent_id) === $agent->id
            && is_string($values['pan_number'] ?? null) && is_string($values['mobile'] ?? null)
            && preg_match('/^[A-Z]{5}\d{4}[A-Z]$/iD', $values['pan_number'])
            && preg_match('/^\d{10}$/D', $values['mobile'])
            && strtoupper($values['pan_number']) === strtoupper($data['pan_number'] ?? '')
            && $values['mobile'] === ($data['mobile'] ?? null);
    }

    public function available(Media $file): bool
    {
        return in_array($file->collection_name, self::KEYS, true)
            && $file->getCustomProperty('field_name') === $file->collection_name
            && $file->getCustomProperty('verified_by')
            && ! $file->getCustomProperty('superseded_by')
            && ! $file->getCustomProperty('correction')
            && $file->disk === 'private';
    }

    public function copies(User $agent, string $slug, array $input): array
    {
        if (empty($input['reuse'])) {
            return [];
        }
        validator($input, ['reuse' => 'array|max:3', 'reuse.*' => 'integer', 'reuse_consent' => 'accepted'])->validate();
        $documents = [];
        foreach ($input['reuse'] as $key => $id) {
            $file = Media::find($id);
            $source = $file?->model;
            if (! $file || ! $source instanceof Application || $file->collection_name !== $key || ! $this->available($file)
                || $source->service?->slug !== $slug || ! $this->matches($source, $agent, $input) || ! is_file($file->getPath())
                || isset($input['documents'][$key])) {
                throw ValidationException::withMessages(['reuse' => 'Verify the client details and select one source for each identity document.']);
            }
            $documents[$key] = new UploadedFile($file->getPath(), $file->file_name, test: true);
        }

        return $documents;
    }
}
