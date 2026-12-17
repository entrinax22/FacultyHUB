<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

import { Button } from '@/components/ui/button';
import type { PollStatus } from '@/lib/lobby';

/** Tells the viewer that a lobby page is no longer being kept up to date. */
defineProps<{
    status: PollStatus;
    /** Shown when the server no longer gives this viewer the page. */
    missingText: string;
    backHref: string;
    backLabel: string;
}>();

/** Signing in brings the viewer back to the page they reloaded. */
function reloadPage() {
    window.location.reload();
}
</script>

<template>
    <div
        v-if="
            status === 'offline' ||
            status === 'signed_out' ||
            status === 'missing'
        "
        class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-500 bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-100"
        role="alert"
    >
        <p v-if="status === 'offline'" class="font-medium">
            Connection lost. Retrying… This page may be out of date.
        </p>
        <template v-else-if="status === 'signed_out'">
            <p class="font-medium">You were signed out.</p>
            <Button type="button" size="sm" @click="reloadPage">
                Sign in again
            </Button>
        </template>
        <template v-else>
            <p class="font-medium">{{ missingText }}</p>
            <Button size="sm" as-child>
                <Link :href="backHref">{{ backLabel }}</Link>
            </Button>
        </template>
    </div>
</template>
