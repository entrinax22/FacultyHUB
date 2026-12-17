<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { login, register } from '@/routes';

const props = defineProps<{
    user: boolean;
    canRegister: boolean;
    dashboardUrl: string;
    dashboardLabel: string;
}>();

// The hidden theme's picture is lazy, so the browser does not download it.
const previews = [
    { theme: 'light', class: 'dark:hidden' },
    { theme: 'dark', class: 'hidden dark:block' },
];
</script>

<template>
    <section class="relative isolate overflow-hidden border-b border-border/40">
        <div
            class="landing-glow pointer-events-none absolute inset-0 -z-10 bg-[radial-gradient(circle_at_top_right,hsl(74_74%_85%/.55),transparent_38%),linear-gradient(135deg,hsl(80_20%_98%),hsl(142_20%_94%))] dark:bg-[radial-gradient(circle_at_top_right,hsl(74_45%_28%/.35),transparent_38%),linear-gradient(135deg,hsl(142_20%_6%),hsl(142_20%_10%))]"
        />

        <div
            class="mx-auto grid max-w-7xl items-center gap-12 px-4 pt-28 pb-16 sm:px-6 sm:pt-36 sm:pb-24 lg:grid-cols-[1fr_1.1fr] lg:px-8"
        >
            <div>
                <h1
                    class="landing-fade-up max-w-3xl text-4xl leading-[1.05] font-extrabold tracking-tight text-balance sm:text-6xl"
                >
                    One calm workspace for teaching and learning
                </h1>
                <p
                    class="landing-fade-up mt-6 max-w-xl text-base leading-7 text-pretty text-muted-foreground sm:text-lg"
                    style="animation-delay: 100ms"
                >
                    Teachers run their classes, exams and grading here. Students
                    find their modules, assignments and grades in the same
                    place.
                </p>
                <div
                    class="landing-fade-up mt-8 flex flex-col gap-3 sm:flex-row"
                    style="animation-delay: 200ms"
                >
                    <template v-if="!props.user">
                        <Button
                            v-if="props.canRegister"
                            size="lg"
                            class="h-12 rounded-full px-6 font-semibold"
                            as-child
                        >
                            <Link :href="register()"
                                >Create a student account
                                <ArrowRight class="size-4"
                            /></Link>
                        </Button>
                        <Button
                            :variant="props.canRegister ? 'outline' : 'default'"
                            size="lg"
                            class="h-12 rounded-full px-6"
                            as-child
                        >
                            <Link :href="login()">Log in</Link>
                        </Button>
                    </template>
                    <Button
                        v-else
                        size="lg"
                        class="h-12 rounded-full px-6 font-semibold"
                        as-child
                    >
                        <Link :href="props.dashboardUrl"
                            >{{ props.dashboardLabel }}
                            <ArrowRight class="size-4"
                        /></Link>
                    </Button>
                </div>
                <p
                    v-if="!props.user"
                    class="landing-fade-up mt-5 text-sm text-muted-foreground"
                    style="animation-delay: 300ms"
                >
                    Teachers: ask your administrator for teaching access.
                </p>
            </div>

            <figure
                class="landing-fade-in min-w-0"
                style="animation-delay: 250ms"
            >
                <picture
                    v-for="preview in previews"
                    :key="preview.theme"
                    :class="preview.class"
                >
                    <source
                        media="(max-width: 639px)"
                        :srcset="`/images/landing/dashboard-phone-${preview.theme}.webp`"
                        width="780"
                        height="888"
                    />
                    <img
                        :src="`/images/landing/dashboard-${preview.theme}.webp`"
                        alt="The teacher dashboard: a running midterm exam, work waiting to be graded, upcoming deadlines and class sections."
                        width="1300"
                        height="993"
                        loading="lazy"
                        class="h-auto w-full rounded-2xl border border-border shadow-xl shadow-primary/10"
                    />
                </picture>
                <figcaption
                    class="mt-3 text-center text-sm text-muted-foreground"
                >
                    The teacher dashboard, with sample data
                </figcaption>
            </figure>
        </div>
    </section>
</template>
