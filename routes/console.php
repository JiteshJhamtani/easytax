<?php

use App\Services\DraftAttachments;
use App\Services\SystemHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function (): void {
    app(DraftAttachments::class)->purge();
    Cache::put(SystemHealth::CLEANUP_KEY, now()->timestamp, now()->addWeek());
})
    ->name('purge-expired-agent-draft-files')->hourly()->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
Schedule::command('gst:send-reminders')->everyFiveMinutes()->withoutOverlapping();
