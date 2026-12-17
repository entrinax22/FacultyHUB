<script setup lang="ts">
import axios from 'axios';
import { FileUp, LoaderCircle } from 'lucide-vue-next';
import { ref } from 'vue';
import { toast } from 'vue-sonner';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { QUESTION_TYPE_LABELS } from '@/lib/assignmentTypes';
import type {
    AssignmentDraft,
    AssignmentQuestion,
} from '@/lib/assignmentTypes';
import { showApiError, showApiToast } from '@/lib/flashToast';

const props = defineProps<{
    sectionId: string;
    /** Applies the draft; resolves false when the teacher cancels. */
    apply: (draft: AssignmentDraft) => Promise<boolean> | boolean;
}>();

const pdfInput = ref<HTMLInputElement | null>(null);
const importingPdf = ref(false);
const pdfDraft = ref<AssignmentDraft | null>(null);
const codeLanguages = [
    'python',
    'javascript',
    'java',
    'cpp',
    'csharp',
    'php',
    'ruby',
    'go',
];

async function importPdf(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];

    if (!file) {
        return;
    }

    if (file.type !== 'application/pdf') {
        toast.error('Only PDF files can be uploaded.');
        input.value = '';

        return;
    }

    const payload = new FormData();
    payload.append('document', file);
    importingPdf.value = true;

    try {
        const response = await axios.post(
            `/sections/${props.sectionId}/assignments/import-pdf`,
            payload,
            {
                headers: {
                    'Content-Type': 'multipart/form-data',
                    Accept: 'application/json',
                },
            },
        );
        const data = response.data?.data ?? response.data;
        pdfDraft.value = {
            title: data.title ?? '',
            type: data.type ?? 'essay',
            category: data.category ?? null,
            language: data.language ?? null,
            instructions: data.instructions ?? '',
            rubric: data.rubric ?? '',
            questions: data.questions ?? [],
        };
        showApiToast(response);
        toast.success(
            'PDF converted. Review and edit the draft before applying it.',
        );
    } catch (error) {
        console.error('PDF import error:', error);
        showApiError(error);
    } finally {
        importingPdf.value = false;
        input.value = '';
    }
}

const applying = ref(false);

async function applyDraft() {
    if (!pdfDraft.value || applying.value) {
        return;
    }

    applying.value = true;

    try {
        // Keep the draft open when the teacher cancels applying it.
        if (await props.apply(pdfDraft.value)) {
            pdfDraft.value = null;
        }
    } finally {
        applying.value = false;
    }
}

/** Read-only answer key summary for non multiple-choice questions. */
// A Python block header followed by more code on the same line.
const FLAT_CODE =
    /(?:^|\s)(?:(?:def|class|if|elif|for|while|with|except)\s[^\n]*?|try|else|finally):[ \t]+\S/;

function hasFlattenedCode(question: AssignmentQuestion): boolean {
    return question.choices.some(
        ({ choice_text: text }) =>
            !text.includes('\n') && /[()=]/.test(text) && FLAT_CODE.test(text),
    );
}

function answerSummary(question: AssignmentQuestion): string {
    const config = question.answer_config ?? {};

    switch (question.type) {
        case 'identification':
            return `Accepted: ${(config.accepted_answers ?? []).filter(Boolean).join(', ') || 'none detected'}`;
        case 'enumeration':
            return `${config.items?.length ?? 0} expected item(s): ${(
                config.items ?? []
            )
                .map((item) =>
                    item.accepted_answers.filter(Boolean).join(' / '),
                )
                .filter(Boolean)
                .join('; ')}`;
        case 'essay':
            return config.guidelines
                ? `Guidelines: ${config.guidelines}`
                : 'Essay answer';
        default:
            return '';
    }
}
</script>

