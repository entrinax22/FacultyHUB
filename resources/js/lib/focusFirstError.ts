/**
 * Moves focus to the first field with an error. Field ids match their names.
 */
export function focusFirstError(errors: Record<string, string>) {
    const selector = Object.keys(errors)
        .map((name) => `#${CSS.escape(name)}`)
        .join(',');

    if (selector) {
        // querySelector returns the first match in page order.
        document.querySelector<HTMLElement>(selector)?.focus();
    }
}
