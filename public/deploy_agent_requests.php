<?php
/**
 * EasyTax - Agent Registration & Approval Schema Deployer
 *
 * Runs pending migrations (creates agent_requests table) and clears caches without SSH.
 *
 * URL:
 * https://your-domain.com/deploy_agent_requests.php?token=easytax_agent_reg_2026
 */
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

@set_time_limit(180);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

define('LARAVEL_START', microtime(true));

try {
    require __DIR__.'/../vendor/autoload.php';
    $app = require_once __DIR__.'/../bootstrap/app.php';

    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
} catch (Throwable $e) {
    http_response_code(500);
    echo '<pre>Bootstrap Error: '.htmlspecialchars($e->getMessage()).'</pre>';
    exit(1);
}

$expectedToken = 'easytax_agent_reg_2026';
$providedToken = $_GET['token'] ?? $_POST['token'] ?? null;
$isAuthorized = is_string($providedToken) && hash_equals($expectedToken, $providedToken);

if (! $isAuthorized) {
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><title>Access Denied</title></head><body style="font-family:sans-serif;padding:40px;">';
    echo '<h2 style="color:#dc2626;">Access Denied</h2><p>Provide a valid <code>?token=...</code> query parameter.</p>';
    echo '</body></html>';
    exit;
}

$logs = [];
$log = function (string $message, string $status = 'info') use (&$logs): void {
    $logs[] = ['message' => $message, 'status' => $status];
};

try {
    $log('Starting Agent Registration DB & Cache update...', 'info');

    try {
        Artisan::call('migrate', ['--force' => true]);
        $output = trim(Artisan::output());
        $log('Artisan migrate: '.($output !== '' ? $output : 'Nothing to migrate.'), 'ok');
    } catch (Throwable $e) {
        $log('Artisan migrate warning: '.$e->getMessage(), 'warn');
    }

    if (! Schema::hasTable('agent_requests')) {
        Schema::create('agent_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->index();
            $table->string('mobile_number', 20)->nullable();
            $table->string('password')->nullable();
            $table->string('status', 20)->default('PENDING')->index();
            $table->string('token_hash', 64)->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('approved_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        $log('Created agent_requests table directly via Schema fallback.', 'ok');
    } else {
        Schema::table('agent_requests', function (Blueprint $table) use ($log): void {
            if (! Schema::hasColumn('agent_requests', 'mobile_number')) {
                $table->string('mobile_number', 20)->nullable()->after('email');
                $log('Added mobile_number column to agent_requests.', 'ok');
            }
            $table->string('password')->nullable()->change();
        });
        $log('Verified agent_requests table and columns.', 'ok');
    }

    if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'created_by')) {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('created_by')->nullable()->after('marketer_id')->constrained('users')->nullOnDelete();
        });
        $log('Added created_by column to users.', 'ok');
    } else {
        $log('Verified users.created_by column exists.', 'ok');
    }

    Artisan::call('optimize:clear');
    $log('Cleared Laravel config, route, and view caches.', 'ok');
    $log('Active Mail Config: '.config('mail.default').' | '.config('mail.mailers.smtp.host').':'.config('mail.mailers.smtp.port').' | From: '.config('mail.from.address'), 'info');
} catch (Throwable $e) {
    $log('Fatal error: '.$e->getMessage(), 'err');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>EasyTax - Agent Requests DB Update</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; background: #0f172a; color: #f8fafc; padding: 40px 20px; }
        .card { max-width: 760px; margin: 0 auto; background: #1e293b; border-radius: 12px; padding: 28px; border: 1px solid #334155; }
        h1 { margin: 0 0 8px; font-size: 1.4rem; }
        p { margin: 0 0 20px; color: #94a3b8; font-size: 0.95rem; }
        .log { font-family: monospace; font-size: 0.88rem; padding: 8px 12px; border-radius: 6px; margin-bottom: 8px; background: #0f172a; white-space: pre-wrap; }
        .ok { color: #4ade80; }
        .info { color: #93c5fd; }
        .warn { color: #facc15; }
        .err { color: #f87171; }
    </style>
</head>
<body>
<div class="card">
    <h1>EasyTax - Agent Registration DB Update</h1>
    <p>Execution results for <code>agent_requests</code> migration and cache clear:</p>
    <?php foreach ($logs as $entry) { ?>
        <div class="log <?php echo htmlspecialchars($entry['status']); ?>">
            <?php echo htmlspecialchars($entry['message']); ?>
        </div>
    <?php } ?>
</div>
</body>
</html>
