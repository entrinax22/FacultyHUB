<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import { ArrowLeft } from 'lucide-vue-next';
import { ref } from 'vue';

import LobbyAvatar from '@/components/LobbyAvatar.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFocusMode } from '@/composables/useFocusMode';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { usePolling } from '@/lib/lobby';

type Player = { nickname: string; avatar: string; you?: boolean };

const props = defineProps<{
    assignment: { id: string; title: string; section: string };
    avatars: string[];
    requiresLobby?: boolean;
}>();

const players = ref<Player[]>([]);
const nickname = ref('');
const avatar = ref('');
const saving = ref(false);
let leaving = false;
// False while there is no lobby this student can wait in.
const joined = ref(false);

type WaitReason = 'closed' | 'waiting' | 'ended' | 'excluded';

const MESSAGES: Record<WaitReason, string> = {
    closed: 'Waiting for your teacher to open the lobby',
    waiting: 'Waiting for your teacher to start',
    ended: 'This session has ended. Ask your teacher for a make-up session, then wait here.',
    excluded:
        'A make-up session is running for selected students only. Ask your teacher if you should be in it.',
};
const reason = ref<WaitReason>('closed');

useFocusMode(ref(true));

usePolling(async () => {
    if (leaving) {
        return;
    }

    const response = await axios.post(
        `/assignments/${props.assignment.id}/lobby/ping`,
        {},
        { timeout: 10000 },
    );
    const data = response.data?.data;

    if (!data && props.requiresLobby) {
        reason.value = 'closed';
        joined.value = false;
        players.value = [];

        return;
    }

    // Started for this student: the assessment page takes over from here.
    if (!data?.wait_reason) {
        leaving = true;
        router.visit(`/assignments/${props.assignment.id}/submit`);

        return;
    }

    reason.value = data.wait_reason;
    joined.value = reason.value === 'waiting';
    players.value = data.players;

    // Filled once, so polling never overwrites what is being typed.
    if (!avatar.value) {
        avatar.value = data.me.avatar;
        nickname.value = data.me.nickname.startsWith('Player ')
            ? ''
            : data.me.nickname;
    }
}, 8000);

async function save() {
    saving.value = true;

    try {
        const response = await axios.post(
            `/assignments/${props.assignment.id}/waiting-room`,
            { nickname: nickname.value.trim(), avatar: avatar.value },
        );
        showApiToast(response);
        players.value = players.value.map((player) =>
            player.you ? { ...response.data.data, you: true } : player,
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
                        {{ MESSAGES[reason] }}
                    </p>
                </div>
            </header>

            <ul class="flex flex-wrap justify-center gap-4">
                <li
                    v-for="(player, index) in players"
                    :key="index"
                    class="flex w-28 flex-col items-center gap-1 rounded-xl p-3 text-white sm:w-32"
                    :class="player.you ? 'stage-tile-you' : 'stage-tile'"
                >
                    <LobbyAvatar
                        :name="player.avatar"
                        class="size-16 motion-safe:animate-bounce sm:size-20"
                        :style="{
                            animationDelay: `${(index % 6) * 150}ms`,
                            animationDuration: '2s',
                        }"
                    />
                    <span
                        class="w-full truncate text-center text-sm font-semibold"
                    >
                        {{ player.nickname }}
                    </span>
                    <span v-if="player.you" class="text-xs">You</span>
                </li>
            </ul>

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
                            class="rounded-xl border-2 p-1"
                            :class="
                                avatar === option
                                    ? 'border-primary bg-primary/20'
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
