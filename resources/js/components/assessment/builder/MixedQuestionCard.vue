<script setup lang="ts">
import { ArrowDown, ArrowUp, Copy, Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';

import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { QUESTION_TYPE_META } from '@/lib/assignmentDisplay';
import { blankQuestion, QUESTION_TYPE_LABELS } from '@/lib/assignmentTypes';
import type { AssignmentQuestion, QuestionType } from '@/lib/assignmentTypes';
import { errorUnder, fieldError } from '@/lib/formErrors';
import type { FormErrors } from '@/lib/formErrors';
import { withReference } from '@/lib/questionReference';

import AcceptedAnswersEditor from './AcceptedAnswersEditor.vue';
import ChoiceEditor from './ChoiceEditor.vue';
import EnumerationEditor from './EnumerationEditor.vue';

const question = defineModel<AssignmentQuestion>({ required: true });

const props = defineProps<{
    index: number;
    total: number;
    errors: FormErrors;
    /** Text of the question above, to copy its code or passage from. */
    previous?: string;
}>();

const emit = defineEmits<{
    moveUp: [];
    moveDown: [];
    duplicate: [];
    remove: [];
}>();

const base = computed(() => `questions.${props.index}`);
const domId = computed(() => `question-${props.index}`);
const type = computed<QuestionType>(
    () => question.value.type ?? 'multiple_choice',
);

/** Errors for this question that no individual field displays. */
const configError = computed(
    () =>
        fieldError(props.errors, `${base.value}.choices`) ??
        errorUnder(props.errors, `${base.value}.answer_config`) ??
        fieldError(props.errors, base.value),
);

const canCopyReference = computed(
    () =>
        withReference(props.previous ?? '', question.value.question) !==
        question.value.question,
);

function copyReference() {
    question.value.question = withReference(
        props.previous ?? '',
        question.value.question,
    );
}

function changeType(value: unknown) {
    if (typeof value !== 'string' || value === type.value) {
        return;
    }

    // Keep what the instructor wrote; reset only the type-specific parts.
    const fresh = blankQuestion(value as QuestionType);
    question.value = {
        ...fresh,
        id: question.value.id,
        key: question.value.key,
        question: question.value.question,
    };
}

const accepted = computed({
    get: () => question.value.answer_config?.accepted_answers ?? [''],
    set: (value: string[]) => {
        question.value.answer_config = {
            ...(question.value.answer_config ?? {}),
            accepted_answers: value,
        };
    },
});

const guidelines = computed({
    get: () => question.value.answer_config?.guidelines ?? '',
    set: (value: string) => {
        question.value.answer_config = { guidelines: value };
    },
});
</script>

<template>
    <article
        class="rounded-xl border border-l-4 bg-card"
        :class="[
            QUESTION_TYPE_META[type].accent,
            errorUnder(props.errors, base) ? 'border-destructive/60' : '',
        ]"
        :aria-labelledby="`${domId}-heading`"
    >
        <header
            class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b px-4 py-3"
        >
            <h3
                :id="`${domId}-heading`"
                class="flex items-center gap-2 text-sm font-semibold"
            >
                <component
                    :is="QUESTION_TYPE_META[type].icon"
                    class="size-4"
                    :class="QUESTION_TYPE_META[type].text"
                    aria-hidden="true"
                />
                Question {{ props.index + 1 }}
            </h3>

            <Select :model-value="type" @update:model-value="changeType">
                <SelectTrigger
                    class="h-8 w-[10.5rem]"
                    :aria-label="`Question ${props.index + 1} type`"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="(label, value) in QUESTION_TYPE_LABELS"
                        :key="value"
                        :value="value"
                    >
                        {{ label }}
                    </SelectItem>
                </SelectContent>
            </Select>

            <div class="flex items-center gap-1.5">
                <Label :for="`${domId}-points`" class="text-xs font-normal">
                    Points
                </Label>
                <Input
                    :id="`${domId}-points`"
                    v-model.number="question.points"
                    type="number"
                    min="0.5"
                    max="1000"
                    step="0.5"
                    inputmode="decimal"
                    class="h-8 w-20"
                    :aria-invalid="
                        Boolean(fieldError(props.errors, `${base}.points`))
                    "
                />
            </div>

            <div class="ml-auto flex items-center gap-0.5">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="size-8"
                    :disabled="props.index === 0"
                    :aria-label="`Move question ${props.index + 1} up`"
                    @click="emit('moveUp')"
                >
                    <ArrowUp class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="size-8"
                    :disabled="props.index === props.total - 1"
                    :aria-label="`Move question ${props.index + 1} down`"
                    @click="emit('moveDown')"
                >
                    <ArrowDown class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="size-8"
                    :aria-label="`Duplicate question ${props.index + 1}`"
                    @click="emit('duplicate')"
                >
                    <Copy class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="size-8 text-destructive hover:text-destructive"
                    :aria-label="`Delete question ${props.index + 1}`"
                    @click="emit('remove')"
                >
                    <Trash2 class="size-4" />
                </Button>
            </div>
        </header>

        <div class="space-y-4 p-4">
            <div class="space-y-1.5">
                <Label :for="`${domId}-text`">Question</Label>
                <Textarea
                    :id="`${domId}-text`"
                    v-model="question.question"
                    :rows="Math.max(2, question.question.split('\n').length)"
                    maxlength="5000"
                    class="field-sizing-content min-h-[64px]"
                    :aria-invalid="
                        Boolean(fieldError(props.errors, `${base}.question`))
                    "
                />
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-muted-foreground">
                        Wrap code in ``` lines to keep its layout.
                    </p>
                    <Button
                        v-if="canCopyReference"
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="copyReference"
                    >
                        Copy reference from question above
                    </Button>
                </div>
                <InputError
                    :message="
                        fieldError(props.errors, `${base}.question`) ??
                        fieldError(props.errors, `${base}.points`) ??
                        fieldError(props.errors, `${base}.type`)
                    "
                />
            </div>

            <ChoiceEditor
                v-if="type === 'multiple_choice'"
                v-model="question"
                :index="props.index"
                :errors="props.errors"
            />

            <div v-else-if="type === 'identification'" class="space-y-1.5">
                <p class="text-sm font-medium">Accepted answers</p>
                <p class="text-xs text-muted-foreground">
                    Matching ignores capital letters and extra spaces. Accents
                    count, so add both spellings if you accept either.
                </p>
                <AcceptedAnswersEditor
                    v-model="accepted"
                    :label="`Question ${props.index + 1}`"
                    :id-prefix="`${domId}-accepted`"
                    :invalid="Boolean(configError)"
                />
            </div>

            <EnumerationEditor
                v-else-if="type === 'enumeration'"
                v-model="question"
                :index="props.index"
                :errors="props.errors"
            />

            <div v-else class="space-y-1.5">
                <Label :for="`${domId}-guidelines`">
                    Grading criteria
                    <span class="font-normal text-muted-foreground"
                        >(optional, faculty only)</span
                    >
                </Label>
                <Textarea
                    :id="`${domId}-guidelines`"
                    v-model="guidelines"
                    rows="3"
                    maxlength="5000"
                    placeholder="What a complete answer should include"
                />
                <p class="text-xs text-muted-foreground">
                    You score essay answers yourself after students submit.
                </p>
            </div>

            <InputError :message="configError" />
        </div>
    </article>
</template>
