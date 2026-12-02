<script setup lang="ts">
import { AlertTriangle, Check, CloudOff, Loader2 } from 'lucide-vue-next';
import { computed } from 'vue';

import { Button } from '@/components/ui/button';

export type AutosaveState = 'idle' | 'pending' | 'saving' | 'saved' | 'error';

const props = defineProps<{
    state: AutosaveState;
    savedAt?: Date | null;
    online?: boolean;
}>();

const emit = defineEmits<{
    retry: [];
}>();

const savedTime = computed(() =>
    props.savedAt
        ? props.savedAt.toLocaleTimeString([], {
              hour: 'numeric',
              minute: '2-digit',
          })
        : '',
);
</script>

<template>
    <div
        class="flex min-h-8 items-center gap-2 text-sm"
        role="status"
        aria-live="polite"
    >
        <template v-if="props.online === false">
            <CloudOff class="size-4 text-amber-600" aria-hidden="true" />
            <span>
                You're offline. Answers are kept on this device and will save
                when you reconnect.
            </span>
        </template>
        <template v-else-if="props.state === 'saving'">
            <Loader2
                class="size-4 animate-spin text-muted-foreground motion-reduce:animate-none"
                aria-hidden="true"
            />
            <span class="text-muted-foreground">Saving…</span>
        </template>
        <template v-else-if="props.state === 'error'">
            <AlertTriangle class="size-4 text-destructive" aria-hidden="true" />
            <span>Not saved yet. Answers are kept on this device.</span>
            <Button
                type="button"
                variant="outline"
                size="sm"
                class="h-7"
                @click="emit('retry')"
            >
                Retry now
            </Button>
        </template>
        <template v-else-if="props.state === 'pending'">
            <span class="text-muted-foreground">Unsaved changes</span>
        </template>
        <template v-else-if="props.state === 'saved'">
            <Check class="size-4 text-emerald-600" aria-hidden="true" />
            <span class="text-muted-foreground">
                Saved{{ savedTime ? ` at ${savedTime}` : '' }}
            </span>
        </template>
    </div>
</template>
