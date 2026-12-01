<?php

use App\Models\User;
use App\Models\UserOtp;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordChangeOtpNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Notification::fake();
});

/**
 * Request an OTP as the given user and return the code captured from the faked notification.
 */
function requestPasswordOtp(User $user): string
{
    test()->actingAs($user)->postJson(route('user-password.otp.send'))->assertOk();

    $code = null;

    Notification::assertSentTo($user, PasswordChangeOtpNotification::class, function ($notification) use (&$code) {
        $code = $notification->code;

        return true;
    });

    return $code;
}

function verifyPasswordOtp(User $user, string $code)
{
    return test()->actingAs($user)->postJson(route('user-password.otp.verify'), ['code' => $code]);
}

function changePassword(
    User $user,
    string $password = 'new-password',
    ?string $confirmation = null,
    ?string $currentPassword = 'password',
) {
    $payload = [
        'password' => $password,
        'password_confirmation' => $confirmation ?? $password,
    ];

    if ($currentPassword !== null) {
        $payload['current_password'] = $currentPassword;
    }

    return test()->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), $payload);
}

function otpRows(User $user)
{
    return UserOtp::query()
        ->where('user_id', $user->id)
        ->where('purpose', UserOtp::PURPOSE_PASSWORD_CHANGE);
}

// ---------------------------------------------------------------------------
// OTP request
// ---------------------------------------------------------------------------

test('authenticated user can request an otp sent to their registered email', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->postJson(route('user-password.otp.send'));

    $response->assertOk()->assertJson(['success' => true]);

    $code = null;
    Notification::assertSentTo($user, PasswordChangeOtpNotification::class, function ($notification, $channels, $notifiable) use ($user, &$code) {
        $code = $notification->code;

        return $channels === ['mail'] && $notifiable->routeNotificationFor('mail') === $user->email;
    });
    Notification::assertSentTimes(PasswordChangeOtpNotification::class, 1);

    expect($code)->toMatch('/^\d{6}$/')
        ->and($response->getContent())->not->toContain($code);

    $otp = otpRows($user)->sole();

    expect($otp->code_hash)->not->toBe($code)
        ->and(Hash::check($code, $otp->code_hash))->toBeTrue()
        ->and((int) round(now()->diffInMinutes($otp->expires_at)))->toBe(10)
        ->and($otp->attempt_count)->toBe(0)
        ->and($otp->verified_at)->toBeNull();
});

test('resend cooldown is enforced and resending invalidates the previous code', function () {
    $user = User::factory()->create();
    $firstCode = requestPasswordOtp($user);

    $this->actingAs($user)->postJson(route('user-password.otp.send'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code');

    $this->travel(61)->seconds();
    Notification::fake();
    $secondCode = requestPasswordOtp($user);

    expect(otpRows($user)->count())->toBe(1);

    if ($firstCode !== $secondCode) {
        verifyPasswordOtp($user, $firstCode)->assertUnprocessable();
    }

    verifyPasswordOtp($user, $secondCode)->assertOk();
});

test('otp request is rate limited per user', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($user)->postJson(route('user-password.otp.send'))->assertOk();
        $this->travel(61)->seconds();
    }

    $this->actingAs($user)->postJson(route('user-password.otp.send'))->assertTooManyRequests();
});

test('guests cannot request or verify an otp', function () {
    $this->postJson(route('user-password.otp.send'))->assertUnauthorized();
    $this->postJson(route('user-password.otp.verify'), ['code' => '123456'])->assertUnauthorized();

    Notification::assertNothingSent();
});

// ---------------------------------------------------------------------------
// OTP verification
// ---------------------------------------------------------------------------

test('correct otp establishes server side verification', function () {
    $user = User::factory()->create();
    $code = requestPasswordOtp($user);

    verifyPasswordOtp($user, $code)->assertOk()->assertJson(['success' => true]);

    expect(otpRows($user)->sole()->verified_at)->not->toBeNull();

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('passwordChange.status', 'verified'));
});

test('incorrect otp fails and counts the attempt', function () {
    $user = User::factory()->create();
    $code = requestPasswordOtp($user);
    $wrong = $code === '000000' ? '111111' : '000000';

    verifyPasswordOtp($user, $wrong)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code' => 'incorrect']);

    $otp = otpRows($user)->sole();
    expect($otp->attempt_count)->toBe(1)->and($otp->verified_at)->toBeNull();
});

