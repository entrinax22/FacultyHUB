<?php

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;

function linkedStudent(array $userAttributes = []): Student
{
    $user = User::factory()->create(array_merge([
        'role' => 'student',
        'first_name' => 'Old',
        'middle_name' => 'Mid',
        'last_name' => 'Name',
        'name' => 'Old Mid Name',
    ], $userAttributes));

    return Student::create([
        'user_id' => $user->id,
        'student_no' => '2024-00001',
        'first_name' => 'Old',
        'last_name' => 'Name',
        'email' => $user->email,
        'course' => 'BSIT',
        'year_level' => 1,
    ]);
}

function studentPayload(Student $student, array $overrides = []): array
{
    return array_merge([
        'student_no' => $student->student_no,
        'first_name' => $student->first_name,
        'last_name' => $student->last_name,
        'email' => $student->email,
        'course' => $student->course,
        'year_level' => $student->year_level,
    ], $overrides);
}

test('admin student edit syncs the name to the linked user account', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = linkedStudent();

    $this->actingAs($admin)
        ->putJson(route('students.update', Crypt::encryptString((string) $student->id)), studentPayload($student, [
            'first_name' => 'New',
            'last_name' => 'Surname',
        ]))
        ->assertOk();

    $user = $student->user->fresh();

    expect($user->first_name)->toBe('New')
        ->and($user->last_name)->toBe('Surname')
        ->and($user->middle_name)->toBe('Mid')
        ->and($user->name)->toBe('New Mid Surname');
});

test('the student edit form cannot change the email of a student with a linked account', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = linkedStudent();
    $originalEmail = $student->email;

    $this->actingAs($admin)
        ->putJson(route('students.update', Crypt::encryptString((string) $student->id)), studentPayload($student, [
            'email' => 'attacker@example.com',
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect($student->fresh()->email)->toBe($originalEmail)
        ->and($student->user->fresh()->email)->toBe($originalEmail);
});

test('admin email change syncs to the linked student record', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = linkedStudent();

    $this->actingAs($admin)
        ->putJson(route('admin.users.update', Crypt::encryptString((string) $student->user_id)), [
            'name' => 'Old Mid Name',
            'email' => 'renamed@example.com',
        ])
        ->assertOk();

    expect($student->fresh()->email)->toBe('renamed@example.com')
        ->and($student->user->fresh()->email)->toBe('renamed@example.com');
});

test('admin email change is rejected when another student record uses it', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = linkedStudent();
    Student::create([
        'student_no' => '2024-00009',
        'first_name' => 'Other',
        'last_name' => 'Roster',
        'email' => 'taken@example.com',
        'course' => 'BSIT',
        'year_level' => 1,
    ]);

    $this->actingAs($admin)
        ->putJson(route('admin.users.update', Crypt::encryptString((string) $student->user_id)), [
            'name' => 'Old Mid Name',
            'email' => 'taken@example.com',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect($student->user->fresh()->email)->toBe($student->email);
});

test('backfill command is a dry run unless forced', function () {
    $student = linkedStudent(['first_name' => 'Fresh', 'last_name' => 'Value']);

    $this->artisan('students:sync-from-users')->assertSuccessful();

    expect($student->fresh()->first_name)->toBe('Old');

    $this->artisan('students:sync-from-users', ['--force' => true])->assertSuccessful();

    expect($student->fresh()->first_name)->toBe('Fresh')
        ->and($student->fresh()->last_name)->toBe('Value');
});

function rosterStudent(array $attributes = []): Student
{
    return Student::create(array_merge([
        'student_no' => '2024-00005',
        'first_name' => 'Roster',
        'last_name' => 'Copy',
        'email' => 'roster@example.com',
        'course' => 'BSIT',
        'year_level' => 1,
    ], $attributes));
}

test('admin can edit a linked student whose record email differs from the account', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = linkedStudent();
    $student->forceFill(['email' => 'legacy@example.com'])->save();

    $this->actingAs($admin)
        ->putJson(route('students.update', Crypt::encryptString((string) $student->id)), studentPayload($student, [
            'course' => 'BSCS',
        ]))
        ->assertOk();

    expect($student->fresh()->course)->toBe('BSCS');
});

test('admin can save names longer than 100 characters', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = linkedStudent();
    $longName = str_repeat('a', 150);

    $this->actingAs($admin)
        ->putJson(route('students.update', Crypt::encryptString((string) $student->id)), studentPayload($student, [
            'first_name' => $longName,
        ]))
        ->assertOk();

    expect($student->user->fresh()->first_name)->toBe($longName);
});

test('profile update links and syncs an unlinked record with the same email', function () {
    $user = User::factory()->create(['role' => 'student']);
    $student = rosterStudent(['email' => $user->email]);

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => 'Linked',
        'middle_name' => null,
        'last_name' => 'Now',
    ])->assertSessionHasNoErrors();

    $student->refresh();

    expect($student->user_id)->toBe($user->id)
        ->and($student->first_name)->toBe('Linked')
        ->and($student->last_name)->toBe('Now');
});

test('profile update never links a faculty account to a student record', function () {
    $user = User::factory()->create(['role' => 'faculty']);
    $student = rosterStudent(['email' => $user->email]);

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => 'Faculty',
        'middle_name' => null,
        'last_name' => 'Member',
    ])->assertSessionHasNoErrors();

    expect($student->fresh()->user_id)->toBeNull()
        ->and($student->fresh()->first_name)->toBe('Roster');
});

test('linking on a student page copies the account details', function () {
    $user = User::factory()->create(['role' => 'student', 'first_name' => 'Account', 'last_name' => 'Holder']);
    $student = rosterStudent(['email' => $user->email]);

    $this->actingAs($user)->get(route('student.dashboard'))->assertOk();

    $student->refresh();

    expect($student->user_id)->toBe($user->id)
        ->and($student->first_name)->toBe('Account')
        ->and($student->last_name)->toBe('Holder');
});

test('registration matched by student ID and email copies the account details', function () {
    $student = rosterStudent(['email' => 'new@example.com']);

    $this->post(route('register.store'), [
        'student_no' => $student->student_no,
        'first_name' => 'Reg',
        'last_name' => 'Istered',
        'email' => 'new@example.com',
        'course' => 'BSIT',
        'year_level' => 1,
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $student->refresh();
    $user = User::where('email', 'new@example.com')->firstOrFail();

    expect($student->user_id)->toBe($user->id)
        ->and($student->first_name)->toBe('Reg')
        ->and($student->last_name)->toBe('Istered')
        ->and($student->email)->toBe('new@example.com');
});

test('admin email change links and moves an unlinked record with the old email', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $user = User::factory()->create(['role' => 'student']);
    $student = rosterStudent(['email' => $user->email]);

    $this->actingAs($admin)
        ->putJson(route('admin.users.update', Crypt::encryptString((string) $user->id)), [
            'name' => $user->name,
            'email' => 'moved@example.com',
        ])
        ->assertOk();

    $student->refresh();

    expect($student->user_id)->toBe($user->id)
        ->and($student->email)->toBe('moved@example.com');
});

test('faculty can still edit the email of an unlinked student', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $student = Student::create([
        'student_no' => '2024-00002',
        'first_name' => 'Solo',
        'last_name' => 'Roster',
        'email' => 'solo@example.com',
        'course' => 'BSIT',
        'year_level' => 1,
    ]);

    $this->actingAs($admin)
        ->putJson(route('students.update', Crypt::encryptString((string) $student->id)), studentPayload($student, [
            'email' => 'solo.new@example.com',
        ]))
        ->assertOk();

    expect($student->fresh()->email)->toBe('solo.new@example.com');
});
