<script setup lang="ts">
import type { Component } from 'vue';
import { ref } from 'vue';
import { useLandingReveal } from '@/composables/useLandingReveal';

export interface LandingFeature {
    icon: Component;
    title: string;
    description: string;
}

defineProps<{
    features: LandingFeature[];
}>();

const section = ref<HTMLElement | null>(null);
useLandingReveal(section);
</script>

<template>
    <section
        ref="section"
        id="features"
        class="scroll-mt-16 bg-muted/30 py-16 sm:py-24"
    >
        <div
            class="landing-reveal mx-auto max-w-7xl px-4 sm:px-6 lg:px-8"
            data-landing-reveal
        >
            <h2
                class="max-w-2xl text-3xl font-bold tracking-tight text-balance sm:text-4xl"
            >
                What you can do in FacultyHUB
            </h2>
            <dl
                class="mt-10 grid gap-x-10 sm:grid-cols-2 lg:mt-12 lg:grid-cols-3"
            >
                <div
                    v-for="feature in features"
                    :key="feature.title"
                    class="border-t border-border py-6"
                >
                    <dt class="flex items-center gap-2.5 font-semibold">
                        <component
                            :is="feature.icon"
                            class="size-5 shrink-0 text-primary"
                            aria-hidden="true"
                        />
                        {{ feature.title }}
                    </dt>
                    <dd
                        class="mt-2 text-base leading-7 text-pretty text-muted-foreground"
                    >
                        {{ feature.description }}
                    </dd>
                </div>
            </dl>
        </div>
    </section>
</template>
