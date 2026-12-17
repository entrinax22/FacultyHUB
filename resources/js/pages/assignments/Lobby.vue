<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import { ArrowLeft } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';

import LobbyAvatar from '@/components/LobbyAvatar.vue';
import LobbyConnection from '@/components/LobbyConnection.vue';
import LobbyTimeLeft from '@/components/LobbyTimeLeft.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { confirmAction } from '@/composables/useConfirmDialog';
import { useFocusMode } from '@/composables/useFocusMode';
import { closedReasonText } from '@/lib/closedReason';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { holdPlace } from '@/lib/listMotion';
import { lobbyTime, usePolling } from '@/lib/lobby';
import type { LobbyDetails } from '@/lib/lobby';

type Participant = {
    id: string;
    key: string;
    nickname: string;
    avatar: string;
    name: string;
    online: boolean;
    locked: boolean;
    status: 'waiting' | 'in_progress' | 'submitted';
    answered: number;
    violations: number;
    closed_reason: string | null;
    retake_request: string | null;
    submission_id: string | null;
};

type Board = {
    session: LobbyDetails;
    participants: Participant[];
    questions: number;
};

const props = defineProps<{
    assignment: {
        id: string;
        title: string;
        section: string;
        proctoring_enabled: boolean;
    };
    lobby: { id: string; number: number };
}>();

const list = `/assignments/${props.assignment.id}/lobbies`;
const url = `${list}/${props.lobby.id}`;
const board = ref<Board | null>(null);
const messages = ref<Record<string, string>>({});
/** Minutes to give back on reopening; empty means the time that was left. */
const reopenMinutes = ref<Record<string, number | string>>({});
const busy = ref(false);
let latest = 0;

const state = computed(() => board.value?.session.state ?? null);

/** Finished students are listed apart from those still to finish. */
const groups = computed(() => {
    const all = board.value?.participants ?? [];
    // Nobody can start in an ended lobby any more.
    const ended = state.value === 'ended';

    return [
        {
            title: 'Still to finish',
            rows: all.filter(
                (p) =>
                    p.status === 'in_progress' ||
                    (p.status === 'waiting' && !ended),
            ),
        },
        { title: 'Done', rows: all.filter((p) => p.status === 'submitted') },
        {
            title: 'Did not start',
            rows: ended ? all.filter((p) => p.status === 'waiting') : [],
        },
    ].filter((group) => group.rows.length);
});

/** One flat list, so a card can glide from one group to the next. */
const entries = computed(() =>
    groups.value.flatMap((group) => [
        { key: group.title, group, participant: null },
        ...group.rows.map((participant) => ({
            key: participant.key,
            group,
            participant,
        })),
    ]),
);

/** Students with a new violation or retake request since the last check. */
const alerts = ref(new Set<string>());

const STATUS = {
    waiting: 'Not started',
    in_progress: 'Answering',
    submitted: 'Submitted',
};

/** Shows the newest board; replies still on their way are older. */
function apply(data: Board) {
    latest++;

    const before = new Map(
        board.value?.participants.map((p) => [p.key, p] as const),
    );
    alerts.value = new Set(
        data.participants
            .filter((now) => {
                const old = before.get(now.key);

                return (
                    old &&
                    (now.violations > old.violations ||
                        (now.retake_request !== null &&
                            old.retake_request === null))
                );
            })
            .map((p) => p.key),
    );
    board.value = data;
}

async function refresh() {
    const request = ++latest;
    const { data } = await axios.get(`${url}/data`, { timeout: 20000 });

    // A check sent before a change must not undo it on the page.
    if (request === latest) {
        apply(data.data);
    }
}

useFocusMode(ref(true));
const connection = usePolling(refresh, 5000);

async function send(request: () => Promise<any>) {
    busy.value = true;

    try {
        const response = await request();
        apply(response.data.data);
        showApiToast(response);

        return true;
    } catch (error) {
        showApiError(error);

        return false;
    } finally {
        busy.value = false;
    }
}

async function start() {
    const confirmed = await confirmAction({
        title: 'Start for everyone?',
        message: `Everyone gets ${board.value?.session.duration_minutes} minute(s) from now, or until the due date if that is sooner. This cannot be restarted.`,
        confirmText: 'Start',
    });

    if (confirmed) {
        await send(() => axios.post(`${url}/start`));
    }
}

