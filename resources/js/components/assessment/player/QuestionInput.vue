<script setup lang="ts">
import { computed } from 'vue';
import FormattedText from '@/components/FormattedText.vue';

import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { QUESTION_TYPE_META } from '@/lib/assignmentDisplay';
import { QUESTION_TYPE_LABELS } from '@/lib/assignmentTypes';
import type { MixedAnswerValue, PlayerQuestion } from '@/lib/assignmentTypes';

/**
 * One question as a student answers it. The value format matches what the
 * server expects for mixed assessments: choice ids (array) for multiple
 * choice, text for identification and essay, a list of texts for
 * enumeration.
 */
const answer = defineModel<MixedAnswerValue | undefined>();

const props = defineProps<{
    question: PlayerQuestion;
    number: number;
    disabled?: boolean;
}>();

const type = computed(() => props.question.type ?? 'multiple_choice');
const multiple = computed(() => Boolean(props.question.multiple_answers));
const domId = computed(() => `answer-${props.number}`);
const pointsLabel = computed(() => {
    const points = Number(props.question.points);

    return `${points} point${points === 1 ? '' : 's'}`;
});

const selected = computed<string[]>(() =>
    Array.isArray(answer.value) ? answer.value : [],
);

function toggleChoice(choiceId: string, checked: boolean) {
    if (!multiple.value) {
        answer.value = [choiceId];

        return;
    }

    const next = new Set(selected.value);

    if (checked) {
        next.add(choiceId);
    } else {
        next.delete(choiceId);
    }

    // Keep the order the choices are shown in.
    answer.value = props.question.choices
        .map((choice) => choice.id)
        .filter((id) => next.has(id));
}

const text = computed({
    get: () => (typeof answer.value === 'string' ? answer.value : ''),
    set: (value: string) => {
        answer.value = value;
    },
});

const expected = computed(() =>
    Math.max(1, props.question.expected_count ?? 1),
);

const items = computed<string[]>(() => {
    const current = Array.isArray(answer.value) ? answer.value : [];

    return Array.from({ length: expected.value }, (_, i) => current[i] ?? '');
});

function setItem(index: number, value: string | number) {
    const next = [...items.value];
    next[index] = String(value);
    answer.value = next;
}
</script>

<template>
    <fieldset class="min-w-0 space-y-4" :disabled="props.disabled">
        <legend class="mb-1 w-full">
            <span class="flex flex-wrap items-baseline justify-between gap-2">
                <span
                    class="flex items-center gap-1.5 text-sm font-medium text-muted-foreground"
                >
                    <component
                        :is="QUESTION_TYPE_META[type].icon"
                        class="size-4"
                        :class="QUESTION_TYPE_META[type].text"
                        aria-hidden="true"
                    />
                    Question {{ props.number }}
                    <span class="font-normal"
                        >· {{ QUESTION_TYPE_LABELS[type] }}</span
                    >
                </span>
                <span class="text-xs text-muted-foreground tabular-nums">
                    {{ pointsLabel }}
                </span>
            </span>
            <span
                class="mt-1 block text-base leading-relaxed font-medium whitespace-pre-line"
                ><FormattedText :text="props.question.question"
            /></span>
        </legend>

        <!-- Multiple choice -->
        <div v-if="type === 'multiple_choice'" class="space-y-2">
            <p class="text-xs text-muted-foreground">
                {{ multiple ? 'Select all that apply.' : 'Select one answer.' }}
            </p>
            <label
                v-for="(choice, choiceIndex) in props.question.choices"
                :key="choice.id"
                :for="`${domId}-c${choiceIndex}`"
                class="flex cursor-pointer items-start gap-3 rounded-lg border px-3 py-2.5 transition-colors has-[:checked]:border-primary has-[:checked]:bg-primary/5 has-[:disabled]:cursor-not-allowed has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring/50"
            >
                <input
                    :id="`${domId}-c${choiceIndex}`"
                    :type="multiple ? 'checkbox' : 'radio'"
                    :name="domId"
                    :value="choice.id"
                    :checked="selected.includes(choice.id)"
                    class="mt-0.5 size-4 shrink-0 accent-primary"
                    @change="
                        toggleChoice(
                            choice.id,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                <span class="min-w-0 text-sm break-words"
                    ><FormattedText :text="choice.choice_text"
                /></span>
            </label>
        </div>

        <!-- Identification -->
        <div v-else-if="type === 'identification'" class="space-y-1.5">
            <label :for="`${domId}-text`" class="text-sm">Your answer</label>
            <Input
                :id="`${domId}-text`"
                v-model="text"
                maxlength="1000"
                autocomplete="off"
                spellcheck="false"
            />
        </div>

        <!-- Enumeration -->
        <div v-else-if="type === 'enumeration'" class="space-y-2">
            <p class="text-xs text-muted-foreground">
                Give {{ expected }} answer{{ expected === 1 ? '' : 's'
                }}{{
                    props.question.ordered ? ', in order' : ', in any order'
                }}.
            </p>
            <ol class="space-y-2">
                <li
                    v-for="(item, index) in items"
                    :key="index"
                    class="flex items-center gap-2"
                >
                    <label
                        :for="`${domId}-i${index}`"
                        class="w-6 shrink-0 text-right text-sm text-muted-foreground tabular-nums"
                        >{{ index + 1 }}.</label
                    >
                    <Input
                        :id="`${domId}-i${index}`"
                        :model-value="item"
                        maxlength="1000"
                        autocomplete="off"
                        spellcheck="false"
                        :aria-label="`Answer ${index + 1} of ${expected}`"
                        @update:model-value="setItem(index, $event)"
                    />
                </li>
            </ol>
        </div>

        <!-- Essay -->
        <div v-else class="space-y-1.5">
            <label :for="`${domId}-essay`" class="text-sm">Your answer</label>
            <Textarea
                :id="`${domId}-essay`"
                v-model="text"
                rows="8"
                maxlength="20000"
                class="min-h-[180px]"
            />
            <p class="text-right text-xs text-muted-foreground tabular-nums">
                {{ text.length.toLocaleString() }} / 20,000
            </p>
        </div>
    </fieldset>
</template>
