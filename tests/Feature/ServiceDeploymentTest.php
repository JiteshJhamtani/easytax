<?php

use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

it('rejects publication into a different dashboard master', function (): void {
    config(['database.connections.master_connection.database' => 'other_dashboard']);
    $this->artisan('services:deploy --apply')->assertFailed();
    $this->artisan('services:publish-standard --publish')->assertFailed();
    $this->artisan('services:publish-specialists --publish')->assertFailed();
});

it('preserves the publication guard outside a deliberate release', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    $this->artisan('services:publish-standard --publish')->assertFailed();
    $this->artisan('services:publish-specialists --publish')->assertFailed();
    $this->artisan('services:publish-standard --publish --deploy-database=wrong')->assertFailed();
});

it('checks the release without writing and protects drafts and withdrawals', function (): void {
    $migration = '2026_12_26_182133_create_service_rate_cards_table';
    if (Schema::hasTable('service_rate_cards') && ! DB::table('migrations')->where('migration', $migration)->exists()) {
        expect(fn () => $this->artisan('services:deploy')->run())->toThrow(RuntimeException::class, 'Schema and migration history disagree');
        DB::table('migrations')->insert(['migration' => $migration, 'batch' => 1]);
    }
    $before = Service::count();
    $this->artisan('services:deploy')->expectsOutput('Missing catalogue services: 35')->assertSuccessful();
    expect(Service::count())->toBe($before)->and(DB::table('service_rate_cards')->count())->toBe(0);
    DB::table('service_rate_cards')->insert(['slug' => 'iec-application', 'draft' => '{}']);
    expect(fn () => $this->artisan('services:deploy --apply')->run())->toThrow(RuntimeException::class, 'Review iec-application');
    expect(DB::table('service_rate_cards')->count())->toBe(1)->and(Service::count())->toBe($before);
})->skip(! getenv('UAT_CATALOG_TESTS'), 'Requires the isolated empty publication fixture.');

it('requires a signed-in active full administrator and explicit POST confirmation', function (): void {
    $url = route('admin.service-deployment');
    $this->get($url)->assertRedirect(route('login'));
    foreach ([['AGENT', true], ['SUB-ADMIN', true], ['ADMIN', false]] as [$role, $active]) {
        $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]));
        $this->get($url)->assertForbidden();
        $this->post($url, ['apply' => 'services'])->assertForbidden();
    }
    foreach (['ADMIN', 'SUPER_ADMIN'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
        $this->post($url.'?apply=services')->assertUnprocessable();
    }
    config(['database.connections.master_connection.database' => 'other_dashboard']);
    $this->get($url)->assertStatus(503)->assertSee('Update stopped')->assertDontSee('Run service update');
});

it('runs the public PHP updater in a browser and preserves the original price list on retry', function (): void {
    $dir = getenv('JOURNEY_DIR');
    expect(realpath($dir))->toBe($dir)->and($dir)->toMatch('#^/tmp/et-person\.[a-zA-Z0-9]+$#D')
        ->and(config('database.connections.mysql.unix_socket'))->toBe($dir.'/db.sock');
    $db = config('database.connections.mysql');
    $db['database'] = 'et_web_release';
    expect($db['url'])->toBeEmpty();
    config(['database.connections.release' => $db]);
    $release = DB::connection('release');
    expect($release->selectOne('SELECT @@datadir AS dir')->dir)->toBe($dir.'/data/');
    $original = $release->table('services')->where('active', true)->orderBy('id')->get()->toArray();
    expect($original)->toHaveCount(15);
    $secret = Str::random(32);
    $admin = User::factory()->make(['role' => 'ADMIN', 'is_active' => true, 'password' => bcrypt($secret)]);
    $admin->setConnection('release')->save();
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $host = stream_socket_get_name($socket, false);
    fclose($socket);
    $env = [
        'APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://'.$host,
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'DB_DATABASE' => $db['database'], 'DB_MASTER_DATABASE' => $db['database'],
        'APP_CONFIG_CACHE' => $dir.'/config.php', 'APP_ROUTES_CACHE' => $dir.'/routes.php',
        'APP_SERVICES_CACHE' => $dir.'/services.php', 'APP_PACKAGES_CACHE' => $dir.'/packages.php',
        'VIEW_COMPILED_PATH' => $dir.'/views', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'database',
        'SESSION_DOMAIN' => 'null', 'SESSION_SECURE_COOKIE' => 'false', 'LOG_CHANNEL' => 'stderr',
        'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
    ];
    $server = new Process([PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.enable_file_override=1',
        '-d', 'opcache.file_update_protection=0', '-S', $host, '-t', public_path()], base_path(), $env);
    $server->start();
    try {
        $client = new Process(['node', __DIR__.'/Admin/service-deployment.cjs'], base_path(), [
            'APP_URL' => $env['APP_URL'], 'JOURNEY_EMAIL' => $admin->email, 'JOURNEY_SECRET' => $secret,
        ]);
        $client->setTimeout(40)->run();
        $errors = collect(explode("\n", $server->getErrorOutput()))->filter(fn (string $line): bool => str_contains($line, '.ERROR:'))->implode("\n");
        expect($client->isSuccessful())->toBeTrue($client->getErrorOutput().substr($errors, 0, 1200));
        expect($release->table('services')->where('active', true)->orderBy('id')->get()->toArray())->toEqual($original)
            ->and($release->table('service_rate_cards')->whereNotNull('published')->count())->toBe(19)
            ->and($release->table('service_rate_cards')->whereNull('published')->count())->toBe(16)
            ->and($release->table('services')->where('slug', 'like', 'catalog-%')->count())->toBe(35);
    } finally {
        $server->stop();
    }
})->skip(! getenv('JOURNEY_DEPLOY'), 'Requires a disposable release database and local Chromium.');
