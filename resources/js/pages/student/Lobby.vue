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
// False until the teacher opens a required lobby.
const joined = ref(false);

useFocusMode(ref(true));

usePolling(async () => {
    if (leaving) {
        return;
    }

    const response = await axios.post(
        `/assignments/${props.assignment.id}/lobby/ping`,
    );
    const data = response.data?.data;

    if (!data && props.requiresLobby) {
        joined.value = false;
        players.value = [];

        return;
    }

    // Started (or closed): the assessment page takes over from here.
    if (!data || data.state !== 'waiting') {
        leaving = true;
        router.visit(`/assignments/${props.assignment.id}/submit`);

        return;
    }

    joined.value = true;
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
                    <p class="mt-3 font-semibold">
                        {{
                            joined
                                ? 'Waiting for your teacher to start'
                                : 'Waiting for your teacher to open the lobby'
                        }}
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
