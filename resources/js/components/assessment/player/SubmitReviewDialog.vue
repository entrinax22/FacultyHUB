<script setup lang="ts">
import { AlertTriangle, CheckCircle2, Loader2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * Review step before the final, one-time submission: shows what is still
 * unanswered and lets the student jump back or confirm.
 */
const open = defineModel<boolean>('open', { required: true });

const props = defineProps<{
    answered: boolean[];
    submitting?: boolean;
    /** Unanswered questions block submission (legacy all-answers rule). */
    requireAll?: boolean;
}>();

const emit = defineEmits<{
    confirm: [];
    go: [index: number];
}>();

const unanswered = computed(() =>
    props.answered
        .map((isAnswered, index) => (isAnswered ? -1 : index))
        .filter((index) => index >= 0),
);
const blocked = computed(
    () => Boolean(props.requireAll) && unanswered.value.length > 0,
);

/* A second tap on the same spot must not be able to submit. */
const sure = ref(false);

watch(open, () => {
    sure.value = false;
});

function goTo(index: number) {
    open.value = false;
    emit('go', index);
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Submit your answers?</DialogTitle>
                <DialogDescription>
                    You can submit only once. After that, your answers can't be
                    changed.
                </DialogDescription>
            </DialogHeader>

            <div class="space-y-3 text-sm">
                <p
                    v-if="unanswered.length === 0"
                    class="flex items-center gap-2"
                >
                    <CheckCircle2
                        class="size-4 text-emerald-600"
                        aria-hidden="true"
                    />
                    All {{ props.answered.length }} questions are answered.
                </p>
                <template v-else>
                    <p class="flex items-start gap-2">
                        <AlertTriangle
                            class="mt-0.5 size-4 shrink-0 text-amber-600"
                            aria-hidden="true"
                        />
                        <span>
                            {{ unanswered.length }} of
                            {{ props.answered.length }} questions
                            {{ unanswered.length === 1 ? 'is' : 'are' }} not
                            answered{{
                                blocked
                                    ? '. Answer every question before submitting.'
                                    : ' and will earn no points.'
                            }}
                        </span>
                    </p>
                    <div>
                        <p class="mb-2 text-muted-foreground">
                            Go to an unanswered question:
                        </p>
                        <ul class="flex flex-wrap gap-1.5">
                            <li v-for="index in unanswered" :key="index">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="h-8 min-w-10 tabular-nums"
                                    :aria-label="`Go to question ${index + 1}`"
                                    @click="goTo(index)"
                                >
                                    {{ index + 1 }}
                                </Button>
                            </li>
                        </ul>
                    </div>
                </template>

                <label
                    v-if="!blocked"
                    class="flex cursor-pointer items-start gap-3 rounded-lg border p-3"
                >
                    <input
                        v-model="sure"
                        type="checkbox"
                        class="mt-0.5 size-4 shrink-0 accent-primary"
                    />
                    <span>I am finished and want to submit my answers.</span>
                </label>
            </div>

            <DialogFooter class="gap-2">
                <Button
                    type="button"
                    variant="outline"
                    :disabled="props.submitting"
                    @click="open = false"
                >
                    Keep working
                </Button>
                <Button
                    type="button"
                    :disabled="props.submitting || blocked || !sure"
                    @click="emit('confirm')"
                >
                    <Loader2
                        v-if="props.submitting"
                        class="mr-1.5 size-4 animate-spin motion-reduce:animate-none"
                        aria-hidden="true"
                    />
                    {{ props.submitting ? 'Submitting…' : 'Submit answers' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
