<?php

namespace App\Console\Commands;

use App\Models\Service;
use App\Services\ServiceRateCard;
use App\Services\SpecialistReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PublishSpecialistServices extends Command
{
    protected $signature = 'services:publish-specialists {--publish}';

    protected $description = 'Enable requests for specialist review without automatic pricing';

    public function handle(): int
    {
        $database = DB::connection()->getDatabaseName();
        if ($this->option('publish') && (! in_array($database, ['easytax_uat', 'et_price_test'], true)
            || $database !== config('database.connections.master_connection.database') || app()->isProduction())) {
            $this->error('Use the isolated UAT catalogue for this release.');

            return self::FAILURE;
        }
        if (! Schema::hasTable('specialist_reviews')) {
            $this->error('Run the specialist review migration first.');

            return self::FAILURE;
        }
        $count = DB::transaction(function (): int {
            $count = 0;
            foreach (SpecialistReview::definitions() as $slug => $definition) {
                $cards = DB::table('service_rate_cards')->where('slug', $slug);
                if ($this->option('publish')) {
                    $cards->insertOrIgnore(['slug' => $slug, 'created_at' => now()]);
                }
                $record = $cards->lockForUpdate()->first();
                $key = ServiceRateCard::PREFIX.$slug;
                $service = Service::where('slug', $key)->lockForUpdate()->first();
                if ($record?->published || ($service && ($service->active || $record?->service_id !== $service->id)) || (! $service && $record?->service_id)) {
                    throw new \RuntimeException("Conflicting service key $key");
                }
                if ($service) {
                    continue;
                }
                $count++;
                if ($this->option('publish')) {
                    $service = Service::create([
                        'slug' => $key, 'name' => $definition['name'], 'description' => $definition['group'],
                        'active' => false, 'sort_order' => 1100, 'price' => 0, 'commission_type' => 'flat', 'commission_value' => 0,
                        'primary_data_field' => 'applicant_name', 'applicant_email_field' => 'email',
                    ]);
                    $cards->update(['service_id' => $service->id, 'updated_at' => now()]);
                }
            }

            return $count;
        });
        $this->info(($this->option('publish') ? 'Enabled' : 'Ready to enable')." $count specialist services.");

        return self::SUCCESS;
    }
}
