<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import type { ClassSummary } from '@/types';

const page = usePage();
const { isMobile, setOpenMobile } = useSidebar();

const classes = computed(() => page.props.taughtClasses ?? []);

/** IDs are encrypted afresh each time, so compare what the teacher sees. */
function isOpen(item: ClassSummary): boolean {
    const current = page.props.currentClass;

    return (
        current?.name === item.name &&
        current.subject_code === item.subject_code &&
        current.cover === item.cover
    );
}

function handleNavigation() {
    if (isMobile.value) {
        setOpenMobile(false);
    }
}
</script>

<template>
    <SidebarGroup v-if="classes.length" class="px-3 py-0">
        <SidebarGroupLabel
            class="px-2 text-xs font-semibold text-sidebar-foreground/75"
        >
            My sections
        </SidebarGroupLabel>
        <SidebarMenu class="gap-1">
            <SidebarMenuItem
                v-for="item in classes"
                :key="`${item.cover}-${item.name}-${item.subject_code}`"
            >
                <SidebarMenuButton
                    as-child
                    :is-active="isOpen(item)"
                    :tooltip="`${item.name}, ${item.subject_code}`"
                >
                    <Link
                        :href="`/sections/show/${item.id}`"
                        class="min-h-10"
                        @click="handleNavigation"
                    >
                        <span
                            class="notebook-swatch h-4 w-3.5 shrink-0"
                            :class="`cover-${item.cover}`"
                            aria-hidden="true"
                        />
                        <span class="truncate font-medium">{{ item.name }}</span>
                        <span
                            class="ml-auto shrink-0 text-xs text-sidebar-foreground/75 group-data-[collapsible=icon]:hidden"
                            >{{ item.subject_code }}</span
                        >
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