async function copyCode() {
    try {
        await navigator.clipboard.writeText(board.value?.session.code ?? '');
        toast.success('Code copied.');
    } catch {
        toast.error('Copying is blocked. Write the code down instead.');
    }
}

async function remove(participant: Participant) {
    const confirmed = await confirmAction({
        title: `Remove ${participant.name}?`,
        message: 'They can join this or another lobby again with its code.',
        confirmText: 'Remove',
        destructive: true,
    });

    if (confirmed) {
        await send(() => axios.delete(`${url}/participants/${participant.id}`));
    }
}

async function end() {
    const count = (status: Participant['status']) =>
        board.value?.participants.filter((p) => p.status === status).length ??
        0;
    const confirmed = await confirmAction({
        title: 'End this lobby now?',
        message: `${count('in_progress')} still answering will be submitted with their saved answers. Anyone who has not started needs another lobby. Other lobbies are not affected.`,
        confirmText: 'End lobby',
        destructive: true,
    });

    if (confirmed) {
        await send(() => axios.post(`${url}/end`));
    }
}

async function declineRetake(participant: Participant) {
    const confirmed = await confirmAction({
        title: 'Decline this request?',
        message: `${participant.name} cannot ask again for this attempt.`,
        confirmText: 'Decline',
        destructive: true,
    });

    if (!confirmed) {
        return;
    }

    busy.value = true;

    try {
        showApiToast(
            await axios.post(
                `/submissions/${participant.submission_id}/retake-decline`,
            ),
        );
        await refresh();
    } catch (error) {
        showApiError(error);
    } finally {
        busy.value = false;
    }
}

function act(participant: Participant, path: string, body = {}) {
    return send(() =>
        axios.post(`${url}/participants/${participant.id}/${path}`, body),
    );
}

async function warn(participant: Participant) {
    const message = messages.value[participant.key]?.trim();

    if (message && (await act(participant, 'warn', { message }))) {
        messages.value[participant.key] = '';
    }
}

async function reopen(participant: Participant) {
    const minutes = reopenMinutes.value[participant.key] || null;
    const confirmed = await confirmAction({
        title: 'Reopen this attempt?',
        message: `${participant.name} keeps their answers and gets ${minutes ? `${minutes} minute(s)` : 'back the time they had left (at least 5 minutes)'}, counted from when they return. Their score is removed until they submit again.`,
        confirmText: 'Reopen',
    });

    if (confirmed && (await act(participant, 'reopen', { minutes }))) {
        delete reopenMinutes.value[participant.key];
    }
}

async function submitFor(participant: Participant) {
    const confirmed = await confirmAction({
        title: 'Submit this attempt?',
        message: `${participant.name} cannot continue after this.`,
        confirmText: 'Submit',
        destructive: true,
    });

    if (confirmed) {
        await act(participant, 'submit');
    }
}
</script>

