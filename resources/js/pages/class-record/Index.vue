<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import { ChevronDown, FileDown, Settings } from 'lucide-vue-next';
import { ref, computed, onMounted } from 'vue';
import ContentSkeleton from '@/components/ContentSkeleton.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { confirmAction } from '@/composables/useConfirmDialog';
import { showApiToast, showApiError } from '@/lib/flashToast';

/*
|--------------------------------------------------------------------------
| Types
|--------------------------------------------------------------------------
*/

type Student = {
    id: string;
    student_no: string;
    first_name: string;
    last_name: string;
    course: string;
    year_level: number;
};

type AssignmentGrade = {
    score: number;
    max: number;
    pct: number;
    released: boolean;
} | null;

type Row = {
    student: Student;
    enrollment_id: string;
    scores: Record<string, number | null>;
    assignment_grades: Record<string, AssignmentGrade>;
    midterm_grade: number | null;
    finals_grade: number | null;
    total_grade: number | null;
    final_grade: string | null;
    midterm_final_grade: string | null;
    finals_final_grade: string | null;
};

type GradingComponent = {
    id: string;
    name: string;
    weight_percentage: number;
    max_score: number;
    period: string | null;
    is_locked: boolean;
};

type GradingItem = {
    id: string;
    section_id: string;
    component_id: string;
    assignment_id: string | null;
    name: string;
    max_score: number;
    is_enabled: boolean;
    order: number;
};

type Assignment = {
    id: string;
    title: string;
    max_score: number;
    type: string;
};

type Section = {
    id: string;
    name: string;
    subject: {
        id?: string;
        code: string;
        name: string;
    } | null;
    semester: {
        id?: string;
        name: string;
        school_year?: string;
    } | null;
    faculty?: {
        name: string;
    } | null;
};

type ClassRecordData = {
    section: Section;
    components: GradingComponent[];
    items: GradingItem[];
    assignments: Assignment[];
    midtermWeight: number;
    finalsWeight: number;
    generalWeight: number;
    rows: Row[];
    hasCustomScale: boolean;
};

/*
|--------------------------------------------------------------------------
| Props
|--------------------------------------------------------------------------
|
| The page route only provides enough information to render the page.
| The actual class-record data is loaded from the /data endpoint.
|
*/

