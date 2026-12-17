/**
 * For a TransitionGroup's before-leave: holds the leaving item where it was,
 * so the others can slide past it. The list itself must be `relative`.
 */
export function holdPlace(element: Element): void {
    const item = element as HTMLElement;
    const { offsetLeft, offsetTop, offsetWidth } = item;

    Object.assign(item.style, {
        position: 'absolute',
        left: `${offsetLeft}px`,
        top: `${offsetTop}px`,
        width: `${offsetWidth}px`,
    });
}
