/**
 * Client view of a timed exam attempt, derived only from what the server
 * sends (`exam` props). The server stays authoritative for every deadline.
 */

export type ExamAttemptProps = {
    started_at: string | null;
    expires_at: string | null;
    proctoring_enabled: boolean;
} | null;

/**
 * Started from the attempt itself. Legacy Exams without a time limit have
 * no end time, but their attempt is still started.
 */
export function isAttemptStarted(
    startedAt: string | null | undefined,
): boolean {
    return Boolean(startedAt);
}

/**
 * A countdown is shown only for an end time the server sent: the attempt's
 * time limit, capped at the due date. Legacy attempts without a time limit
 * get none (the server still enforces their due date).
 */
export function hasEnforcedEndTime(
    startedAt: string | null | undefined,
    expiresAt: string | null | undefined,
): boolean {
    return isAttemptStarted(startedAt) && Boolean(expiresAt);
}

/** Fullscreen and monitoring wording belong to monitored attempts only. */
export function isMonitored(exam: ExamAttemptProps | undefined): boolean {
    return Boolean(exam?.proctoring_enabled);
}
