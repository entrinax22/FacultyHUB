import { usePage } from '@inertiajs/vue3';
import type { ComputedRef } from 'vue';
import { computed } from 'vue';
import type { BreadcrumbItem, ClassArea, CurrentClass } from '@/types';

export type ClassTab = { area: ClassArea; title: string; href: string };

type UseCurrentClassReturn = {
    currentClass: ComputedRef<CurrentClass | null>;
    tabs: ComputedRef<ClassTab[]>;
    withClass: (breadcrumbs: BreadcrumbItem[]) => BreadcrumbItem[];
};

/** Page crumbs the class crumbs already cover. */
const REPLACED = ['Dashboard', 'Sections', 'My Classes'];

export function useCurrentClass(): UseCurrentClassReturn {
    const page = usePage();

    const currentClass = computed(
        () => (page.props.currentClass as CurrentClass | null) ?? null,
    );

    const isStudent = computed(() => page.props.auth.role === 'student');

    const tabs = computed<ClassTab[]>(() => {
        const id = currentClass.value?.id;

        if (!id) {
            return [];
        }

        if (isStudent.value) {
            const base = `/my-sections/${id}`;

            return [
                { area: 'modules', title: 'Modules', href: base },
                {
                    area: 'assignments',
                    title: 'Assignments',
                    href: `${base}/assignments`,
                },
                { area: 'grades', title: 'Grades', href: `${base}/grades` },
            ];
        }

        const base = `/sections/${id}`;

        return [
            { area: 'overview', title: 'Overview', href: `/sections/show/${id}` },
            { area: 'modules', title: 'Modules', href: `${base}/modules` },
            {
                area: 'assignments',
                title: 'Assignments',
                href: `${base}/assignments`,
            },
            {
                area: 'attendance',
                title: 'Attendance',
                href: `${base}/attendance`,
            },
            {
                area: 'class-record',
                title: 'Class record',
                href: `${base}/class-record`,
            },
        ];
    });

    /** Puts the class between the list of classes and the page. */
    function withClass(breadcrumbs: BreadcrumbItem[]): BreadcrumbItem[] {
        const current = currentClass.value;

        if (!current) {
            return breadcrumbs;
        }

        const own = breadcrumbs
            .filter((crumb) => !REPLACED.includes(crumb.title))
            .map((crumb) => ({
                ...crumb,
                href:
                    crumb.href === '#'
                        ? (tabs.value.find(
                              (tab) =>
                                  tab.title.toLowerCase() ===
                                  crumb.title.toLowerCase(),
                          )?.href ?? crumb.href)
                        : crumb.href,
            }));

        return [
            isStudent.value
                ? { title: 'My classes', href: '/my-sections' }
                : { title: 'Sections', href: '/sections' },
            { title: current.name, href: tabs.value[0].href },
            ...own,
        ];
    }

    return { currentClass, tabs, withClass };
}
