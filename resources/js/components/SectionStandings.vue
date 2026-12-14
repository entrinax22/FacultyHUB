<script setup lang="ts">
import LobbyAvatar from '@/components/LobbyAvatar.vue';
import LobbyBadges from '@/components/LobbyBadges.vue';

export type StandingRow = {
    rank: number;
    nickname: string;
    avatar: string;
    points: number;
    played: number;
    badges: Record<string, number>;
    /** The viewer's own row (student view). */
    you?: boolean;
    /** Teacher view only. */
    name?: string;
};

defineProps<{ rows: StandingRow[] }>();
</script>

<template>
    <section class="rounded-2xl border bg-card p-4">
        <h2 class="text-sm font-semibold">Section standings</h2>
        <p class="text-xs text-muted-foreground">
            Percentages from released lobby assessments, added up.
        </p>
        <ol class="mt-3 space-y-1">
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
                    <span v-if="row.name" class="text-muted-foreground">
                        · {{ row.name }}
                    </span>
                </span>
                <LobbyBadges :badges="row.badges" />
                <span class="shrink-0 tabular-nums">
                    {{ row.points }} pts · {{ row.played }} played
                </span>
            </li>
        </ol>
    </section>
</template>
