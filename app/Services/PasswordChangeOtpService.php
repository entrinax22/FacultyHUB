<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\UserOtp;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordChangeOtpNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Email OTP lifecycle for authenticated password changes.
 *
 * The verified OTP row itself is the server-side authorization to change the
 * password: it is valid only for its owner, for a short window after
 * verification, and only until it is marked used.
 */
class PasswordChangeOtpService
{
    public const EXPIRES_IN_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const VERIFIED_WINDOW_MINUTES = 10;

    /**
     * Issue a new code, replacing any previous code for this user, and email it.
     *
     * @throws ValidationException when the resend cooldown is still active.
     */
    public function issue(User $user): UserOtp
    {
        [$otp, $code] = DB::transaction(function () use ($user): array {
            // Serialize concurrent issue requests for the same user.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $latest = $this->query($user)->whereNull('used_at')->latest('id')->first();
            $wait = $latest ? $this->secondsUntilResend($latest) : 0;

            if ($wait > 0) {
                throw ValidationException::withMessages([
                    'code' => __('Please wait :seconds seconds before requesting a new code.', ['seconds' => $wait]),
                ]);
            }

            $this->query($user)->delete();

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            $otp = UserOtp::create([
                'user_id' => $user->id,
                'purpose' => UserOtp::PURPOSE_PASSWORD_CHANGE,
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(self::EXPIRES_IN_MINUTES),
                'attempt_count' => 0,
                'last_sent_at' => now(),
            ]);

            return [$otp, $code];
        });

        try {
            $user->notify(new PasswordChangeOtpNotification($code, self::EXPIRES_IN_MINUTES));
        } catch (Throwable $e) {
            // An undelivered code must not block an immediate retry via the cooldown.
            $otp->delete();

            throw $e;
        }

        return $otp;
    }

    /**
     * Verify a submitted code against the user's active OTP.
     *
     * @throws ValidationException when the code is missing, expired, locked, or wrong.
     */
    public function verify(User $user, string $code): void
    {
        // Attempt increments must be committed even when verification fails,
        // so the outcome is resolved inside the transaction and thrown after it.
        $outcome = DB::transaction(function () use ($user, $code): string {
            // Same lock order as issue() and changePassword() (user row, then OTP
            // rows) so verify, resend and change for one user fully serialize.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $otp = $this->query($user)
                ->whereNull('used_at')
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $otp) {
                return 'missing';
            }

            if ($otp->expires_at->isPast()) {
                return 'expired';
            }

            if ($otp->attempt_count >= self::MAX_ATTEMPTS) {
                return 'locked';
            }

            $otp->increment('attempt_count');

            if (! Hash::check($code, $otp->code_hash)) {
                return $otp->attempt_count >= self::MAX_ATTEMPTS ? 'locked' : 'invalid';
            }

            $otp->forceFill(['verified_at' => now()])->save();

            return 'verified';
        });

        if ($outcome === 'verified') {
            return;
        }

        throw ValidationException::withMessages([
            'code' => match ($outcome) {
                'expired' => __('This verification code has expired. Request a new code.'),
                'locked' => __('Too many incorrect attempts. Request a new code.'),
                'invalid' => __('The verification code is incorrect.'),
                default => __('No active verification code. Request a new code.'),
            },
        ]);
    }

    /**
     * Change the password using a verified, unused OTP, consuming it. With the
     * email code switched off, no OTP is needed and no alert is sent.
     *
     * @throws ValidationException when a code is required and none is verified.
     */
    public function changePassword(User $user, string $password): void
    {
        $requiresCode = AppSetting::current()->require_password_change_code;

        DB::transaction(function () use ($user, $password, $requiresCode): void {
            // Lock the user row first, matching issue(), so concurrent resend and
            // password-change requests cannot deadlock on opposite lock order.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $otp = $this->authorizationQuery($user)->latest('id')->lockForUpdate()->first();

            if (! $otp && $requiresCode) {
                throw ValidationException::withMessages([
                    'otp' => __('Verify the code sent to your email before changing your password.'),
                ]);
            }

            $user->forceFill(['password' => $password]);
            $user->setRememberToken(Str::random(60));
            $user->save();

            $otp?->forceFill(['used_at' => now()])->save();

            $this->query($user)->when($otp, fn ($query) => $query->whereKeyNot($otp->id))->delete();
        });

        if (! $requiresCode) {
            return;
        }

        try {
            $user->notify(new PasswordChangedNotification);
        } catch (Throwable $e) {
            // The password change has already succeeded; do not report it as failed.
            report($e);
        }
    }

    /**
     * Current workflow state for the Security page (never includes code data).
     *
     * @return array{status: 'idle'|'code_sent'|'verified', resend_available_in: int}
     */
    public function state(User $user): array
    {
        $otp = $this->query($user)->whereNull('used_at')->latest('id')->first();

        if (! $otp) {
            return ['status' => 'idle', 'resend_available_in' => 0];
        }

        $status = match (true) {
            $otp->verified_at !== null => $otp->verified_at->gt(now()->subMinutes(self::VERIFIED_WINDOW_MINUTES))
                ? 'verified'
                : 'idle',
            $otp->expires_at->isFuture() && $otp->attempt_count < self::MAX_ATTEMPTS => 'code_sent',
            default => 'idle',
        };

        return ['status' => $status, 'resend_available_in' => $this->secondsUntilResend($otp)];
    }

    private function query(User $user): Builder
    {
        return UserOtp::query()
            ->where('user_id', $user->id)
            ->where('purpose', UserOtp::PURPOSE_PASSWORD_CHANGE);
    }

    private function authorizationQuery(User $user): Builder
    {
        return $this->query($user)
            ->whereNull('used_at')
            ->whereNotNull('verified_at')
            ->where('verified_at', '>', now()->subMinutes(self::VERIFIED_WINDOW_MINUTES));
    }

    private function secondsUntilResend(UserOtp $otp): int
    {
        return max(0, $otp->last_sent_at->getTimestamp() + self::RESEND_COOLDOWN_SECONDS - now()->getTimestamp());
    }
}
