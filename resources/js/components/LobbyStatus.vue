<script setup lang="ts">
import LobbyTimeLeft from '@/components/LobbyTimeLeft.vue';
import { Badge } from '@/components/ui/badge';
import { LOBBY_STATE } from '@/lib/lobby';
import type { LobbySnapshot } from '@/lib/lobby';

/** A lobby's state in the teacher's list, with the time left while it runs. */
defineProps<{ lobby: LobbySnapshot }>();
</script>

<template>
    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
        <Badge
            :variant="
                lobby.state === 'running'
                    ? 'default'
                    : lobby.state === 'waiting'
                      ? 'secondary'
                      : 'outline'
            "
        >
            {{ LOBBY_STATE[lobby.state] }}
        </Badge>
        <LobbyTimeLeft
            v-if="lobby.state === 'running' && lobby.ends_at"
            :ends-at="lobby.ends_at"
            :server-now="lobby.server_now"
            class="font-semibold"
        />
    </div>
</template>
