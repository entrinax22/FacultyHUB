<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { Plus, Search } from 'lucide-vue-next';
import { computed, ref } from 'vue';

import BaseTable from '@/components/BaseTable.vue';
import LobbyActions from '@/components/LobbyActions.vue';
import LobbyConnection from '@/components/LobbyConnection.vue';
import LobbyLeaderboard from '@/components/LobbyLeaderboard.vue';
import type { LeaderboardRow } from '@/components/LobbyLeaderboard.vue';
import LobbyStatus from '@/components/LobbyStatus.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Button } from '@/components/ui/button';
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
import { confirmAction } from '@/composables/useConfirmDialog';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { LOBBY_STATE, lobbyTime, usePolling } from '@/lib/lobby';
import type { LobbyDetails } from '@/lib/lobby';

type Lobby = LobbyDetails & {
    id: string;
    students: number;
    opened_by: string | null;
};

type Summary = {
    enrolled: number;
    not_started: number;
    blocked_reason: string | null;
    default_duration: number | null;
    leaderboard: LeaderboardRow[];
};

type Pagination = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
};

const props = defineProps<{
    assignment: {
        id: string;
        title: string;
        section: string;
        proctoring_enabled: boolean;
    };
}>();

const url = `/assignments/${props.assignment.id}/lobbies`;

const columns = [
    { key: 'number', label: 'Lobby', class: 'whitespace-nowrap' },
    { key: 'code', label: 'Code' },
    { key: 'state', label: 'Status' },
    {
        key: 'students',
        label: 'Students',
        align: 'center',
        class: 'hidden text-center lg:table-cell',
    },
    {
        key: 'duration_minutes',
        label: 'Minutes',
        align: 'center',
        class: 'hidden text-center lg:table-cell',
    },
    {
        key: 'started_at',
        label: 'Started',
        class: 'hidden 2xl:table-cell',
    },
    {
        key: 'ends_at',
        label: 'Ends',
        class: 'hidden whitespace-nowrap lg:table-cell',
    },
    {
        key: 'opened_by',
        label: 'Opened by',
        class: 'hidden 2xl:table-cell',
    },
    { key: 'actions', label: 'Actions', align: 'right' },
];

const lobbies = ref<Lobby[]>([]);
const pagination = ref<Pagination | null>(null);
const summary = ref<Summary | null>(null);
/** What is typed; the list uses it only once it is submitted. */
const search = ref('');
const appliedSearch = ref('');
const status = ref('');
const page = ref(1);
const perPage = ref(10);
const loading = ref(true);
const busy = ref(false);
let latest = 0;

async function load() {
    const request = ++latest;

    try {
        const { data } = await axios.get(`${url}/data`, {
            params: {
                page: page.value,
                per_page: perPage.value,
                search: appliedSearch.value || undefined,
                status: status.value || undefined,
            },
            timeout: 20000,
        });

        // A slow earlier reply must not undo a newer search.
        if (request !== latest) {
            return;
        }

        // The last lobby of this page was deleted: show the last page left.
        if (page.value > data.pagination.last_page) {
            page.value = data.pagination.last_page;
            await load();

            return;
        }

        lobbies.value = data.data;
        pagination.value = data.pagination;
        summary.value = data.summary;
    } finally {
        if (request === latest) {
            loading.value = false;
        }
    }
}

const connection = usePolling(load, 10000);

async function reload(toPage = 1) {
    page.value = toPage;
    loading.value = true;

    try {
        await load();
    } catch (error) {
        showApiError(error);
    }
}

function applyFilters() {
    appliedSearch.value = search.value.trim();
    void reload();
}

function changePerPage(value: number) {
    perPage.value = value;
    void reload();
}

/** Runs a change, then shows the list as the server has it now. */
async function send(request: () => Promise<any>) {
    busy.value = true;

    try {
        const response = await request();
        showApiToast(response);
        await load().catch(() => undefined);

        return response;
    } catch (error) {
        showApiError(error);

        return null;
    } finally {
        busy.value = false;
    }
}

/* Open or edit */

const dialogOpen = ref(false);
/** The lobby being edited; null when a new one is opened. */
const editing = ref<Lobby | null>(null);
const duration = ref<number | string>(30);
const limit = ref<number | string>(3);
const action = ref<'warn' | 'lock' | 'submit'>('warn');

function openDialog(lobby: Lobby | null) {
    editing.value = lobby;
    duration.value =
        lobby?.duration_minutes ?? summary.value?.default_duration ?? 30;
    limit.value = lobby ? (lobby.violation_limit ?? '') : 3;
    action.value = lobby?.violation_action ?? 'warn';
    dialogOpen.value = true;
}

