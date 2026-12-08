<?php

namespace App\Http\Middleware;

use App\Services\LeakShield\LeakShieldAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * leakshield:<permission> — LeakShield's role-based access control (config/leakshield.php). A role without LeakShield
 * access is sent to its own dashboard; a LeakShield role without this permission gets 403.
 */
class EnsureLeakShieldPermission
{
    public function handle(Request $request, Closure $next, string $permission = 'view'): Response
    {
        $user = $request->user();

        if (!LeakShieldAccess::canView($user)) {
            return $request->expectsJson()
                ? response()->json(['message' => 'LeakShield is not available for your role.'], 403)
                : redirect('/');
        }

        if (!LeakShieldAccess::can($user, $permission)) {
            abort(403, 'Your LeakShield role does not allow this action.');
        }

        return $next($request);
    }
}
