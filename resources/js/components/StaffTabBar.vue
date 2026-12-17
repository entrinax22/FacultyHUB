<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Menu } from 'lucide-vue-next';
import { computed } from 'vue';
import MobileTabBar from '@/components/MobileTabBar.vue';
import { useSidebar } from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { useWorkspace } from '@/composables/useWorkspace';
import {
    administrationNavItems,
    commonNavItems,
    teachingNavItems,
} from '@/config/navigation';

const page = usePage();
const { workspace } = useWorkspace();
const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();
const { setOpenMobile } = useSidebar();

const tabs = computed(() => {
    const isAdmin = page.props.auth.role === 'admin';
    let items = [...commonNavItems, ...teachingNavItems];

    if (isAdmin) {
        items =
            workspace.value === 'administration'
                ? administrationNavItems.slice(0, 4)
                : teachingNavItems;
    }

    // Home (the landing page) stays in the More menu: five tabs fit a phone.
    return items.filter((item) => item.href !== '/').map((item) => ({
        title: item.title,
        href: String(item.href),
        icon: item.icon!,
        active:
            isCurrentUrl(item.href) ||
            isCurrentOrParentUrl(`${item.href}/`) ||
            (item.href === '/sections' && page.props.currentClass !== null),
    }));
});
</script>

<template>
    <MobileTabBar :tabs="tabs" label="Main pages">
        <button
            type="button"
            class="flex min-w-0 flex-1 flex-col items-center justify-center gap-0.5 text-xs font-medium text-muted-foreground outline-none focus-visible:bg-muted"
            @click="setOpenMobile(true)"
        >
            <span class="flex h-7 items-center">
                <Menu class="size-5" aria-hidden="true" />
            </span>
            More
        </button>
    </MobileTabBar>
</template>
