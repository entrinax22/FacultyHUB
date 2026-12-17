<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import { ArrowLeft } from 'lucide-vue-next';
import { ref } from 'vue';

import LobbyAvatar from '@/components/LobbyAvatar.vue';
import LobbyConnection from '@/components/LobbyConnection.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFocusMode } from '@/composables/useFocusMode';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { holdPlace } from '@/lib/listMotion';
import { usePolling } from '@/lib/lobby';

type Player = { key: string; nickname: string; avatar: string; you?: boolean };

const props = defineProps<{
    assignment: { id: string; title: string; section: string };
    avatars: string[];
}>();

const players = ref<Player[]>([]);
const nickname = ref('');
const avatar = ref('');
const saving = ref(false);
let leaving = false;
// False while there is no lobby this student can wait in.
const joined = ref(false);

type WaitReason = 'closed' | 'code' | 'waiting' | 'ended' | 'unavailable';

const MESSAGES: Record<WaitReason, string> = {
    closed: 'Waiting for your teacher to open a lobby',
    code: 'Enter the code your teacher gives you',
    waiting: 'Waiting for your teacher to start',
    ended: 'Your lobby has ended. Ask your teacher for the code of another one.',
    unavailable:
        'This assessment is not available right now. Ask your teacher.',
};
/** Null until the first check is answered. */
const reason = ref<WaitReason | null>(null);
const code = ref('');
const entering = ref(false);
let latest = 0;

useFocusMode(ref(true));

async function refresh() {
    if (leaving) {
        return;
    }

    const request = ++latest;

    let data;

    try {
        const response = await axios.post(
            `/assignments/${props.assignment.id}/lobby/ping`,
            {},
            { timeout: 10000 },
        );
        data = response.data?.data;
    } catch (error) {
        if (!axios.isAxiosError(error) || error.response?.status !== 404) {
            throw error;
        }

        // Unpublished. The next check brings the page back if it returns.
        if (request === latest) {
            reason.value = 'unavailable';
            joined.value = false;
            players.value = [];
        }

        return;
    }

    // A check sent before the code was entered must not undo it.
    if (!data || request !== latest || leaving) {
        return;
    }

    // Started for this student: the assessment page takes over from here.
    if (!data.wait_reason) {
        leaving = true;
        router.visit(`/assignments/${props.assignment.id}/submit`);

        return;
    }

    reason.value = data.wait_reason;
    joined.value = reason.value === 'waiting';
    players.value = data.players;

    // Filled once, so polling never overwrites what is being typed.
    if (joined.value && !avatar.value) {
        avatar.value = data.me.avatar;
        nickname.value = /^Player \d+$/.test(data.me.nickname)
            ? ''
            : data.me.nickname;
    }
}

const connection = usePolling(refresh, 8000);

async function enter() {
    entering.value = true;

    try {
        showApiToast(
            await axios.post(
                `/assignments/${props.assignment.id}/lobby/enter`,
                { code: code.value },
            ),
        );
        code.value = '';
        // Each lobby has its own character.
        avatar.value = '';
        await refresh().catch(() => undefined);
    } catch (error) {
        showApiError(error);
    } finally {
        entering.value = false;
    }
}

