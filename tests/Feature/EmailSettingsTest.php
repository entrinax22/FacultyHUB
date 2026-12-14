<?php

use App\Models\AppSetting;
use App\Models\Student;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

function registration(array $overrides = []): array
{
    return [
        'student_no' => '2026-00001',
        'first_name' => 'Ana',
        'last_name' => 'Cruz',
        'email' => 'ana@example.com',
        'course' => 'BSIT',
        'year_level' => 1,
        'password' => 'password',
        'password_confirmation' => 'password',
        ...$overrides,
    ];
}

function rosterRecord(): Student
{
    return Student::create([
        'student_no' => '2026-00001',
        'first_name' => 'Ana',
        'last_name' => 'Cruz',
        'email' => 'ana@example.com',
        'course' => 'BSIT',
        'year_level' => 1,
    ]);
}

function turnOff(string $setting): void
{
    AppSetting::current()->fill([$setting => false])->save();
}

test('unverified students reach the open pages but not class actions', function () {
    $user = User::factory()->unverified()->create(['role' => 'student']);
    Student::create([...rosterRecord()->only(['first_name', 'last_name', 'course', 'year_level']), 'student_no' => '2026-00002', 'email' => $user->email, 'user_id' => $user->id]);

    $this->actingAs($user);

    $this->get(route('dashboard'))->assertRedirect(route('student.dashboard'));
    $this->get(route('student.dashboard'))->assertOk();
    $this->get(route('profile.edit'))->assertOk();
    $this->post('/my-sections/x/self-enroll')->assertRedirect(route('verification.notice'));
    $this->get('/my-sections/x')->assertRedirect(route('verification.notice'));
});

test('unverified faculty still have to verify', function () {
    turnOff('require_student_email_verification');

    $this->actingAs(User::factory()->unverified()->create(['role' => 'faculty']))
        ->get(route('dashboard'))
        ->assertRedirect(route('verification.notice'));
});

test('with verification off students are not asked, mailed or marked verified', function () {
    Notification::fake();
    turnOff('require_student_email_verification');

    $this->post(route('register.store'), registration());

    $user = User::where('email', 'ana@example.com')->firstOrFail();

    expect($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->email_verified_at)->toBeNull();
    Notification::assertNotSentTo($user, VerifyEmail::class);
});

test('a roster record is linked only when email and student ID both match', function (array $input) {
    $record = rosterRecord();

    $this->post(route('register.store'), registration($input))->assertSessionHasErrors('student_no');

    expect($record->fresh()->user_id)->toBeNull()
        ->and(User::count())->toBe(0);
})->with([
    'other email' => [['email' => 'other@example.com']],
    'other student ID' => [['student_no' => '2026-00009']],
]);

test('a matching sign-up claims the roster record', function () {
    $record = rosterRecord();

    $this->post(route('register.store'), registration())->assertSessionHasNoErrors();

    expect($record->fresh()->user_id)->toBe(User::firstOrFail()->id);
});

test('registration is rate limited', function () {
    foreach (range(1, 30) as $attempt) {
        $this->post(route('register.store'), []);
    }

    $this->post(route('register.store'), [])->assertTooManyRequests();
});

test('an unverified student can correct their email with the current password', function () {
    Notification::fake();
    $user = User::factory()->unverified()->create(['role' => 'student']);

    $this->actingAs($user)
        ->patch(route('verification.email.update'), ['email' => 'new@example.com', 'current_password' => 'wrong'])
        ->assertSessionHasErrors('current_password');

    $this->patch(route('verification.email.update'), ['email' => 'New@example.com', 'current_password' => 'password'])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('new@example.com');
    Notification::assertSentTo($user, VerifyEmail::class);
});

test('password changes need no code once the code is switched off', function () {
    Notification::fake();
    turnOff('require_password_change_code');
    $user = User::factory()->create(['role' => 'student']);

    $this->actingAs($user)->postJson(route('user-password.otp.send'))->assertNotFound();

    $this->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'new-password-1',
        'password_confirmation' => 'new-password-1',
    ])->assertSessionHasNoErrors();

    expect(Hash::check('new-password-1', $user->fresh()->password))->toBeTrue();
    Notification::assertNothingSent();
});

test('only admins can change the email settings', function () {
    $payload = ['require_student_email_verification' => false, 'require_password_change_code' => false];

    $this->actingAs(User::factory()->create(['role' => 'faculty']))
        ->putJson(route('admin.email-settings.update'), $payload)
        ->assertForbidden();

    $admin = User::factory()->create(['role' => 'admin']);
    $admin->forceFill(['two_factor_secret' => encrypt('x'), 'two_factor_confirmed_at' => now()])->save();

    $this->actingAs($admin)
        ->putJson(route('admin.email-settings.update'), $payload)
        ->assertOk();

    expect(AppSetting::current()->require_student_email_verification)->toBeFalse();
});
