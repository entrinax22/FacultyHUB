<script setup lang="ts">
import { Check, Plus, Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Textarea } from '@/components/ui/textarea';
import type { AssignmentQuestion } from '@/lib/assignmentTypes';
import { fieldError } from '@/lib/formErrors';
import type { FormErrors } from '@/lib/formErrors';

const question = defineModel<AssignmentQuestion>({ required: true });

const props = defineProps<{
    index: number;
    errors: FormErrors;
}>();

const MAX_CHOICES = 10;

const multiple = computed({
    get: () => Boolean(question.value.answer_config?.multiple_answers),
    set: (value: boolean) => {
        question.value.answer_config = {
            ...(question.value.answer_config ?? {}),
            multiple_answers: value,
        };

        // Leaving multi-answer mode keeps only the first correct choice.
        if (!value) {
            let kept = false;
            question.value.choices.forEach((choice) => {
                choice.is_correct = choice.is_correct && !kept;
                kept = kept || choice.is_correct;
            });
        }
    },
});

function toggleCorrect(choiceIndex: number) {
    const choices = question.value.choices;

    if (multiple.value) {
        choices[choiceIndex].is_correct = !choices[choiceIndex].is_correct;

        return;
    }

    choices.forEach((choice, index) => {
        choice.is_correct = index === choiceIndex;
    });
}

function addChoice() {
    question.value.choices.push({ choice_text: '', is_correct: false });
}

function removeChoice(choiceIndex: number) {
    question.value.choices.splice(choiceIndex, 1);
}

const label = computed(() => `question ${props.index + 1}`);
</script>

<template>
    <div class="space-y-3">
        <label
            class="flex w-fit cursor-pointer items-center gap-2 text-sm text-muted-foreground"
        >
            <Checkbox
                :model-value="multiple"
                @update:model-value="multiple = $event === true"
            />
            More than one answer is correct
        </label>

        <p class="text-xs text-muted-foreground">
            {{
                multiple
                    ? 'Students must select every correct choice, and no others, to earn the points.'
                    : 'Select the one correct choice.'
            }}
        </p>

        <ul class="space-y-2" :aria-label="`Choices for ${label}`">
            <li
                v-for="(choice, choiceIndex) in question.choices"
                :key="choice.id ?? choiceIndex"
                class="flex items-center gap-2"
            >
                <button
                    type="button"
                    :role="multiple ? 'checkbox' : 'radio'"
                    :aria-checked="choice.is_correct"
                    :aria-label="`Choice ${choiceIndex + 1} is correct`"
                    class="flex size-7 shrink-0 items-center justify-center rounded-full border transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                    :class="[
                        multiple ? 'rounded-md' : 'rounded-full',
                        choice.is_correct
                            ? 'border-emerald-600 bg-emerald-600 text-white dark:border-emerald-500 dark:bg-emerald-500'
                            : 'border-input text-transparent hover:border-muted-foreground',
                    ]"
                    @click="toggleCorrect(choiceIndex)"
                >
                    <Check class="size-4" />
                </button>
                <Textarea
                    v-model="choice.choice_text"
                    maxlength="1000"
                    :placeholder="`Choice ${choiceIndex + 1}`"
                    :aria-label="`Choice ${choiceIndex + 1} text`"
                    :aria-invalid="
                        Boolean(
                            fieldError(
                                props.errors,
                                `questions.${props.index}.choices.${choiceIndex}.choice_text`,
                            ),
                        )
                    "
                    :rows="choice.choice_text.split('\n').length"
                    class="field-sizing-content min-h-9 min-w-0 flex-1 py-1.5 font-mono whitespace-pre-wrap"
                />
                <Button
                    v-if="question.choices.length > 2"
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="size-8 shrink-0 text-muted-foreground"
                    :aria-label="`Remove choice ${choiceIndex + 1}`"
                    @click="removeChoice(choiceIndex)"
                >
                    <Trash2 class="size-4" />
                </Button>
            </li>
        </ul>

        <Button
            v-if="question.choices.length < MAX_CHOICES"
            type="button"
            variant="ghost"
            size="sm"
            class="h-8 px-2 text-xs"
            @click="addChoice"
        >
            <Plus class="mr-1 size-3.5" />
            Add choice
        </Button>
    </div>
</template>
