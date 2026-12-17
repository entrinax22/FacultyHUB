<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import axios from 'axios';
import { AlertTriangle, BarChart2, CheckCircle2, Play, RefreshCw, ShieldCheck, XCircle } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';

import BaseTable from '@/components/BaseTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { showApiError, showApiToast, showApiWarning } from '@/lib/flashToast';

type Student = { id: string; first_name: string; last_name: string; student_number: string };
type Report = { id: string; similarity_score: number; flagged: boolean; explanation: string | null; student_a: Student | null; student_b: Student | null };
type Assignment = { id: string; title: string; section: { id: string; name: string; subject: { code: string; name: string } | null } | null };
type ProcessingRun = { status: 'pending' | 'processing' | 'completed' | 'failed'; preparation_status: string; total_pairs: number; completed_pairs: number; failed_pairs: number; remaining_pairs: number; progress_percentage: number; error_code: string | null; next_eligible_at: string | null; published_at: string | null; can_continue: boolean; outcome?: 'completed' | 'deferred' | 'failed' };
type ApiResponse<T> = { success: boolean; message: string; data: T };

const props = defineProps<{ assignmentId: string }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Assignments', href: '/sections' }, { title: 'Plagiarism report', href: '#' }] } });

const assignment = ref<Assignment | null>(null);
const reports = ref<Report[]>([]);
const processing = ref<ProcessingRun | null>(null);
const loading = ref(true);
const busy = ref(false);
const reportColumns = [
    { key: 'student_a', label: 'Student A' },
    { key: 'student_b', label: 'Student B' },
    { key: 'similarity_score', label: 'Similarity', align: 'center' as const },
    { key: 'flagged', label: 'Flag', align: 'center' as const },
    { key: 'explanation', label: 'Explanation', class: 'max-w-xs' },
];
const canStartNewAnalysis = computed(() => !processing.value || (processing.value.status === 'failed' && ['cancelled', 'provider_unavailable', 'provider_rate_limited', 'provider_request_failed'].includes(processing.value.error_code ?? '')));
const canRetry = computed(() => processing.value?.status === 'pending'
    && !processing.value.can_continue
    && processing.value.failed_pairs === 0
    && (!processing.value.next_eligible_at || new Date(processing.value.next_eligible_at) <= new Date()));
const canCancel = computed(() => ['pending', 'processing'].includes(processing.value?.status ?? ''));
const canPublish = computed(() => processing.value?.status === 'completed' && !processing.value.published_at);

function endpoint(action: string): string {
    return '/assignments/' + props.assignmentId + '/plagiarism/' + action;
}

function scoreColor(score: number): string {
    return score >= 70 ? 'text-destructive' : score >= 40 ? 'text-warning' : 'text-success';
}

function formatDate(value: string | null): string {
    return value ? new Date(value).toLocaleString() : 'Not scheduled';
}

async function loadReports(): Promise<void> {
    const response = await axios.get<ApiResponse<{ assignment: Assignment; reports: Report[] }>>(endpoint('data'));
    assignment.value = response.data.data.assignment;
    reports.value = response.data.data.reports;
}

async function loadStatus(): Promise<void> {
    try {
        const response = await axios.get<ApiResponse<ProcessingRun>>(endpoint('processing/status'));
        processing.value = response.data.data;
    } catch (error: any) {
        if (error.response?.status === 404) {
            processing.value = null;

            return;
        }

        throw error;
    }
}

async function refresh(): Promise<void> {
    loading.value = true;

    try {
        await Promise.all([loadReports(), loadStatus()]);
    } catch (error) {
        showApiError(error);
    } finally {
        loading.value = false;
    }
}

async function runAction(action: 'start' | 'next' | 'retry' | 'cancel' | 'publish'): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;

    try {
        const response = await axios.post<ApiResponse<ProcessingRun>>(endpoint('processing/' + action));
        processing.value = response.data.data;

        if ((action === 'next' || action === 'retry') && response.data.data.outcome === 'deferred') {
            showApiWarning(response);
        } else {
            showApiToast(response);
        }

        if (action === 'publish') {
            await loadReports();
        }
    } catch (error) {
        showApiError(error);
    } finally {
        busy.value = false;

        if (action === 'next' || action === 'retry') {
            await refresh();
        }
    }
}

onMounted(refresh);
</script>

