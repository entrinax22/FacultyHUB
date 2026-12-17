<?php

use App\Support\PasswordHint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

afterEach(fn () => Password::defaults(null));

test('the hint lists every active password rule', function () {
    Password::defaults(fn () => Password::min(12)->mixedCase()->letters()->numbers()->symbols()->uncompromised());

    expect(PasswordHint::text())->toBe(
        'Use at least 12 characters, with upper and lower case letters, a number and a symbol. Passwords found in known data leaks are not accepted.'
    );
});

test('the sign-up and reset pages receive the hint', function (string $url) {
    $this->get($url)->assertInertia(
        fn (AssertableInertia $page) => $page->where('passwordHint', 'Use at least 8 characters.')
    );
})->with(['/register', '/reset-password/token?email=ana@demo.test']);
