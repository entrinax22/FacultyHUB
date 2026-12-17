<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import BrandLogo from '@/components/BrandLogo.vue';
import { home } from '@/routes';

defineProps<{
    title?: string;
    description?: string;
    /** Long forms only: a short form stays narrow enough to read. */
    wide?: boolean;
}>();
</script>

<template>
    <div
        class="min-h-svh bg-muted/70 px-4 py-6 transition-colors motion-reduce:transition-none sm:px-6 sm:py-8 lg:px-10 lg:py-12 xl:px-12 2xl:px-16"
    >
        <div
            :class="[
                'mx-auto flex w-full flex-col gap-6',
                wide ? 'max-w-4xl' : 'max-w-lg',
            ]"
        >
            <!-- Brand -->
            <Link
                :href="home()"
                class="mx-auto rounded-lg py-1 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                <BrandLogo class-name="h-auto w-44 sm:w-52" />
            </Link>

            <!-- Single Auth Card -->
            <div
                class="w-full animate-rise overflow-hidden rounded-2xl border border-border/70 bg-background shadow-lg shadow-black/5 lg:rounded-3xl dark:shadow-black/20"
            >
                <div
                    v-if="title || description"
                    class="px-5 pt-7 pb-6 text-center sm:px-8 sm:pt-8"
                >
                    <h1
                        v-if="title"
                        class="text-xl font-semibold tracking-tight sm:text-2xl"
                    >
                        {{ title }}
                    </h1>

                    <p
                        v-if="description"
                        class="mx-auto mt-2 text-sm leading-relaxed text-balance text-muted-foreground"
                    >
                        {{ description }}
                    </p>
                </div>

                <div
                    :class="[
                        'px-5 py-7 sm:px-8 sm:py-8',
                        wide && 'lg:px-12 lg:py-10',
                        (title || description) && 'border-t',
                    ]"
                >
                    <slot />
                </div>
            </div>
        </div>
    </div>
</template>
