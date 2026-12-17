<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AiGradingController;
use App\Http\Controllers\AiSettingsController;
use App\Http\Controllers\AppSettingsController;
use App\Http\Controllers\Auth\CorrectEmailController;
use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\AttendanceRecordController;
use App\Http\Controllers\AttendanceSessionController;
use App\Http\Controllers\ClassRecordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GradingComponentController;
use App\Http\Controllers\AssessmentLobbyController;
use App\Http\Controllers\AssignmentBulkGradingController;
use App\Http\Controllers\GradingController;
use App\Http\Controllers\GradingItemController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\PlagiarismController;
use App\Http\Controllers\SectionController;
use App\Http\Controllers\SectionCopyController;
use App\Http\Controllers\SemesterController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentModuleController;
use App\Http\Controllers\StudentNotificationController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\SubmissionController;
use App\Http\Controllers\TransmutationController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

Route::inertia('/', 'Welcome', [
    'canRegister' => Features::enabled(Features::registration()),
])->name('home');

/*
|--------------------------------------------------------------------------
| SEO
|--------------------------------------------------------------------------
*/

Route::inertia('/privacy', 'Privacy')->name('privacy');

Route::get('/robots.txt', function () {
    return response(
        "User-agent: *\n"
        ."Disallow: /admin/\n"
        ."Disallow: /dashboard\n"
        ."Disallow: /my-sections/\n"
        ."Disallow: /subjects/\n"
        ."Disallow: /sections/\n"
        ."Disallow: /students/\n"
        ."Disallow: /assignments/\n"
        ."Disallow: /submissions/\n"
        ."Disallow: /grades/\n"
        ."Disallow: /attendance/\n"
        ."Disallow: /modules/\n"
        ."Disallow: /forgot-password/\n"
        .'Sitemap: '.url('/sitemap.xml')."\n",
        200
    )->header('Content-Type', 'text/plain');
})->name('robots');

Route::get('/sitemap.xml', function () {
    $xml = '<?xml version="1.0" encoding="UTF-8"?>'
        .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        .'<url>'
        .'<loc>'.url('/').'</loc>'
        .'<changefreq>weekly</changefreq>'
        .'<priority>1.0</priority>'
        .'</url>'
        .'<url>'
        .'<loc>'.route('privacy').'</loc>'
        .'<changefreq>yearly</changefreq>'
        .'</url>'
        .'</urlset>';

    return response($xml, 200)
        ->header('Content-Type', 'application/xml');
})->name('sitemap');

// Students land here before verifying, on the way to My classes.
Route::get('dashboard', DashboardController::class)->middleware(['auth', 'verified.staff'])->name('dashboard');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('module-files/{id}/serve', [ModuleController::class, 'serveFile'])->name('modules.files.serve');
});

