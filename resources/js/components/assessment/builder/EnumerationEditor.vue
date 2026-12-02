<script setup lang="ts">
import { Plus, Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import type {
    AssignmentQuestion,
    EnumerationItem,
} from '@/lib/assignmentTypes';
import { fieldError } from '@/lib/formErrors';
import type { FormErrors } from '@/lib/formErrors';

import AcceptedAnswersEditor from './AcceptedAnswersEditor.vue';

const question = defineModel<AssignmentQuestion>({ required: true });

const props = defineProps<{
    index: number;
    errors: FormErrors;
}>();

const MAX_ITEMS = 50;

const items = computed<EnumerationItem[]>(
    () => question.value.answer_config?.items ?? [],
);

const ordered = computed({
    get: () => Boolean(question.value.answer_config?.ordered),
    set: (value: boolean) => {
        question.value.answer_config = {
            ...(question.value.answer_config ?? {}),
            ordered: value,
        };
    },
});

const perItem = computed(() => {
    const count = items.value.length || 1;
    const value = Number(question.value.points || 0) / count;

    return Number.isFinite(value) ? Math.round(value * 100) / 100 : 0;
});

function addItem() {
    const config = (question.value.answer_config ??= {});
    (config.items ??= []).push({ accepted_answers: [''] });
}

function removeItem(itemIndex: number) {
    question.value.answer_config?.items?.splice(itemIndex, 1);
}
</script>

<template>
    <div class="space-y-3">
        <label
            class="flex w-fit cursor-pointer items-center gap-2 text-sm text-muted-foreground"
        >
            <Checkbox
                :model-value="ordered"
                @update:model-value="ordered = $event === true"
            />
            Answers must be in this order
        </label>

        <p class="text-xs text-muted-foreground">
            Students get {{ perItem }} point{{ perItem === 1 ? '' : 's' }} for
            each correct item{{
                ordered ? ' in the right position' : ', in any order'
            }}. Repeating an answer earns credit only once.
        </p>

        <ol class="space-y-3">
            <li
                v-for="(item, itemIndex) in items"
                :key="itemIndex"
                class="rounded-lg border border-dashed p-3"
            >
                <div class="mb-2 flex items-center justify-between gap-2">
                    <span class="text-sm font-medium">
                        Item {{ itemIndex + 1 }}
                    </span>
                    <Button
                        v-if="items.length > 1"
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-8 text-muted-foreground"
                        :aria-label="`Remove item ${itemIndex + 1}`"
                        @click="removeItem(itemIndex)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>
                <AcceptedAnswersEditor
                    v-model="item.accepted_answers"
                    :label="`Item ${itemIndex + 1}`"
                    :id-prefix="`q${props.index}-item${itemIndex}`"
                    :invalid="
                        Boolean(
                            fieldError(
                                props.errors,
                                `questions.${props.index}.answer_config.items.${itemIndex}`,
                            ),
                        )
                    "
                />
            </li>
        </ol>

        <Button
            v-if="items.length < MAX_ITEMS"
            type="button"
            variant="ghost"
            size="sm"
            class="h-8 px-2 text-xs"
            @click="addItem"
        >
            <Plus class="mr-1 size-3.5" />
            Add item
        </Button>
    </div>
</template>
