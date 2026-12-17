<script setup lang="ts">
import axios from 'axios';
import { ref } from 'vue';

import { Button } from '@/components/ui/button';
import { usePolling } from '@/lib/lobby';

type Warning = { id: number; body: string };

const props = defineProps<{ assignmentId: string }>();

const emit = defineEmits<{
    locked: [locked: boolean];
    /** The server submitted the attempt while this page was open. */
    closed: [];
}>();

const warnings = ref<Warning[]>([]);
const locked = ref(false);
let seen: number[] = [];
let wasOpen = false;

usePolling(async () => {
    const sent = [...seen];
    const response = await axios.post(
        `/assignments/${props.assignmentId}/lobby/ping`,
        { seen: sent },
        // Without a limit, one request lost on a weak connection would stop
        // all later ones, and the teacher would see the student as offline.
        { timeout: 10000 },
    );
    const data = response.data?.data;

    if (!data) {
        return;
    }

    seen = seen.filter((id) => !sent.includes(id));
    warnings.value = data.warnings.filter(
        (warning: Warning) => !seen.includes(warning.id),
    );

    if (locked.value !== data.locked) {
        locked.value = data.locked;
        emit('locked', data.locked);
    }

    if (!data.finalized) {
        wasOpen = true;
    } else if (wasOpen) {
        wasOpen = false;
        emit('closed');
    }
}, 10000);

function dismiss(id: number) {
    seen.push(id);
    warnings.value = warnings.value.filter((warning) => warning.id !== id);
}
</script>

<template>
    <div v-if="locked || warnings.length" class="space-y-2">
        <div
            v-if="locked"
            class="animate-drop rounded-xl border border-red-500 bg-red-50 p-4 text-sm text-red-900 dark:bg-red-950/30 dark:text-red-200"
            role="alert"
        >
            <p class="font-semibold">Your attempt is locked.</p>
            <p class="mt-1">
                Wait for your teacher to let you continue. The timer is still
                running.
            </p>
        </div>
        <div
            v-for="warning in warnings"
            :key="warning.id"
            class="animate-drop fixed inset-x-4 top-4 z-50 mx-auto max-w-md rounded-xl border border-amber-500 bg-amber-50 p-4 text-sm text-amber-950 shadow-lg dark:bg-amber-950 dark:text-amber-100"
            role="alert"
        >
            <p class="font-semibold">Message from your teacher</p>
            <p class="mt-1 break-words">{{ warning.body }}</p>
            <Button
                type="button"
                size="sm"
                class="mt-2"
                @click="dismiss(warning.id)"
            >
                I understand
            </Button>
        </div>
    </div>
</template>