// ─── Faculty & Admin ─────────────────────────────────────────────────────────
Route::middleware(['auth', 'verified', 'role:faculty,admin', 'faculty.resource'])->group(function () {

    Route::get('staff/notifications', [StudentNotificationController::class, 'index'])->name('staff.notifications.index');
    Route::post('staff/notifications/read-all', [StudentNotificationController::class, 'markAllRead'])->name('staff.notifications.read-all');
    Route::post('staff/notifications/{id}/read', [StudentNotificationController::class, 'markRead'])->name('staff.notifications.read');

    // Subjects
    Route::get('/subjects', [SubjectController::class, 'index'])->name('subjects');
    Route::get('/subjects/data', [SubjectController::class, 'subjects_data'])->name('subjects.data');
    Route::get('/subjects/create', [SubjectController::class, 'create'])->name('subjects.create');
    Route::post('/subjects/store', [SubjectController::class, 'store'])->name('subjects.store');
    Route::get('/subjects/edit/{id}', [SubjectController::class, 'edit'])->name('subjects.edit')->middleware('role:admin');
    Route::put('/subjects/update/{id}', [SubjectController::class, 'update'])->name('subjects.update')->middleware('role:admin');
    Route::delete('/subjects/delete/{id}', [SubjectController::class, 'destroy'])->name('subjects.destroy')->middleware('role:admin');

    // Sections
    Route::get('/sections', [SectionController::class, 'index'])->name('sections.index');
    Route::get('/sections/data', [SectionController::class, 'sections_data'])->name('sections.data');
    Route::get('/sections/form-data', [SectionController::class, 'form_data'])->name('sections.form-data');
    Route::get('/sections/create', [SectionController::class, 'create'])->name('sections.create');
    Route::post('/sections/store', [SectionController::class, 'store'])->name('sections.store');
    Route::get('/sections/show/{id}', [SectionController::class, 'show'])->name('sections.show');
    Route::get('/sections/data/{id}', [SectionController::class, 'section_data'])->name('sections.section-data');
    Route::get('/sections/edit/{id}', [SectionController::class, 'edit'])->name('sections.edit');
    Route::put('/sections/update/{id}', [SectionController::class, 'update'])->name('sections.update');
    Route::delete('/sections/delete/{id}', [SectionController::class, 'destroy'])->name('sections.destroy');

    // Enrollment
    Route::get('sections/{id}/students/search', [StudentController::class, 'search'])->name('sections.students.search');
    Route::post('sections/{id}/enroll', [StudentController::class, 'enroll'])->name('sections.enroll');
    Route::post('sections/{id}/bulk-enroll', [StudentController::class, 'bulkEnroll'])->name('sections.bulk-enroll');

    // Module
    Route::get('sections/{sectionId}/modules', [ModuleController::class, 'index'])->name('sections.modules.index');
    Route::get('sections/{sectionId}/modules/create', [ModuleController::class, 'create'])->name('sections.modules.create');
    Route::post('sections/{sectionId}/modules', [ModuleController::class, 'store'])->middleware('throttle:uploads')->name('sections.modules.store');
    Route::post('sections/{sectionId}/modules/reorder', [ModuleController::class, 'reorder'])->name('sections.modules.reorder');
    Route::get('modules/{id}', [ModuleController::class, 'show'])->name('modules.show');
    Route::get('modules/{id}/edit', [ModuleController::class, 'edit'])->name('modules.edit');
    Route::put('modules/{id}', [ModuleController::class, 'update'])->middleware('throttle:uploads')->name('modules.update');
    Route::delete('modules/{id}', [ModuleController::class, 'destroy'])->name('modules.destroy');
    Route::post('modules/{id}/toggle-publish', [ModuleController::class, 'togglePublish'])->name('modules.toggle-publish');
    Route::delete('module-files/{id}', [ModuleController::class, 'destroyFile'])->name('module-files.destroy');

    // Assignments
    Route::get('sections/{sectionId}/assignments', [AssignmentController::class, 'index'])->name('sections.assignments.index');
    Route::get('sections/{sectionId}/assignments/data', [AssignmentController::class, 'data'])->name('sections.assignments.data');
    Route::get('sections/{sectionId}/assignments/create', [AssignmentController::class, 'create'])->name('sections.assignments.create');
    Route::post('sections/{sectionId}/assignments/import-pdf', [AssignmentController::class, 'importPdf'])->middleware('throttle:uploads')->name('sections.assignments.import-pdf');
    Route::post('sections/{sectionId}/assignments', [AssignmentController::class, 'store'])->name('sections.assignments.store');
    Route::get('assignments/{id}', [AssignmentController::class, 'show'])->name('assignments.show');
    Route::get('assignments/{id}/lobbies', [AssessmentLobbyController::class, 'index'])->name('assignments.lobby.index');
    Route::get('assignments/{id}/lobbies/data', [AssessmentLobbyController::class, 'data'])->name('assignments.lobby.data');
    Route::post('assignments/{id}/lobbies', [AssessmentLobbyController::class, 'store'])->name('assignments.lobby.store');
    Route::get('assignments/{id}/lobbies/{lobby}', [AssessmentLobbyController::class, 'room'])->name('assignments.lobby.room');
    Route::get('assignments/{id}/lobbies/{lobby}/data', [AssessmentLobbyController::class, 'show'])->name('assignments.lobby.show');
    Route::put('assignments/{id}/lobbies/{lobby}', [AssessmentLobbyController::class, 'update'])->name('assignments.lobby.update');
    Route::delete('assignments/{id}/lobbies/{lobby}', [AssessmentLobbyController::class, 'destroy'])->name('assignments.lobby.destroy');
    Route::post('assignments/{id}/lobbies/{lobby}/code', [AssessmentLobbyController::class, 'renewCode'])->name('assignments.lobby.code');
    Route::post('assignments/{id}/lobbies/{lobby}/start', [AssessmentLobbyController::class, 'start'])->name('assignments.lobby.start');
    Route::post('assignments/{id}/lobbies/{lobby}/end', [AssessmentLobbyController::class, 'end'])->name('assignments.lobby.end');
    Route::delete('assignments/{id}/lobbies/{lobby}/participants/{participant}', [AssessmentLobbyController::class, 'remove'])->name('assignments.lobby.remove');
    Route::post('assignments/{id}/lobbies/{lobby}/participants/{participant}/warn', [AssessmentLobbyController::class, 'warn'])->name('assignments.lobby.warn');
    Route::post('assignments/{id}/lobbies/{lobby}/participants/{participant}/unlock', [AssessmentLobbyController::class, 'unlock'])->name('assignments.lobby.unlock');
    Route::post('assignments/{id}/lobbies/{lobby}/participants/{participant}/reopen', [AssessmentLobbyController::class, 'reopen'])->name('assignments.lobby.reopen');
    Route::post('assignments/{id}/lobbies/{lobby}/participants/{participant}/submit', [AssessmentLobbyController::class, 'submit'])->name('assignments.lobby.submit');
    Route::delete('assignments/{id}/lobbies/{lobby}/participants/{participant}/nickname', [AssessmentLobbyController::class, 'resetNickname'])->name('assignments.lobby.nickname');
    Route::get('assignments/{id}/submissions/data', [AssignmentController::class, 'submissionsData'])->name('assignments.submissions.data');
    Route::post('assignments/{id}/submissions/bulk-approve', AssignmentBulkGradingController::class)->name('assignments.submissions.bulk-approve');
    Route::get('assignments/{id}/edit', [AssignmentController::class, 'edit'])->name('assignments.edit');
    Route::put('assignments/{id}', [AssignmentController::class, 'update'])->name('assignments.update');
    Route::post('assignments/{id}/copy', [SectionCopyController::class, 'assignment'])->name('assignments.copy');
    Route::delete('assignments/{id}', [AssignmentController::class, 'destroy'])->name('assignments.destroy');
    Route::post('assignments/{id}/toggle-publish', [AssignmentController::class, 'togglePublish'])->name('assignments.toggle-publish');

    // Grading
    Route::get('submissions/{id}/grade', [GradingController::class, 'show'])->name('submissions.grade');
    Route::get('submissions/{id}/grade/data', [GradingController::class, 'data'])->name('submissions.grade.data');
    Route::post('submissions/{id}/approve', [GradingController::class, 'approve'])->name('submissions.approve');
    Route::post('submissions/{id}/reopen', [GradingController::class, 'reopen'])->name('submissions.reopen');
    Route::post('submissions/{id}/retake-decline', [GradingController::class, 'declineRetake'])->name('submissions.retake-decline');
    Route::post('grades/release', [GradingController::class, 'releaseGrades'])->name('grades.release');
    Route::post('assignments/{assignmentId}/ai-grading/start', [AiGradingController::class, 'start'])->middleware('admin.2fa')->name('assignments.ai-grading.start');
    Route::get('assignments/{assignmentId}/ai-grading/status', [AiGradingController::class, 'status'])->middleware('admin.2fa')->name('assignments.ai-grading.status');
    Route::post('assignments/{assignmentId}/ai-grading/next', [AiGradingController::class, 'process'])->middleware(['admin.2fa', 'throttle:ai'])->name('assignments.ai-grading.next');
    Route::post('assignments/{assignmentId}/ai-grading/retry', [AiGradingController::class, 'retry'])->middleware(['admin.2fa', 'throttle:ai'])->name('assignments.ai-grading.retry');
    Route::post('assignments/{assignmentId}/ai-grading/recover', [AiGradingController::class, 'recover'])->middleware(['admin.2fa', 'throttle:ai'])->name('assignments.ai-grading.recover');
    Route::post('assignments/{assignmentId}/ai-grading/cancel', [AiGradingController::class, 'cancel'])->middleware('admin.2fa')->name('assignments.ai-grading.cancel');

    // Plagiarism
    Route::get('assignments/{assignmentId}/plagiarism', [PlagiarismController::class, 'show'])->name('assignments.plagiarism');
    Route::get('assignments/{assignmentId}/plagiarism/data', [PlagiarismController::class, 'data'])->name('assignments.plagiarism.data');
    Route::post('assignments/{assignmentId}/plagiarism/processing/start', [PlagiarismController::class, 'start'])->name('assignments.plagiarism.processing.start');
    Route::get('assignments/{assignmentId}/plagiarism/processing/status', [PlagiarismController::class, 'status'])->name('assignments.plagiarism.processing.status');
    Route::post('assignments/{assignmentId}/plagiarism/processing/next', [PlagiarismController::class, 'process'])->middleware('throttle:ai')->name('assignments.plagiarism.processing.next');
    Route::post('assignments/{assignmentId}/plagiarism/processing/retry', [PlagiarismController::class, 'retry'])->middleware('throttle:ai')->name('assignments.plagiarism.processing.retry');
    Route::post('assignments/{assignmentId}/plagiarism/processing/cancel', [PlagiarismController::class, 'cancel'])->name('assignments.plagiarism.processing.cancel');
    Route::post('assignments/{assignmentId}/plagiarism/processing/publish', [PlagiarismController::class, 'publish'])->name('assignments.plagiarism.processing.publish');

    // Students
    Route::get('/students', [StudentController::class, 'index'])->name('students.index');
    Route::get('/students/data', [StudentController::class, 'students_data'])->name('students.data');
    Route::get('/students/create', [StudentController::class, 'create'])->name('students.create');
    Route::post('/students/store', [StudentController::class, 'store'])->name('students.store');
    Route::get('/students/{id}', [StudentController::class, 'show'])->name('students.show');
    Route::get('/students/edit/{id}', [StudentController::class, 'edit'])->name('students.edit')->middleware('role:admin');
    Route::put('/students/update/{id}', [StudentController::class, 'update'])->name('students.update')->middleware('role:admin');
    Route::delete('/students/delete/{id}', [StudentController::class, 'destroy'])->name('students.destroy')->middleware('role:admin');

    Route::delete('enrollments/{id}', [StudentController::class, 'unenroll'])->name('enrollments.destroy');

    // Class Record
    Route::get('sections/{sectionId}/class-record', [ClassRecordController::class, 'page'])->name('sections.class-record');
    Route::get('sections/{sectionId}/class-record/data', [ClassRecordController::class, 'show'])->name('sections.class-record.data');
    Route::put('class-record/grades', [ClassRecordController::class, 'updateGrade'])->name('class-record.grades.update');
    Route::put('class-record/item-scores', [ClassRecordController::class, 'updateItemScore'])->name('class-record.item-scores.update');
    Route::post('sections/{sectionId}/class-record/release-all', [ClassRecordController::class, 'releaseAll'])->name('sections.class-record.release-all');
    Route::get(
        'sections/{sectionId}/class-record/pdf',
        [ClassRecordController::class, 'exportPdf']
    )->name('class-record.pdf');

    // Grading Components
    Route::get('sections/{sectionId}/components', [GradingComponentController::class, 'index'])->name('sections.components');
    Route::get('sections/{sectionId}/components/data', [GradingComponentController::class, 'data'])->name('sections.components.data');
    Route::post('sections/{sectionId}/components', [GradingComponentController::class, 'store'])->name('sections.components.store');
    Route::get('sections/{sectionId}/copy-targets', [SectionCopyController::class, 'targets'])->name('sections.copy-targets');
    Route::post('sections/{sectionId}/components/copy', [SectionCopyController::class, 'components'])->name('sections.components.copy');
    Route::put('components/{componentId}', [GradingComponentController::class, 'update'])->name('components.update');
    Route::delete('components/{componentId}', [GradingComponentController::class, 'destroy'])->name('components.destroy');
    Route::post('components/{componentId}/toggle-lock', [GradingComponentController::class, 'toggleLock'])->name('components.toggle-lock');

    // Grading Items (per component, e.g. Quiz 1, Quiz 2...)
    Route::get('sections/{sectionId}/items', [GradingItemController::class, 'index'])->name('sections.items');
    Route::get('sections/{sectionId}/items/data', [GradingItemController::class, 'data'])->name('sections.items.data');
    Route::post('sections/{sectionId}/items', [GradingItemController::class, 'store'])->name('sections.items.store');
    Route::put('items/{itemId}', [GradingItemController::class, 'update'])->name('items.update');
    Route::delete('items/{itemId}', [GradingItemController::class, 'destroy'])->name('items.destroy');
    Route::post('items/{itemId}/toggle', [GradingItemController::class, 'toggle'])->name('items.toggle');

    // Transmutation
    Route::get('sections/{sectionId}/transmutation', [TransmutationController::class, 'index'])->name('sections.transmutation');
    Route::get('sections/{sectionId}/transmutation/data', [TransmutationController::class, 'data'])->name('sections.transmutation.data');
    Route::post('sections/{sectionId}/transmutation', [TransmutationController::class, 'store'])->name('sections.transmutation.store');
    Route::post('sections/{sectionId}/transmutation/default', [TransmutationController::class, 'useDefault'])->name('sections.transmutation.default');
    Route::delete('sections/{sectionId}/transmutation', [TransmutationController::class, 'reset'])->name('sections.transmutation.reset');
    // Attendance

    // Attendance - Index Page
    Route::get(
        'sections/{sectionId}/attendance',
        [AttendanceSessionController::class, 'page']
    )->name('attendance.index');

    // Attendance - Index Data
    Route::get(
        'sections/{sectionId}/attendance/data',
        [AttendanceSessionController::class, 'index']
    )->name('attendance.data');

    // Attendance - Summary Page
    Route::get(
        'sections/{sectionId}/attendance/summary',
        [AttendanceSessionController::class, 'summaryPage']
    )->name('attendance.summary');

    // Attendance - Summary Data
    Route::get(
        'sections/{sectionId}/attendance/summary/data',
        [AttendanceSessionController::class, 'summary']
    )->name('attendance.summary.data');

    // Attendance - Create Session
    Route::post(
        'sections/{sectionId}/attendance',
        [AttendanceSessionController::class, 'store']
    )->name('attendance.store');

    // Attendance - Session Page
    Route::get(
        'sections/{sectionId}/attendance/{sessionId}',
        [AttendanceSessionController::class, 'sessionPage']
    )->name('attendance.sessionPage');

    // Attendance - Session Data
    Route::get(
        'sections/{sectionId}/attendance/{sessionId}/data',
        [AttendanceSessionController::class, 'show']
    )->name('attendance.session.data');

    // Attendance - Close Session
    Route::post(
        'attendance-sessions/{sessionId}/close',
        [AttendanceSessionController::class, 'close']
    )->name('attendance.close');

    // Attendance - Delete Session
    Route::delete(
        'attendance-sessions/{sessionId}',
        [AttendanceSessionController::class, 'destroy']
    )->name('attendance.destroy');

    // Attendance Records - Bulk Update
    Route::post(
        'attendance-sessions/{sessionId}/bulk',
        [AttendanceRecordController::class, 'bulkUpdate']
    )->name('attendance.bulk');

    // Attendance Records - Mark All
    Route::post(
        'attendance-sessions/{sessionId}/mark-all',
        [AttendanceRecordController::class, 'markAll']
    )->name('attendance.mark-all');

    // Attendance - Summary PDF
    Route::get(
        'sections/{sectionId}/attendance/summary/pdf',
        [AttendanceSessionController::class, 'exportSummaryPdf']
    )->name('attendance.summary.pdf');
});

