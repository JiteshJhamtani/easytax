<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GstReminder extends Model
{
    protected $fillable = ['application_id', 'due_at', 'status', 'note', 'request_id', 'consented_phone', 'confirmed_by', 'confirmed_at'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'attempted_at' => 'datetime', 'confirmed_at' => 'datetime'];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public static function syncCompletion(Application $application): void
    {
        if (! $application->isCompleted() || ! $application->completed_at) {
            if ($application->getOriginal('completed_at')) {
                self::where('application_id', $application->id)->whereIn('status', ['scheduled', 'awaiting_consent'])->update(['status' => 'reopened']);
            }

            return;
        }
        if (! $application->service()->where('slug', 'gst-registration')->exists()) {
            return;
        }
        $consent = $application->gst_whatsapp_consent;
        $phone = self::phone($application->customer_phone ?: ($application->form_data[$application->service->whatsapp_number_field ?: 'mobile'] ?? null));
        if (($consent['granted'] ?? false) !== true || ! $phone || $phone !== ($consent['phone'] ?? null)
            || empty($consent['recorded_by']) || empty($consent['recorded_at'])) {
            return;
        }

        $details = [
            'due_at' => $application->completed_at->copy()->addDays(10),
            'status' => 'scheduled',
            'consented_phone' => $phone,
            'confirmed_by' => $consent['recorded_by'],
            'confirmed_at' => $consent['recorded_at'],
        ];
        $reminder = self::firstOrCreate(['application_id' => $application->id], $details);
        if (! $reminder->wasRecentlyCreated) {
            self::whereKey($reminder->id)->whereIn('status', ['reopened', 'scheduled'])
                ->where(fn ($query) => $query->where('status', 'reopened')->orWhere('due_at', '!=', $details['due_at']))
                ->update($details);
        }
    }

    public static function enabled(): bool
    {
        $config = config('services.msg91');

        return $config['enabled'] && filled($config['key']) && filled($config['template']) && filled($config['language']) && self::phone($config['sender']) !== null;
    }

    public static function phone(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $digits = preg_replace('/[\s()-]/', '', (string) $value);

        return preg_match('/^(?:\+?91)?([6-9]\d{9})$/D', $digits, $matches) ? '91'.$matches[1] : null;
    }

    public function recipient(): ?string
    {
        $app = $this->application;
        if (! $app) {
            return null;
        }
        $field = $app->service?->whatsapp_number_field ?: 'mobile';

        return self::phone($app->customer_phone ?: ($app->form_data[$field] ?? null));
    }

    /** @return array{string,string,string}|null */
    public function variables(): ?array
    {
        $app = $this->application;
        if (! $app) {
            return null;
        }
        $agent = $app->subAgent ?? $app->agent;
        $customer = $app->customer_name ?: ($app->form_data['applicant_name'] ?? null);
        $contact = self::phone($agent?->whatsapp_no ?: $agent?->mobile_number);
        if ($app->source === 'WEBSITE_DIRECT') {
            $contact = self::phone(config('services.msg91.sender'));
            $agentName = 'EasyTax';
        } else {
            $agentName = $agent?->name;
        }

        return is_string($customer) && filled($customer) && filled($agentName) && $contact ? [$customer, $agentName, '+'.$contact] : null;
    }

    public function eligible(): bool
    {
        $app = $this->application;

        return $app?->isCompleted()
            && ($app->gst_whatsapp_consent['granted'] ?? false) === true
            && ($app->gst_whatsapp_consent['phone'] ?? null) === $this->consented_phone
            && $app->service?->slug === 'gst-registration'
            && $app->completed_at?->copy()->addDays(10)->equalTo($this->due_at)
            && ! in_array($app->payment_status, [PaymentStatus::REFUNDED, PaymentStatus::FAILED], true);
    }
}
