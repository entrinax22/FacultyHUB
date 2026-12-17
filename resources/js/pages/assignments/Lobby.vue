<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';

import LobbyAvatar from '@/components/LobbyAvatar.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { confirmAction } from '@/composables/useConfirmDialog';
import { closedReasonText } from '@/lib/closedReason';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { usePolling } from '@/lib/lobby';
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

/** Finished students are listed apart from those still to finish. */
const groups = computed(() => {
    const all = board.value?.participants ?? [];

    return [
        {
            title: 'Still to finish',
            rows: all.filter((p) => p.status !== 'submitted'),
        },
        { title: 'Done', rows: all.filter((p) => p.status === 'submitted') },
    ].filter((group) => group.rows.length);
});

const state = computed(() => board.value?.session.state ?? null);

const STATUS = {
    waiting: 'Not started',
    in_progress: 'Answering',
    submitted: 'Submitted',
};

function apply(data: Board) {
    board.value = data;
}

async function refresh() {
    apply((await axios.get(`${url}/data`)).data.data);
}

usePolling(refresh, 5000);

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
        message: `The ${board.value?.session.duration_minutes}-minute timer begins now and cannot be restarted.`,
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

    <div class="flex flex-1 flex-col gap-5 p-3 sm:p-5 lg:p-8">
        <SectionBackLink :href="list" label="Back to Lobbies" />

        <header class="text-center">
            <p class="text-sm text-muted-foreground">
                {{ assignment.section }} · Lobby {{ lobby.number }}
            </p>
            <h1 class="text-2xl font-bold break-words">
                {{ assignment.title }}
            </h1>
            <p v-if="board" class="mt-1 text-sm" role="status">
                {{
                    state === 'waiting'
                        ? 'Waiting to start'
                        : state === 'running'
                          ? 'In progress'
                          : 'Ended'
                }}
                · {{ board.participants.length }} of
                {{ board.session.capacity }} joined
                <template v-if="board.session.ends_at">
                    · {{ state === 'ended' ? 'ended' : 'ends' }}
                    {{ new Date(board.session.ends_at).toLocaleTimeString() }}
                </template>
            </p>
        </header>

        <div
            v-if="board && state !== 'ended'"
            class="mx-auto flex flex-col items-center gap-2 rounded-2xl border bg-card px-6 py-4 text-center"
        >
            <p class="text-sm text-muted-foreground">
                Students open the assessment and enter this code
            </p>
            <p
                class="font-mono text-4xl font-bold tracking-[0.2em] sm:text-6xl"
            >
                {{ board.session.code }}
            </p>
            <Button type="button" variant="ghost" size="sm" @click="copyCode">
                Copy code
            </Button>
        </div>

        <div v-if="state === 'waiting'" class="flex justify-center gap-2">
            <Button type="button" size="lg" :disabled="busy" @click="start">
                Start for everyone
            </Button>
        </div>

        <div v-if="state === 'running'" class="flex justify-center">
            <Button
                type="button"
                variant="destructive"
                :disabled="busy"
                @click="end"
            >
                End lobby
            </Button>
        </div>

        <!-- Waiting room -->
        <ul
            v-if="board && state === 'waiting'"
            class="flex flex-wrap justify-center gap-3"
        >
            <li
                v-for="participant in board.participants"
                :key="participant.key"
                class="flex w-36 flex-col items-center gap-1 rounded-2xl border bg-card p-3 text-center"
                :class="participant.online ? '' : 'opacity-50'"
            >
                <LobbyAvatar
                    :name="participant.avatar"
                    class="size-20 motion-safe:animate-bounce"
                    style="animation-duration: 2s"
                />
                <span class="w-full truncate font-semibold">{{
                    participant.nickname
                }}</span>
                <span class="w-full truncate text-xs text-muted-foreground">{{
                    participant.name
                }}</span>
                <button
                    type="button"
                    class="text-xs underline"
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
                    class="text-xs text-destructive underline"
                    :disabled="busy"
                    @click="remove(participant)"
                >
                    Remove student
                </button>
            </li>
        </ul>

        <!-- Monitor board -->
        <section
            v-for="group in board && state && state !== 'waiting' ? groups : []"
            :key="group.title"
            class="space-y-2"
        >
            <h2 class="text-sm font-semibold">
                {{ group.title }} ({{ group.rows.length }})
            </h2>
            <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <li
                    v-for="participant in group.rows"
                    :key="participant.key"
                    class="space-y-2 rounded-2xl border bg-card p-3"
                    :class="
                        participant.locked
                            ? 'border-red-500'
                            : participant.violations
                              ? 'border-amber-500'
                              : ''
                    "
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
                            <p class="truncate text-xs text-muted-foreground">
                                {{ participant.nickname }} ·
                                {{
                                    participant.locked
                                        ? 'Locked'
                                        : STATUS[participant.status]
                                }}
                                <template
                                    v-if="
                                        participant.status !== 'submitted' &&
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
                                class="text-xs text-amber-700 dark:text-amber-300"
                            >
                                Exam page closed or no connection
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 text-xs">
                        <progress
                            class="h-2 flex-1"
                            :value="participant.answered"
                            :max="board?.questions"
                            :aria-label="`${participant.name} progress`"
                        />
                        <span>
                            {{ participant.answered }}/{{ board?.questions }}
                        </span>
                        <span v-if="assignment.proctoring_enabled">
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
                        class="rounded-lg border border-amber-500 p-2 text-xs"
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
                            class="h-8 w-24"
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
                            class="h-8"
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
                </li>
            </ul>
        </section>
    </div>
</template>
