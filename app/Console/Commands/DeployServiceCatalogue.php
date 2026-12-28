<?php

namespace App\Console\Commands;

use App\Models\Service;
use App\Services\ServiceRateCard;
use App\Services\SpecialistReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class DeployServiceCatalogue extends Command
{
    protected $signature = 'services:deploy {--apply : Run the three catalogue migrations and publish missing services}';

    protected $description = 'Check the service release or apply it to the primary dashboard';

    private const MIGRATIONS = [
        '2026_12_26_182133_create_service_rate_cards_table' => [
            'service_rate_cards' => ['slug', 'service_id', 'revision', 'draft', 'published', 'updated_by', 'created_at', 'updated_at'],
            'application_rate_snapshots' => ['application_id', 'quote', 'created_at'],
        ],
        '2026_12_28_112322_create_service_team_rates_table' => [
            'service_team_rates' => ['parent_id', 'target_id', 'slug', 'tier', 'version', 'fee_paise', 'commission_paise'],
        ],
        '2026_12_28_132014_create_specialist_reviews_table' => [
            'specialist_reviews' => ['application_id', 'owner_id', 'next_agent_id', 'status', 'revision', 'offer', 'expires_at', 'created_at', 'updated_at'],
        ],
    ];

    public static function mayPublish(?string $target): bool
    {
        $database = DB::connection()->getDatabaseName();

        if ($database === '' || $database !== config('database.connections.master_connection.database')) {
            return false;
        }
        if (PHP_SAPI === 'cli') {
            return $target === $database || (! app()->isProduction() && in_array($database, ['easytax_uat', 'et_price_test'], true));
        }

        return $target === $database && request()->routeIs('admin.service-deployment') && request()->isMethod('post')
            && request()->user()?->isActive() && request()->user()->canViewSystemHealth();
    }

    /** @return array{database:string, paths:list<string>, missing:int, active:int} */
    public function inspect(): array
    {
        $database = DB::connection()->getDatabaseName();
        if ($database === '' || $database !== config('database.connections.master_connection.database')
            || DB::connection()->getDriverName() !== 'mysql') {
            throw new RuntimeException('Run on the primary MySQL dashboard where DB_DATABASE and DB_MASTER_DATABASE match.');
        }

        if (app()->configurationIsCached()) {
            foreach (['service_catalogue', 'service_previews', 'service_details', 'government_fees'] as $name) {
                config([$name => require config_path($name.'.php')]);
            }
        }
        if (count(config('service_catalogue', [])) !== 50 || count(config('service_previews', [])) !== 35
            || count(config('service_details', [])) !== 48 || ! config('government_fees')) {
            throw new RuntimeException('Service configuration is incomplete. Check the release files.');
        }

        $paths = $this->pendingMigrations();
        $missing = $this->checkServices();
        $active = Service::where('active', true)->count();

        return compact('database', 'paths', 'missing', 'active');
    }

    public function handle(ServiceRateCard $cards): int
    {
        $database = DB::connection()->getDatabaseName();
        $this->info("Service catalogue on $database (".app()->environment().')');
        if ($this->option('apply') && ! self::mayPublish($database)) {
            $this->error('Use the primary dashboard with matching DB_DATABASE and DB_MASTER_DATABASE.');

            return self::FAILURE;
        }

        $lock = 'services:deploy:'.substr(hash('sha256', $database), 0, 40);
        if ((int) DB::scalar('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            $this->error('Another service deployment is running.');

            return self::FAILURE;
        }
        try {
            ['paths' => $paths, 'missing' => $missing] = $this->inspect();
            foreach ($paths as $path) {
                $this->line('Pending '.basename($path));
            }
            $this->line("Missing catalogue services: $missing");
            if (! $this->option('apply')) {
                $this->info('Check complete. Back up the database, then run php scripts/deploy-services.php --apply.');

                return self::SUCCESS;
            }

            if ($paths && $this->call('migrate', ['--force' => true, '--path' => $paths]) !== self::SUCCESS) {
                throw new RuntimeException('Catalogue migration failed. Check migration status before retrying.');
            }
            if ($this->pendingMigrations()) {
                throw new RuntimeException('Catalogue migrations are incomplete.');
            }

            DB::transaction(function () use ($database, $cards): void {
                foreach (['services:publish-standard', 'services:publish-specialists'] as $command) {
                    if ($this->call($command, ['--publish' => true, '--deploy-database' => $database]) !== self::SUCCESS) {
                        throw new RuntimeException("Publication failed for $command.");
                    }
                }
                $published = $cards->published();
                $specialists = SpecialistReview::enabled();
                $this->checkServices();
                $tiers = array_sum(array_map(fn (array $card): int => count($card['rates']), $published));
                if (count($published) !== 19 || count($specialists) !== 16 || $tiers !== 57) {
                    throw new RuntimeException('Expected 19 standard services with 57 tiers and 16 specialist services. Check existing drafts and withdrawals.');
                }
            });

            // OPcache's file override can report deleted Blade, route and config files as present after redirect.
            if (function_exists('opcache_invalidate') && ini_get('opcache.enable_file_override')) {
                $views = config('view.compiled') ? (glob(config('view.compiled').'/*.php') ?: []) : [];
                foreach ([app()->getCachedConfigPath(), app()->getCachedRoutesPath(), ...$views] as $file) {
                    if (is_file($file)) {
                        opcache_invalidate($file, true);
                    }
                }
            }
            foreach (['config:clear', 'route:clear', 'view:clear'] as $command) {
                if ($this->call($command) !== self::SUCCESS) {
                    throw new RuntimeException("Catalogue saved. Retry $command before serving traffic.");
                }
            }
            $this->info('Verified 19 standard services, 57 price tiers and 16 specialist services. Existing service prices were preserved.');
            $this->info('Available services including active legacy entries: '.(Service::where('active', true)->count() + 35));

            return self::SUCCESS;
        } finally {
            DB::scalar('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @return list<string> */
    private function pendingMigrations(): array
    {
        foreach (['users', 'applications', 'services', 'migrations'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Missing $table. This release requires an existing dashboard.");
            }
        }
        $ran = DB::table('migrations')->pluck('migration')->all();
        $paths = [];
        foreach (self::MIGRATIONS as $name => $tables) {
            $path = "database/migrations/$name.php";
            if (! is_file(base_path($path))) {
                throw new RuntimeException("Missing $path.");
            }
            $installed = in_array($name, $ran, true);
            foreach ($tables as $table => $columns) {
                if (Schema::hasTable($table) !== $installed || ($installed && ! Schema::hasColumns($table, $columns))) {
                    throw new RuntimeException("Check $table against $name. Schema and migration history disagree.");
                }
            }
            if (! $installed) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    private function checkServices(): int
    {
        $cards = Schema::hasTable('service_rate_cards') ? DB::table('service_rate_cards')->get()->keyBy('slug') : collect();
        $services = Service::where('slug', 'like', ServiceRateCard::PREFIX.'%')->get()->keyBy('slug');
        $missing = 0;
        foreach (config('service_previews') as $slug => $definition) {
            $card = $cards->get($slug);
            $service = $services->get(ServiceRateCard::PREFIX.$slug);
            if (! $service && ! $card) {
                $missing++;

                continue;
            }
            if (! $card || ! $service || $service->active || $service->id !== $card->service_id
                || $definition['review'] !== ($card->published === null)) {
                throw new RuntimeException("Review $slug before deploying. Existing drafts, withdrawals and conflicting services are protected.");
            }
        }

        return $missing;
    }
}
