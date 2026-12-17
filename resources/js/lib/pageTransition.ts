import type { VisitOptions } from '@inertiajs/core';

/** Waiting room and answering pages: they must open at once, with no fade. */
const EXAM_PAGE = /\/assignments\/[^/]+\/(submit|waiting-room|lobbies\/[^/]+)\/?([?#]|$)/;

/**
 * Crossfades page changes. Refreshes, filters, form posts and background
 * loads keep the same page, so they swap instantly.
 */
export function pageTransition(
    href: string,
    options: VisitOptions,
): VisitOptions {
    const samePage =
        options.async ||
        options.preserveState ||
        options.only?.length ||
        options.except?.length ||
        (options.method ?? 'get') !== 'get';

    if (samePage || EXAM_PAGE.test(href)) {
        return {};
    }

    return {
        // Clicking again mid-fade skips the fade, which is not an error.
        viewTransition: (transition) => {
            transition.ready.catch(() => undefined);
        },
    };
}