const props = defineProps<{
    section: Section;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Sections', href: '/sections' },
            { title: 'Class record', href: '#' },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| State
|--------------------------------------------------------------------------
*/

const section = ref<Section>(props.section);

const components = ref<GradingComponent[]>([]);
const items = ref<GradingItem[]>([]);
const assignments = ref<Assignment[]>([]);
const rows = ref<Row[]>([]);

const midtermWeight = ref(0);
const finalsWeight = ref(0);
const generalWeight = ref(0);

const hasCustomScale = ref(false);

const loading = ref(true);
const releasing = ref(false);

const pendingScores = ref<Record<string, Record<string, string>>>({});

const savingScores = ref<Record<string, Record<string, boolean>>>({});

/** Cells that flash because their score was just saved. */
const savedCells = ref(new Set<string>());

/*
|--------------------------------------------------------------------------
| Load Class Record
|--------------------------------------------------------------------------
|
| IMPORTANT:
| Do not call:
|
| /sections/{sectionId}/class-record
|
| because that is now the Inertia page route.
|
| Axios must call:
|
| /sections/{sectionId}/class-record/data
|
*/

async function loadClassRecord() {
    loading.value = true;

    try {
        const response = await axios.get(
            `/sections/${props.section.id}/class-record/data`,
        );

        const data: ClassRecordData = response.data.data;

        section.value = data.section;
        components.value = data.components ?? [];
        items.value = data.items ?? [];
        assignments.value = data.assignments ?? [];
        rows.value = data.rows ?? [];

        midtermWeight.value = Number(data.midtermWeight ?? 0);

        finalsWeight.value = Number(data.finalsWeight ?? 0);

        generalWeight.value = Number(data.generalWeight ?? 0);

        hasCustomScale.value = Boolean(data.hasCustomScale);
    } catch (error) {
        showApiError(error);
    } finally {
        loading.value = false;
    }
}

onMounted(() => {
    loadClassRecord();
});

/*
|--------------------------------------------------------------------------
| Score Helpers
|--------------------------------------------------------------------------
*/

function getDisplayScore(row: Row, item: GradingItem): string {
    const pending = pendingScores.value[row.student.id]?.[item.id];

    if (pending !== undefined) {
        return pending;
    }

    const score = row.scores[item.id];

    return score !== null && score !== undefined ? score.toString() : '';
}

function onInput(studentId: string, itemId: string, value: string) {
    if (!pendingScores.value[studentId]) {
        pendingScores.value[studentId] = {};
    }

    pendingScores.value[studentId][itemId] = value;
}

function setSaving(studentId: string, itemId: string, value: boolean) {
    if (!savingScores.value[studentId]) {
        savingScores.value[studentId] = {};
    }

    savingScores.value[studentId][itemId] = value;
}

function isSaving(studentId: string, itemId: string): boolean {
    return Boolean(savingScores.value[studentId]?.[itemId]);
}

/** Announced quietly after each save; a toast per score would pile up. */
const saveStatus = ref('');

/** Enter moves down the column, as in a spreadsheet. */
function focusNextRow(event: Event) {
    const input = event.target as HTMLInputElement;
    const column = input.closest('td')!.cellIndex;
    let next = input.closest('tr')?.nextElementSibling;

    while (next) {
        const cell = (next as HTMLTableRowElement).cells[column];
        const target = cell?.querySelector<HTMLInputElement>(
            'input:not(:disabled)',
        );

        if (target) {
            target.focus();
            target.select();

            return;
        }

        next = next.nextElementSibling;
    }

    input.blur();
}

/*
|--------------------------------------------------------------------------
| Save Score
|--------------------------------------------------------------------------
*/

async function saveScore(row: Row, item: GradingItem) {
    const rawValue = pendingScores.value[row.student.id]?.[item.id];

    if (rawValue === undefined) {
        return;
    }

    const trimmedValue = rawValue.trim();

    const score =
        trimmedValue === ''
            ? null
            : Number(trimmedValue);

    // ---------------------------------------------------------
    // Validate score
    // ---------------------------------------------------------

    if (
        score !== null &&
        (
            Number.isNaN(score) ||
            score < 0 ||
            score > Number(item.max_score)
        )
    ) {
        showApiError({
            response: {
                data: {
                    message: `Score must be between 0 and ${item.max_score}.`,
                },
            },
        });

        return;
    }

    // ---------------------------------------------------------
    // Remove pending value before saving
    // ---------------------------------------------------------

    delete pendingScores.value[row.student.id]?.[item.id];
    savedCells.value.delete(`${row.student.id}:${item.id}`);

    setSaving(
        row.student.id,
        item.id,
        true,
    );

    try {
        const response = await axios.put(
            '/class-record/item-scores',
            {
                student_id: row.student.id,
                section_id: section.value.id,
                item_id: item.id,
                score,
            },
        );

        // Every response encrypts the IDs again, so a reload would replace the
        // cell the teacher is typing in. Only the totals of this row change.
        const saved = response.data.data.row as Row | null;

        row.scores[item.id] = score;
        savedCells.value.add(`${row.student.id}:${item.id}`);

        if (saved) {
            row.midterm_grade = saved.midterm_grade;
            row.finals_grade = saved.finals_grade;
            row.total_grade = saved.total_grade;
            row.final_grade = saved.final_grade;
            row.midterm_final_grade = saved.midterm_final_grade;
            row.finals_final_grade = saved.finals_final_grade;
        }

        saveStatus.value = `Saved ${row.student.first_name} ${row.student.last_name}, ${item.name}.`;
    } catch (error) {
        // -----------------------------------------------------
        // Restore user's input if saving fails
        // -----------------------------------------------------

        pendingScores.value[row.student.id] ??= {};

        pendingScores.value[row.student.id][item.id] =
            rawValue;

        showApiError(error);
    } finally {
        setSaving(
            row.student.id,
            item.id,
            false,
        );
    }
}

/*
|--------------------------------------------------------------------------
| Grade Colors
|--------------------------------------------------------------------------
*/

function gradeColor(value: number | null): string {
    if (value === null) {
        return 'text-muted-foreground';
    }

    if (value >= 75) {
        return 'text-success font-semibold';
    }

    if (value >= 60) {
        return 'text-warning font-semibold';
    }

    return 'text-destructive font-semibold';
}

function transmutedColor(grade: string | null): string {
    if (!grade) {
        return 'text-muted-foreground';
    }

    return parseFloat(grade) <= 3.0
        ? 'text-success font-bold'
        : 'text-destructive font-bold';
}

function pctColor(pct: number): string {
    if (pct >= 75) {
        return 'text-success';
    }

    if (pct >= 60) {
        return 'text-warning';
    }

    return 'text-destructive';
}

/*
|--------------------------------------------------------------------------
| Weight Computation
|--------------------------------------------------------------------------
*/

const weightOk = (weight: number) => Math.abs(weight - 100) < 0.01;

const hasMidtermComponents = computed(() =>
    components.value.some((component) => component.period === 'midterm'),
);

const hasFinalsComponents = computed(() =>
    components.value.some((component) => component.period === 'finals'),
);

const hasGeneralComponents = computed(() =>
    components.value.some((component) => !component.period),
);

const isWeightComplete = computed(() => {
    if (hasMidtermComponents.value && !weightOk(midtermWeight.value)) {
        return false;
    }

    if (hasFinalsComponents.value && !weightOk(finalsWeight.value)) {
        return false;
    }

    if (hasGeneralComponents.value && !weightOk(generalWeight.value)) {
        return false;
    }

    return components.value.length > 0;
});

/*
|--------------------------------------------------------------------------
| Component / Item Grouping
|--------------------------------------------------------------------------
*/

const enabledItems = computed(() =>
    items.value.filter((item) => item.is_enabled !== false),
);

const itemsByComponent = computed(() => {
    const map: Record<string, GradingItem[]> = {};

    for (const component of components.value) {
        map[component.id] = [];
    }

    for (const item of enabledItems.value) {
        if (!map[item.component_id]) {
            map[item.component_id] = [];
        }

        map[item.component_id].push(item);
    }

    for (const key of Object.keys(map)) {
        map[key].sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
    }

    return map;
});

const componentsWithItems = computed(() =>
    components.value.filter(
        (component) => (itemsByComponent.value[component.id]?.length ?? 0) > 0,
    ),
);

const hasPeriods = computed(() =>
    components.value.some(
        (component) =>
            component.period === 'midterm' || component.period === 'finals',
    ),
);

/*
|--------------------------------------------------------------------------
| Release grades
|--------------------------------------------------------------------------
*/

async function releaseAll() {

    if (
        !(await confirmAction({
            title: 'Release grades',
            message: 'Release all component grades to students?',
            confirmText: 'Release',
            initialFocus: 'cancel',
        }))
    ) {

        return;
    }

    releasing.value = true;

    const url = `/sections/${section.value.id}/class-record/release-all`;

    try {

        const response = await axios.post(url);

        showApiToast(response);

        await loadClassRecord();
    } catch (error) {
        showApiError(error);
    } finally {
        releasing.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Utilities
|--------------------------------------------------------------------------
*/

function exportPdf() {
    window.open(`/sections/${section.value.id}/class-record/pdf`, '_blank');
}

const typeLabel: Record<string, string> = {
    essay: 'Essay',
    mcq: 'MCQ',
    code: 'Code',
    mixed: 'Mixed',
};

function getItemAverage(itemId: string): string {
    const scores = rows.value
        .map((row) => row.scores[itemId])
        .filter(
            (value): value is number => value !== null && value !== undefined,
        );

    if (!scores.length) {
        return '—';
    }

    return (
        scores.reduce((total, value) => total + value, 0) / scores.length
    ).toFixed(1);
}

function getAssignmentAverage(assignmentId: string): string {
    const percentages = rows.value
        .map((row) => row.assignment_grades[assignmentId]?.pct)
        .filter(
            (value): value is number => value !== null && value !== undefined,
        );

    if (!percentages.length) {
        return '—';
    }

    return (
        (
            percentages.reduce((total, value) => total + value, 0) /
            percentages.length
        ).toFixed(1) + '%'
    );
}

function getGradeAverage(type: 'midterm' | 'finals' | 'total'): string {
    const values = rows.value
        .map((row) => {
            if (type === 'midterm') {
                return row.midterm_grade;
            }

            if (type === 'finals') {
                return row.finals_grade;
            }

            return row.total_grade;
        })
        .filter(
            (value): value is number => value !== null && value !== undefined,
        );

    if (!values.length) {
        return '—';
    }

    return (
        (
            values.reduce((total, value) => total + value, 0) / values.length
        ).toFixed(2) + '%'
    );
}

const setupPages = [
    {
        title: 'Components',
        path: 'components',
        help: 'What counts toward the grade, and how much',
    },
    { title: 'Items', path: 'items', help: 'The quizzes and tests you score' },
    {
        title: 'Transmutation',
        path: 'transmutation',
        help: 'Which percentage becomes which grade',
    },
];

const passingCount = computed(
    () =>
        rows.value.filter(
            (row) => row.final_grade && parseFloat(row.final_grade) <= 3.0,
        ).length,
);
</script>

<template>
    <Head :title="`Class record — ${section.name}`" />

    <div class="flex h-full flex-1 flex-col gap-4 p-3 sm:p-4 lg:p-6">
        <!-- Header -->
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between print:hidden">
            <div class="flex min-w-0 flex-col gap-3 sm:flex-row sm:items-start">

                <div>
                    <h1 class="text-xl font-semibold sm:text-2xl">Class record</h1>
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <Button variant="outline" size="sm">
                            <Settings class="size-4" />
                            Grading setup
                            <ChevronDown class="size-4" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="w-72">
                        <DropdownMenuItem
                            v-for="item in setupPages"
                            :key="item.path"
                            as-child
                        >
                            <Link
                                :href="`/sections/${section.id}/${item.path}`"
                                class="flex-col items-start! gap-0.5!"
                            >
                                <span class="font-medium">{{ item.title }}</span>
                                <span class="text-xs text-muted-foreground">{{
                                    item.help
                                }}</span>
                            </Link>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>

                <Button variant="outline" size="sm" @click="exportPdf">
                    <FileDown class="size-4" />
                    Export PDF
                </Button>

                <Button
                    v-if="rows.length > 0"
                    size="sm"
                    :disabled="releasing"
                    @click="releaseAll"
                >
                    {{ releasing ? 'Releasing...' : 'Release grades' }}
                </Button>
            </div>
        </div>

        <!-- Loading -->
        <ContentSkeleton
            v-if="loading"
            label="Loading class record"
        />

        <template v-else>
            <!-- Weight Warning -->
            <div
                v-if="!isWeightComplete && components.length > 0"
                class="rounded-lg border border-warning/30 bg-warning/10 px-4 py-2 text-sm text-warning print:hidden"
            >
                <span v-if="hasMidtermComponents && !weightOk(midtermWeight)">
                    Midterm weights:
                    {{ midtermWeight.toFixed(1) }}%.
                </span>

                <span
                    v-if="hasFinalsComponents && !weightOk(finalsWeight)"
                    class="ml-2"
                >
                    Finals weights:
                    {{ finalsWeight.toFixed(1) }}%.
                </span>

                <span
                    v-if="hasGeneralComponents && !weightOk(generalWeight)"
                    class="ml-2"
                >
                    General weights:
                    {{ generalWeight.toFixed(1) }}%.
                </span>

                <span class="ml-2">
                    Each group must total 100% for grades to compute correctly.
                </span>

                <Link
                    :href="`/sections/${section.id}/components`"
                    class="ml-1 underline"
                >
                    Fix weights
                </Link>
            </div>

            <!-- Period Tip -->
            <div
                v-if="components.length > 0 && !hasPeriods"
                class="rounded-lg border border-info/30 bg-info/10 px-4 py-2 text-sm text-info print:hidden"
            >
                Tip: Tag each component as
                <strong>Midterm</strong> or <strong>Finals</strong> in
                <Link
                    :href="`/sections/${section.id}/components`"
                    class="underline"
                >
                    Components
                </Link>
                to auto-compute Midterm Grade, Finals Grade, and Total.
            </div>

            <!-- No Components -->
            <div
                v-if="components.length === 0"
                class="rounded-xl border border-dashed p-10 text-center text-muted-foreground print:hidden"
            >
                <p class="text-sm">No grading components set up yet.</p>

                <Button variant="outline" size="sm" class="mt-3" as-child>
                    <Link :href="`/sections/${section.id}/components`">
                        Set up components
                    </Link>
                </Button>
            </div>

            <!-- No Students -->
            <div
                v-else-if="rows.length === 0"
                class="rounded-xl border border-dashed p-10 text-center text-muted-foreground"
            >
                <p class="text-sm">No students enrolled in this section.</p>
            </div>

            <!-- Spreadsheet -->
            <div v-else class="overflow-x-auto rounded-xl border">
                <!-- Print Header -->
                <div class="hidden border-b p-4 text-center print:block">
                    <h2 class="text-lg font-bold">CLASS RECORD</h2>

                    <p class="text-sm">
                        {{ section.subject?.name }}
                        ({{ section.subject?.code }}) ·
                        {{ section.name }}
                    </p>

                    <p class="text-sm">
                        {{ section.semester?.name }}
                        {{ section.semester?.school_year ?? '' }}
                        · Faculty:
                        {{ section.faculty?.name ?? '—' }}
                    </p>
                </div>

                <table class="w-full min-w-max text-sm">
                    <thead class="border-b bg-muted/50">
                        <!-- Group Header -->
                        <tr>
                            <th
                                class="sticky left-0 z-10 bg-muted px-4 py-2 text-left font-medium text-muted-foreground"
                            >
                                #
                            </th>

                            <th
                                class="sticky left-8 z-10 bg-muted px-4 py-2 text-left font-medium whitespace-nowrap text-muted-foreground"
                            >
                                Student
                            </th>

                            <!-- Components -->
                            <th
                                v-for="comp in componentsWithItems"
                                :key="comp.id"
                                :colspan="itemsByComponent[comp.id].length"
                                class="px-3 py-2 text-center font-medium whitespace-nowrap text-muted-foreground"
                            >
                                <div
                                    class="flex items-center justify-center gap-1"
                                >
                                    <span>
                                        {{ comp.name }}
                                    </span>

                                    <Badge
                                        v-if="comp.period"
                                        variant="outline"
                                        class="px-1 py-0 text-xs capitalize"
                                    >
                                        {{ comp.period }}
                                    </Badge>
                                </div>

                                <div class="text-xs font-normal opacity-70">
                                    {{ comp.weight_percentage }}%
                                </div>
                            </th>

                            <!-- Assignments -->
                            <th
                                v-if="assignments.length > 0"
                                :colspan="assignments.length"
                                class="border-l px-3 py-2 text-center font-medium whitespace-nowrap text-muted-foreground"
                            >
                                Assignments
                            </th>

                            <!-- Summary -->
                            <th
                                v-if="hasPeriods"
                                class="border-l bg-info/5 px-4 py-2 text-center font-medium whitespace-nowrap text-muted-foreground"
                            >
                                Midterm
                            </th>

                            <th
                                v-if="hasPeriods"
                                class="bg-info/5 px-4 py-2 text-center font-medium whitespace-nowrap text-muted-foreground"
                            >
                                Finals
                            </th>

                            <th
                                class="px-4 py-2 text-center font-medium whitespace-nowrap text-muted-foreground"
                                :class="hasPeriods ? 'bg-info/5' : ''"
                            >
                                Total %
                            </th>

                            <th
                                class="bg-primary/5 px-4 py-2 text-center font-medium whitespace-nowrap text-muted-foreground"
                            >
                                Final grade
                            </th>
                        </tr>

                        <!-- Item Header -->
                        <tr class="border-t bg-muted/30">
                            <th
                                class="sticky left-0 z-10 bg-muted px-4 py-1.5"
                            ></th>

                            <th
                                class="sticky left-8 z-10 bg-muted px-4 py-1.5 text-left text-xs font-medium text-muted-foreground"
                            >
                                Items
                            </th>

                            <template
                                v-for="comp in componentsWithItems"
                                :key="comp.id"
                            >
                                <th
                                    v-for="item in itemsByComponent[comp.id]"
                                    :key="item.id"
                                    class="px-2 py-1.5 text-center text-xs font-medium whitespace-nowrap text-muted-foreground"
                                >
                                    <div>
                                        {{ item.name }}
                                    </div>

                                    <div
                                        class="text-xs font-normal opacity-70"
                                    >
                                        /
                                        {{ item.max_score }}
                                    </div>
                                </th>
                            </template>

                            <template v-if="assignments.length > 0">
                                <th
                                    v-for="assignment in assignments"
                                    :key="assignment.id"
                                    class="border-l px-2 py-1.5 text-center text-xs font-medium whitespace-nowrap text-muted-foreground"
                                >
                                    <div class="max-w-[100px] truncate">
                                        {{ assignment.title }}
                                    </div>

                                    <div
                                        class="text-xs font-normal opacity-70"
                                    >
                                        {{
                                            typeLabel[assignment.type] ??
                                            assignment.type
                                        }}
                                        /
                                        {{ assignment.max_score }}
                                    </div>
                                </th>
                            </template>

                            <th
                                v-if="hasPeriods"
                                class="border-l bg-info/5 px-4 py-1.5"
                            ></th>

                            <th
                                v-if="hasPeriods"
                                class="bg-info/5 px-4 py-1.5"
                            ></th>

                            <th
                                class="px-4 py-1.5"
                                :class="hasPeriods ? 'bg-info/5' : ''"
                            ></th>

                            <th class="bg-primary/5 px-4 py-1.5"></th>
                        </tr>
                    </thead>

                    <tbody class="divide-y">
                        <tr
                            v-for="(row, index) in rows"
                            :key="row.student.id"
                            class="transition-colors hover:bg-muted/20"
                        >
                            <!-- Number -->
                            <td
                                class="sticky left-0 z-10 bg-card px-4 py-2 text-center text-xs text-muted-foreground"
                            >
                                {{ index + 1 }}
                            </td>

                            <!-- Student -->
                            <td
                                class="sticky left-8 z-10 bg-card px-4 py-2 whitespace-nowrap"
                            >
                                <p class="font-medium">
                                    {{ row.student.last_name }},
                                    {{ row.student.first_name }}
                                </p>

                                <p
                                    class="font-mono text-xs text-muted-foreground"
                                >
                                    {{ row.student.student_no }}
                                </p>
                            </td>

                            <!-- Scores -->
                            <template
                                v-for="comp in componentsWithItems"
                                :key="comp.id"
                            >
                                <td
                                    v-for="item in itemsByComponent[comp.id]"
                                    :key="item.id"
                                    class="px-2 py-1.5 text-center"
                                    :class="
                                        savedCells.has(
                                            `${row.student.id}:${item.id}`,
                                        ) && 'animate-saved'
                                    "
                                >
                                    <input
                                        type="number"
                                        min="0"
                                        :max="item.max_score"
                                        step="0.5"
                                        :value="getDisplayScore(row, item)"
                                        :aria-label="`${item.name} score for ${row.student.first_name} ${row.student.last_name}, out of ${item.max_score}`"
                                        :disabled="
                                            comp.is_locked ||
                                            isSaving(row.student.id, item.id)
                                        "
                                        class="w-16 rounded-md border border-input bg-transparent px-2 py-1 text-center text-sm focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50 print:border-0"
                                        placeholder="—"
                                        @input="
                                            onInput(
                                                row.student.id,
                                                item.id,
                                                (
                                                    $event.target as HTMLInputElement
                                                ).value,
                                            )
                                        "
                                        @blur="saveScore(row, item)"
                                        @keydown.enter.prevent="focusNextRow"
                                    />
                                </td>
                            </template>

                            <!-- Assignment Grades -->
                            <template v-if="assignments.length > 0">
                                <td
                                    v-for="assignment in assignments"
                                    :key="assignment.id"
                                    class="border-l px-3 py-1.5 text-center"
                                >
                                    <template
                                        v-if="
                                            row.assignment_grades[assignment.id]
                                        "
                                    >
                                        <span
                                            :class="
                                                pctColor(
                                                    row.assignment_grades[
                                                        assignment.id
                                                    ]!.pct,
                                                )
                                            "
                                            class="text-sm font-medium"
                                        >
                                            {{
                                                row.assignment_grades[
                                                    assignment.id
                                                ]!.pct
                                            }}%
                                        </span>

                                        <div
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{
                                                row.assignment_grades[
                                                    assignment.id
                                                ]!.score
                                            }}
                                            /
                                            {{
                                                row.assignment_grades[
                                                    assignment.id
                                                ]!.max
                                            }}
                                        </div>
                                    </template>

                                    <span v-else class="text-muted-foreground">
                                        —
                                    </span>
                                </td>
                            </template>

                            <!-- Midterm -->
                            <td
                                v-if="hasPeriods"
                                class="border-l bg-info/5 px-4 py-2 text-center"
                                :class="gradeColor(row.midterm_grade)"
                            >
                                <template v-if="row.midterm_grade !== null">
                                    <div class="font-semibold">
                                        {{ row.midterm_final_grade }}
                                    </div>

                                    <div class="text-xs text-muted-foreground">
                                        {{ row.midterm_grade.toFixed(2) }}%
                                    </div>
                                </template>

                                <template v-else> — </template>
                            </td>

                            <!-- Finals -->
                            <td
                                v-if="hasPeriods"
                                class="bg-info/5 px-4 py-2 text-center"
                                :class="gradeColor(row.finals_grade)"
                            >
                                <template v-if="row.finals_grade !== null">
                                    <div class="font-semibold">
                                        {{ row.finals_final_grade }}
                                    </div>

                                    <div class="text-xs text-muted-foreground">
                                        {{ row.finals_grade.toFixed(2) }}%
                                    </div>
                                </template>

                                <template v-else> — </template>
                            </td>

                            <!-- Total -->
                            <td
                                class="px-4 py-2 text-center"
                                :class="[
                                    gradeColor(row.total_grade),
                                    hasPeriods ? 'bg-info/5' : '',
                                ]"
                            >
                                {{
                                    row.total_grade !== null
                                        ? row.total_grade.toFixed(2) + '%'
                                        : '—'
                                }}
                            </td>

                            <!-- Final Grade -->
                            <td
                                class="bg-primary/5 px-4 py-2 text-center"
                                :class="transmutedColor(row.final_grade)"
                            >
                                {{ row.final_grade ?? '—' }}
                            </td>
                        </tr>
                    </tbody>

                    <!-- Summary -->
                    <tfoot class="border-t bg-muted/30">
                        <tr>
                            <td
                                colspan="2"
                                class="sticky left-0 bg-muted px-4 py-2 text-xs font-medium text-muted-foreground"
                            >
                                Class average
                            </td>

                            <!-- Item averages -->
                            <template
                                v-for="comp in componentsWithItems"
                                :key="comp.id"
                            >
                                <td
                                    v-for="item in itemsByComponent[comp.id]"
                                    :key="item.id"
                                    class="px-2 py-2 text-center text-xs text-muted-foreground"
                                >
                                    {{ getItemAverage(item.id) }}
                                </td>
                            </template>

                            <!-- Assignment averages -->
                            <template v-if="assignments.length > 0">
                                <td
                                    v-for="assignment in assignments"
                                    :key="assignment.id"
                                    class="border-l px-3 py-2 text-center text-xs text-muted-foreground"
                                >
                                    {{ getAssignmentAverage(assignment.id) }}
                                </td>
                            </template>

                            <!-- Midterm average -->
                            <td
                                v-if="hasPeriods"
                                class="border-l px-4 py-2 text-center text-xs text-muted-foreground"
                            >
                                {{ getGradeAverage('midterm') }}
                            </td>

                            <!-- Finals average -->
                            <td
                                v-if="hasPeriods"
                                class="px-4 py-2 text-center text-xs text-muted-foreground"
                            >
                                {{ getGradeAverage('finals') }}
                            </td>

                            <!-- Total average -->
                            <td
                                class="px-4 py-2 text-center text-xs text-muted-foreground"
                            >
                                {{ getGradeAverage('total') }}
                            </td>

                            <!-- Passing -->
                            <td
                                class="bg-primary/5 px-4 py-2 text-center text-xs text-muted-foreground"
                            >
                                {{ passingCount }} /
                                {{ rows.length }}
                                passing
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </template>

        <div class="space-y-1 text-sm text-muted-foreground print:hidden">
            <p role="status">{{ saveStatus }}</p>
            <p v-if="components.length && rows.length">
                Scores save when you leave a box. Press Enter to go to the next
                student. Assignment grades come from submissions.
            </p>
        </div>
    </div>
</template>

<style scoped>
@media print {
    table {
        font-size: 11px;
    }

    input {
        border: 1px solid #ccc !important;
    }
}
</style>
