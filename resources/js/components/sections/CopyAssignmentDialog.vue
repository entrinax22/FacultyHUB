<script setup lang="ts">
import axios from 'axios';
import { ref, watch } from 'vue';
import SectionPicker from '@/components/sections/SectionPicker.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { showApiError, showApiToast } from '@/lib/flashToast';

type Result = {
    section: string;
    status: 'copied' | 'skipped';
    component: 'linked' | 'added' | 'missing' | 'over_limit' | null;
};

const props = defineProps<{ sectionId: string }>();

// The assignment being copied; null keeps the dialog closed.
const assignment = defineModel<{ id: string; title: string } | null>({
    required: true,
});

const selected = ref<string[]>([]);
const dueDate = ref('');
const releaseAt = ref('');
const createComponent = ref(true);
const results = ref<Result[] | null>(null);
const copying = ref(false);

watch(assignment, () => {
    selected.value = [];
    dueDate.value = '';
    releaseAt.value = '';
    createComponent.value = true;
    results.value = null;
});

const componentNotes: Record<NonNullable<Result['component']>, string> = {
    linked: 'Added to the class record.',
    added: 'Grading component set up and added to the class record.',
    missing: 'No matching grading component. Choose one before grading.',
    over_limit:
        'The grading component would pass 100%, so none was set. Choose one before grading.',
};

function describe(result: Result): string {
    if (result.status === 'skipped') {
        return 'Skipped: an assignment with this title and period is already there.';
    }

    return [
        'Copied as a draft.',
        result.component ? componentNotes[result.component] : '',
    ].join(' ');
}

function needsAttention(result: Result): boolean {
    return result.component === 'missing' || result.component === 'over_limit';
}

function toUtcDateTime(value: string): string | null {
    return value ? new Date(value).toISOString() : null;
}

async function copy(): Promise<void> {
    if (!assignment.value) {
        return;
    }

    copying.value = true;

    try {
        const response = await axios.post(
            `/assignments/${assignment.value.id}/copy`,
            {
                section_ids: selected.value,
                due_date: toUtcDateTime(dueDate.value),
                answer_release_at: toUtcDateTime(releaseAt.value),
                create_component: createComponent.value,
            },
        );

        showApiToast(response);
        results.value = response.data.data;
    } catch (error) {
        showApiError(error);
    } finally {
        copying.value = false;
    }
}
</script>

<template>
    <Dialog
        :open="assignment !== null"
        @update:open="(open) => !open && (assignment = null)"
    >
        <DialogContent class="max-h-[85vh] overflow-y-auto sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>Copy to sections</DialogTitle>
                <DialogDescription class="break-words">
                    "{{ assignment?.title }}" is copied with its questions as a
                    draft. Publish each copy when you are ready.
                </DialogDescription>
            </DialogHeader>

            <ul v-if="results" class="space-y-3 text-sm" role="status">
                <li v-for="result in results" :key="result.section">
                    <p class="font-medium">{{ result.section }}</p>
                    <p
                        :class="
                            needsAttention(result)
                                ? 'text-destructive'
                                : 'text-muted-foreground'
                        "
                    >
                        {{ describe(result) }}
                    </p>
                </li>
            </ul>

            <div v-else class="space-y-4">
                <SectionPicker
                    v-model="selected"
                    :section-id="props.sectionId"
                />

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="copy_due_date">Due date (optional)</Label>
                        <Input
                            id="copy_due_date"
                            v-model="dueDate"
                            type="datetime-local"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="copy_release_at">
                            Release answers (optional)
                        </Label>
                        <Input
                            id="copy_release_at"
                            v-model="releaseAt"
                            type="datetime-local"
                        />
                    </div>
                </div>

                <div class="flex items-center gap-3">
                    <Checkbox
                        id="copy_create_component"
                        v-model="createComponent"
                    />
                    <Label for="copy_create_component">
                        Add the grading component if missing
                    </Label>
                </div>
            </div>

            <DialogFooter>
                <Button v-if="results" @click="assignment = null">Done</Button>
                <Button
                    v-else
                    :disabled="copying || selected.length === 0"
                    @click="copy"
                >
                    <Spinner v-if="copying" aria-hidden="true" />
                    Copy to {{ selected.length }}
                    {{ selected.length === 1 ? 'section' : 'sections' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
