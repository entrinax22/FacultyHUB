<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight } from 'lucide-vue-next';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { useLandingReveal } from '@/composables/useLandingReveal';
import { login, register } from '@/routes';

const props = defineProps<{
    user: boolean;
    canRegister: boolean;
    dashboardUrl: string;
    dashboardLabel: string;
}>();

const section = ref<HTMLElement | null>(null);
useLandingReveal(section);
</script>

<template>
    <section
        ref="section"
        id="get-started"
        class="scroll-mt-16 px-4 py-10 sm:px-6 sm:py-14 lg:px-8"
    >
        <div
            class="landing-reveal brand-gradient mx-auto max-w-7xl rounded-[2rem] px-6 py-14 text-center sm:py-20"
            data-landing-reveal
        >
            <h2
                class="brand-cta-text text-3xl font-bold tracking-tight sm:text-4xl"
            >
                Ready to open your classes?
            </h2>
            <div class="mt-8 flex flex-col justify-center gap-3 sm:flex-row">
                <Button
                    v-if="props.user"
                    size="lg"
                    class="brand-cta-surface h-12 rounded-full px-6 font-semibold shadow-md"
                    as-child
                >
                    <Link :href="props.dashboardUrl"
                        >{{ props.dashboardLabel }} <ArrowRight class="size-4"
                    /></Link>
                </Button>
                <template v-else>
                    <Button
                        v-if="props.canRegister"
                        size="lg"
                        class="brand-cta-surface h-12 rounded-full px-6 font-semibold shadow-md"
                        as-child
                    >
                        <Link :href="register()"
                            >Create a student account
                            <ArrowRight class="size-4"
                        /></Link>
                    </Button>
                    <Button
                        variant="ghost"
                        size="lg"
                        class="brand-cta-text h-12 rounded-full px-6 font-semibold"
                        as-child
                    >
                        <Link :href="login()">Log in</Link>
                    </Button>
                </template>
            </div>
        </div>
    </section>
</template>
