<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import {
    BarChart2,
    BookOpen,
    Bot,
    CalendarCheck,
    ClipboardList,
    Users,
} from 'lucide-vue-next';
import { computed } from 'vue';
import CallToAction from '@/components/landing/CallToAction.vue';
import FeaturesSection from '@/components/landing/FeaturesSection.vue';
import type { LandingFeature } from '@/components/landing/FeaturesSection.vue';
import HeroSection from '@/components/landing/HeroSection.vue';
import LandingFooter from '@/components/landing/LandingFooter.vue';
import LandingHeader from '@/components/landing/LandingHeader.vue';
import StartSection from '@/components/landing/StartSection.vue';
import type { User } from '@/types';

withDefaults(defineProps<{ canRegister: boolean }>(), { canRegister: true });

const page = usePage();
const user = computed(() => (page.props.auth?.user ?? null) as User | null);
const role = computed(() => page.props.auth?.role);
const dashboardUrl = computed(() =>
    role.value === 'admin'
        ? '/admin/dashboard'
        : role.value === 'faculty'
          ? '/dashboard'
          : role.value === 'student'
            ? '/my-sections'
            : '/',
);
const dashboardLabel = computed(() =>
    role.value === 'admin'
        ? 'Admin Dashboard'
        : role.value === 'faculty'
          ? 'Faculty Dashboard'
          : role.value === 'student'
            ? 'Student Dashboard'
            : 'Dashboard',
);

const features: LandingFeature[] = [
    {
        icon: BookOpen,
        title: 'Learning modules',
        description:
            'Teachers publish course materials by class. Students open them any time.',
    },
    {
        icon: ClipboardList,
        title: 'Assignments & exams',
        description:
            'Set quizzes, essays and code tasks with deadlines, or run a timed exam from a waiting room.',
    },
    {
        icon: Bot,
        title: 'AI-assisted grading',
        description:
            'Get a suggested score and feedback for essays and code. The teacher reviews it before release.',
    },
    {
        icon: BarChart2,
        title: 'Class record & grades',
        description:
            'Weight each component your way. Students see their released scores by class.',
    },
    {
        icon: CalendarCheck,
        title: 'Attendance for teachers',
        description:
            'Record attendance for each meeting and check the summary for the whole section.',
    },
    {
        icon: Users,
        title: 'Sections by semester',
        description:
            'Keep every class, subject and student list in order from one term to the next.',
    },
];

function logout() {
    router.post('/logout');
}
</script>

<template>
    <Head>
        <title>
            FacultyHUB LMS — Learning Management for Faculty & Students
        </title>
        <meta
            name="description"
            content="FacultyHUB LMS connects faculty and students through course materials, assignments, quizzes, attendance, grading, feedback, and academic progress."
        />
        <meta name="robots" content="index, follow" />
        <link rel="canonical" href="https://www.faculty-lms.online/" />
        <meta property="og:type" content="website" />
        <meta
            property="og:title"
            content="FacultyHUB LMS — Learning Management for Faculty & Students"
        />
        <meta
            property="og:description"
            content="Connect faculty and students through course materials, assessments, attendance, grading, feedback, and academic progress."
        />
        <meta property="og:url" content="https://www.faculty-lms.online/" />
        <meta property="og:site_name" content="FacultyHUB LMS" />
        <meta name="twitter:card" content="summary" />
        <meta
            name="twitter:title"
            content="FacultyHUB LMS — Learning Management for Faculty & Students"
        />
        <meta
            name="twitter:description"
            content="A learning management system for faculty and students with modules, assessments, attendance, grading, feedback, and academic progress."
        />
    </Head>

    <div
        class="flex min-h-screen min-w-0 flex-col bg-background text-foreground"
    >
        <LandingHeader
            :user="user"
            :can-register="canRegister"
            :dashboard-url="dashboardUrl"
            :dashboard-label="dashboardLabel"
            @logout="logout"
        />
        <main class="min-w-0 flex-1">
            <HeroSection
                :user="Boolean(user)"
                :can-register="canRegister"
                :dashboard-url="dashboardUrl"
                :dashboard-label="dashboardLabel"
            />
            <FeaturesSection :features="features" />
            <StartSection />
            <CallToAction
                :user="Boolean(user)"
                :can-register="canRegister"
                :dashboard-url="dashboardUrl"
                :dashboard-label="dashboardLabel"
            />
        </main>
        <LandingFooter :user="Boolean(user)" :can-register="canRegister" />
    </div>
</template>
