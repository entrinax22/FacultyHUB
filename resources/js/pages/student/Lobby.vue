<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { ref } from 'vue';

import LobbyAvatar from '@/components/LobbyAvatar.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { usePolling } from '@/lib/lobby';

type Player = { nickname: string; avatar: string; you?: boolean };

const props = defineProps<{
    assignment: { id: string; title: string; section: string };
    avatars: string[];
}>();

const players = ref<Player[]>([]);
const nickname = ref('');
const avatar = ref('');
const saving = ref(false);
let leaving = false;

usePolling(async () => {
    if (leaving) {
        return;
    }

    const response = await axios.post(
        `/assignments/${props.assignment.id}/lobby/ping`,
    );
    const data = response.data?.data;

    // Started (or closed): the assessment page takes over from here.
    if (!data || data.state !== 'waiting') {
        leaving = true;
        router.visit(`/assignments/${props.assignment.id}/submit`);

        return;
    }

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

    <div class="flex flex-1 flex-col gap-5 p-3 sm:p-5 lg:p-8">
        <header class="text-center">
            <p class="text-sm text-muted-foreground">
                {{ assignment.section }}
            </p>
            <h1 class="text-2xl font-bold break-words">
                {{ assignment.title }}
            </h1>
            <p class="mt-1 text-sm" role="status">
                Waiting for your teacher to start · {{ players.length }} in the
                lobby
            </p>
        </header>

        <div
            class="grid gap-5 lg:grid-cols-[minmax(0,32rem)_minmax(0,1fr)] lg:items-start"
        >
            <form
                class="mx-auto w-full max-w-xl space-y-3 rounded-2xl border bg-card p-4"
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
                                    ? 'border-primary bg-primary/10'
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

            <ul class="flex flex-wrap justify-center gap-3 lg:justify-start">
                <li
                    v-for="(player, index) in players"
                    :key="index"
                    class="flex w-28 flex-col items-center gap-1 rounded-2xl border bg-card p-3"
                    :class="player.you ? 'border-primary' : ''"
                >
                    <LobbyAvatar
                        :name="player.avatar"
                        class="size-16 motion-safe:animate-bounce"
                        :style="{
                            animationDelay: `${(index % 6) * 150}ms`,
                            animationDuration: '2s',
                        }"
                    />
                    <span
                        class="w-full truncate text-center text-sm font-medium"
                    >
                        {{ player.nickname }}
                    </span>
                </li>
            </ul>
        </div>
    </div>
</template>
