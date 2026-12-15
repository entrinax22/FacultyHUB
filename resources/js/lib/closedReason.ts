/** Why an attempt was submitted by someone other than the student's own tap. */
const REASONS: Record<string, string> = {
    violation_limit_reached:
        'Submitted automatically: the violation limit was reached.',
    session_ended_by_teacher: 'Submitted when the teacher ended the session.',
    submitted_by_teacher: 'Submitted by the teacher.',
    time_expired: 'Submitted automatically: time ran out.',
    time_expired_using_saved_draft: 'Submitted automatically: time ran out.',
    time_expired_without_saved_answers:
        'Submitted automatically: time ran out before any answer was saved.',
    submitted_after_expiry_using_saved_draft:
        'Submitted automatically: time ran out.',
};

export function closedReasonText(reason: string | null | undefined): string {
    return reason ? (REASONS[reason] ?? '') : '';
}
