<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePanelAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure()) {
            return response()->json(['message' => 'HTTPS is required.'], 403, ['Cache-Control' => 'no-store']);
        }

        $limitKey = 'admin-api-login:'.$request->ip();
        if (RateLimiter::tooManyAttempts($limitKey, 10)) {
            return response()->json(['message' => 'Too many authentication attempts.'], 429, [
                'Retry-After' => RateLimiter::availableIn($limitKey),
                'Cache-Control' => 'no-store',
            ]);
        }

        $guard = Auth::guard('web');
        $email = $request->getUser();
        $password = $request->getPassword();
        if (! is_string($email) || ! is_string($password) || $password === '' ||
            ! $guard->once(['email' => $email, 'password' => $password])) {
            RateLimiter::hit($limitKey, 60);

            return response()->json(['message' => 'Invalid admin credentials.'], 401, ['Cache-Control' => 'no-store']);
        }

        if (! $guard->user()->canAccessPanel(Filament::getPanel('admin'))) {
            return response()->json(['message' => 'Access denied.'], 403, ['Cache-Control' => 'no-store']);
        }

        $videoUpload = $request->isMethod('POST') && $request->routeIs('tutorials.admin.store', 'tutorials.admin.update')
            && str_starts_with(strtolower($request->header('Content-Type', '')), 'multipart/form-data;');
        if (! $request->isMethodSafe() && ($request->query->count() > 0 ||
            (! $videoUpload && $request->getContent() !== '' && ! $request->isJson()))) {
            return response()->json(['message' => 'Send admin changes in a JSON body.'], 415, ['Cache-Control' => 'no-store']);
        }

        RateLimiter::clear($limitKey);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