<template>
    <Head :title="'Plagiarism report — ' + (assignment?.title ?? 'Assignment')" />
    <div class="flex h-full flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">
        <SectionBackLink
            class="-mb-3"
            :href="`/assignments/${props.assignmentId}`"
            label="Back to assignment"
        />
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex items-start gap-3">

                <div>
                    <h1 class="text-xl font-semibold sm:text-2xl">Plagiarism analysis</h1>
                    <p class="text-sm text-muted-foreground">{{ assignment?.title ?? 'Loading assignment…' }}<template v-if="assignment?.section?.subject"> · {{ assignment.section.subject.code }}</template></p>
                </div>
            </div>
            <Button variant="outline" size="sm" :disabled="loading || busy" @click="refresh"><RefreshCw class="mr-1.5 h-4 w-4" :class="{ 'animate-spin': loading }" />Refresh</Button>
        </div>

        <div class="rounded-xl border bg-card p-4 sm:p-5" aria-live="polite">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2"><h2 class="font-semibold">Pairwise processing</h2><Badge v-if="processing" variant="outline" class="capitalize">{{ processing.status }}</Badge><Badge v-if="processing?.published_at" variant="default">Published</Badge></div>
                    <p class="text-sm text-muted-foreground"><template v-if="processing">{{ processing.completed_pairs }} of {{ processing.total_pairs }} comparisons completed; {{ processing.remaining_pairs }} remaining.</template><template v-else>Start an analysis to create a bounded, resumable comparison run.</template></p>
                    <p v-if="processing?.error_code" :class="processing.status === 'failed' ? 'text-sm text-destructive' : 'text-sm text-warning'">{{ processing.status === 'failed' ? 'Processing failed' : 'Processing paused' }}: {{ processing.error_code }}.</p>
                    <p v-if="processing?.next_eligible_at" class="text-xs text-muted-foreground">Next eligible processing time: {{ formatDate(processing.next_eligible_at) }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canStartNewAnalysis" size="sm" :disabled="busy" @click="runAction('start')"><BarChart2 class="mr-1.5 h-4 w-4" />{{ processing ? 'Start New analysis' : 'Start analysis' }}</Button>
                    <Button v-if="processing?.can_continue" size="sm" :disabled="busy" @click="runAction('next')"><Play class="mr-1.5 h-4 w-4" />Process next pair</Button>
                    <Button v-if="canRetry" variant="outline" size="sm" :disabled="busy" @click="runAction('retry')"><RefreshCw class="mr-1.5 h-4 w-4" />Resume</Button>
                    <Button v-if="canCancel" variant="outline" size="sm" :disabled="busy" @click="runAction('cancel')"><XCircle class="mr-1.5 h-4 w-4" />Cancel</Button>
                    <Button v-if="canPublish" size="sm" :disabled="busy" @click="runAction('publish')"><CheckCircle2 class="mr-1.5 h-4 w-4" />Publish results</Button>
                </div>
            </div>
            <div v-if="processing" class="mt-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                <div class="rounded-lg bg-muted/50 p-3"><p class="text-xs text-muted-foreground">Progress</p><p class="font-semibold">{{ processing.progress_percentage }}%</p></div>
                <div class="rounded-lg bg-muted/50 p-3"><p class="text-xs text-muted-foreground">Completed</p><p class="font-semibold">{{ processing.completed_pairs }}</p></div>
                <div class="rounded-lg bg-muted/50 p-3"><p class="text-xs text-muted-foreground">Failed</p><p class="font-semibold">{{ processing.failed_pairs }}</p></div>
                <div class="rounded-lg bg-muted/50 p-3"><p class="text-xs text-muted-foreground">Published</p><p class="font-semibold">{{ processing.published_at ? 'Yes' : 'No' }}</p></div>
            </div>
        </div>

        <div class="flex flex-wrap gap-4 text-xs text-muted-foreground"><span class="flex items-center gap-1.5"><span class="inline-block h-2.5 w-2.5 rounded-full bg-destructive/100" /> ≥70% Flagged</span><span class="flex items-center gap-1.5"><span class="inline-block h-2.5 w-2.5 rounded-full bg-warning" /> 40–69% Review</span><span class="flex items-center gap-1.5"><span class="inline-block h-2.5 w-2.5 rounded-full bg-success/100" /> &lt;40% OK</span></div>
        <div
            v-if="!loading && reports.some((report) => report.flagged)"
            class="flex items-center gap-2 text-sm font-semibold text-destructive"
        >
            <AlertTriangle class="h-4 w-4" />{{
                reports.filter((report) => report.flagged).length
            }}
            flagged pair(s) above 70% similarity
        </div>
        <BaseTable
            :columns="reportColumns"
            :data="loading ? [] : reports"
            :loading="loading"
            :show-page-size="false"
            :show-pagination="false"
            caption="Published plagiarism comparisons"
            table-class="min-w-[680px]"
            :row-class="
                (report: Report) =>
                    report.flagged ? 'bg-destructive/5' : ''
            "
        >
            <template #empty>
                <EmptyState
                    inset
                    :icon="ShieldCheck"
                    title="No published plagiarism reports yet."
                    description="Staged comparisons remain private until you publish a completed run."
                />
            </template>
            <template #cell-student_a="{ row }">
                <p class="font-medium">
                    {{ row.student_a?.last_name }},
                    {{ row.student_a?.first_name }}
                </p>
                <p class="font-mono text-xs text-muted-foreground">
                    {{ row.student_a?.student_number }}
                </p>
            </template>
            <template #cell-student_b="{ row }">
                <p class="font-medium">
                    {{ row.student_b?.last_name }},
                    {{ row.student_b?.first_name }}
                </p>
                <p class="font-mono text-xs text-muted-foreground">
                    {{ row.student_b?.student_number }}
                </p>
            </template>
            <template #cell-similarity_score="{ row }">
                <span
                    class="text-lg font-bold"
                    :class="scoreColor(row.similarity_score)"
                    >{{ row.similarity_score.toFixed(1) }}%</span
                >
            </template>
            <template #cell-flagged="{ row }">
                <Badge v-if="row.flagged" variant="destructive">Flagged</Badge>
                <span v-else class="text-xs text-muted-foreground">—</span>
            </template>
            <template #cell-explanation="{ row }">
                <span class="text-xs text-muted-foreground">{{
                    row.explanation || '—'
                }}</span>
            </template>
        </BaseTable>
    </div>
</template>
