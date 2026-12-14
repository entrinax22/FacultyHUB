<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify has no limiter option for registration. The limit is per IP and
 * generous, because a whole class may register from one campus address.
 */
class ThrottleRegistration
{
    public const PER_MINUTE = 30;

    public function __construct(private RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->is('register')) {
            $key = 'register|'.$request->ip();

            if ($this->limiter->tooManyAttempts($key, self::PER_MINUTE)) {
                return response('Too many registration attempts.', 429)
                    ->header('Retry-After', (string) $this->limiter->availableIn($key));
            }

            $this->limiter->hit($key, 60);
        }

        return $next($request);
    }
}
