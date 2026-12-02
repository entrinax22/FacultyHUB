<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useConfirmDialogHost } from '@/composables/useConfirmDialog';

const {
    state,
    confirm,
    cancel,
    registerHost,
    unregisterHost,
    takeReturnFocus,
} = useConfirmDialogHost();

const cancelButton = ref<InstanceType<typeof Button> | null>(null);
// Bumped to remount the dialog instantly (no exit animation) on navigation.
const dialogKey = ref(0);
const confirmButton = ref<InstanceType<typeof Button> | null>(null);

function focusInitial(event: Event): void {
    // Destructive and high-impact actions start on Cancel so Enter never confirms by accident.
    const target =
        state.initialFocus === 'cancel'
            ? cancelButton.value
            : confirmButton.value;
    const el = target?.$el as HTMLElement | undefined;

    if (el) {
        event.preventDefault();
        el.focus();
    }
}

function restoreFocus(event: Event): void {
    const el = takeReturnFocus();

    if (el && el.isConnected) {
        event.preventDefault();
        el.focus();
    }
}

function onOpenChange(open: boolean): void {
    // Escape, overlay click and the close (X) button all land here.
    if (!open) {
        cancel();
    }
}

/*
 * The host lives in the persistent layout, so it survives page changes.
 * Any real navigation must cancel a pending confirmation; otherwise a later
 * click on Confirm would run the previous page's action.
 */
function cancelOnNavigation(): void {
    if (state.open) {
        cancel();
        // The exit animation can stall while the page swaps, leaving a stale
        // (already cancelled) dialog on screen; remove it immediately instead.
        takeReturnFocus();
        dialogKey.value++;
    }
}

const stopListeners: Array<() => void> = [];

onMounted(() => {
    registerHost();

    stopListeners.push(
        // Server visits (links, router.visit, form posts). Partial reloads and
        // prefetches keep the current page, so they must not cancel the dialog.
        router.on('start', (event) => {
            const visit = event.detail.visit;

            if (
                visit.prefetch ||
                visit.only.length > 0 ||
                visit.except.length > 0
            ) {
                return;
            }

            cancelOnNavigation();
        }),
    );

    // Browser Back/Forward: fires before Inertia swaps the page.
    window.addEventListener('popstate', cancelOnNavigation);
    stopListeners.push(() =>
        window.removeEventListener('popstate', cancelOnNavigation),
    );
});

onBeforeUnmount(() => {
    stopListeners.splice(0).forEach((stop) => stop());
    unregisterHost();
});
</script>

<template>
    <Dialog :key="dialogKey" :open="state.open" @update:open="onOpenChange">
        <DialogContent
            class="sm:max-w-md"
            data-test="confirm-dialog"
            @open-auto-focus="focusInitial"
            @close-auto-focus="restoreFocus"
        >
            <DialogHeader>
                <DialogTitle>{{ state.title }}</DialogTitle>
                <DialogDescription class="break-words">
                    {{ state.message }}
                </DialogDescription>
            </DialogHeader>

            <DialogFooter>
                <Button
                    ref="cancelButton"
                    type="button"
                    variant="outline"
                    data-test="confirm-dialog-cancel"
                    @click="cancel"
                >
                    {{ state.cancelText }}
                </Button>
                <Button
                    ref="confirmButton"
                    type="button"
                    :variant="state.destructive ? 'destructive' : 'default'"
                    data-test="confirm-dialog-confirm"
                    @click="confirm"
                >
                    {{ state.confirmText }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
