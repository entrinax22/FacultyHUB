import assert from 'node:assert/strict';
import test from 'node:test';

import { validateSchedule } from '../../resources/js/lib/assignmentWizard.ts';
import {
    hasEnforcedEndTime,
    isAttemptStarted,
    isMonitored,
} from '../../resources/js/lib/examAttempt.ts';

const STARTED = '2026-12-02T10:00:00+00:00';
const ENDS = '2026-12-02T10:30:00+00:00';

test('a legacy attempt without a time limit is started but has no timer', () => {
    assert.equal(isAttemptStarted(STARTED), true);
    assert.equal(hasEnforcedEndTime(STARTED, null), false);
});

test('a timed attempt shows a timer only once started', () => {
    assert.equal(hasEnforcedEndTime(STARTED, ENDS), true);
    assert.equal(hasEnforcedEndTime(null, ENDS), false);
    assert.equal(isAttemptStarted(null), false);
});

test('monitoring wording and fullscreen follow the monitoring flag only', () => {
    const exam = { started_at: STARTED, expires_at: ENDS };

    assert.equal(isMonitored({ ...exam, proctoring_enabled: false }), false);
    assert.equal(isMonitored({ ...exam, proctoring_enabled: true }), true);
    assert.equal(isMonitored(null), false);
});

test('a locked Exam is not forced to gain a time limit in the wizard', () => {
    const legacyExam = {
        type: 'essay',
        category: 'exam',
        proctoring_enabled: false,
        duration_minutes: '',
    };

    // New or unattempted Exams still need a time limit.
    assert.ok(
        validateSchedule({ ...legacyExam, structureLocked: false })
            .duration_minutes,
    );
    assert.deepEqual(
        validateSchedule({ ...legacyExam, structureLocked: true }),
        {},
    );
});
