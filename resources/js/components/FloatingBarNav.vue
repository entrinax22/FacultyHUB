<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import type { Component } from 'vue';
import {
    NavigationMenu,
    NavigationMenuItem,
    NavigationMenuLink,
    NavigationMenuList,
} from '@/components/ui/navigation-menu';

/** Icon and label links for the floating bar. "#" links stay on the page. */
const props = defineProps<{
    label: string;
    items: {
        title: string;
        href: string;
        icon: Component;
        active: boolean;
    }[];
}>();

const track = ref<HTMLElement | null>(null);

/** The pill behind the open link. It slides only from one link to another. */
const pill = reactive({ left: 0, width: 0, visible: false, slides: false });
let observer: ResizeObserver | null = null;

function placePill(slides: boolean) {
    const link = track.value?.querySelector<HTMLElement>('[data-active]');

    if (!track.value || !link || !link.offsetWidth) {
        pill.visible = false;

        return;
    }

    pill.slides = slides && pill.visible;
    pill.left =
        link.getBoundingClientRect().left -
        track.value.getBoundingClientRect().left;
    pill.width = link.offsetWidth;
    pill.visible = true;
}

watch(
    () => props.items.findIndex((item) => item.active),
    async () => {
        await nextTick();
        placePill(true);
    },
);

onMounted(() => {
    // Also runs once at the start, and again when the font has loaded.
    observer = new ResizeObserver(() => placePill(false));

    if (track.value) {
        observer.observe(track.value);
    }
});

onBeforeUnmount(() => observer?.disconnect());
</script>

<template>
    <div
        ref="track"
        class="relative hidden rounded-full bg-foreground/8 p-1 md:block"
    >
        <span
            class="pointer-events-none absolute inset-y-1 left-0 rounded-full bg-primary/20 ease-settle"
            :class="[
                pill.visible ? 'opacity-100' : 'opacity-0',
                pill.slides
                    ? 'transition-[translate,width,opacity] duration-300'
                    : 'transition-opacity duration-200',
            ]"
            :style="{
                width: `${pill.width}px`,
                translate: `${pill.left}px 0`,
            }"
            aria-hidden="true"
        />
        <NavigationMenu :viewport="false" :aria-label="label">
            <NavigationMenuList>
                <NavigationMenuItem v-for="item in items" :key="item.href">
                    <NavigationMenuLink
                        as-child
                        :active="item.active"
                        class="h-9 flex-row items-center gap-2 rounded-full px-4 font-medium whitespace-nowrap text-muted-foreground duration-300 hover:bg-transparent hover:text-foreground focus:bg-transparent data-[active]:text-primary [&_svg]:text-current [&_svg]:transition-[scale] [&_svg]:duration-300 [&_svg]:ease-settle data-[active]:[&_svg]:scale-115"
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
    </div>
</template>
