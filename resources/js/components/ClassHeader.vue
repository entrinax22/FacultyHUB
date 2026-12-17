<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { nextTick, ref, watch } from 'vue';
import { useCurrentClass } from '@/composables/useCurrentClass';

const { currentClass, tabs } = useCurrentClass();

const tabList = ref<HTMLElement | null>(null);

/** On a phone the row scrolls, so bring the open tab into view. */
watch(
    () => [currentClass.value?.area, tabList.value],
    async () => {
        await nextTick();

        const list = tabList.value;
        const open = list?.querySelector<HTMLElement>('[aria-current]');

        if (list && open) {
            list.scrollLeft =
                open.offsetLeft - (list.clientWidth - open.clientWidth) / 2;
        }
    },
    { immediate: true, flush: 'post' },
);
</script>

<template>
    <div
        v-if="currentClass"
        class="notebook-cover pt-4 pr-3 pl-8 sm:pt-5 sm:pr-4 sm:pl-10 lg:pr-6 lg:pl-12 print:hidden"
        :class="`cover-${currentClass.cover}`"
    >
        <div
            class="flex flex-wrap items-end justify-between gap-x-6 gap-y-1"
        >
            <div class="min-w-0">
                <p
                    class="text-2xl leading-tight font-semibold tracking-tight break-words sm:text-3xl"
                >
                    {{ currentClass.name }}
                </p>
                <p class="mt-0.5 text-sm break-words">
                    {{ currentClass.subject_code }}
                    {{ currentClass.subject_name }}
                </p>
            </div>
            <p v-if="currentClass.term" class="text-sm">
                {{ currentClass.term }}
            </p>
        </div>

        <nav aria-label="Class pages" class="mt-4">
            <ul ref="tabList" class="notebook-tabs relative flex gap-1">
                <li v-for="tab in tabs" :key="tab.area" class="shrink-0">
                    <Link
                        :href="tab.href"
                        class="notebook-tab"
                        :aria-current="
                            tab.area === currentClass.area ? 'page' : undefined
                        "
                    >
                        {{ tab.title }}
                    </Link>
                </li>
            </ul>
        </nav>
    </div>
</template>