// ─── Student ──────────────────────────────────────────────────────────────────
// Open to students who have not verified their email yet.
Route::middleware(['auth', 'role:student'])->group(function () {
    Route::get('student/notifications', [StudentNotificationController::class, 'index'])->name('student.notifications.index');
    Route::post('student/notifications/read-all', [StudentNotificationController::class, 'markAllRead'])->name('student.notifications.read-all');
    Route::post('student/notifications/{id}/read', [StudentNotificationController::class, 'markRead'])->name('student.notifications.read');

    Route::get('my-sections', [StudentModuleController::class, 'dashboard'])->name('student.dashboard');
    Route::get('my-sections/browse', [StudentModuleController::class, 'browseSections'])->name('student.browse');
});

Route::middleware(['auth', 'verified', 'role:student'])->group(function () {
    Route::post('my-sections/{id}/self-enroll', [StudentModuleController::class, 'selfEnroll'])->name('student.self-enroll');
    Route::get('my-sections/{id}', [StudentModuleController::class, 'sectionModules'])->name('student.section');
    Route::get('my-sections/{sectionId}/modules/{moduleId}', [StudentModuleController::class, 'viewModule'])->name('student.module');
    Route::post('modules/{id}/mark-read', [StudentModuleController::class, 'markRead'])->name('modules.mark-read');
    Route::get('my-sections/{id}/grades', [StudentModuleController::class, 'grades'])->name('student.grades');

    Route::get('my-sections/{sectionId}/assignments', [SubmissionController::class, 'studentAssignments'])->name('student.submissions');
    Route::get('assignments/{assignmentId}/submit', [SubmissionController::class, 'create'])->name('assignments.submit');
    Route::get('assignments/{assignmentId}/waiting-room', [AssessmentLobbyController::class, 'join'])->name('assignments.lobby.join');
    Route::post('assignments/{assignmentId}/waiting-room', [AssessmentLobbyController::class, 'profile'])->middleware('throttle:20,1,lobby-profile')->name('assignments.lobby.profile');
    Route::post('assignments/{assignmentId}/lobby/enter', [AssessmentLobbyController::class, 'enter'])->middleware('throttle:20,1,lobby-enter')->name('assignments.lobby.enter');
    Route::post('assignments/{assignmentId}/lobby/ping', [AssessmentLobbyController::class, 'ping'])->middleware('throttle:60,1,lobby')->name('assignments.lobby.ping');
    Route::post('assignments/{assignmentId}/start', [SubmissionController::class, 'startExam'])->name('assignments.start');
    Route::post('assignments/{assignmentId}/draft', [SubmissionController::class, 'saveDraft'])->middleware('throttle:120,1')->name('assignments.draft');
    Route::post('assignments/{assignmentId}/submit', [SubmissionController::class, 'store'])->middleware('throttle:ai')->name('assignments.submit.store');
    Route::post('submissions/{id}/proctoring-events', [SubmissionController::class, 'recordProctoringEvent'])->middleware('throttle:60,1,proctoring')->name('submissions.proctoring-events');
    Route::post('submissions/{id}/retake-request', [SubmissionController::class, 'requestRetake'])->middleware('throttle:10,1,retake')->name('submissions.retake-request');
    Route::get('submissions/{id}', [SubmissionController::class, 'show'])->name('submissions.show');
});

