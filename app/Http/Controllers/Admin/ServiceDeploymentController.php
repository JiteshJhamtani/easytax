<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\DeployServiceCatalogue;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ServiceDeploymentController extends Controller
{
    public function __invoke(Request $request, DeployServiceCatalogue $deployment): Response|RedirectResponse
    {
        abort_unless($request->user()->isActive() && $request->user()->canViewSystemHealth(), 403);
        $apply = $request->isMethod('post');
        if ($apply) {
            abort_unless($request->post('apply') === 'services', 422);
        }

        try {
            $status = $deployment->inspect();
            if ($apply) {
                if (Artisan::call('services:deploy', ['--apply' => true, '--no-interaction' => true]) !== 0) {
                    throw new RuntimeException('Service deployment failed.');
                }
                Log::info('Service catalogue deployment completed', [
                    'admin_id' => $request->user()->id,
                    'database' => $status['database'],
                    'added' => $status['missing'],
                ]);

                return to_route('admin.service-deployment')->with('services_updated', true);
            }

            return response()->view('admin.service-deployment', compact('status'))
                ->header('Cache-Control', 'private, no-store');
        } catch (Throwable $error) {
            report($error);

            return response()->view('admin.service-deployment', [
                'failure' => get_class($error) === RuntimeException::class && ! $apply
                    ? $error->getMessage()
                    : 'Check the application log and the database before retrying.',
            ], 503)->header('Cache-Control', 'private, no-store');
        }
    }
}
