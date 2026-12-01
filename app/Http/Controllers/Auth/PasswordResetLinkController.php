<?php

namespace App\Http\Controllers\Auth;

use App\Services\PasswordResetDiagnosticLogger;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Fortify's reset-link controller, with handling for mail delivery failures.
 *
 * Bound in AppServiceProvider so Fortify's existing `password.email` route,
 * validation, broker, and response contracts remain unchanged.
 */
class PasswordResetLinkController extends FortifyPasswordResetLinkController
{
    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        try {
            return parent::store($request);
        } catch (TransportExceptionInterface $exception) {
            $this->discardUndeliveredToken($request);

            // Controlled fields only. Transport messages can quote recipient
            // addresses (e.g. SMTP "550 <user@domain> rejected"), and a stack trace
            // could expose the reset token passed to the notification.
            Log::error('Password reset email could not be delivered.', [
                'category' => 'mail_transport_failure',
                'exception' => $exception::class,
                'previous' => $exception->getPrevious() ? $exception->getPrevious()::class : null,
                'code' => $exception->getCode(),
            ]);

            app(PasswordResetDiagnosticLogger::class)->record('delivery_failed', true);

            throw ValidationException::withMessages([
                Fortify::email() => __('We could not send the password reset email right now. Please try again in a few minutes.'),
            ]);
        }
    }

    /**
     * Remove the token created for the failed email so the broker's
     * per-user throttle does not silently block an immediate retry.
     */
    private function discardUndeliveredToken(SendPasswordResetLinkRequest $request): void
    {
        $broker = $this->broker();

        // getUser()/deleteToken() exist on Laravel's broker, not on the contract.
        if (! $broker instanceof PasswordBroker) {
            return;
        }

        $user = $broker->getUser($request->only(Fortify::email()));

        if ($user) {
            $broker->deleteToken($user);
        }
    }
}
