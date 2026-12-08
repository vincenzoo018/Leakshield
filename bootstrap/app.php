<?php

use App\Http\Middleware\CheckRole;
use App\Http\Middleware\DenyRole;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetTeamUrlDefaults;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->redirectUsersTo(function (Request $request) {
            $user = $request->user();
            if (!$user) return '/login';
            
            $roleName = strtolower($user->role->role_name ?? '');
            return match ($roleName) {
                'admin'           => '/admin',
                'mayor'           => '/mayor',
                'department head' => '/department-head',
                'cart'            => '/cart',
                'receiving clerk' => '/receiving',
                'hr'              => '/hr',
                // LeakShield roles work only in LeakShield
                'data protection officer', 'security analyst' => '/leakshield',
                default           => '/login',
            };
        });

        $middleware->alias([
            'role'     => CheckRole::class,
            'not-role' => DenyRole::class,
            // LeakShield RBAC: leakshield:view, leakshield:scan, leakshield:rules.manage, ...
            'leakshield' => \App\Http\Middleware\EnsureLeakShieldPermission::class,
            // Deactivated / role-less accounts are signed out on their next request
            'active'   => \App\Http\Middleware\EnsureActiveAccount::class,
        ]);

        // Local development: 127.0.0.1 → localhost, where the login captcha (Cloudflare Turnstile) can run
        $middleware->web(prepend: [
            \App\Http\Middleware\RedirectLoopbackToLocalhost::class,
        ]);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SetTeamUrlDefaults::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
