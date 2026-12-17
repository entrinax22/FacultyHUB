<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Home, ArrowLeft, ShieldOff, SearchX, ServerCrash, WifiOff } from 'lucide-vue-next';
import { computed } from 'vue';
import BrandLogo from '@/components/BrandLogo.vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{ status: number }>();
const goBack = (): void => window.history.back();

const config = computed(() => {
    const map: Record<number, { icon: any; title: string; description: string }> = {
        403: {
            icon: ShieldOff,
            title: 'Access denied',
            description: "You don't have permission to access this page. If you believe this is a mistake, please contact your administrator.",
        },
        404: {
            icon: SearchX,
            title: 'Page not found',
            description: "The page you're looking for doesn't exist or has moved. Check the address, or go to the home page.",
        },
        500: {
            icon: ServerCrash,
            title: 'Server error',
            description: 'Something went wrong on our end. The team has been notified. Please try again in a moment.',
        },
        503: {
            icon: WifiOff,
            title: 'Service unavailable',
            description: 'The system is temporarily unavailable for maintenance. Please check back shortly.',
        },
    };

    return map[props.status] ?? {
        icon: ServerCrash,
        title: 'Unexpected error',
        description: 'An unexpected error occurred. Please try again or contact support.',
    };
});
</script>

<template>
    <Head :title="config.title" />

    <div class="stagger flex min-h-svh flex-col items-center justify-center gap-8 bg-muted/30 p-6">
        <!-- Brand -->
        <Link href="/" aria-label="FacultyHUB home" class="h-10 w-40">
            <BrandLogo class-name="h-full w-full" />
        </Link>

        <!-- Error card -->
        <div class="w-full max-w-md rounded-lg border bg-card p-8 text-center space-y-5">
            <!-- Status code -->
            <div class="relative mx-auto flex h-20 w-20 items-center justify-center rounded-full bg-muted">
                <component :is="config.icon" class="h-9 w-9 text-muted-foreground" />
                <span class="absolute -top-1 -right-1 flex h-7 w-12 items-center justify-center rounded-full bg-primary text-xs font-bold text-primary-foreground">
                    {{ status }}
                </span>
            </div>

            <div class="space-y-2">
                <h1 class="text-xl font-semibold sm:text-2xl">{{ config.title }}</h1>
                <p class="text-sm text-muted-foreground leading-relaxed">{{ config.description }}</p>
            </div>

            <div class="flex flex-col gap-2 sm:flex-row sm:justify-center">
                <Button as-child>
                    <Link href="/">
                        <Home class="mr-2 h-4 w-4" />
                        Go to the home page
                    </Link>
                </Button>
                <Button variant="outline" @click="goBack">
                    <ArrowLeft class="mr-2 h-4 w-4" />
                    Go back
                </Button>
            </div>
        </div>
    </div>
</template>
