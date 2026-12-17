<script setup lang="ts">
import LobbyAvatar from '@/components/LobbyAvatar.vue';
import LobbyBadges from '@/components/LobbyBadges.vue';

export type LeaderboardRow = {
    rank: number;
    nickname: string;
    avatar: string;
    score: number;
    max_score: number;
    seconds: number;
    badges: string[];
    /** Number of the lobby the student took it in. */
    lobby: number;
    /** The viewer's own row (student view). */
    you?: boolean;
    /** Teacher view only. */
    name?: string;
    released?: boolean;
};

defineProps<{ rows: LeaderboardRow[] }>();

function time(seconds: number): string {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}
</script>

<template>
    <section class="rounded-2xl border bg-card p-4">
        <h2 class="text-sm font-semibold">Leaderboard</h2>
        <p class="text-xs text-muted-foreground">
            Highest score first; the faster finish breaks ties.
        </p>
        <ol class="stagger mt-3 space-y-1">
            <li
                v-for="(row, index) in rows"
                :key="index"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border px-3 py-2 text-sm"
                :class="row.you ? 'border-primary bg-primary/10' : ''"
            >
                <span class="w-6 shrink-0 text-center font-bold">
                    {{ row.rank }}
                </span>
                <LobbyAvatar :name="row.avatar" class="size-8 shrink-0" />
                <span class="min-w-0 flex-1 truncate">
                    <span class="font-medium">{{ row.nickname }}</span>
                    <span v-if="row.you" class="text-muted-foreground">
                        (you)
                    </span>
                    <span v-if="row.lobby > 1" class="text-muted-foreground">
                        · Lobby {{ row.lobby }}
                    </span>
                    <span v-if="row.name" class="text-muted-foreground">
                        · {{ row.name }}
                        {{ row.released ? '' : '(not released)' }}
                    </span>
                </span>
                <LobbyBadges :badges="row.badges" />
                <span class="shrink-0 tabular-nums">
                    {{ row.score }}/{{ row.max_score }}
                </span>
                <span
                    class="w-12 shrink-0 text-right text-muted-foreground tabular-nums"
                >
                    {{ time(row.seconds) }}
                </span>
            </li>
        </ol>
    </section>
</template>
