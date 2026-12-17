<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\AppSetting;
use App\Services\PasswordChangeOtpService;
use App\Support\PasswordHint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;
use Throwable;

class SecurityController extends Controller implements HasMiddleware
{
    /**
     * Get the middleware that should be assigned to the controller.
     */
    public static function middleware(): array
    {
        return Features::canManageTwoFactorAuthentication()
            && Features::optionEnabled(Features::twoFactorAuthentication(), 'confirmPassword')
                ? [new Middleware('password.confirm', only: ['edit'])]
                : [];
    }

    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request, PasswordChangeOtpService $otps): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'passwordChange' => $otps->state($request->user()),
            'requiresPasswordCode' => AppSetting::current()->require_password_change_code,
            'passwordHint' => PasswordHint::text(),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/Security', $props);
    }

    /**
     * Email a password-change verification code to the authenticated user.
     */
    public function sendPasswordOtp(Request $request, PasswordChangeOtpService $otps): JsonResponse
    {
        abort_unless(AppSetting::current()->require_password_change_code, 404);

        try {
            $otps->issue($request->user());

            return response()->json([
                'success' => true,
                'message' => __('A verification code has been sent to your registered email address.'),
                'data' => [
                    'resend_available_in' => PasswordChangeOtpService::RESEND_COOLDOWN_SECONDS,
                    'expires_in_minutes' => PasswordChangeOtpService::EXPIRES_IN_MINUTES,
                ],
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => __('The verification code could not be sent. Please try again.'),
                'data' => null,
            ], 500);
        }
    }

    /**
     * Verify the password-change code for the authenticated user.
     */
    public function verifyPasswordOtp(Request $request, PasswordChangeOtpService $otps): JsonResponse
    {
        abort_unless(AppSetting::current()->require_password_change_code, 404);

        $validated = $request->validate([
            'code' => ['required', 'string', 'digits:6'],
        ]);

        $otps->verify($request->user(), $validated['code']);

        return response()->json([
            'success' => true,
            'message' => __('Code verified. You can now set a new password.'),
            'data' => [
                'verified_window_minutes' => PasswordChangeOtpService::VERIFIED_WINDOW_MINUTES,
            ],
        ]);
    }

    /**
     * Update the user's password after a verified email code.
     */
    public function update(PasswordUpdateRequest $request, PasswordChangeOtpService $otps): RedirectResponse
    {
        $otps->changePassword($request->user(), $request->validated('password'));

        // Issue a new session ID and destroy the old session record, so a
        // previously captured session ID stops working; the user stays signed in.
        $request->session()->regenerate(true);

        $this->logoutOtherSessions($request);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }

    /**
     * Remove the user's other database-backed sessions, keeping the current one.
     */
    private function logoutOtherSessions(Request $request): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->where('id', '!=', $request->session()->getId())
            ->delete();
    }
}
