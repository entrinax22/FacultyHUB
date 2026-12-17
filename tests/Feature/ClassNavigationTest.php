<?php

use App\Models\AssessmentSession;
use App\Models\Assignment;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Module;
use App\Models\ModuleProgress;
use App\Models\Submission;
use App\Models\User;
use App\Services\CurrentClassService;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AssessmentFixtures;

function homeWork(array $room, array $attributes = []): Assignment
{
    return Assignment::create([
        'section_id' => $room['section']->id,
        'title' => 'Essay',
        'instructions' => 'Write.',
        'type' => 'essay',
        'max_score' => 10,
        'is_published' => true,
        ...$attributes,
    ]);
}

test('class pages tell the layout which class and tab is open', function () {
    $room = AssessmentFixtures::classroom();
    $id = AssessmentFixtures::enc($room['section']->id);

    $this->actingAs($room['faculty'])
        ->get("/sections/{$id}/attendance")
        ->assertInertia(fn (Assert $page) => $page
            ->where('currentClass.name', $room['section']->name)
            ->where('currentClass.area', 'attendance')
            ->where('currentClass.cover', CurrentClassService::cover($room['section']->id))
            ->has('taughtClasses', 1));

    $this->actingAs($room['studentUser'])
        ->get("/my-sections/{$id}/grades")
        ->assertInertia(fn (Assert $page) => $page
            ->where('currentClass.area', 'grades')
            ->where('taughtClasses', []));
});

test('a refused visitor is not told about the class', function () {
    $room = AssessmentFixtures::classroom();
    $id = AssessmentFixtures::enc($room['section']->id);

    $request = Request::create("/sections/show/{$id}");
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
    $class = fn (User $user) => tap($request)->setUserResolver(fn () => $user)
        ? app(CurrentClassService::class)->forRequest($request)
        : null;

    expect($class($room['faculty'])['name'])->toBe($room['section']->name)
        ->and($class(User::factory()->create(['role' => 'faculty'])))->toBeNull()
        ->and($class(User::factory()->create(['role' => 'student'])))->toBeNull();
});

test('the teacher home page links to working class pages and lists work to grade', function () {
    $room = AssessmentFixtures::classroom();
    $waiting = homeWork($room, ['title' => 'Waiting']);
    $running = homeWork($room, ['title' => 'Running', 'category' => 'exam']);

    Submission::create(['assignment_id' => $waiting->id, 'student_id' => $room['student']->id, 'status' => 'pending']);
    // Still answering, so there is nothing to grade yet.
    Submission::create(['assignment_id' => $running->id, 'student_id' => $room['student']->id, 'status' => 'pending', 'started_at' => now()]);
    AssessmentSession::create([
        'assignment_id' => $running->id, 'created_by' => $room['faculty']->id, 'number' => 1,
        'code' => 'ABC234', 'duration_minutes' => 30, 'started_at' => now(), 'ends_at' => now()->addMinutes(30),
    ]);

    $props = null;

    $this->actingAs($room['faculty'])
        ->get('/dashboard')
        ->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
            $page->has('toGrade', 1)
                ->where('toGrade.0.title', 'Waiting')
                ->where('toGrade.0.waiting_count', 1)
                ->has('liveLobbies', 1)
                ->where('liveLobbies.0.title', 'Running');
        });

    $id = $props['mySections'][0]['id'];

    $this->get("/sections/show/{$id}")->assertOk();
    $this->get("/sections/{$id}/assignments")->assertOk();
    $this->get("/assignments/{$props['liveLobbies'][0]['assignment_id']}/lobbies/{$props['liveLobbies'][0]['id']}")->assertOk();
});

test('students see running and undated work on their home page', function () {
    $room = AssessmentFixtures::classroom();
    $running = homeWork($room, ['title' => 'Running', 'category' => 'exam']);
    $done = homeWork($room, ['title' => 'Done']);
    homeWork($room, ['title' => 'Undated']);
    homeWork($room, ['title' => 'Soon', 'due_date' => now()->addDay()]);
    homeWork($room, ['title' => 'Missed', 'due_date' => now()->subDay()]);
    homeWork($room, ['title' => 'Draft', 'is_published' => false]);

    Submission::create(['assignment_id' => $running->id, 'student_id' => $room['student']->id, 'status' => 'pending', 'started_at' => now()]);
    Submission::create(['assignment_id' => $done->id, 'student_id' => $room['student']->id, 'status' => 'pending']);

    $this->actingAs($room['studentUser'])
        ->get('/my-sections')
        ->assertInertia(fn (Assert $page) => $page
            ->where('todoCount', 3)
            ->where('todo.0.title', 'Running')
            ->where('todo.0.in_progress', true)
            ->where('todo.1.title', 'Soon')
            ->where('todo.2.title', 'Undated'));
});

test('the teacher home page shows deadlines, submitted work and the latest attendance', function () {
    $room = AssessmentFixtures::classroom();
    $other = AssessmentFixtures::classroom('OTH');
    $later = homeWork($room, ['title' => 'Later', 'due_date' => now()->addDays(3)]);
    $soon = homeWork($room, ['title' => 'Soon', 'due_date' => now()->addDay()]);
    homeWork($room, ['title' => 'Past', 'due_date' => now()->subDay()]);
    homeWork($room, ['title' => 'Draft', 'due_date' => now()->addDay(), 'is_published' => false]);
    $theirs = homeWork($other, ['title' => 'Not mine', 'due_date' => now()->addDay()]);

    Submission::create(['assignment_id' => $soon->id, 'student_id' => $room['student']->id, 'status' => 'pending', 'submitted_at' => now()]);
    Submission::create(['assignment_id' => $later->id, 'student_id' => $room['student']->id, 'status' => 'pending', 'started_at' => now()]);
    Submission::create(['assignment_id' => $theirs->id, 'student_id' => $other['student']->id, 'status' => 'pending', 'submitted_at' => now()]);

    foreach (['2026-01-05' => 'absent', '2026-01-06' => 'late'] as $date => $status) {
        $session = AttendanceSession::create(['section_id' => $room['section']->id, 'created_by' => $room['faculty']->id, 'date' => $date]);
        AttendanceRecord::create(['session_id' => $session->id, 'student_id' => $room['student']->id, 'status' => $status]);
    }

    $this->actingAs($room['faculty'])
        ->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page
            ->has('deadlines', 2)
            ->where('deadlines.0.title', 'Soon')
            ->where('deadlines.0.submitted_count', 1)
            ->where('deadlines.1.submitted_count', 0)
            ->has('recentSubmissions', 1)
            ->where('recentSubmissions.0.title', 'Soon')
            ->where('mySections.0.attendance.date', '2026-01-06')
            ->where('mySections.0.attendance.attended', 1)
            ->where('mySections.0.attendance.total', 1));
});

test('students see published modules they have not opened', function () {
    $room = AssessmentFixtures::classroom();
    $module = fn (string $title, bool $published = true) => Module::create([
        'section_id' => $room['section']->id, 'title' => $title, 'is_published' => $published,
    ]);
    $read = $module('Read');
    $module('New');
    $module('Draft', false);
    ModuleProgress::create(['module_id' => $read->id, 'student_id' => $room['student']->id]);

    $this->actingAs($room['studentUser'])
        ->get('/my-sections')
        ->assertInertia(fn (Assert $page) => $page
            ->has('newModules', 1)
            ->where('newModules.0.title', 'New'));
});
