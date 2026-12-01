<?php

namespace App\Http\Middleware;

use App\Support\Access;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Role-based access to the app's pages (see App\Support\Access): the page's permission comes from its URL,
 * or from the middleware parameter (`access:module.pnr_settings`). Without it, the user goes back to their
 * own first page with a message (AJAX calls get a 403). Banned members are signed out at once.
 */
class CheckAccess
{
    public function handle(Request $request, Closure $next, ?string $permission = null)
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->guest(route('login'));
        }

        if (strcasecmp((string) $user->status, 'Banned') === 0) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'Your account has been banned. Please ask an admin.']);
        }

        $permission = $permission ?? Access::permissionForPath($request->path());
        if (Access::allows($user, $permission)) {
            return $next($request);
        }

        $message = 'Your role (' . (Access::ROLES[Access::roleOf($user)] ?? 'no role') . ') can’t open ' . Access::label($permission) . '.';
        if ($request->expectsJson()) {
            abort(403, $message);
        }

        $home = Access::homeUrl($user);
        if ($home === null || url($home) === $request->url()) {
            abort(403, 'Your role has no modules yet. Please ask an admin.');
        }
        toastr()->error($message);

        return redirect($home);
    }
}
