<?php

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Test',
            'middle_name' => 'Profile',
            'last_name' => 'User',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->first_name)->toBe('Test')
        ->and($user->middle_name)->toBe('Profile')
        ->and($user->last_name)->toBe('User')
        ->and($user->name)->toBe('Test Profile User');
});

test('profile update accepts the frontend method-spoofed patch request', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('profile.update', ['_method' => 'PATCH']), [
            'first_name' => 'Spoofed',
            'middle_name' => null,
            'last_name' => 'Patch',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->name)->toBe('Spoofed Patch');
});

test('all user roles can update only their own profile information', function (string $role) {
    $user = User::factory()->create(['role' => $role]);
    $other = User::factory()->create(['role' => $role]);

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => 'Updated',
        'middle_name' => null,
        'last_name' => $role,
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));

    expect($user->refresh()->name)->toBe('Updated '.$role)
        ->and($user->role)->toBe($role)
        ->and($other->refresh()->name)->not->toBe('Updated '.$role);
})->with(['admin', 'faculty', 'student']);

test('middle name may be empty', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Test',
            'middle_name' => '',
            'last_name' => 'User',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->middle_name)->toBeNull();
});

test('profile rejects invalid and protected fields', function () {
    $user = User::factory()->create();
    $originalPassword = $user->password;

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => '',
            'middle_name' => str_repeat('x', 256),
            'last_name' => 'User',
            'email' => 'changed@example.com',
            'role' => 'admin',
            'password' => 'changed-password',
            'user_id' => $user->id + 1,
            'unrelated' => 'value',
        ])
        ->assertSessionHasErrors(['first_name', 'middle_name', 'email', 'role', 'password', 'user_id', 'unrelated']);

    expect($user->refresh()->email)->not->toBe('changed@example.com')
        ->and($user->role)->not->toBe('admin')
        ->and($user->password)->toBe($originalPassword)
        ->and(Hash::check('changed-password', $user->password))->toBeFalse();
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    expect($user->fresh())->toBeNull();
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrors('password')
        ->assertRedirect(route('profile.edit'));

    expect($user->fresh())->not->toBeNull();
});

test('profile update syncs the name to the linked student record', function () {
    $user = User::factory()->create(['role' => 'student']);
    $student = Student::create([
        'user_id' => $user->id,
        'student_no' => '2024-00001',
        'first_name' => 'Old',
        'last_name' => 'Name',
        'email' => $user->email,
        'course' => 'BSIT',
        'year_level' => 1,
    ]);

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => 'New',
        'middle_name' => 'M',
        'last_name' => 'Surname',
    ])->assertSessionHasNoErrors();

    $student->refresh();

    expect($student->first_name)->toBe('New')
        ->and($student->last_name)->toBe('Surname')
        ->and($student->email)->toBe($user->email);
});
