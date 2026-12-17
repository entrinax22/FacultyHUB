<?php

use App\Actions\Fortify\ResetUserPassword;
use App\Models\Student;
use App\Models\User;
use App\Notifications\TeacherInvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->details = ['first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'Maria@Example.com'];
});

test('an administrator creates a teacher who can set a password and open the dashboard', function () {
    Notification::fake();

    $this->actingAs($this->admin)
        ->postJson(route('admin.users.teachers.store'), [...$this->details, 'role' => 'admin'])
        ->assertCreated()
        ->assertJsonPath('data.role', 'faculty');

    $teacher = User::where('email', 'maria@example.com')->sole();
    expect($teacher->name)->toBe('Maria Santos')
        ->and($teacher->role)->toBe('faculty')
        ->and($teacher->email_verified_at)->toBeNull();

    $link = null;
    Notification::assertSentTo($teacher, TeacherInvitationNotification::class, function ($notification) use ($teacher, &$link) {
        $link = $notification->toMail($teacher)->actionUrl;

        return true;
    });

    auth()->logout();
    $this->get($link)->assertOk();

    parse_str(parse_url($link, PHP_URL_QUERY), $query);
    $this->post(route('password.update'), [
        'token' => basename(parse_url($link, PHP_URL_PATH)),
        'email' => $query['email'],
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertSessionHasNoErrors();

    $teacher->refresh();
    expect(Hash::check('new-password', $teacher->password))->toBeTrue()
        ->and($teacher->email_verified_at)->not->toBeNull();
    $this->actingAs($teacher)->get(route('dashboard'))->assertOk();
});

test('only administrators can create teachers', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->postJson(route('admin.users.teachers.store'), $this->details)
        ->assertForbidden();

    $this->assertDatabaseMissing('users', ['email' => 'maria@example.com']);
})->with(['faculty', 'student']);

test('an email used by an account or a student record is refused', function () {
    Notification::fake();
    User::factory()->create(['email' => 'maria@example.com']);
    Student::create([
        'student_no' => '2026-12345', 'first_name' => 'A', 'last_name' => 'B',
        'email' => 'roster@example.com', 'course' => 'BSIT', 'year_level' => 1,
    ]);

    foreach (['Maria@Example.com', 'roster@example.com', 'not-an-email', ''] as $email) {
        $this->actingAs($this->admin)
            ->postJson(route('admin.users.teachers.store'), [...$this->details, 'email' => $email])
            ->assertJsonValidationErrors('email');
    }

    Notification::assertNothingSent();
});

test('no account is left behind when the email cannot be sent', function () {
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('rejected');
        }

        public function __toString(): string
        {
            return 'failing';
        }
    });
    config(['mail.mailers.failing' => ['transport' => 'failing'], 'mail.default' => 'failing']);

    $this->actingAs($this->admin)
        ->postJson(route('admin.users.teachers.store'), $this->details)
        ->assertStatus(500)
        ->assertJsonPath('success', false);

    $this->assertDatabaseMissing('users', ['email' => 'maria@example.com']);
    expect(DB::table('password_reset_tokens')->count())->toBe(0);
});

test('resetting a password does not verify a student email', function () {
    $student = User::factory()->unverified()->create(['role' => 'student']);

    (new ResetUserPassword)->reset($student, [
        'password' => 'new-password', 'password_confirmation' => 'new-password',
    ]);

    expect($student->refresh()->email_verified_at)->toBeNull();
});