async function save() {
    saving.value = true;

    try {
        const response = await axios.post(
            `/assignments/${props.assignment.id}/waiting-room`,
            { nickname: nickname.value.trim(), avatar: avatar.value },
        );
        showApiToast(response);
        players.value = players.value.map((player) =>
            player.you ? { ...player, ...response.data.data } : player,
        );
    } catch (error) {
        showApiError(error);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Head :title="`Lobby — ${assignment.title}`" />

    <div class="dark exam-stage flex min-h-dvh w-full flex-col">
        <div
            class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 p-3 sm:p-5"
        >
            <div>
                <Button variant="outline" size="icon" as-child class="size-9">
                    <Link href="/my-sections">
                        <ArrowLeft class="size-4" />
                        <span class="sr-only">Back to my classes</span>
                    </Link>
                </Button>
            </div>

            <LobbyConnection
                :status="connection"
                missing-text="You can no longer open this assessment. Ask your teacher."
                back-href="/my-sections"
                back-label="Back to my classes"
            />

            <header class="flex flex-col items-center text-center">
                <p
                    v-if="joined"
                    class="relative z-10 -mb-3 rounded-full bg-background px-4 py-1 text-sm font-bold text-primary tabular-nums"
                    role="status"
                >
                    {{ players.length }} in the lobby
                </p>
                <div
                    class="w-full rounded-2xl bg-background/70 px-5 pt-7 pb-6 sm:px-8"
                >
                    <h1 class="text-2xl font-bold break-words sm:text-3xl">
                        {{ assignment.title }}
                    </h1>
                    <p class="mt-2 text-sm text-muted-foreground">
                        {{ assignment.section }}
                    </p>
                    <p class="mt-3 font-semibold" role="status">
                        {{ reason ? MESSAGES[reason] : 'Loading…' }}
                    </p>
                    <component
                        v-if="reason && reason !== 'unavailable'"
                        :is="joined ? 'details' : 'div'"
                        class="mx-auto mt-4 w-full max-w-sm text-sm"
                    >
                        <summary
                            v-if="joined"
                            class="cursor-pointer text-muted-foreground"
                        >
                            Join a different lobby
                        </summary>
                        <form
                            class="mt-2 flex items-end gap-2 text-left"
                            @submit.prevent="enter"
                        >
                            <div class="grid flex-1 gap-1">
                                <Label for="code">Lobby code</Label>
                                <Input
                                    id="code"
                                    v-model="code"
                                    maxlength="20"
                                    autocomplete="off"
                                    autocapitalize="characters"
                                    spellcheck="false"
                                    class="h-12 text-center font-mono text-xl tracking-[0.2em] uppercase"
                                    required
                                />
                            </div>
                            <Button
                                type="submit"
                                class="h-12"
                                :disabled="entering"
                            >
                                Join
                            </Button>
                        </form>
                    </component>
                </div>
            </header>

            <TransitionGroup
                tag="ul"
                name="tile"
                class="relative flex flex-wrap justify-center gap-4"
                @before-leave="holdPlace"
            >
                <li
                    v-for="player in players"
                    :key="player.key"
                    class="flex w-28 flex-col items-center gap-1 rounded-xl p-3 text-white sm:w-32"
                    :class="player.you ? 'stage-tile-you' : 'stage-tile'"
                >
                    <LobbyAvatar
                        :key="player.avatar"
                        :name="player.avatar"
                        class="size-16 animate-hop sm:size-20"
                    />
                    <span
                        class="w-full truncate text-center text-sm font-semibold"
                    >
                        {{ player.nickname }}
                    </span>
                    <span v-if="player.you" class="text-xs">You</span>
                </li>
            </TransitionGroup>

            <form
                v-if="joined"
                class="mx-auto mt-auto w-full max-w-xl space-y-3 rounded-2xl border bg-card p-4"
                @submit.prevent="save"
            >
                <fieldset>
                    <legend class="mb-2 text-sm font-medium">
                        Your character
                    </legend>
                    <div class="grid grid-cols-4 gap-2 sm:grid-cols-8">
                        <button
                            v-for="option in avatars"
                            :key="option"
                            type="button"
                            class="rounded-xl border-2 p-1 transition-[scale] duration-200 ease-settle"
                            :class="
                                avatar === option
                                    ? 'scale-110 border-primary bg-primary/20'
                                    : 'border-transparent'
                            "
                            :aria-pressed="avatar === option"
                            :aria-label="option"
                            @click="avatar = option"
                        >
                            <LobbyAvatar :name="option" class="w-full" />
                        </button>
                    </div>
                </fieldset>
                <div class="flex items-end gap-2">
                    <div class="grid flex-1 gap-1">
                        <Label for="nickname">Nickname</Label>
                        <Input
                            id="nickname"
                            v-model="nickname"
                            minlength="2"
                            maxlength="20"
                            required
                        />
                    </div>
                    <Button type="submit" :disabled="saving || !avatar">
                        Save
                    </Button>
                </div>
            </form>
        </div>
    </div>
</template>
