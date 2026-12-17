<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import type { NavItem } from '@/types';

defineProps<{
    items: NavItem[];
    label?: string;
}>();

const page = usePage();
const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();
const { isMobile, setOpenMobile } = useSidebar();

/** Pages inside a class, such as an assignment, still belong to Sections. */
function isActive(item: NavItem): boolean {
    return (
        isCurrentUrl(item.href) ||
        isCurrentOrParentUrl(`${item.href}/`) ||
        (item.href === '/sections' && page.props.currentClass !== null)
    );
}

function handleNavigation() {
    if (isMobile.value) {
        setOpenMobile(false);
    }
}
</script>

<template>
    <SidebarGroup class="px-3 py-0">
        <SidebarGroupLabel class="px-2 text-xs font-semibold text-sidebar-foreground/75">
            {{ label ?? 'Navigation' }}
        </SidebarGroupLabel>
        <SidebarMenu class="gap-1">
            <SidebarMenuItem v-for="item in items" :key="item.title">
                <SidebarMenuButton
                    as-child
                    size="default"
                    :is-active="isActive(item)"
                    :tooltip="item.title"
                >
                    <Link :href="item.href" class="min-h-10" @click="handleNavigation">
                        <component :is="item.icon" />
                        <span class="font-medium">{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
