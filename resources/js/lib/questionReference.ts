/**
 * The part of a question that the following items share: the lead-in and its
 * code block, or otherwise everything above the last blank line. Items that
 * refer to the same code or passage each carry their own copy of it, so it
 * stays on screen with every one of them.
 */
export function sharedReference(question: string): string {
    const text = question.replace(/\r\n?/g, '\n').trim();
    const block = text.match(/^[\s\S]*```[\s\S]*?```/);

    if (block) {
        return block[0];
    }

    const blankLine = text.lastIndexOf('\n\n');

    return blankLine > 0 ? text.slice(0, blankLine).trimEnd() : '';
}

/** `question` with the reference of `previous` put above it. */
export function withReference(previous: string, question: string): string {
    const reference = sharedReference(previous);
    const own = question.replace(/\r\n?/g, '\n');

    if (!reference || own.startsWith(reference)) {
        return question;
    }

    return `${reference}\n\n${own.trimStart()}`;
}
