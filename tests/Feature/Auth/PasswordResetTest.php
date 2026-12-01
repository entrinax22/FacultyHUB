<?php

use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('legacy custom password reset endpoints are unavailable', function () {
    $this->post('/forgot-password/verify', [
        'mode' => 'email',
        'identifier' => 'person@example.com',
    ])->assertNotFound();
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});

test('password reset links are configured to expire after 120 minutes', function () {
    expect(config('auth.passwords.'.config('auth.defaults.passwords').'.expire'))->toBe(120);
});

test('password reset tokens remain valid before 120 minutes', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $this->travel(119)->minutes();

        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertSessionHasNoErrors();

        expect(Hash::check('newpassword123', $user->refresh()->password))->toBeTrue();

        return true;
    });
});

test('password reset tokens expire', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $this->travel(121)->minutes();

        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertSessionHasErrors('email');

        return true;
    });
});

test('password reset tokens cannot be reused', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $payload = [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ];

        $this->post(route('password.update'), $payload)->assertSessionHasNoErrors();
        expect(Hash::check('newpassword123', $user->refresh()->password))->toBeTrue();

        $this->post(route('password.update'), $payload)->assertSessionHasErrors('email');

        return true;
    });
});

test('unknown password reset requests return a generic response', function () {
    Notification::fake();

    $response = $this->from(route('password.request'))
        ->post(route('password.email'), ['email' => 'unknown@example.com']);

    $response->assertRedirect(route('password.request'));
    $response->assertSessionHas('status', __('passwords.sent'));
    Notification::assertNothingSent();
});

test('password reset requests are throttled', function () {
    Notification::fake();

    foreach (range(1, 5) as $attempt) {
        $this->post(route('password.email'), ['email' => 'throttle@example.com']);
    }

    $this->post(route('password.email'), ['email' => 'throttle@example.com'])
        ->assertTooManyRequests();
});

/**
 * Route all mail through a transport that fails the way Laravel's Resend transport does.
 */
function failPasswordResetMailDelivery(): void
{
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            // Realistic transport messages can quote the recipient address.
            $recipient = $message->getEnvelope()->getRecipients()[0]->getAddress();

            throw new TransportException("Request to Resend API failed. Reason: 550 <{$recipient}> rejected, key re_secret_detail.");
        }

        public function __toString(): string
        {
            return 'failing';
        }
    });

    config([
        'mail.mailers.failing' => ['transport' => 'failing'],
        'mail.default' => 'failing',
    ]);
}

test('reset link request reports success when the email is sent', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->from(route('password.request'))
        ->post(route('password.email'), ['email' => $user->email])
        ->assertRedirect(route('password.request'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', __('passwords.sent'));
});

test('reset link email delivery failure returns a safe error without reporting success', function () {
    failPasswordResetMailDelivery();
    Log::spy();

    $user = User::factory()->create();

    $response = $this->from(route('password.request'))
        ->post(route('password.email'), ['email' => $user->email]);

    $response->assertRedirect(route('password.request'))
        ->assertSessionHasErrors(['email' => 'We could not send the password reset email right now. Please try again in a few minutes.'])
        ->assertSessionMissing('status');

    $message = session('errors')->first('email');
    expect($message)->not->toContain('Resend')
        ->and($message)->not->toContain('re_secret_detail');

    $message = session('errors')->first('email');
    expect($message)->not->toContain($user->email);

    Log::shouldHaveReceived('error')
        ->with('Password reset email could not be delivered.', Mockery::on(fn ($context) => array_keys($context) === ['category', 'exception', 'previous', 'code']
            && $context['category'] === 'mail_transport_failure'
            && $context['exception'] === TransportException::class
            && ! str_contains(json_encode($context), $user->email)
            && ! str_contains(json_encode($context), 're_secret_detail')
        ))
        ->once();
});

test('the password.email route resolves to the delivery-aware controller with existing middleware', function () {
    $route = Route::getRoutes()->getByName('password.email');

    expect($route->methods())->toContain('POST')
        ->and($route->uri())->toBe('forgot-password')
        ->and($route->getActionName())->toBe(FortifyPasswordResetLinkController::class.'@store')
        ->and($route->getController())->toBeInstanceOf(PasswordResetLinkController::class)
        ->and($route->gatherMiddleware())->toContain('web')
        ->and($route->gatherMiddleware())->toContain('guest:web');
});

test('non-transport failures during reset link requests are not swallowed', function () {
    Mail::extend('broken', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new RuntimeException('Unexpected failure.');
        }

        public function __toString(): string
        {
            return 'broken';
        }
    });
    config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertServerError();
});

test('reset link delivery failure returns a json error without technical details', function () {
    failPasswordResetMailDelivery();

    $user = User::factory()->create();

    $response = $this->postJson(route('password.email'), ['email' => $user->email]);

    $response->assertUnprocessable()->assertJsonValidationErrors('email');
    expect($response->getContent())->not->toContain('Resend')
        ->and($response->getContent())->not->toContain('re_secret_detail')
        ->and($response->getContent())->not->toContain('TransportException');
});

test('failed delivery discards the token so the user can retry immediately', function () {
    failPasswordResetMailDelivery();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasErrors('email');
    expect(DB::table('password_reset_tokens')->where('email', $user->email)->exists())->toBeFalse();

    Notification::fake();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertSentTo($user, ResetPassword::class);
});

test('unknown emails still receive the generic response when mail delivery is failing', function () {
    failPasswordResetMailDelivery();

    $this->from(route('password.request'))
        ->post(route('password.email'), ['email' => 'unknown@example.com'])
        ->assertRedirect(route('password.request'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', __('passwords.sent'));
});

test('password reset diagnostics are disabled by default', function () {
    Log::spy();
    Notification::fake();

    $this->post(route('password.email'), ['email' => 'unknown@example.com']);

    Log::shouldNotHaveReceived('info');
});

test('password reset diagnostics record only sanitized broker outcomes', function () {
    config(['password_reset.diagnostics_enabled' => true]);
    Log::spy();
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);
    $this->post(route('password.email'), ['email' => $user->email]);
    $this->post(route('password.email'), ['email' => 'unknown@example.com']);

    Log::shouldHaveReceived('info')
        ->with('password_reset_diagnostic', Mockery::on(fn ($context) => in_array($context['outcome'], ['sent', 'reset_throttled', 'invalid_user'], true)
            && is_string($context['request_id'])
            && is_bool($context['exception'])
            && ! str_contains(json_encode($context), $user->email)
        ))
        ->atLeast()->once();
});
