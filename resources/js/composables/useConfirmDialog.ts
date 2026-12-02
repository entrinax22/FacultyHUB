import { reactive, readonly } from 'vue';

export type ConfirmOptions = {
    title: string;
    message: string;
    confirmText?: string;
    cancelText?: string;
    destructive?: boolean;
    /** Which button gets focus first. Defaults to Cancel for destructive dialogs. */
    initialFocus?: 'cancel' | 'confirm';
};

type ConfirmState = Required<ConfirmOptions> & { open: boolean };

const state = reactive<ConfirmState>({
    open: false,
    title: '',
    message: '',
    confirmText: 'Confirm',
    cancelText: 'Cancel',
    destructive: false,
    initialFocus: 'confirm',
});

let resolver: ((value: boolean) => void) | null = null;
let returnFocusTo: HTMLElement | null = null;
let mountedHosts = 0;

function settle(value: boolean): void {
    const resolve = resolver;

    resolver = null;
    state.open = false;
    resolve?.(value);
}

/**
 * Ask the user to confirm an action. Resolves true only when the confirm
 * button is pressed; Cancel, Escape, overlay click, close, or a newer
 * confirmation request all resolve false.
 */
export function confirmAction(options: ConfirmOptions): Promise<boolean> {
    // No dialog host mounted (e.g. a layout without it): keep the old behaviour.
    if (mountedHosts === 0) {
        return Promise.resolve(window.confirm(options.message));
    }

    // Only one confirmation may be pending; an earlier one is treated as cancelled.
    if (resolver) {
        settle(false);
    }

    const active = document.activeElement;

    returnFocusTo =
        active instanceof HTMLElement && active !== document.body
            ? active
            : null;

    Object.assign(state, {
        title: options.title,
        message: options.message,
        confirmText: options.confirmText ?? 'Confirm',
        cancelText: options.cancelText ?? 'Cancel',
        destructive: options.destructive ?? false,
        initialFocus:
            options.initialFocus ??
            (options.destructive ? 'cancel' : 'confirm'),
    });
    state.open = true;

    return new Promise<boolean>((resolve) => {
        resolver = resolve;
    });
}

/** Internal API for the single ConfirmDialog host component. */
export function useConfirmDialogHost() {
    return {
        state: readonly(state),
        confirm: () => settle(true),
        cancel: () => settle(false),
        registerHost: () => {
            mountedHosts++;
        },
        unregisterHost: () => {
            mountedHosts = Math.max(0, mountedHosts - 1);

            if (mountedHosts === 0 && resolver) {
                settle(false);
            }
        },
        takeReturnFocus: (): HTMLElement | null => {
            const el = returnFocusTo;

            returnFocusTo = null;

            return el;
        },
    };
}
