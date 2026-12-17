<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/** One class shown as a notebook: a coloured cover with a name label. */
defineProps<{
    name: string;
    subjectCode: string | null;
    subjectName: string | null;
    cover: number;
    href?: string;
}>();
</script>

<template>
    <article
        class="flex min-w-0 flex-col overflow-hidden rounded-xl border bg-card shadow-sm transition-[box-shadow,translate] duration-200 hover:shadow-md"
        :class="[`cover-${cover}`, href && 'hover:-translate-y-0.5']"
    >
        <div class="notebook-cover relative py-5 pr-5 pl-9">
            <div class="notebook-label">
                <h3
                    class="line-clamp-2 text-lg leading-tight font-semibold break-words"
                    :title="name"
                >
                    <Link
                        v-if="href"
                        :href="href"
                        class="rounded-sm outline-none after:absolute after:inset-0 focus-visible:underline focus-visible:underline-offset-4"
                        >{{ name }}</Link
                    >
                    <template v-else>{{ name }}</template>
                </h3>
                <p
                    class="notebook-rule truncate text-sm"
                    :title="`${subjectCode ?? ''} ${subjectName ?? ''}`"
                >
                    {{ subjectCode }} {{ subjectName }}
                </p>
            </div>
        </div>

        <div class="flex flex-1 flex-col gap-3 p-4">
            <slot />
        </div>
    </article>
</template>
