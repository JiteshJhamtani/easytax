<?php

namespace App\Console\Commands;

use App\Models\GstReminder;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class SendGstReminders extends Command
{
    protected $signature = 'gst:send-reminders';

    protected $description = 'Submit consented day-ten GST reminders to MSG91';

    public function handle(): int
    {
        GstReminder::where('status', 'sending')->where('attempted_at', '<', now()->subMinutes(15))->update(['status' => 'review', 'note' => 'Interrupted send. Check MSG91 before resending.']);
        GstReminder::whereIn('status', ['awaiting_consent', 'scheduled'])->where('due_at', '<=', now()->subDay())->update(['status' => 'expired']);
        if (! GstReminder::enabled()) {
            $this->info('MSG91 sending is disabled or incomplete.');

            return self::SUCCESS;
        }
        GstReminder::where('status', 'scheduled')->where('due_at', '<=', now())
            ->with(['application.service', 'application.agent', 'application.subAgent'])
            ->eachById(function (GstReminder $reminder): void {
                $this->send($reminder);
            }, 50);

        return self::SUCCESS;
    }

    private function send(GstReminder $reminder): void
    {
        $phone = $reminder->recipient();
        $variables = $reminder->variables();
        $pending = GstReminder::whereKey($reminder->id)->where('status', 'scheduled')->where('due_at', $reminder->due_at)
            ->where('consented_phone', $reminder->consented_phone)->where('due_at', '>', now()->subDay());
        if (! $phone || $phone !== $reminder->consented_phone || ! $variables || ! $reminder->eligible()) {
            $pending->update(['status' => 'skipped', 'note' => 'Application or contact details changed.']);

            return;
        }
        if (! $pending->update(['status' => 'sending', 'attempted_at' => now()])) {
            return;
        }
        $components = [];
        foreach ($variables as $index => $value) {
            $components['body_'.($index + 1)] = ['type' => 'text', 'value' => $value];
        }
        try {
            $response = Http::acceptJson()->withHeaders(['authkey' => config('services.msg91.key')])->withoutRedirecting()->connectTimeout(4)->timeout(12)
                ->post('https://control.msg91.com/api/v5/whatsapp/whatsapp-outbound-message/bulk/', [
                    'integrated_number' => GstReminder::phone(config('services.msg91.sender')),
                    'content_type' => 'template',
                    'payload' => ['type' => 'template', 'template' => [
                        'name' => config('services.msg91.template'),
                        'language' => ['code' => config('services.msg91.language'), 'policy' => 'deterministic'],
                        'to_and_components' => [['to' => [$phone], 'components' => $components]],
                    ]],
                ]);
            if ($response->successful() && $response->json('status') === 'success' && ! $response->json('hasError')) {
                $reminder->update(['status' => 'accepted', 'request_id' => $response->json('request_id')]);

                return;
            }
            $reminder->update(['status' => $response->clientError() ? 'failed' : 'review', 'note' => 'Check MSG91 logs (HTTP '.$response->status().').']);
        } catch (ConnectionException) {
            $reminder->update(['status' => 'review', 'note' => 'Unknown outcome. Check MSG91 before resending.']);
        }
    }
}
