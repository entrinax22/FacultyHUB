<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import ClassHeader from '@/components/ClassHeader.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import StaffTabBar from '@/components/StaffTabBar.vue';
import { Toaster } from '@/components/ui/sonner';
import { useCurrentClass } from '@/composables/useCurrentClass';
import { focusMode } from '@/composables/useFocusMode';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

const { withClass } = useCurrentClass();
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar v-if="!focusMode" />
        <AppContent variant="sidebar" class="min-w-0 overflow-x-clip bg-background"
            :class="focusMode ? '' : 'pb-16 md:pb-0'"
        >
            <AppSidebarHeader v-if="!focusMode" :breadcrumbs="withClass(breadcrumbs)" />
            <ClassHeader v-if="!focusMode" />
            <slot />
        </AppContent>
        <StaffTabBar v-if="!focusMode" />
        <Toaster />
        <ConfirmDialog />
    </AppShell>
</template>
