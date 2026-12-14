<?php

use App\Models\Enrollment;
use App\Models\Module;
use App\Models\ModuleFile;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Tests\Support\AssessmentFixtures as F;

test('faculty can add a subject but cannot edit or delete one', function () {
    $this->actingAs(User::factory()->create(['role' => 'faculty']));

    $this->postJson(route('subjects.store'), ['code' => 'IT101', 'name' => 'Intro', 'units' => 3])
        ->assertSuccessful();

    $id = Crypt::encryptString((string) Subject::sole()->id);

    $this->putJson(route('subjects.update', $id), ['code' => 'IT101', 'name' => 'Changed', 'units' => 3])
        ->assertForbidden();
    $this->deleteJson(route('subjects.destroy', $id))->assertForbidden();

    expect(Subject::sole()->name)->toBe('Intro');
});

test('faculty cannot edit or delete students', function () {
    $this->actingAs(User::factory()->create(['role' => 'faculty']));
    $id = Crypt::encryptString('1');

    $this->putJson(route('students.update', $id), [])->assertForbidden();
    $this->deleteJson(route('students.destroy', $id))->assertForbidden();
});

test('faculty cannot unenroll students or download module files from another faculty section', function () {
    $room = F::classroom();
    $enrollment = Enrollment::sole();
    $module = Module::create(['section_id' => $room['section']->id, 'title' => 'Week 1']);
    $file = ModuleFile::create([
        'module_id' => $module->id, 'file_name' => 'a.pdf', 'file_path' => 'modules/a.pdf',
        'file_type' => 'application/pdf', 'file_size' => 1,
    ]);

    $this->actingAs(User::factory()->create(['role' => 'faculty']));

    $this->deleteJson(route('enrollments.destroy', F::enc($enrollment->id)))->assertForbidden();
    $this->get(route('modules.files.serve', F::enc($file->id)))->assertForbidden();

    $this->actingAs($room['faculty'])
        ->deleteJson(route('enrollments.destroy', F::enc($enrollment->id)))
        ->assertOk();
});
