export type FormErrors = Record<string, string | string[] | undefined>;

/** First message for a field; Laravel returns arrays of messages. */
export function fieldError(
    errors: FormErrors,
    key: string,
): string | undefined {
    const value = errors[key];

    return Array.isArray(value) ? value[0] : value;
}

/** First message for any key under a prefix (e.g. "questions.2."). */
export function errorUnder(
    errors: FormErrors,
    prefix: string,
): string | undefined {
    const key = Object.keys(errors).find(
        (name) => name === prefix || name.startsWith(`${prefix}.`),
    );

    return key ? fieldError(errors, key) : undefined;
}
