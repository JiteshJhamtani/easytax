<?php

use App\Models\User;
use App\Services\RazorpayService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

$dir = getenv('JOURNEY_DIR');
if (! in_array(PHP_SAPI, ['cli', 'cli-server'], true) || ! is_string($dir)
    || ! preg_match('#^/tmp/et-person\.[a-zA-Z0-9]+$#D', $dir) || realpath($dir) !== $dir
    || getenv('DB_SOCKET') !== $dir.'/db.sock' || getenv('DB_DATABASE') !== 'et_price_test'
    || ! getenv('JOURNEY_TOKEN') || getenv('APP_ENV') !== 'testing') {
    exit(1);
}
if (PHP_SAPI === 'cli-server') {
    if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1' || ! hash_equals(getenv('JOURNEY_TOKEN'), $_SERVER['HTTP_X_JOURNEY'] ?? '')) {
        http_response_code(403);
        exit;
    }
    foreach (json_decode(getenv('JOURNEY_LIMITS'), true, flags: JSON_THROW_ON_ERROR) as $setting => $expected) {
        if (ini_get($setting) !== $expected) {
            http_response_code(500);
            exit('Unexpected PHP limit for '.$setting);
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $part = str_ends_with($_SERVER['REQUEST_URI'], '/draft/part');
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ini_parse_quantity(ini_get('post_max_size')) || count($_FILES) > ($part ? 1 : 0)) {
            http_response_code(413);
            exit;
        }
    }
    $asset = realpath(__DIR__.'/../../../public'.parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    if ($asset && str_starts_with($asset, realpath(__DIR__.'/../../../public').'/') && preg_match('/\.(css|js|woff2?|png|jpe?g|svg|ico|webp)$/i', $asset)) {
        return false;
    }
    if (! str_starts_with($_SERVER['REQUEST_URI'], '/livewire-') && preg_match('/\.(css|js|woff2?|png|jpe?g|svg|ico|webp)$/i', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
        http_response_code(404);
        exit;
    }
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = realpath(__DIR__.'/../../../public/index.php');
}
$base = dirname(__DIR__, 3);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function () use ($dir): void {
    $db = config('database.connections.mysql');
    if ($db['unix_socket'] !== $dir.'/db.sock' || $db['database'] !== 'et_price_test' || ! empty($db['url'])) {
        exit(2);
    }
    foreach (array_keys(config('database.connections')) as $name) {
        config(["database.connections.$name" => $db]);
    }
    config(['app.env' => 'local', 'app.debug' => false, 'session.driver' => 'file', 'session.files' => $dir.'/sessions',
        'session.domain' => null, 'session.secure' => false, 'cache.prefix' => getenv('JOURNEY_RUN'), 'cache.default' => 'database', 'queue.default' => 'sync',
        'mail.default' => 'array', 'broadcasting.default' => 'null', 'filesystems.disks.private.root' => $dir.'/private',
        'filesystems.disks.public.root' => $dir.'/public', 'filesystems.disks.local.root' => $dir.'/local',
        'logging.default' => 'single', 'logging.channels.single.path' => $dir.'/journey.log']);
});
$app->booted(static function () use ($app, $dir): void {
    app(Vite::class)->useHotFile($dir.'/no-vite-server');
    URL::forceScheme('http');
    Notification::fake();
    Http::preventStrayRequests();
    Http::fake([
        'api.postalpincode.in/*' => Http::response([['Status' => 'Success', 'PostOffice' => [['State' => 'Rajasthan', 'District' => 'Jaipur']]]]),
        'ifsc.razorpay.com/*' => Http::response(['BANK' => 'Test Bank', 'BRANCH' => 'Jaipur']),
    ]);
    $app->instance(RazorpayService::class, new class extends RazorpayService
    {
        public function __construct()
        {
            // No live payment client.
        }

        public function createOrder(string $receiptId, int $amountPaise, array $notes = []): array
        {
            $id = 'order_sim_'.$notes['application_id'].(! empty($notes['retry']) ? '_retry' : '');
            file_put_contents(getenv('JOURNEY_DIR').'/'.$id, (string) $amountPaise);

            return ['success' => true, 'currency' => 'INR', 'order_id' => $id, 'amount' => $amountPaise];
        }

        public function verifySignature(string $orderId, string $paymentId, string $signature): bool
        {
            return $paymentId === 'pay_'.$orderId && $signature === 'journey-test' && preg_match('/^order_sim_\d+(?:_retry)?$/D', $orderId);
        }

        public function fetchOrderStatus(string $orderId): ?string
        {
            return 'created';
        }

        public function fetchOrderPayments(string $orderId): array
        {
            return [];
        }

        public function fetchPayment(string $paymentId): ?array
        {
            $order = substr($paymentId, 4);
            if (! preg_match('/^order_sim_\d+(?:_retry)?$/D', $order)) {
                return null;
            }

            return ['id' => $paymentId, 'order_id' => $order, 'amount' => (int) file_get_contents(getenv('JOURNEY_DIR').'/'.$order), 'status' => 'captured', 'currency' => 'INR'];
        }
    });
});
if (PHP_SAPI === 'cli') {
    $app->make(Kernel::class)->bootstrap();
    if (DB::selectOne('SELECT @@datadir AS dir')->dir !== $dir.'/data/') {
        exit(3);
    }
    $roles = ['AGENT', 'TEAM', 'ADMIN'];
    if (getenv('JOURNEY_CATALOGUE')) {
        foreach (['services:publish-standard', 'services:publish-specialists'] as $command) {
            if (Artisan::call($command, ['--publish' => true]) !== 0) {
                throw new RuntimeException(Artisan::output());
            }
        }
        $roles = [...$roles, 'AGENT2', 'AGENT3', 'AGENT4'];
    }
    foreach ($roles as $role) {
        $user = User::factory()->create(['role' => rtrim($role, '234'), 'name' => 'QA '.$role, 'email' => strtolower($role).'.'.getenv('JOURNEY_RUN').'@example.test', 'password' => bcrypt(getenv('JOURNEY_SECRET')), 'is_active' => true]);
        $ids[$role] = $user->id;
    }
    echo json_encode($ids);
    exit;
}
$app->handleRequest(Request::capture());
