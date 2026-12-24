<?php

namespace App\Services;

use App\Models\Service;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

class SystemHealth
{
    public const CLEANUP_KEY = 'agent-drafts:last-cleanup';

    /** @return array<string, array{status:string, detail:string}> */
    public function checks(): array
    {
        $checks = [];
        foreach ([
            'Database' => 'database',
            'PHP runtime' => 'runtime',
            'Document uploads' => 'uploads',
            'Private storage' => 'storage',
            'ZIP archives' => 'zip',
            'PDF generation' => 'pdf',
            'Razorpay configuration' => 'payments',
            'Draft cleanup' => 'cleanup',
            'Form versions' => 'forms',
            'Pricing configuration' => 'pricing',
            'Installed release' => 'release',
        ] as $title => $method) {
            try {
                $checks[$title] = $this->{$method}();
            } catch (Throwable $exception) {
                report($exception);
                $checks[$title] = $this->result('Check failed. Ask the server administrator to review the application log.', 'Failed');
            }
        }

        return $checks;
    }

    private function result(string $detail, string $status = 'Passed'): array
    {
        return compact('status', 'detail');
    }

    private function database(): array
    {
        DB::selectOne('select 1');

        return $this->result('The application database answered a read query.');
    }

    private function runtime(): array
    {
        return $this->result('PHP '.PHP_VERSION.' · Memory limit '.ini_get('memory_limit').' · Execution limit '.ini_get('max_execution_time').' s');
    }

    private function uploads(): array
    {
        $size = ChunkedUpload::partSize();
        $ready = filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN) && (int) ini_get('max_file_uploads') > 0 && $size >= 1024;
        $limits = sprintf('File %s · POST %s · %d %s per request. ', ini_get('upload_max_filesize'), ini_get('post_max_size'), ini_get('max_file_uploads'), (int) ini_get('max_file_uploads') === 1 ? 'file' : 'files');

        return $ready
            ? $this->result($limits.number_format($size / 1024, 1).' KiB chunks supported by PHP. Proxy limits require a browser test.')
            : $this->result($limits.'Enable file uploads and allow at least 1 KiB per chunk plus 8 KiB POST overhead.', 'Failed');
    }

    private function storage(): array
    {
        $disk = Storage::disk('private');
        $key = 'health-'.Str::uuid();
        try {
            $ok = $disk->put($key, 'probe') && $disk->get($key) === 'probe';
        } finally {
            $removed = $disk->delete($key);
        }

        return $ok && $removed ? $this->result('Temporary file written, read and removed.')
            : $this->result('Check private disk permissions and free space.', 'Failed');
    }

    private function zip(): array
    {
        $temp = tmpfile();
        $path = stream_get_meta_data($temp)['uri'];
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) === true && $zip->addFromString('probe.txt', 'probe') && $zip->close()
                && $zip->open($path) === true && $zip->getFromName('probe.txt') === 'probe' && $zip->close()) {
                return $this->result('Temporary archive created and verified.');
            }

            return $this->result('Check the PHP ZIP extension and temporary storage.', 'Failed');
        } finally {
            fclose($temp);
        }
    }

    private function pdf(): array
    {
        return str_starts_with(Pdf::loadHTML('<p>Health check</p>')->output(), '%PDF-')
            ? $this->result('Sample PDF rendered in memory.')
            : $this->result('Check the PDF renderer and font cache.', 'Failed');
    }

    private function payments(): array
    {
        $missing = collect(['key_id', 'key_secret', 'webhook_secret'])->filter(fn (string $key): bool => blank(config("razorpay.$key")));

        return $missing->isEmpty() ? $this->result('API and webhook credentials present. No gateway request sent.')
            : $this->result('Ask the administrator to configure missing API or webhook credentials.', 'Review');
    }

    private function cleanup(): array
    {
        $last = Cache::get(self::CLEANUP_KEY);
        if (! is_int($last)) {
            return $this->result('No recent run recorded. Check the hourly scheduler and shared cache after the next hour.', 'Review');
        }

        $time = now()->setTimestamp($last);
        $stale = $time->lt(now()->subHours(2));

        return $this->result('Last successful run '.$time->diffForHumans().'. '.($stale ? 'Check the scheduler.' : 'Runs hourly.'), $stale ? 'Review' : 'Passed');
    }

    private function forms(): array
    {
        $builder = app(FormSchema::class);
        $published = $versions = $missing = 0;
        foreach (array_keys($builder->definitions()) as $slug) {
            $state = $builder->state($slug);
            if (isset($state['published'])) {
                $published++;
                $versions += count($state['history'] ?? []);
                if (empty($state['history'])) {
                    $missing++;
                }
            }
        }

        return $this->result("$published published overrides · $versions previous versions. ".($missing ? "$missing missing history." : 'Only local builder history checked.'), $missing ? 'Review' : 'Passed');
    }

    private function pricing(): array
    {
        $services = Service::where('active', true)->with('pricingRules')->get();
        $invalid = $services->filter(function (Service $service): bool {
            $rules = $service->pricingRules;

            return ($rules->isEmpty() && ($service->price <= 0 || in_array($service->slug, ['itr-filing', 'gst-return-filing', 'gst-annual-package'], true)))
                || $rules->contains(fn ($rule): bool => $rule->base_price <= 0 || $rule->commission_amount < 0 || $rule->commission_amount > $rule->base_price);
        });

        return $invalid->isEmpty() && $services->isNotEmpty()
            ? $this->result($services->count().' active services checked for base fees or rules. Amounts require business review.')
            : $this->result('Review the active catalog for missing rules, fees or invalid commissions.', 'Review');
    }

    private function release(): array
    {
        $head = base_path('.git/HEAD');
        $commit = is_readable($head) ? trim(file_get_contents($head)) : '';
        if (preg_match('~^ref: (refs/heads/[a-zA-Z0-9_./-]+)$~D', $commit, $match) && ! str_contains($commit, '..')) {
            $ref = base_path('.git/'.$match[1]);
            $commit = is_readable($ref) ? trim(file_get_contents($ref)) : '';
        }

        return preg_match('/^[a-f0-9]{40,64}$/D', $commit)
            ? $this->result('Git HEAD '.substr($commit, 0, 12).' · Local edits excluded.')
            : $this->result('Commit unavailable. Verify the deployed revision with the server administrator.', 'Review');
    }
}
