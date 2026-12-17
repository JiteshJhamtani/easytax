<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Gift;
use App\Models\Service;
use App\Services\SessionResolver;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GiftController extends Controller
{
    public function index(Request $request): View
    {
        $gifts = Gift::with('conditionGroups.conditions.service', 'media')
            ->withCount('conditionGroups')
            ->get()
            ->map(function (Gift $gift): array {
                $services = $gift->conditionGroups->flatMap->conditions->pluck('service')->filter()->unique('id');
                $minimum = $gift->conditionGroups->filter(fn ($group) => $group->conditions->isNotEmpty())
                    ->min(fn ($group) => $group->conditions->groupBy('service_id')
                        ->sum(fn ($conditions) => $conditions->max('min_count')));

                return ['gift' => $gift, 'services' => $services, 'minimum' => $minimum];
            });

        $services = $gifts->flatMap(fn (array $entry) => $entry['services'])->unique('id')->sortBy('name');
        $serviceId = $request->integer('service_id');
        $sections = $gifts
            ->filter(fn (array $entry): bool => ! $serviceId || $entry['services']->contains('id', $serviceId))
            ->groupBy(fn (array $entry): string => match ($entry['services']->count()) {
                0 => 'unconfigured',
                1 => 'service-'.$entry['services']->first()->id,
                default => 'multi',
            })
            ->map(fn ($entries, string $key): array => [
                'title' => match ($key) {
                    'multi' => 'Multi-service rewards',
                    'unconfigured' => 'Gifts without service rules',
                    default => $entries->first()['services']->first()->name,
                },
                'entries' => $entries->sortBy([
                    fn (array $left, array $right): int => ($left['minimum'] ?? PHP_INT_MAX) <=> ($right['minimum'] ?? PHP_INT_MAX),
                    fn (array $left, array $right): int => strcasecmp($left['gift']->name, $right['gift']->name),
                ]),
            ])->sortBy(fn (array $section, string $key): string => (str_starts_with($key, 'service-') ? '0' : '1').$section['title'], SORT_NATURAL | SORT_FLAG_CASE);

        return view('admin.gifts.index', [
            'sections' => $sections,
            'services' => $services,
            'serviceId' => $serviceId,
            'sessions' => SessionResolver::all(),
            'currentSessionLabel' => SessionResolver::activeSessionLabel(),
        ]);
    }

    public function create()
    {
        $services = Service::where('active', true)->orderBy('name')->get();

        return view('admin.gifts.form', compact('services'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'period_type' => 'nullable|in:monthly,quarterly,yearly,session',
            'banner' => 'nullable|image|mimes:jpeg,png,webp,jpg|max:10240',
            'groups' => 'required|array|min:1',
            'groups.*.conditions' => 'required|array|min:1',
            'groups.*.conditions.*.service_id' => 'required|exists:services,id',
            'groups.*.conditions.*.min_count' => 'required|integer|min:1',
        ]);

        $gift = DB::transaction(function () use ($request) {
            $gift = Gift::create([
                'name' => $request->name,
                'description' => $request->description,
                'period_type' => $request->input('period_type') ?? 'session',
                'is_active' => $request->boolean('is_active'),
            ]);

            foreach ($request->input('groups') as $i => $groupData) {
                $group = $gift->conditionGroups()->create(['sort_order' => $i]);
                foreach ($groupData['conditions'] as $condData) {
                    $group->conditions()->create([
                        'service_id' => $condData['service_id'],
                        'min_count' => $condData['min_count'],
                    ]);
                }
            }

            return $gift;
        });

        // Media upload is file I/O — must be outside the DB transaction
        if ($request->hasFile('banner')) {
            $media = $gift->addMediaFromRequest('banner')
                ->toMediaCollection('gift_banner');
            $this->ensurePublicStorageCopy($media);
        }

        return redirect()->route('admin.gifts.index')->with('success', 'Gift created.');
    }

    public function edit(Gift $gift)
    {
        $gift->load('conditionGroups.conditions');
        $services = Service::where('active', true)->orderBy('name')->get();

        return view('admin.gifts.form', compact('gift', 'services'));
    }

    public function update(Request $request, Gift $gift)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'period_type' => 'nullable|in:monthly,quarterly,yearly,session',
            'banner' => 'nullable|image|mimes:jpeg,png,webp,jpg|max:10240',
            'groups' => 'required|array|min:1',
            'groups.*.conditions' => 'required|array|min:1',
            'groups.*.conditions.*.service_id' => 'required|exists:services,id',
            'groups.*.conditions.*.min_count' => 'required|integer|min:1',
        ]);

        DB::transaction(function () use ($request, $gift) {
            $gift->update([
                'name' => $request->name,
                'description' => $request->description,
                'period_type' => $request->input('period_type') ?? $gift->period_type,
                'is_active' => $request->boolean('is_active'),
            ]);

            // Wipe and recreate — simplest safe approach for nested conditions
            $gift->conditionGroups()->delete();

            foreach ($request->input('groups') as $i => $groupData) {
                $group = $gift->conditionGroups()->create(['sort_order' => $i]);
                foreach ($groupData['conditions'] as $condData) {
                    $group->conditions()->create([
                        'service_id' => $condData['service_id'],
                        'min_count' => $condData['min_count'],
                    ]);
                }
            }
        });

        // Media upload outside transaction — singleFile() auto-removes the old one
        if ($request->hasFile('banner')) {
            $media = $gift->addMediaFromRequest('banner')
                ->toMediaCollection('gift_banner');
            $this->ensurePublicStorageCopy($media);
        }

        return redirect()->route('admin.gifts.index')->with('success', 'Gift updated.');
    }

    public function destroy(Gift $gift)
    {
        $gift->delete(); // cascades to groups + conditions via DB foreign keys

        return redirect()->route('admin.gifts.index')->with('success', 'Gift deleted.');
    }

    /**
     * If public/storage is a physical directory on production (not a symlink),
     * auto-copy the file into public/storage as well so web servers can serve it directly.
     */
    protected function ensurePublicStorageCopy($media): void
    {
        if (! $media) {
            return;
        }

        $publicStorage = public_path('storage');
        if (is_dir($publicStorage) && ! is_link($publicStorage)) {
            $targetDir = $publicStorage.'/'.$media->id;
            if (! is_dir($targetDir)) {
                @mkdir($targetDir, 0755, true);
            }
            @copy($media->getPath(), $targetDir.'/'.$media->file_name);
        }
    }
}
