<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ChunkedUpload
{
    public const MAX_PART_KIB = 1024;

    public static function partSize(): int
    {
        $upload = ini_parse_quantity(ini_get('upload_max_filesize')) ?: PHP_INT_MAX;
        $post = ini_parse_quantity(ini_get('post_max_size')) ?: PHP_INT_MAX;

        return max(0, min(self::MAX_PART_KIB * 1024, $upload, $post - 8192));
    }

    public function __construct(private DraftAttachments $attachments) {}

    /** Called under the draft lock. One private staging directory per document slot. */
    public function receive(int $owner, string $slug, array $data): array
    {
        $id = $data['draft_id'];
        $field = $data['field'];
        $definition = collect(config("service_forms.$slug.documents"))->firstWhere('name', $field);
        abort_unless($definition, 422);
        $disk = Storage::disk('private');
        $dir = $this->attachments->folder($owner, $slug, $id).'/parts/'.hash('sha256', $field);
        if ($data['action'] === 'remove') {
            $disk->deleteDirectory($dir);
            $this->attachments->update($owner, $slug, $id, [], [$field]);

            return ['removed' => true];
        }

        $size = (int) $data['size'];
        $offset = (int) $data['offset'];
        $count = (int) $data['count'];
        $index = (int) $data['index'];
        $transfer = $data['transfer'];
        $chunk = $data['chunk'];
        $limit = $definition['max_files'] ?? 1;
        $ext = strtolower(pathinfo($data['filename'], PATHINFO_EXTENSION));
        abort_if($size > FormSchema::maxKilobytes($definition) * 1024 || $index >= $count || $count > $limit || ! in_array($ext, $definition['mimes'], true)
            || ! $chunk->getSize() || $chunk->getSize() + $offset > $size, 422);

        $saved = $this->attachments->listing($owner, $slug, $id)[$field] ?? null;
        if (($saved['transfer'] ?? null) === $transfer) {
            return ['revision' => $saved['revision']];
        }

        $manifest = $dir.'/state';
        $state = $disk->exists($manifest) ? Crypt::decrypt($disk->get($manifest)) : [];
        if (($state['transfer'] ?? null) !== $transfer) {
            abort_if($offset, 409);
            $disk->deleteDirectory($dir);
            $disk->makeDirectory($dir);
            $state = ['transfer' => $transfer, 'count' => $count, 'files' => []];
        }
        abort_unless($state['count'] === $count, 409);
        $metadata = ['name' => $data['filename'], 'size' => $size, 'sha256' => $data['sha256']];
        if (! isset($state['files'][$index])) {
            abort_if($offset, 409);
            $state['files'][$index] = $metadata;
            File::replace($disk->path($manifest), Crypt::encrypt($state));
        }
        abort_if(array_diff_assoc($metadata, $state['files'][$index]), 409);
        $path = $disk->path($dir.'/'.$index);
        $length = is_file($path) ? filesize($path) : 0;
        abort_if($offset > $length, 409);
        if ($length === $offset) {
            $written = File::append($path, $chunk->get(), true);
            throw_unless($written === $chunk->getSize(), \RuntimeException::class, 'Could not store upload part.');
            $length += $written;
        }
        if ($length < $size) {
            return ['offset' => $length];
        }
        if (! hash_equals($data['sha256'], hash_file('sha256', $path))) {
            $disk->deleteDirectory($dir);
            throw ValidationException::withMessages(['chunk' => 'File integrity check failed. Select the file again.']);
        }
        $state['files'][$index]['complete'] = true;
        File::replace($disk->path($manifest), Crypt::encrypt($state));
        // Files can finish in either order. Publish only a fully verified selection.
        if (count(array_filter(array_column($state['files'], 'complete'))) !== $count) {
            return ['offset' => $length];
        }

        ksort($state['files'], SORT_NUMERIC);
        $files = [];
        foreach ($state['files'] as $number => $file) {
            $files[] = new UploadedFile($disk->path($dir.'/'.$number), $file['name'], test: true);
        }
        try {
            $this->attachments->update($owner, $slug, $id, [$field => $limit > 1 ? $files : $files[0]], [], $transfer);
        } catch (ValidationException $exception) {
            $disk->deleteDirectory($dir);
            throw $exception;
        }
        $disk->deleteDirectory($dir);

        return ['revision' => $this->attachments->listing($owner, $slug, $id)[$field]['revision']];
    }
}