async function save() {
    const body = {
        duration_minutes: duration.value,
        violation_limit: props.assignment.proctoring_enabled
            ? limit.value || null
            : null,
        violation_action: action.value,
    };
    const lobby = editing.value;
    const response = await send(() =>
        lobby ? axios.put(`${url}/${lobby.id}`, body) : axios.post(url, body),
    );

    if (!response) {
        return;
    }

    dialogOpen.value = false;

    if (!lobby) {
        router.visit(`${url}/${response.data.data.id}`);
    }
}

/* Row actions */

async function start(lobby: Lobby) {
    const confirmed = await confirmAction({
        title: `Start Lobby ${lobby.number}?`,
        message: `${lobby.students} student(s) joined. Everyone gets ${lobby.duration_minutes} minute(s) from now, or until the due date if that is sooner. This cannot be restarted.`,
        confirmText: 'Start',
    });

    if (confirmed) {
        await send(() => axios.post(`${url}/${lobby.id}/start`));
    }
}

async function end(lobby: Lobby) {
    const confirmed = await confirmAction({
        title: `End Lobby ${lobby.number} now?`,
        message:
            'Its students who are still answering will be submitted with their saved answers. Other lobbies are not affected.',
        confirmText: 'End lobby',
        destructive: true,
    });

    if (confirmed) {
        await send(() => axios.post(`${url}/${lobby.id}/end`));
    }
}

async function renewCode(lobby: Lobby) {
    const confirmed = await confirmAction({
        title: 'Get a new code?',
        message: `${lobby.code} stops working. Students who already joined stay in.`,
        confirmText: 'New code',
    });

    if (confirmed) {
        await send(() => axios.post(`${url}/${lobby.id}/code`));
    }
}

async function destroy(lobby: Lobby) {
    const confirmed = await confirmAction({
        title: `Delete Lobby ${lobby.number}?`,
        message: `${lobby.students} joined student(s) will have to join another lobby.`,
        confirmText: 'Delete',
        destructive: true,
    });

    if (confirmed) {
        await send(() => axios.delete(`${url}/${lobby.id}`));
    }
}

/** Shared by the table and the phone cards. */
function actions(lobby: Lobby) {
    return {
        lobby,
        href: `${url}/${lobby.id}`,
        busy: busy.value,
        onStart: () => start(lobby),
        onEnd: () => end(lobby),
        onEdit: () => openDialog(lobby),
        onRenew: () => renewCode(lobby),
        onDestroy: () => destroy(lobby),
    };
}

const emptyText = computed(() => {
    if (!summary.value) {
        return 'The lobbies could not be loaded.';
    }

    return appliedSearch.value || status.value
        ? 'No lobbies match.'
        : 'No lobbies yet.';
});
</script>

