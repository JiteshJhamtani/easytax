<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class AgentFormDrafts
{
    private function key(int $userId, string $slug): string
    {
        return "agent-intake:{$userId}:{$slug}";
    }

    public function listing(int $userId, string $slug): array
    {
        $index = $this->key($userId, $slug);

        return collect(Cache::get($index, []))
            ->filter(fn (int $timestamp): bool => $timestamp > now()->subDays(7)->timestamp)
            ->sortDesc()->all();
    }

    public function upload(int $userId, string $slug, array $data, ChunkedUpload $upload): array
    {
        $key = $this->key($userId, $slug);
        if (! empty($data['correction'])) {
            $data['draft_id'] = 'correction:'.$data['draft_id'];
        }
        $id = $data['draft_id'];

        return Cache::lock($key.':lock', 120)->block(5, function () use ($userId, $slug, $id, $key, $data, $upload): array {
            abort_if(Cache::has($key.':closed:'.$id), 409);
            $result = $upload->receive($userId, $slug, $data);
            if (empty($data['correction']) && (isset($result['revision']) || isset($result['removed']))) {
                $this->remember($userId, $slug, $id, Cache::get($key.':'.$id) ?? Crypt::encrypt([]));
            }

            return $result;
        });
    }

    private function remember(int $userId, string $slug, string $id, string $encrypted): void
    {
        $key = $this->key($userId, $slug);
        $index = $this->listing($userId, $slug);
        $index[$id] = now()->timestamp;
        Cache::put($key.':'.$id, $encrypted, now()->addDays(7));
        Cache::put($key, $index, now()->addDays(7));
    }

    public function save(int $userId, string $slug, string $id, array $values, array $uploads = [], array $removed = []): void
    {
        $key = $this->key($userId, $slug);
        Cache::lock($key.':lock', 120)->block(2, function () use ($userId, $slug, $id, $values, $key, $uploads, $removed): void {
            if (Cache::has($key.':closed:'.$id)) {
                return;
            }
            app(DraftAttachments::class)->update($userId, $slug, $id, $uploads, $removed);
            $this->remember($userId, $slug, $id, Crypt::encrypt($values));
        });
    }

    public function read(int $userId, string $slug, string $id): array
    {
        $value = Cache::get($this->key($userId, $slug).':'.$id);
        abort_unless(is_string($value), 404);

        return Crypt::decrypt($value);
    }

    public function forget(int $userId, string $slug, string $id): void
    {
        $key = $this->key($userId, $slug);
        Cache::lock($key.':lock', 5)->block(2, function () use ($userId, $slug, $id, $key): void {
            $index = $this->listing($userId, $slug);
            unset($index[$id]);
            Cache::forget($key.':'.$id);
            Cache::put($key.':closed:'.$id, true, now()->addDays(7));
            app(DraftAttachments::class)->forget($userId, $slug, $id);
            Cache::put($key, $index, now()->addDays(7));
        });
    }
}
