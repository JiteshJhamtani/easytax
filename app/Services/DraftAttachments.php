<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DraftAttachments
{
    public function folder(int $owner, string $slug, string $id): string
    {
        return 'agent-drafts/'.hash('sha256', $owner.':'.$slug.':'.$id);
    }

    public function listing(int $owner, string $slug, string $id): array
    {
        $disk = Storage::disk('private');
        $path = $this->folder($owner, $slug, $id).'/manifest';
        if (! $disk->exists($path)) {
            return [];
        }
        $state = Crypt::decrypt($disk->get($path));

        return $state['expires'] > now()->timestamp ? $state['files'] : [];
    }

    public function update(int $owner, string $slug, string $id, array $uploads, array $removed, ?string $transfer = null): void
    {
        $disk = Storage::disk('private');
        $dir = $this->folder($owner, $slug, $id);
        $files = $this->listing($owner, $slug, $id);
        if (! $files && ! $uploads) {
            return;
        }
        $definitions = collect(config("service_forms.$slug.documents"))->keyBy('name');
        $rules = ['documents' => 'array:'.$definitions->keys()->implode(',')];
        foreach ($definitions as $key => $doc) {
            $path = 'documents.'.$key;
            if (($doc['max_files'] ?? 1) > 1) {
                $rules[$path] = ['sometimes', 'array', 'list', 'max:'.$doc['max_files']];
                $path .= '.*';
            }
            $rules[$path] = ['sometimes', 'file', 'max:'.FormSchema::maxKilobytes($doc), 'extensions:'.implode(',', $doc['mimes']), 'mimes:'.implode(',', $doc['mimes'])];
        }
        validator(['documents' => $uploads], $rules)->validate();
        $old = $files;
        foreach ($removed as $key) {
            unset($files[$key]);
        }
        foreach ($uploads as $key => $upload) {
            $files[$key] = ['revision' => Str::random(32), 'transfer' => $transfer, 'items' => []];
            foreach (is_array($upload) ? $upload : [$upload] as $file) {
                $path = $disk->putFileAs($dir, $file, Str::uuid().'.'.strtolower($file->getClientOriginalExtension()));
                throw_unless($path, \RuntimeException::class, 'Could not store attachment.');
                $files[$key]['items'][] = ['path' => $path, 'name' => $file->getClientOriginalName()];
            }
        }
        File::replace($disk->path($dir.'/manifest'), Crypt::encrypt(['expires' => now()->addDays(7)->timestamp, 'files' => $files]));
        foreach ($old as $key => $entry) {
            if (($files[$key]['revision'] ?? null) !== $entry['revision']) {
                $disk->delete(array_column($entry['items'], 'path'));
            }
        }
    }

    public function restore(int $owner, string $slug, string $id, array $requested): array
    {
        $available = $this->listing($owner, $slug, $id);
        $documents = [];
        foreach ($requested as $key => $revision) {
            $entry = $available[$key] ?? null;
            if (! $entry || ! is_string($revision) || ! hash_equals($entry['revision'], $revision)) {
                throw ValidationException::withMessages(['documents.'.$key => 'Attachment expired or changed. Resume the draft or attach it again.']);
            }
            $items = [];
            foreach ($entry['items'] as $item) {
                $path = Storage::disk('private')->path($item['path']);
                abort_unless(is_file($path), 422);
                $items[] = new UploadedFile($path, $item['name'], test: true);
            }
            $definition = collect(config("service_forms.$slug.documents"))->firstWhere('name', $key);
            $documents[$key] = ($definition['max_files'] ?? 1) > 1 ? $items : $items[0];
        }

        return $documents;
    }

    public function forget(int $owner, string $slug, string $id): void
    {
        Storage::disk('private')->deleteDirectory($this->folder($owner, $slug, $id));
    }

    public function purge(): void
    {
        $disk = Storage::disk('private');
        foreach ($disk->directories('agent-drafts') as $dir) {
            $manifest = $dir.'/manifest';
            $modified = $disk->exists($manifest) ? $disk->lastModified($manifest) : filemtime($disk->path($dir));
            if ($modified <= now()->subDays(7)->timestamp) {
                if (! $disk->deleteDirectory($dir)) {
                    throw new \RuntimeException('Expired draft removal failed.');
                }
            }
        }
    }
}