<template>
    <section class="rounded-lg border border-dashed bg-muted/20 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="font-medium">Import from PDF</h2>
                <p class="text-sm text-muted-foreground">
                    AI will create a draft for you to review before applying it.
                </p>
            </div>
            <Button
                type="button"
                variant="outline"
                :disabled="importingPdf"
                @click="pdfInput?.click()"
            >
                <LoaderCircle
                    v-if="importingPdf"
                    class="mr-2 h-4 w-4 animate-spin"
                />
                <FileUp v-else class="mr-2 h-4 w-4" />
                {{ importingPdf ? 'Converting…' : 'Upload PDF' }}
            </Button>
            <input
                ref="pdfInput"
                type="file"
                accept="application/pdf,.pdf"
                class="hidden"
                @change="importPdf"
            />
        </div>

        <div
            v-if="pdfDraft"
            class="mt-4 space-y-4 rounded-md border bg-card p-4"
        >
            <div>
                <h3 class="font-medium">Review extracted draft</h3>
                <p class="text-xs text-muted-foreground">
                    Review the detected assignment type and edit the generated
                    content before applying it.
                </p>
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
                <div class="grid gap-1.5">
                    <Label>Detected type</Label>
                    <Select v-model="pdfDraft.type">
                        <SelectTrigger><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="essay">Essay</SelectItem>
                            <SelectItem value="mcq">Multiple choice</SelectItem>
                            <SelectItem value="mixed"
                                >Mixed assessment</SelectItem
                            >
                            <SelectItem value="code"
                                >Code assignment</SelectItem
                            >
                        </SelectContent>
                    </Select>
                </div>
                <div class="grid gap-1.5">
                    <Label>Category</Label>
                    <Select v-model="pdfDraft.category">
                        <SelectTrigger
                            ><SelectValue placeholder="None"
                        /></SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="null">None</SelectItem>
                            <SelectItem value="quiz">Quiz</SelectItem>
                            <SelectItem value="exam">Exam</SelectItem>
                            <SelectItem value="activity">Activity</SelectItem>
                            <SelectItem value="project">Project</SelectItem>
                        </SelectContent>
                    </Select>
                </div>
                <div v-if="pdfDraft.type === 'code'" class="grid gap-1.5">
                    <Label>Language</Label>
                    <Select v-model="pdfDraft.language">
                        <SelectTrigger
                            ><SelectValue placeholder="Select language"
                        /></SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="language in codeLanguages"
                                :key="language"
                                :value="language"
                            >
                                {{ language }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>
            </div>

            <div class="grid gap-1.5">
                <Label for="pdf_draft_title">Draft title</Label>
                <Input id="pdf_draft_title" v-model="pdfDraft.title" />
            </div>
            <div class="grid gap-1.5">
                <Label for="pdf_draft_instructions">Draft instructions</Label>
                <Textarea
                    id="pdf_draft_instructions"
                    v-model="pdfDraft.instructions"
                    rows="6"
                    class="min-h-[140px]"
                />
            </div>
            <div class="grid gap-1.5">
                <Label for="pdf_draft_rubric">Draft rubric</Label>
                <Textarea
                    id="pdf_draft_rubric"
                    v-model="pdfDraft.rubric"
                    rows="4"
                    class="min-h-[100px]"
                />
            </div>

            <div
                v-if="
                    pdfDraft.questions.length ||
                    pdfDraft.type === 'mcq' ||
                    pdfDraft.type === 'mixed'
                "
                class="space-y-3"
            >
                <div class="flex items-center justify-between">
                    <Label
                        >Generated questions ({{
                            pdfDraft.questions.length
                        }})</Label
                    >
                    <span class="text-xs text-muted-foreground">
                        Checked choices and answers are AI-predicted. Review
                        them carefully.
                    </span>
                </div>
                <div
                    v-for="(question, questionIndex) in pdfDraft.questions"
                    :key="questionIndex"
                    class="space-y-2 rounded-md border p-3"
                >
                    <div class="flex gap-2">
                        <span
                            class="pt-2 text-xs font-semibold text-muted-foreground"
                            >Q{{ questionIndex + 1 }}</span
                        >
                        <Textarea
                            v-model="question.question"
                            :rows="Math.max(2, question.question.split('\n').length)"
                            class="field-sizing-content min-h-[60px] flex-1"
                        />
                        <Input
                            v-model="question.points"
                            type="number"
                            min="0.5"
                            step="0.5"
                            class="w-20"
                        />
                    </div>
                    <p
                        v-if="hasFlattenedCode(question)"
                        class="pl-6 text-xs font-medium text-amber-600 dark:text-amber-400"
                    >
                        Code in an option may have lost its line breaks.
                        Compare it with the PDF and fix it before saving.
                    </p>
                    <p class="pl-6 text-xs text-muted-foreground">
                        {{
                            QUESTION_TYPE_LABELS[
                                question.type ?? 'multiple_choice'
                            ]
                        }}
                        <template v-if="answerSummary(question)">
                            · {{ answerSummary(question) }}
                        </template>
                    </p>
                    <div
                        v-if="question.type === 'identification'"
                        class="grid gap-1 pl-6"
                    >
                        <Label class="text-xs">Accepted answers</Label>
                        <Input
                            v-for="(_, answerIndex) in question.answer_config
                                ?.accepted_answers ?? ['']"
                            :key="answerIndex"
                            v-model="
                                question.answer_config!.accepted_answers![
                                    answerIndex
                                ]
                            "
                            placeholder="Accepted answer"
                        />
                    </div>
                    <div
                        v-else-if="question.type === 'enumeration'"
                        class="grid gap-2 pl-6"
                    >
                        <Label class="text-xs">Expected items</Label>
                        <div
                            v-for="(item, itemIndex) in question.answer_config
                                ?.items ?? []"
                            :key="itemIndex"
                            class="grid gap-1"
                        >
                            <span class="text-xs text-muted-foreground"
                                >Item {{ itemIndex + 1 }}</span
                            >
                            <Input
                                v-for="(
                                    _, answerIndex
                                ) in item.accepted_answers"
                                :key="answerIndex"
                                v-model="item.accepted_answers[answerIndex]"
                                placeholder="Accepted answer"
                            />
                        </div>
                        <label class="flex items-center gap-2 text-xs">
                            <Checkbox
                                v-model="question.answer_config!.ordered"
                            />
                            Answers must be in order
                        </label>
                    </div>
                    <div
                        v-else-if="question.type === 'essay'"
                        class="grid gap-1 pl-6"
                    >
                        <Label class="text-xs">Answer guidelines</Label>
                        <Textarea
                            :model-value="
                                question.answer_config?.guidelines ?? ''
                            "
                            @update:model-value="
                                question.answer_config!.guidelines = $event
                            "
                            rows="3"
                            placeholder="What a good answer should contain"
                        />
                    </div>
                    <div
                        v-for="(choice, choiceIndex) in question.choices"
                        :key="choiceIndex"
                        class="flex items-center gap-2 pl-6"
                    >
                        <Checkbox
                            :model-value="choice.is_correct"
                            :aria-label="`Choice ${choiceIndex + 1} is correct`"
                            @update:model-value="
                                choice.is_correct = $event === true
                            "
                        />
                        <Textarea
                            v-model="choice.choice_text"
                            :rows="choice.choice_text.split('\n').length"
                            class="field-sizing-content min-h-9 flex-1 py-1.5 font-mono whitespace-pre-wrap"
                        />
                    </div>
                </div>
                <p
                    v-if="pdfDraft.questions.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    No questions were detected. You can add them after applying
                    the draft.
                </p>
            </div>

            <div class="flex justify-end gap-2">
                <Button type="button" variant="ghost" @click="pdfDraft = null"
                    >Discard draft</Button
                >
                <Button type="button" :disabled="applying" @click="applyDraft"
                    >Apply to assignment</Button
                >
            </div>
        </div>
    </section>
</template>
