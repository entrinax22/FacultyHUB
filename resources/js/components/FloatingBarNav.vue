<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { Component } from 'vue';
import {
    NavigationMenu,
    NavigationMenuItem,
    NavigationMenuLink,
    NavigationMenuList,
} from '@/components/ui/navigation-menu';

/** Icon and label links for the floating bar. "#" links stay on the page. */
defineProps<{
    label: string;
    items: {
        title: string;
        href: string;
        icon: Component;
        active: boolean;
    }[];
}>();
</script>

<template>
    <NavigationMenu
        :viewport="false"
        :aria-label="label"
        class="mx-auto hidden md:flex"
    >
        <NavigationMenuList>
            <NavigationMenuItem v-for="item in items" :key="item.href">
                <NavigationMenuLink
                    as-child
                    :active="item.active"
                    class="h-10 flex-row items-center gap-2 rounded-full px-3.5 font-medium data-[active]:bg-accent data-[active]:text-accent-foreground [&_svg]:text-current"
                >
                    <a
                        v-if="item.href.startsWith('#')"
                        :href="item.href"
                        :aria-current="item.active ? 'true' : undefined"
                    >
                        <component :is="item.icon" aria-hidden="true" />
                        {{ item.title }}
                    </a>
                    <Link
                        v-else
                        :href="item.href"
                        :aria-current="item.active ? 'page' : undefined"
                    >
                        <component :is="item.icon" aria-hidden="true" />
                        {{ item.title }}
                    </Link>
                </NavigationMenuLink>
            </NavigationMenuItem>
        </NavigationMenuList>
    </NavigationMenu>
</template>
