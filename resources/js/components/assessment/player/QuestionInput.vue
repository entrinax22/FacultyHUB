<script setup lang="ts">
import { Check } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted } from 'vue';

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
    /** Full-screen player: question banner, choice cards and number keys. */
    stage?: boolean;
    total?: number;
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

/* Cards share one row on wide screens; five or six wrap into threes. */
const columns = computed(() => {
    const count = props.question.choices?.length ?? 0;

    if (count === 3 || count === 5 || count === 6) {
        return 'sm:grid-cols-3';
    }

    return count >= 4 ? 'sm:grid-cols-2 lg:grid-cols-4' : 'sm:grid-cols-2';
});

/* Keys 1 to 9 pick a card. They never move to another question. */
function pickByKey(event: KeyboardEvent) {
    const target = event.target as HTMLElement | null;

    if (
        !props.stage ||
        props.disabled ||
        type.value !== 'multiple_choice' ||
        event.repeat ||
        event.ctrlKey ||
        event.metaKey ||
        event.altKey ||
        target?.matches(
            'textarea, select, input:not([type=radio]):not([type=checkbox])',
        ) ||
        document.querySelector('[role="dialog"], [role="alertdialog"]')
    ) {
        return;
    }

    const choice = props.question.choices[Number(event.key) - 1];

    if (choice) {
        event.preventDefault();
        toggleChoice(choice.id, !selected.value.includes(choice.id));
    }
}

onMounted(() => window.addEventListener('keydown', pickByKey));
onBeforeUnmount(() => window.removeEventListener('keydown', pickByKey));

const panel = computed(() =>
    props.stage
        ? 'mx-auto my-auto w-full max-w-2xl rounded-2xl border bg-card p-5 [&_input]:h-12 [&_input]:text-lg'
        : '',
);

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
    <fieldset
        class="min-w-0"
        :class="props.stage ? 'flex flex-1 flex-col' : 'space-y-4'"
        :disabled="props.disabled"
    >
        <legend v-if="!props.stage" class="mb-1 w-full">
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

        <legend v-else class="w-full">
            <span class="flex flex-col items-center">
                <span
                    class="relative z-10 -mb-3 rounded-full bg-background px-4 py-1 text-sm font-bold text-primary tabular-nums"
                >
                    <span class="sr-only">Question </span>
                    {{ props.number }} / {{ props.total }}
                </span>
                <span
                    class="block w-full rounded-2xl bg-background/70 px-5 pt-7 pb-6 text-center sm:px-8"
                >
                    <span
                        class="block text-lg leading-relaxed font-semibold whitespace-pre-line sm:text-2xl [&_code]:text-left [&_code]:text-sm"
                        ><FormattedText :text="props.question.question"
                    /></span>
                    <span class="mt-3 block text-sm text-muted-foreground">
                        {{ QUESTION_TYPE_LABELS[type] }}, {{ pointsLabel }}
                    </span>
                </span>
            </span>
        </legend>

        <!-- Multiple choice: cards -->
        <div
            v-if="type === 'multiple_choice' && props.stage"
            class="flex flex-1 flex-col justify-end gap-3 pt-6"
        >
            <p class="text-center text-sm text-muted-foreground">
                {{ multiple ? 'Select all that apply.' : 'Select one answer.' }}
            </p>
            <div class="grid gap-4" :class="columns">
                <label
                    v-for="(choice, choiceIndex) in props.question.choices"
                    :key="choice.id"
                    :for="`${domId}-c${choiceIndex}`"
                    class="choice-card relative flex min-h-20 cursor-pointer items-center justify-center rounded-xl px-5 py-6 text-center text-white transition-transform select-none active:translate-y-0.5 sm:min-h-52 sm:py-10 lg:min-h-64"
                >
                    <input
                        :id="`${domId}-c${choiceIndex}`"
                        :type="multiple ? 'checkbox' : 'radio'"
                        :name="domId"
                        :value="choice.id"
                        :checked="selected.includes(choice.id)"
                        class="sr-only"
                        @change="
                            toggleChoice(
                                choice.id,
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    <span
                        v-if="choiceIndex < 9"
                        class="absolute top-2 right-2 hidden size-7 items-center justify-center rounded-md bg-black/20 text-sm font-semibold sm:flex"
                        aria-hidden="true"
                        >{{ choiceIndex + 1 }}</span
                    >
                    <span
                        v-if="selected.includes(choice.id)"
                        class="absolute top-2 left-2 flex size-7 items-center justify-center rounded-full bg-[hsl(142_40%_16%)] text-white"
                        aria-hidden="true"
                    >
                        <Check class="size-4" />
                    </span>
                    <span
                        class="max-w-full min-w-0 text-lg font-semibold break-words sm:text-xl [&_code]:text-left [&_code]:text-sm [&_code]:text-white"
                        ><FormattedText :text="choice.choice_text"
                    /></span>
                </label>
            </div>
        </div>

        <!-- Multiple choice -->
        <div v-else-if="type === 'multiple_choice'" class="space-y-2">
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
        <div
            v-else-if="type === 'identification'"
            class="space-y-1.5"
            :class="panel"
        >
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
        <div
            v-else-if="type === 'enumeration'"
            class="space-y-2"
            :class="panel"
        >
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
        <div v-else class="space-y-1.5" :class="panel">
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
