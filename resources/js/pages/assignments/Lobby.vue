<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref } from 'vue';

import LobbyAvatar from '@/components/LobbyAvatar.vue';
import LobbyLeaderboard from '@/components/LobbyLeaderboard.vue';
import type { LeaderboardRow } from '@/components/LobbyLeaderboard.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { confirmAction } from '@/composables/useConfirmDialog';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { usePolling } from '@/lib/lobby';
import type { LobbySnapshot } from '@/lib/lobby';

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
};

type Board = {
    session:
        | (LobbySnapshot & {
              violation_limit: number | null;
              violation_action: 'warn' | 'lock' | 'submit';
          })
        | null;
    participants: Participant[];
    leaderboard: LeaderboardRow[];
    questions: number;
    enrolled: number;
    missed: number;
    blocked_reason: string | null;
    default_duration: number | null;
};

const props = defineProps<{
    assignment: {
        id: string;
        title: string;
        section: string;
        proctoring_enabled: boolean;
    };
}>();

const url = `/assignments/${props.assignment.id}/lobby`;
const board = ref<Board | null>(null);
const duration = ref<number | string>(30);
const limit = ref<number | string>(3);
const action = ref('warn');
const messages = ref<Record<string, string>>({});
const busy = ref(false);

const state = computed(() => board.value?.session?.state ?? null);

const STATUS = {
    waiting: 'Not started',
    in_progress: 'Answering',
    submitted: 'Submitted',
};

function apply(data: Board) {
    if (!board.value && data.default_duration) {
        duration.value = data.default_duration;
    }

    board.value = data;
}

usePolling(async () => apply((await axios.get(url)).data.data), 5000);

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

function open() {
    return send(() =>
        axios.post(url, {
            duration_minutes: duration.value,
            violation_limit: props.assignment.proctoring_enabled
                ? limit.value || null
                : null,
            violation_action: action.value,
        }),
    );
}

async function start() {
    const confirmed = await confirmAction({
        title: 'Start for everyone?',
        message: `The ${board.value?.session?.duration_minutes}-minute timer begins now and cannot be restarted.`,
        confirmText: 'Start',
    });

    if (confirmed) {
        await send(() => axios.post(`${url}/start`));
    }
}

async function close() {
    const confirmed = await confirmAction({
        title: 'Close the lobby?',
        message: `${board.value?.participants.length ?? 0} joined student(s) will be removed from the waiting room.`,
        confirmText: 'Close lobby',
        destructive: true,
    });

    if (confirmed) {
        await send(() => axios.delete(url));
    }
}

async function end() {
    const count = (status: Participant['status']) =>
        board.value?.participants.filter((p) => p.status === status).length ??
        0;
    const confirmed = await confirmAction({
        title: 'End the session now?',
        message: `${count('in_progress')} still answering will be submitted with their saved answers. Anyone who has not started cannot start unless you open a make-up session.`,
        confirmText: 'End session',
        destructive: true,
    });

    if (confirmed) {
        await send(() => axios.post(`${url}/end`));
    }
}

async function makeup() {
    const confirmed = await confirmAction({
        title: 'Open a make-up session?',
        message: `${board.value?.missed} student(s) who never started can take it now. The ${board.value?.session?.duration_minutes}-minute timer begins immediately. Earlier attempts stay as they are.`,
        confirmText: 'Open and start',
    });

    if (confirmed) {
        await send(() => axios.post(`${url}/makeup`));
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
    const confirmed = await confirmAction({
        title: 'Reopen this attempt?',
        message: `${participant.name} keeps their answers and gets back the time they had left (at least 5 minutes). Their score is removed until they submit again.`,
        confirmText: 'Reopen',
    });

    if (confirmed) {
        await act(participant, 'reopen');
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
    <Head :title="`Lobby — ${assignment.title}`" />

    <div class="flex flex-1 flex-col gap-5 p-3 sm:p-5 lg:p-8">
        <SectionBackLink
            :href="`/assignments/${assignment.id}`"
            label="Back to Assignment"
        />

        <header class="text-center">
            <p class="text-sm text-muted-foreground">
                {{ assignment.section }}
            </p>
            <h1 class="text-2xl font-bold break-words">
                {{ assignment.title }}
            </h1>
            <p v-if="board" class="mt-1 text-sm" role="status">
                <template v-if="!state">{{
                    board.blocked_reason ?? 'The lobby is not open yet.'
                }}</template>
                <template v-else>
                    {{
                        state === 'waiting'
                            ? 'Waiting to start'
                            : state === 'running'
                              ? 'In progress'
                              : 'Ended'
                    }}
                    {{ board.session?.makeup ? '(make-up)' : '' }}
                    · {{ board.participants.length }} of
                    {{ board.enrolled }} joined
                    <template v-if="board.session?.ends_at">
                        · ends
                        {{
                            new Date(board.session.ends_at).toLocaleTimeString()
                        }}
                    </template>
                </template>
            </p>
        </header>

        <form
            v-if="board && !state && !board.blocked_reason"
            class="mx-auto flex flex-wrap items-end justify-center gap-3 rounded-2xl border bg-card p-4"
            @submit.prevent="open"
        >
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
                        class="h-9 rounded-md border bg-background px-2 text-sm"
                    >
                        <option value="warn">Warn only</option>
                        <option value="lock">Lock until I allow</option>
                        <option value="submit">Submit automatically</option>
                    </select>
                </div>
            </template>
            <Button type="submit" :disabled="busy">Open lobby</Button>
        </form>

        <div v-if="state === 'waiting'" class="flex justify-center gap-2">
            <Button
                type="button"
                variant="outline"
                :disabled="busy"
                @click="close"
            >
                Close lobby
            </Button>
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
                End session
            </Button>
        </div>

        <div
            v-if="state === 'ended' && board?.missed"
            class="flex justify-center"
        >
            <Button type="button" :disabled="busy" @click="makeup">
                Make-up session ({{ board.missed }} not started)
            </Button>
        </div>

        <LobbyLeaderboard
            v-if="board?.leaderboard.length"
            :rows="board.leaderboard"
        />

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
            </li>
        </ul>

        <!-- Monitor board -->
        <ul
            v-else-if="board && state"
            class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
        >
            <li
                v-for="participant in board.participants"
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
                    </div>
                </div>

                <div class="flex items-center gap-2 text-xs">
                    <progress
                        class="h-2 flex-1"
                        :value="participant.answered"
                        :max="board.questions"
                        :aria-label="`${participant.name} progress`"
                    />
                    <span>
                        {{ participant.answered }}/{{ board.questions }}
                    </span>
                    <span v-if="assignment.proctoring_enabled">
                        {{ participant.violations }} violation{{
                            participant.violations === 1 ? '' : 's'
                        }}
                    </span>
                </div>

                <Button
                    v-if="participant.status === 'submitted'"
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="busy"
                    @click="reopen(participant)"
                >
                    Reopen attempt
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
    </div>
</template>
