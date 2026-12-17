<script setup lang="ts">
import { ref } from 'vue';
import { useLandingReveal } from '@/composables/useLandingReveal';

const guides = [
    {
        title: 'If you are a student',
        steps: [
            'Create your account with your student ID and the email your school has on file.',
            'Open the link we email you, if you are asked to confirm your address.',
            'Find your class in the list and join it.',
        ],
    },
    {
        title: 'If you are a teacher',
        steps: [
            'Ask your administrator for teaching access.',
            'Create a section for each class and add your students.',
            'Publish your modules, assignments and exams.',
        ],
    },
];

const section = ref<HTMLElement | null>(null);
useLandingReveal(section);
</script>

<template>
    <section
        ref="section"
        id="how-to-start"
        class="scroll-mt-16 bg-background py-16 sm:py-24"
    >
        <div
            class="landing-reveal mx-auto max-w-7xl px-4 sm:px-6 lg:px-8"
            data-landing-reveal
        >
            <h2 class="text-3xl font-bold tracking-tight sm:text-4xl">
                How to start
            </h2>
            <div class="mt-10 grid gap-12 lg:grid-cols-2 lg:gap-16">
                <div v-for="guide in guides" :key="guide.title">
                    <h3 class="text-xl font-semibold">{{ guide.title }}</h3>
                    <ol class="mt-5 space-y-4">
                        <li
                            v-for="(step, index) in guide.steps"
                            :key="step"
                            class="flex gap-4 leading-7"
                        >
                            <span
                                class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-semibold text-primary-foreground tabular-nums"
                                aria-hidden="true"
                                >{{ index + 1 }}</span
                            >
                            <span class="text-pretty">{{ step }}</span>
                        </li>
                    </ol>
                </div>
            </div>
        </div>
    </section>
</template>