// ─── Admin Only ───────────────────────────────────────────────────────────────
Route::middleware(['auth', 'verified', 'role:admin', 'admin.2fa'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', [AdminController::class, 'dashboard'])->name('dashboard');
    Route::get('/dashboard/data', [AdminController::class, 'dashboardData'])->name('dashboard.data');

    Route::get('/users', [AdminController::class, 'index'])->name('users');
    Route::get('/users/data', [AdminController::class, 'users'])->name('users.list');
    Route::post('/users/teachers', [AdminController::class, 'storeTeacher'])->middleware('throttle:10,1')->name('users.teachers.store');
    Route::put('/users/{user}', [AdminController::class, 'update'])->name('users.update');
    Route::put('/users/{user}/role', [AdminController::class, 'updateRole'])->name('users.role');

    Route::get('reports', [AdminController::class, 'reports_index'])->name('reports');
    Route::get('reports/data', [AdminController::class, 'reports'])->name('reports.data');

    Route::get('ai-settings', [AiSettingsController::class, 'edit'])
        ->name('ai-settings.edit');

    Route::get('ai-settings/data', [AiSettingsController::class, 'data'])
        ->name('ai-settings.data');

    Route::get('email-settings', [AppSettingsController::class, 'edit'])->name('email-settings.edit');
    Route::put('email-settings', [AppSettingsController::class, 'update'])->name('email-settings.update');

    Route::put('ai-settings', [AiSettingsController::class, 'update'])
        ->name('ai-settings.update');

    Route::put('ai-settings/grading-budget', [AiSettingsController::class, 'updateGradingBudget'])
        ->name('ai-settings.grading-budget.update');

    Route::put('ai-settings/providers/{id}', [AiSettingsController::class, 'updateProvider'])
        ->name('ai-settings.providers.update');

    Route::put('ai-settings/providers/{id}/toggle', [AiSettingsController::class, 'toggleProvider'])
        ->name('ai-settings.providers.toggle');

    Route::post('ai-settings/providers/{id}/check', [AiSettingsController::class, 'checkProvider'])
        ->name('ai-settings.providers.check');

    // Semesters — admin only
    Route::get('/semesters', [SemesterController::class, 'index'])
        ->name('semesters.index');

    Route::get('/semesters/data', [SemesterController::class, 'semesters_data'])
        ->name('semesters.data');

    Route::get('/semesters/create', [SemesterController::class, 'create'])
        ->name('semesters.create');

    Route::post('/semesters/store', [SemesterController::class, 'store'])
        ->name('semesters.store');

    Route::get('/semesters/edit/{id}', [SemesterController::class, 'edit'])
        ->name('semesters.edit');

    Route::put('/semesters/update/{id}', [SemesterController::class, 'update'])
        ->name('semesters.update');

    Route::delete('/semesters/delete/{id}', [SemesterController::class, 'destroy'])
        ->name('semesters.destroy');

    Route::put('/semesters/set-active/{id}', [SemesterController::class, 'setActive'])
        ->name('semesters.setActive');
});

Route::patch('email/correct', CorrectEmailController::class)
    ->middleware(['auth', 'throttle:5,1,email-correct'])
    ->name('verification.email.update');

Route::get('/health', function () {
    return 'OK';
});

require __DIR__.'/settings.php';