<template>
    <Head :title="`Lobby ${lobby.number} — ${assignment.title}`" />

    <!-- Same design as the students' lobby and exam. -->
    <div class="dark exam-stage flex min-h-dvh w-full flex-col">
        <div
            class="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-3 sm:p-5"
        >
            <div>
                <Button variant="outline" size="icon" as-child class="size-9">
                    <Link :href="list">
                        <ArrowLeft class="size-4" />
                        <span class="sr-only">Back to lobbies</span>
                    </Link>
                </Button>
            </div>

            <LobbyConnection
                :status="connection"
                missing-text="This lobby is no longer available."
                :back-href="list"
                back-label="Back to lobbies"
            />

            <header
                class="mx-auto flex w-full max-w-5xl flex-col items-center text-center"
            >
                <p
                    v-if="board"
                    class="relative z-10 -mb-3 rounded-full bg-background px-4 py-1 text-sm font-bold text-primary tabular-nums"
                    role="status"
                >
                    {{ board.participants.length }} of
                    {{ board.session.capacity }} in the lobby
                </p>
                <div
                    class="w-full rounded-2xl bg-background/70 px-4 pt-7 pb-6 sm:px-8"
                >
                    <h1 class="text-2xl font-bold break-words sm:text-3xl">
                        {{ assignment.title }}
                    </h1>
                    <p class="mt-2 text-sm text-muted-foreground">
                        {{ assignment.section }} · Lobby {{ lobby.number }}
                    </p>
                    <p
                        v-if="!board && connection === 'loading'"
                        class="mt-3 font-semibold"
                        role="status"
                    >
                        Loading…
                    </p>
                    <p v-if="board" class="mt-3 font-semibold" role="status">
                        {{
                            state === 'waiting'
                                ? 'Waiting to start'
                                : state === 'running'
                                  ? 'In progress'
                                  : 'Ended'
                        }}
                        <template v-if="board.session.ends_at">
                            · {{ state === 'ended' ? 'ended' : 'ends' }}
                            {{ lobbyTime(board.session.ends_at) }}
                        </template>
                    </p>

                    <div
                        v-if="board && state !== 'ended'"
                        class="mt-5 flex flex-wrap items-start justify-center gap-x-12 gap-y-5"
                    >
                        <div class="flex flex-col items-center gap-1">
                            <p class="text-sm text-muted-foreground">
                                Students open the assessment and enter this code
                            </p>
                            <p
                                class="font-mono text-4xl font-bold tracking-[0.2em] text-primary sm:text-6xl"
                            >
                                {{ board.session.code }}
                            </p>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                @click="copyCode"
                            >
                                Copy code
                            </Button>
                        </div>
                        <div
                            v-if="state === 'running' && board.session.ends_at"
                            class="flex flex-col items-center gap-1"
                        >
                            <p class="text-sm text-muted-foreground">
                                Time left
                            </p>
                            <LobbyTimeLeft
                                :ends-at="board.session.ends_at"
                                :server-now="board.session.server_now"
                                class="text-4xl font-bold sm:text-6xl"
                            />
                        </div>
                    </div>

                    <Button
                        v-if="state === 'waiting'"
                        type="button"
                        size="lg"
                        class="mt-4"
                        :disabled="busy"
                        @click="start"
                    >
                        Start for everyone
                    </Button>
                    <Button
                        v-if="state === 'running'"
                        type="button"
                        variant="destructive"
                        class="mt-4"
                        :disabled="busy"
                        @click="end"
                    >
                        End lobby
                    </Button>
                </div>
            </header>

            <!-- Waiting room -->
            <TransitionGroup
                v-if="board && state === 'waiting'"
                tag="ul"
                name="tile"
                class="relative grid grid-cols-2 gap-2 min-[360px]:grid-cols-3 sm:flex sm:flex-wrap sm:justify-center sm:gap-4"
                @before-leave="holdPlace"
            >
                <li
                    v-for="participant in board.participants"
                    :key="participant.key"
                    class="stage-tile flex min-w-0 flex-col items-center gap-1 rounded-xl p-2 text-center text-white sm:w-36 sm:p-3"
                    :class="participant.online ? '' : 'opacity-50'"
                >
                    <LobbyAvatar
                        :key="participant.avatar"
                        :name="participant.avatar"
                        class="size-14 animate-hop sm:size-20"
                    />
                    <span class="w-full truncate font-semibold">{{
                        participant.nickname
                    }}</span>
                    <span class="w-full truncate text-xs">{{
                        participant.name
                    }}</span>
                    <button
                        type="button"
                        class="min-h-8 w-full text-xs underline"
                        :disabled="busy"
                        @click="
                            send(() =>
                                axios.delete(
                                    `${url}/participants/${participant.id}/nickname`,
                                ),
                            )
                        "
                    >
                        Remove nickname
                    </button>
                    <button
                        type="button"
                        class="min-h-8 w-full text-xs underline"
                        :disabled="busy"
                        @click="remove(participant)"
                    >
                        Remove student
                    </button>
                </li>
            </TransitionGroup>

            <!-- Monitor board -->
            <TransitionGroup
                v-if="board && state !== 'waiting'"
                tag="div"
                name="card"
                class="relative grid grid-cols-1 items-start gap-3 sm:grid-cols-2 xl:grid-cols-3"
                @before-leave="holdPlace"
            >
                <template
                    v-for="{ key, group, participant } in entries"
                    :key="key"
                >
                    <h2
                        v-if="!participant"
                        class="col-span-full mt-3 text-sm font-semibold first:mt-0"
                    >
                        {{ group.title }} ({{ group.rows.length }})
                    </h2>
                    <article
                        v-else
                        class="space-y-2 rounded-2xl border bg-card p-3"
                        :class="[
                            participant.locked
                                ? 'border-destructive/30'
                                : participant.violations
                                  ? 'border-warning/30'
                                  : '',
                            alerts.has(participant.key) && 'animate-alert',
                        ]"
                    >
                        <div class="flex items-center gap-3">
                            <LobbyAvatar
                                :name="participant.avatar"
                                class="size-12 shrink-0"
                            />
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-semibold">
                                    {{ participant.name }}
                                </p>
                                <p
                                    class="truncate text-xs text-muted-foreground"
                                >
                                    {{ participant.nickname }} ·
                                    {{
                                        participant.locked
                                            ? 'Locked'
                                            : STATUS[participant.status]
                                    }}
                                    <template
                                        v-if="
                                            participant.status !==
                                                'submitted' &&
                                            !participant.online
                                        "
                                    >
                                        · offline
                                    </template>
                                </p>
                                <p
                                    v-if="
                                        participant.status === 'in_progress' &&
                                        !participant.online
                                    "
                                    class="text-xs text-warning"
                                >
                                    Exam page closed or no connection
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 text-xs">
                            <progress
                                class="h-2 min-w-0 flex-1 accent-primary"
                                :value="participant.answered"
                                :max="board?.questions"
                                :aria-label="`${participant.name} progress`"
                            />
                            <span>
                                {{ participant.answered }}/{{
                                    board?.questions
                                }}
                            </span>
                            <span
                                v-if="assignment.proctoring_enabled"
                                class="whitespace-nowrap"
                            >
                                {{ participant.violations }} violation{{
                                    participant.violations === 1 ? '' : 's'
                                }}
                            </span>
                        </div>

                        <p
                            v-if="closedReasonText(participant.closed_reason)"
                            class="text-xs text-muted-foreground"
                        >
                            {{ closedReasonText(participant.closed_reason) }}
                        </p>

                        <div
                            v-if="participant.retake_request !== null"
                            class="rounded-lg border border-warning/30 p-2 text-xs"
                        >
                            <p class="font-semibold">Asks to retake</p>
                            <p class="break-words">
                                {{ participant.retake_request }}
                            </p>
                        </div>

                        <div
                            v-if="participant.status === 'submitted'"
                            class="flex flex-wrap gap-2"
                        >
                            <Input
                                v-model="reopenMinutes[participant.key]"
                                type="number"
                                min="1"
                                max="600"
                                placeholder="Minutes"
                                title="Minutes to give. Leave empty for the time they had left."
                                :aria-label="`Minutes to give ${participant.name}`"
                                class="h-8 w-28"
                            />
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                :disabled="busy"
                                @click="reopen(participant)"
                            >
                                Reopen attempt
                            </Button>
                            <Button
                                v-if="participant.retake_request !== null"
                                type="button"
                                size="sm"
                                variant="ghost"
                                :disabled="busy"
                                @click="declineRetake(participant)"
                            >
                                Decline
                            </Button>
                        </div>

                        <Button
                            v-if="
                                participant.status === 'waiting' &&
                                state === 'running'
                            "
                            type="button"
                            size="sm"
                            variant="outline"
                            :disabled="busy"
                            @click="remove(participant)"
                        >
                            Remove
                        </Button>

                        <div v-if="participant.locked" class="flex gap-2">
                            <Button
                                type="button"
                                size="sm"
                                :disabled="busy"
                                @click="act(participant, 'unlock')"
                            >
                                Resume
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="destructive"
                                :disabled="busy"
                                @click="submitFor(participant)"
                            >
                                Submit
                            </Button>
                        </div>

                        <form
                            v-if="participant.status === 'in_progress'"
                            class="flex gap-2"
                            @submit.prevent="warn(participant)"
                        >
                            <Input
                                v-model="messages[participant.key]"
                                maxlength="200"
                                placeholder="Warning message"
                                :aria-label="`Warn ${participant.name}`"
                                class="h-8 min-w-0"
                            />
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                :disabled="busy"
                            >
                                Warn
                            </Button>
                        </form>
                    </article>
                </template>
            </TransitionGroup>
        </div>
    </div>
</template>
