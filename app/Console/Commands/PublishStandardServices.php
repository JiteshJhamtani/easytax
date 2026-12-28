<?php

namespace App\Console\Commands;

use App\Services\ServiceRateCard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PublishStandardServices extends Command
{
    protected $signature = 'services:publish-standard {--publish : Publish missing services in UAT}';

    protected $description = 'Preview the approved UAT catalogue or publish its missing entries without replacing existing decisions';

    private const COMMISSIONS = [
        'iec-application' => ['application' => 150, 'port' => 300, 'export' => 600],
        'brn-rajasthan' => ['san' => 75, 'guidance' => 200, 'compliance' => 500],
        'darpan-profile' => ['profile' => 75, 'schemes' => 200, 'csr' => 500],
        'food-licence' => ['band_0' => 150, 'band_1' => 350, 'band_2' => 700],
        'shop-act' => ['new' => 150, 'records' => 300, 'labour' => 500],
        'startup-recognition' => ['review' => 350, 'application' => 500, 'setup' => 1000],
        'design-protection' => ['filing' => 350, 'response' => 700, 'multiple' => 1100],
        'copyright-filing' => ['standard' => 250, 'software' => 500, 'hearing' => 1000],
        'huf-setup' => ['deed' => 150, 'pan' => 350, 'return' => 800],
        'sole-proprietorship' => ['setup' => 150, 'filings' => 300, 'annual' => 500],
        'ngo-tax-approvals' => ['single' => 500, 'both' => 700, 'regular' => 1350],
        'csr-support' => ['agency' => 350, 'project' => 900, 'annual' => 2250],
        'xbrl-filing' => ['standalone' => 350, 'consolidated' => 700, 'indas' => 1250],
        'roc-compliance' => ['event' => 250, 'annual' => 750, 'retainer' => 1350],
        'gst-consultation' => ['call' => 200, 'reply' => 500, 'ongoing' => 1350],
        'tax-planning' => ['review' => 250, 'family' => 900, 'business' => 3000],
        'tds-statements' => ['band_0' => 150, 'band_1' => 300, 'band_2' => 750],
        'nri-advisory' => ['return' => 300, 'treaty' => 800, 'remit' => 1850],
        'nri-return' => ['ordinary' => 300, 'gains' => 600, 'transaction' => 1500],
    ];

    public function handle(ServiceRateCard $cards): int
    {
        $database = DB::connection()->getDatabaseName();
        if ($this->option('publish') && (! in_array($database, ['easytax_uat', 'et_price_test'], true)
            || $database !== config('database.connections.master_connection.database') || app()->isProduction())) {
            $this->error('Use the isolated UAT catalogue for this release.');

            return self::FAILURE;
        }

        $count = DB::transaction(function () use ($cards): int {
            $count = 0;
            foreach (self::COMMISSIONS as $slug => $commissions) {
                $defaults = $cards->defaults($slug);
                if (array_keys($defaults) !== array_keys($commissions) || config("service_previews.$slug.review")) {
                    throw new RuntimeException("Review the package definitions for $slug.");
                }
                if (DB::table('service_rate_cards')->where('slug', $slug)->exists()) {
                    $this->line("Preserved $slug");

                    continue;
                }
                $rates = [];
                foreach ($defaults as $key => $row) {
                    $rates[$key] = ['fee' => $row['fee'], 'commission' => $commissions[$key], 'type' => 'flat', 'through' => $row['through'] ?? null];
                    $this->line("$slug / $key   ₹{$row['fee']}   commission ₹{$commissions[$key]}");
                }
                if ($this->option('publish')) {
                    $cards->save($slug, null, ['operation' => 'publish', 'revision' => 0, 'rates' => $rates]);
                }
                $count++;
            }

            return $count;
        });
        $this->info(($this->option('publish') ? 'Published ' : 'Ready to publish ').$count.' services.');

        return self::SUCCESS;
    }
}
