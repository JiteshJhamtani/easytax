<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\AgentCreatorMiddleware;
use App\Http\Middleware\AgentMiddleware;
use App\Http\Middleware\LoadSidebarMenu;
use App\Http\Middleware\MarketerMiddleware;
use App\Http\Middleware\ParentAgentOnlyMiddleware;
use App\Http\Middleware\RestrictToB2BDomains;
use App\Http\Middleware\SetTenantContext;
use App\Http\Middleware\TeamMiddleware;
use App\Http\Middleware\VerifyExternalIntakeSecret;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {

        $middleware->trustProxies(at: '*');
        $middleware->append(SetTenantContext::class);

        $middleware->alias([
            'agent' => AgentMiddleware::class,
            'agent_creator' => AgentCreatorMiddleware::class,
            'admin' => AdminMiddleware::class,
            'sidebar' => LoadSidebarMenu::class,
            'team' => TeamMiddleware::class,
            'marketer' => MarketerMiddleware::class,
            'b2b.only' => RestrictToB2BDomains::class,
            'parent_agent_only' => ParentAgentOnlyMiddleware::class,
            'external.intake' => VerifyExternalIntakeSecret::class,
        ]);

        $middleware->redirectUsersTo(fn (Request $request) => match (strtoupper($request->user()->role ?? 'AGENT')) {
            'ADMIN', 'SUPER_ADMIN', 'SUB-ADMIN' => route('admin.dashboard'),
            'TEAM' => route('team.dashboard'),
            'MARKETER' => route('marketer.dashboard'), // Fixes your marketers too!
            'AGENT_CREATOR' => route('agent-creator.dashboard'),
            default => route('agent.dashboard'), // Agents and anyone else
        }
        );

        $middleware->validateCsrfTokens(except: [
            'payment/webhook',
            'api/v1/applications/external-intake',
            'api/applications/external-intake',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['it_password', 'gst_portal_password']);
    })->create();