<template>
    <Head :title="`Lobbies — ${assignment.title}`" />

    <div class="flex flex-1 flex-col gap-5 p-3 sm:p-5 lg:p-8">
        <SectionBackLink
            :href="`/assignments/${assignment.id}`"
            label="Back to Assignment"
        />

        <LobbyConnection
            :status="connection"
            missing-text="This assessment is no longer available."
            back-href="/sections"
            back-label="Back to sections"
        />

        <header class="flex flex-wrap items-end justify-between gap-3">
            <div class="min-w-0">
                <p class="text-sm text-muted-foreground">
                    {{ assignment.section }}
                </p>
                <h1 class="text-2xl font-bold break-words">
                    Lobbies — {{ assignment.title }}
                </h1>
                <p v-if="summary" class="mt-1 text-sm" role="status">
                    {{ summary.not_started }} of
                    {{ summary.enrolled }} student(s) have not started.
                    {{ summary.blocked_reason }}
                </p>
            </div>
            <Button
                type="button"
                :disabled="busy || !summary || !!summary.blocked_reason"
                @click="openDialog(null)"
            >
                <Plus class="mr-2 size-4" />
                Open lobby
            </Button>
        </header>

        <BaseTable
            :columns="columns"
            :data="lobbies"
            :pagination="pagination ?? undefined"
            :empty-text="emptyText"
            :loading="loading"
            caption="Lobbies"
            row-key="number"
            @update:page="reload"
            @update:per-page="changePerPage"
        >
            <template #toolbar>
                <form
                    class="flex w-full flex-wrap gap-2 sm:gap-3"
                    @submit.prevent="applyFilters"
                >
                    <div
                        class="relative w-full sm:w-auto sm:min-w-48 sm:flex-1"
                    >
                        <Search
                            class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            v-model="search"
                            placeholder="Search code, lobby number or teacher…"
                            aria-label="Search lobbies"
                            maxlength="100"
                            class="pl-9"
                        />
                    </div>
                    <select
                        v-model="status"
                        aria-label="Filter by status"
                        class="h-9 min-w-0 flex-1 rounded-md border bg-background px-2 text-sm sm:flex-none"
                        @change="applyFilters"
                    >
                        <option value="">All statuses</option>
                        <option
                            v-for="(label, value) in LOBBY_STATE"
                            :key="value"
                            :value="value"
                        >
                            {{ label }}
                        </option>
                    </select>
                    <Button type="submit" variant="outline" :disabled="loading">
                        Search
                    </Button>
                </form>
            </template>

            <template #cell-number="{ row }">
                <span class="font-medium">Lobby {{ row.number }}</span>
            </template>
            <template #cell-code="{ row }">
                <span
                    class="font-mono tracking-widest"
                    :class="
                        row.state === 'ended' ? 'text-muted-foreground' : ''
                    "
                    >{{ row.code }}</span
                >
            </template>
            <template #cell-state="{ row }">
                <LobbyStatus :lobby="row" />
            </template>
            <template #cell-students="{ row }">
                {{ row.students }}/{{ row.capacity }}
            </template>
            <template #cell-started_at="{ row }">
                {{ lobbyTime(row.started_at) ?? '—' }}
            </template>
            <template #cell-ends_at="{ row }">
                {{
                    lobbyTime(row.ends_at) ??
                    (row.started_at ? 'Not recorded' : '—')
                }}
            </template>
            <template #cell-opened_by="{ row }">
                {{ row.opened_by ?? '—' }}
            </template>
            <template #cell-actions="{ row }">
                <LobbyActions v-bind="actions(row)" class="justify-end" />
            </template>

            <template #mobile-card="{ row }">
                <div class="space-y-3">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="font-medium">Lobby {{ row.number }}</p>
                            <p
                                class="font-mono text-lg tracking-widest"
                                :class="
                                    row.state === 'ended'
                                        ? 'text-muted-foreground'
                                        : ''
                                "
                            >
                                {{ row.code }}
                            </p>
                        </div>
                        <LobbyStatus :lobby="row" class="justify-end" />
                    </div>
                    <p class="text-sm text-muted-foreground">
                        {{ row.students }}/{{ row.capacity }} students ·
                        {{ row.duration_minutes }} min
                        <template v-if="row.ends_at">
                            · {{ row.state === 'ended' ? 'ended' : 'ends' }}
                            {{ lobbyTime(row.ends_at) }}
                        </template>
                    </p>
                    <LobbyActions v-bind="actions(row)" />
                </div>
            </template>
        </BaseTable>

        <LobbyLeaderboard
            v-if="summary?.leaderboard.length"
            :rows="summary.leaderboard"
        />

        <Dialog v-model:open="dialogOpen">
            <DialogContent>
                <form class="space-y-4" @submit.prevent="save">
                    <DialogHeader>
                        <DialogTitle>
                            {{
                                editing
                                    ? `Edit Lobby ${editing.number}`
                                    : 'Open a lobby'
                            }}
                        </DialogTitle>
                        <DialogDescription>
                            Students join with a code. The timer begins when you
                            press Start.
                        </DialogDescription>
                    </DialogHeader>

                    <div class="flex flex-wrap items-end gap-3">
                        <div class="grid gap-1">
                            <Label for="duration">Minutes</Label>
                            <Input
                                id="duration"
                                v-model="duration"
                                type="number"
                                min="1"
                                max="600"
                                class="w-24"
                                required
                            />
                        </div>
                        <template v-if="assignment.proctoring_enabled">
                            <div class="grid gap-1">
                                <Label for="limit">Violation limit</Label>
                                <Input
                                    id="limit"
                                    v-model="limit"
                                    type="number"
                                    min="1"
                                    max="100"
                                    class="w-28"
                                />
                            </div>
                            <div class="grid gap-1">
                                <Label for="action">At the limit</Label>
                                <select
                                    id="action"
                                    v-model="action"
                                    :disabled="!limit"
                                    class="h-9 rounded-md border bg-background px-2 text-sm disabled:opacity-50"
                                >
                                    <option value="warn">Warn only</option>
                                    <option value="lock">
                                        Lock until I allow
                                    </option>
                                    <option value="submit">
                                        Submit automatically
                                    </option>
                                </select>
                            </div>
                            <p
                                v-if="!limit"
                                class="text-xs text-muted-foreground"
                            >
                                Without a limit, violations are counted but
                                nothing happens automatically.
                            </p>
                            <p
                                v-else-if="action === 'submit'"
                                class="text-xs text-amber-700 dark:text-amber-300"
                            >
                                On phones, a notification or a page reload can
                                count as a violation and submit a student by
                                accident. "Lock until I allow" is safer.
                            </p>
                        </template>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            @click="dialogOpen = false"
                        >
                            Cancel
                        </Button>
                        <Button type="submit" :disabled="busy">
                            {{ editing ? 'Save' : 'Open lobby' }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
