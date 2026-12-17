<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { MoreHorizontal } from 'lucide-vue-next';

import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { LobbySnapshot } from '@/lib/lobby';

/** What a teacher can do with one lobby from the list. */
defineProps<{ lobby: LobbySnapshot; href: string; busy: boolean }>();
const emit = defineEmits<{
    start: [];
    end: [];
    edit: [];
    renew: [];
    destroy: [];
}>();
</script>

<template>
    <div class="flex gap-1">
        <Button variant="outline" size="sm" as-child>
            <Link :href="href">View</Link>
        </Button>
        <template v-if="lobby.state === 'waiting'">
            <Button
                type="button"
                size="sm"
                :disabled="busy"
                @click="emit('start')"
            >
                Start
            </Button>
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        :disabled="busy"
                        :aria-label="`More actions for Lobby ${lobby.number}`"
                    >
                        <MoreHorizontal class="size-4" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem @select="emit('edit')">
                        Edit
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="emit('renew')">
                        New code
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        variant="destructive"
                        @select="emit('destroy')"
                    >
                        Delete
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </template>
        <Button
            v-else-if="lobby.state === 'running'"
            type="button"
            variant="destructive"
            size="sm"
            :disabled="busy"
            @click="emit('end')"
        >
            End
        </Button>
    </div>
</template>