test('otp must be six digits', function () {
    $user = User::factory()->create();
    requestPasswordOtp($user);

    verifyPasswordOtp($user, '12ab')->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('expired otp fails', function () {
    $user = User::factory()->create();
    $code = requestPasswordOtp($user);

    $this->travel(11)->minutes();

    verifyPasswordOtp($user, $code)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code' => 'expired']);
});

test('attempt limit locks the otp even for the correct code', function () {
    $user = User::factory()->create();
    $code = requestPasswordOtp($user);
    $wrong = $code === '000000' ? '111111' : '000000';

    for ($i = 0; $i < 5; $i++) {
        verifyPasswordOtp($user, $wrong)->assertUnprocessable();
    }

    verifyPasswordOtp($user, $code)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code' => 'Too many']);

    expect(otpRows($user)->sole()->verified_at)->toBeNull();
});

test('verification is rate limited per user', function () {
    $user = User::factory()->create();
    requestPasswordOtp($user);

    for ($i = 0; $i < 10; $i++) {
        verifyPasswordOtp($user, '999999')->assertUnprocessable();
    }

    verifyPasswordOtp($user, '999999')->assertTooManyRequests();
});

test('another user cannot use an otp', function () {
    $owner = User::factory()->create();
    $attacker = User::factory()->create();
    $code = requestPasswordOtp($owner);

    verifyPasswordOtp($attacker, $code)->assertUnprocessable();

    $otp = otpRows($owner)->sole();
    expect($otp->verified_at)->toBeNull()->and($otp->attempt_count)->toBe(0);
});

test('consumed otp cannot be reused', function () {
    $user = User::factory()->create();
    $code = requestPasswordOtp($user);
    verifyPasswordOtp($user, $code)->assertOk();
    changePassword($user)->assertSessionHasNoErrors();

    verifyPasswordOtp($user, $code)->assertUnprocessable();
    changePassword($user, 'another-password', null, 'new-password')
        ->assertSessionDoesntHaveErrors('current_password')
        ->assertSessionHasErrors('otp');

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

// ---------------------------------------------------------------------------
// Password update
// ---------------------------------------------------------------------------

test('password cannot change without otp verification', function () {
    $user = User::factory()->create();

    changePassword($user)->assertSessionHasErrors('otp')->assertRedirect(route('security.edit'));

    $code = requestPasswordOtp($user);
    changePassword($user)->assertSessionHasErrors('otp');

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue()
        ->and($code)->toMatch('/^\d{6}$/');
});

test('correct current password without otp verification is rejected', function () {
    $user = User::factory()->create();

    changePassword($user)
        ->assertSessionDoesntHaveErrors('current_password')
        ->assertSessionHasErrors('otp');

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
    Notification::assertNotSentTo($user, PasswordChangedNotification::class);
});

test('password change without current password is rejected and keeps the verification', function () {
    $user = User::factory()->create();
    verifyPasswordOtp($user, requestPasswordOtp($user))->assertOk();

    changePassword($user, 'new-password', null, null)->assertSessionHasErrors('current_password');

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue()
        ->and(otpRows($user)->sole()->used_at)->toBeNull();
});

test('incorrect current password is rejected and keeps the verification', function () {
    $user = User::factory()->create();
    verifyPasswordOtp($user, requestPasswordOtp($user))->assertOk();

    changePassword($user, 'new-password', null, 'wrong-password')
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('security.edit'));

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue()
        ->and(otpRows($user)->sole()->used_at)->toBeNull();
    Notification::assertNotSentTo($user, PasswordChangedNotification::class);

    // The same verification still works once the correct current password is given.
    changePassword($user)->assertSessionHasNoErrors();
    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue()
        ->and(otpRows($user)->sole()->used_at)->not->toBeNull();
});

test('password cannot change with an expired verification', function () {
    $user = User::factory()->create();
    verifyPasswordOtp($user, requestPasswordOtp($user))->assertOk();

    $this->travel(11)->minutes();

    changePassword($user)->assertSessionHasErrors('otp');
    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});

test('password cannot change using another users verification', function () {
    $owner = User::factory()->create();
    $attacker = User::factory()->create();
    verifyPasswordOtp($owner, requestPasswordOtp($owner))->assertOk();

    changePassword($attacker)->assertSessionHasErrors('otp');

    expect(Hash::check('password', $attacker->refresh()->password))->toBeTrue()
        ->and(otpRows($owner)->sole()->used_at)->toBeNull();
});

test('verified user can change password and authorization is consumed', function () {
    $user = User::factory()->create();
    $originalRememberToken = $user->remember_token;
    verifyPasswordOtp($user, requestPasswordOtp($user))->assertOk();

    changePassword($user)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    $user->refresh();
    expect($user->password)->not->toBe('new-password')
        ->and(Hash::check('new-password', $user->password))->toBeTrue()
        ->and($user->remember_token)->not->toBe($originalRememberToken)
        ->and(otpRows($user)->sole()->used_at)->not->toBeNull();

    Notification::assertSentTo($user, PasswordChangedNotification::class);

    changePassword($user, 'third-password', null, 'new-password')
        ->assertSessionDoesntHaveErrors('current_password')
        ->assertSessionHasErrors('otp');
    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('failed password validation does not consume the verification', function () {
    $user = User::factory()->create();
    verifyPasswordOtp($user, requestPasswordOtp($user))->assertOk();

    changePassword($user, 'new-password', 'mismatch')->assertSessionHasErrors('password');
    changePassword($user, '')->assertSessionHasErrors('password');

    expect(otpRows($user)->sole()->used_at)->toBeNull();
    Notification::assertNotSentTo($user, PasswordChangedNotification::class);

    changePassword($user)->assertSessionHasNoErrors();
    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('existing password strength rules are applied', function () {
    Password::defaults(fn () => Password::min(12));

    $user = User::factory()->create();
    verifyPasswordOtp($user, requestPasswordOtp($user))->assertOk();

    changePassword($user, 'short')->assertSessionHasErrors('password');
    expect(otpRows($user)->sole()->used_at)->toBeNull();

    Password::defaults(fn () => null);
});

test('password change removes the users other database sessions only', function () {
    config(['session.driver' => 'database']);

    $user = User::factory()->create();
    $other = User::factory()->create();

    DB::table('sessions')->insert([
        ['id' => 'other-device', 'user_id' => $user->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
        ['id' => 'someone-else', 'user_id' => $other->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
    ]);

    verifyPasswordOtp($user, requestPasswordOtp($user))->assertOk();
    changePassword($user)->assertSessionHasNoErrors();

    expect(DB::table('sessions')->where('id', 'other-device')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'someone-else')->exists())->toBeTrue();
});

test('security page exposes workflow state without code data', function () {
    $user = User::factory()->create();
    requestPasswordOtp($user);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('passwordChange.status', 'code_sent')
            ->where('passwordChange.resend_available_in', 60)
            ->missing('passwordChange.code_hash'));
});
