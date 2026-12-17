<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import BrandLogo from '@/components/BrandLogo.vue';

const contactEmail = 'mark.entrina12@gmail.com';

const sections = [
    {
        title: 'What we keep',
        items: [
            'Your account: name, email address and role. Your password is stored scrambled, so we cannot read it.',
            'Student details: student ID, course and year level.',
            'Class work: the classes you join, your exam nickname, your answers, submitted work, scores, feedback and attendance.',
            'Sign-in records: your IP address, browser type and last activity while you are signed in.',
            'Monitored exams only: when you leave the exam tab or full screen, resize the window, or use copy, paste or print screen.',
        ],
    },
    {
        title: 'Your camera',
        items: [
            'A monitored exam may ask for camera permission. We check only whether you allow it. We do not record or keep any picture, video or sound.',
        ],
    },
    {
        title: 'Why we use it',
        items: [
            'To run your classes: show lessons, collect work, record grades and take attendance.',
            'To match you to the class list your teacher made.',
            'To help teachers review how an exam was taken.',
            'To send account emails, such as confirmation and password links.',
        ],
    },
    {
        title: 'Who can see it',
        items: [
            'Your teachers see your details, work, grades and attendance in their own classes.',
            'Administrators can see accounts and reports.',
            'Classmates cannot see your submitted work or your class grades. After an exam with a waiting room, they can see a leaderboard of top scores that shows nicknames, not real names.',
            'We do not sell your information or use it for advertising.',
        ],
    },
    {
        title: 'Services that help us run the site',
        items: [
            'Render hosts the site and its database. Our file storage provider keeps uploaded files.',
            'Resend delivers our emails.',
            'Google Gemini suggests scores and feedback, and helps compare work for copying, when a teacher uses those tools. It receives the question and the submitted work. We do not add your name or email, only an internal number when work is compared, so please avoid writing personal details inside your answers. These requests can pass through Netlify.',
            'These services may process information in other countries.',
        ],
    },
    {
        title: 'On your device',
        items: [
            'We use cookies to keep you signed in and remember your display settings.',
            'During an exam, your browser keeps a copy of your answers in case the connection drops.',
        ],
    },
    {
        title: 'How long we keep it',
        items: [
            'Your account and class records stay while you use FacultyHUB, and for up to one year after your last semester, so grades can still be checked.',
            'Exam monitoring records are kept for up to six months after the semester ends.',
            'After that, we delete them. If you ask us to delete your information sooner, we answer within 30 days. Your school may need us to keep some grade records.',
        ],
    },
    {
        title: 'Your choices',
        items: [
            'You can ask to see, correct or delete your information.',
            'You can delete your own account in Settings. This also removes your student record, your submitted work and your grades.',
        ],
    },
];
</script>

<template>
    <Head title="Privacy">
        <meta
            name="description"
            content="What information FacultyHUB LMS keeps, why, who can see it and how to have it removed."
        />
    </Head>

    <div class="min-h-svh bg-background px-4 py-8 sm:px-6 sm:py-12">
        <div class="mx-auto max-w-2xl">
            <Link
                href="/"
                aria-label="FacultyHUB home"
                class="inline-block rounded-lg outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
            >
                <BrandLogo class-name="h-auto w-44" />
            </Link>

            <main class="mt-10">
                <h1 class="text-3xl font-bold tracking-tight sm:text-4xl">
                    Your privacy
                </h1>
                <p class="mt-4 leading-7 text-muted-foreground">
                    FacultyHUB LMS is run by John Mark Entrina. This page
                    explains what information the site keeps and what you can
                    ask us to do with it. Last updated December 18, 2026.
                </p>

                <section
                    v-for="section in sections"
                    :key="section.title"
                    class="mt-10"
                >
                    <h2 class="text-xl font-semibold">{{ section.title }}</h2>
                    <ul
                        class="mt-3 list-disc space-y-2 pl-5 leading-7 marker:text-primary"
                    >
                        <li v-for="item in section.items" :key="item">
                            {{ item }}
                        </li>
                    </ul>
                </section>

                <section class="mt-10">
                    <h2 class="text-xl font-semibold">Contact</h2>
                    <p class="mt-3 leading-7">
                        Write to John Mark Entrina at
                        <a
                            :href="`mailto:${contactEmail}`"
                            class="inline-block font-medium break-all text-primary underline underline-offset-4"
                            >{{ contactEmail }}</a
                        >.
                    </p>
                </section>
            </main>
        </div>
    </div>
</template>
