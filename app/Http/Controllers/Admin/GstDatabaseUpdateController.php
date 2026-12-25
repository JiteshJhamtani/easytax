<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

class GstDatabaseUpdateController extends Controller
{
    private const MIGRATIONS = [
        'database/migrations/2026_12_25_113312_create_gst_reminders_table.php',
        'database/migrations/2026_12_25_115624_add_gst_whatsapp_consent_to_applications_table.php',
    ];

    public function __invoke(Request $request): Response
    {
        abort_unless($request->getHost() === 'uat.easytax.live'
            && parse_url(config('app.url'), PHP_URL_HOST) === 'uat.easytax.live', 404);
        abort_unless($request->user()->is_active && $request->user()->canViewSystemHealth(), 403);

        $failed = false;
        if ($request->isMethod('post')) {
            abort_unless($request->boolean('apply'), 422);
            try {
                $failed = ! Cache::lock('uat-gst-schema-update', 180)->get(function (): bool {
                    if (! in_array(false, $this->checks(), true)) {
                        return true;
                    }

                    return Artisan::call('migrate', [
                        '--path' => self::MIGRATIONS,
                        '--force' => true,
                        '--no-interaction' => true,
                    ]) === 0 && ! in_array(false, $this->checks(), true);
                });
            } catch (Throwable $exception) {
                report($exception);
                $failed = true;
            }
        }

        return response()->view('admin.gst-database-update', ['checks' => $this->checks(), 'failed' => $failed], $failed ? 503 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, bool> */
    private function checks(): array
    {
        return [
            'GST reminders table' => Schema::hasColumns('gst_reminders', ['id', 'application_id', 'due_at', 'status', 'consented_phone', 'confirmed_by', 'confirmed_at', 'attempted_at', 'request_id', 'note', 'created_at', 'updated_at']),
            'GST consent on applications' => Schema::hasColumn('applications', 'gst_whatsapp_consent'),
        ];
    }
}
