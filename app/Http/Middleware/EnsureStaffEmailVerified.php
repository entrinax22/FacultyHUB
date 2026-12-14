<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For pages that stay open to unverified students: faculty and admins still
 * have to verify.
 */
class EnsureStaffEmailVerified
{
    public function __construct(private EnsureEmailIsVerified $verified) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isStudent()) {
            return $next($request);
        }

        return $this->verified->handle($request, $next);
    }
}
