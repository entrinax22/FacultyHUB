<script setup lang="ts">
import { ChevronLeft, ChevronRight, Inbox } from 'lucide-vue-next';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';

type Column = {
    key: string;
    label: string;
    /** Applied to the header and every cell of the column. */
    class?: string;
    headerClass?: string;
    /** 'left' (default), 'center', or 'right'. */
    align?: string;
};

type RowClass = string | string[] | Record<string, boolean> | undefined;

type Pagination = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from?: number | null;
    to?: number | null;
    has_more_pages?: boolean;
};

const props = withDefaults(
    defineProps<{
        columns: Column[];
        data: any[];
        pagination?: Pagination;
        emptyText?: string;
        perPageOptions?: number[];
        showPageSize?: boolean;
        showPagination?: boolean;
        loading?: boolean;
        /** Accessible table name, read by screen readers only. */
        caption?: string;
        /** Extra classes for the <table>, e.g. a min-width for wide data. */
        tableClass?: string;
        /** Column shown as the heading of each row on phones. Default: the first. */
        titleKey?: string;
        rowKey?: string | ((row: any, index: number) => string | number);
        rowClass?: (row: any, index: number) => RowClass;
    }>(),
    {
        emptyText: 'No records found.',
        perPageOptions: () => [10, 25, 50, 100],
        showPageSize: true,
        showPagination: true,
        loading: false,
    },
);

const titleColumn = computed(
    () =>
        props.columns.find((column) => column.key === props.titleKey) ??
        props.columns[0],
);

const detailColumns = computed(() =>
    props.columns.filter(
        (column) =>
            column.key !== titleColumn.value.key && column.key !== 'actions',
    ),
);

const hasActions = computed(() =>
    props.columns.some((column) => column.key === 'actions'),
);

const alignClass: Record<string, string> = {
    left: 'text-left',
    center: 'text-center',
    right: 'text-right',
};

/**
 * Header alignment follows the column: an explicit `align`, otherwise the
 * text alignment already in its classes, otherwise left. Only one alignment
 * class is ever applied, so headers line up with their cells.
 */
function headerAlign(column: Column): string {
    if (column.align && alignClass[column.align]) {
        return alignClass[column.align];
    }

    const classes = `${column.class ?? ''} ${column.headerClass ?? ''}`;

    return /\btext-(left|center|right)\b/.test(classes) ? '' : 'text-left';
}

function keyFor(row: any, index: number): string | number {
    if (typeof props.rowKey === 'function') {
        return props.rowKey(row, index);
    }

    return (props.rowKey ? row[props.rowKey] : row.id) ?? index;
}

/** The short wait keeps the overlay from flashing when a page loads fast. */
const overlayFade = {
    enterActiveClass: 'transition-opacity delay-150 duration-200',
    enterFromClass: 'opacity-0',
    leaveActiveClass: 'transition-opacity duration-[120ms]',
    leaveToClass: 'opacity-0',
};

const emit = defineEmits<{
    'update:page': [page: number];
    'update:perPage': [value: number];
}>();

/*
|--------------------------------------------------------------------------
| Showing From
|--------------------------------------------------------------------------
*/

const showingFrom = computed(() => {
    if (!props.pagination || props.pagination.total === 0) {
        return 0;
    }

    return (
        props.pagination.from ??
        (props.pagination.current_page - 1) * props.pagination.per_page + 1
    );
});

/*
|--------------------------------------------------------------------------
| Showing To
|--------------------------------------------------------------------------
*/

const showingTo = computed(() => {
    if (!props.pagination || props.pagination.total === 0) {
        return 0;
    }

    return (
        props.pagination.to ??
        Math.min(
            props.pagination.current_page * props.pagination.per_page,
            props.pagination.total,
        )
    );
});

/*
|--------------------------------------------------------------------------
| Page Numbers
|--------------------------------------------------------------------------
|
| Example:
|
| 1 2 3 ... 10
|
| or
|
| 1 ... 4 5 6 ... 10
|
*/

const pageNumbers = computed<(number | 'ellipsis')[]>(() => {
    if (!props.pagination) {
        return [];
    }

    const current = props.pagination.current_page;
    const last = props.pagination.last_page;

    // Show everything when there are only a few pages
    if (last <= 7) {
        return Array.from({ length: last }, (_, index) => index + 1);
    }

    const pages: (number | 'ellipsis')[] = [];

    // Always show first page
    pages.push(1);

    /*
    |--------------------------------------------------------------------------
    | Near beginning
    |--------------------------------------------------------------------------
    */

    if (current <= 4) {
        pages.push(2, 3, 4, 5);
        pages.push('ellipsis');
        pages.push(last);

        return pages;
    }

    /*
    |--------------------------------------------------------------------------
    | Near end
    |--------------------------------------------------------------------------
    */

    if (current >= last - 3) {
        pages.push('ellipsis');
        pages.push(last - 4, last - 3, last - 2, last - 1, last);

        return pages;
    }

    /*
    |--------------------------------------------------------------------------
    | Middle
    |--------------------------------------------------------------------------
    */

    pages.push('ellipsis');
    pages.push(current - 1, current, current + 1);
    pages.push('ellipsis');
    pages.push(last);

    return pages;
});

/*
|--------------------------------------------------------------------------
| Page Change
|--------------------------------------------------------------------------
*/

function changePage(page: number) {
    if (!props.pagination || props.loading) {
        return;
    }

    if (
        page < 1 ||
        page > props.pagination.last_page ||
        page === props.pagination.current_page
    ) {
        return;
    }

    emit('update:page', page);
}

/*
|--------------------------------------------------------------------------
| Previous Page
|--------------------------------------------------------------------------
*/

function previousPage() {
    if (!props.pagination) {
        return;
    }

    changePage(props.pagination.current_page - 1);
}

/*
|--------------------------------------------------------------------------
| Next Page
|--------------------------------------------------------------------------
*/

function nextPage() {
    if (!props.pagination) {
        return;
    }

    changePage(props.pagination.current_page + 1);
}

/*
|--------------------------------------------------------------------------
| Per Page
|--------------------------------------------------------------------------
*/

function changePerPage(value: string) {
    emit('update:perPage', Number(value));
}
</script>

<template>
    <div class="overflow-hidden rounded-xl border bg-card shadow-sm">
        <!-- =========================================================
             TOOLBAR
        ========================================================== -->
        <div
            v-if="$slots.toolbar || showPageSize"
            class="flex flex-col gap-3 border-b px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
        >
            <!-- Custom toolbar -->
            <div class="flex min-w-0 flex-1 items-center gap-2">
                <slot name="toolbar" />
            </div>

            <!-- Page size -->
            <div
                v-if="showPageSize"
                class="flex shrink-0 items-center gap-2 text-sm text-muted-foreground"
            >
                <span>Show</span>

                <select
                    :value="pagination?.per_page"
                    aria-label="Rows per page"
                    :disabled="loading"
                    class="h-8 min-w-[70px] appearance-auto rounded-md border border-input bg-background px-2 text-sm font-medium text-foreground focus:ring-1 focus:ring-ring focus:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                    @change="
                        changePerPage(
                            ($event.target as HTMLSelectElement).value,
                        )
                    "
                >
                    <option
                        v-for="option in perPageOptions"
                        :key="option"
                        :value="option"
                        class="bg-background text-foreground"
                    >
                        {{ option }}
                    </option>
                </select>

                <span>entries</span>
            </div>
        </div>

        <!-- =========================================================
             PHONE ROWS: replace the table below 640px, so nothing has
             to be scrolled sideways. A page can draw its own.
        ========================================================== -->
        <div
            class="relative sm:hidden print:hidden"
            :aria-busy="loading"
        >
            <Transition v-bind="overlayFade">
                <div
                    v-if="loading"
                    class="absolute inset-0 z-10 flex items-center justify-center bg-background/60"
                    role="status"
                    aria-live="polite"
                >
                    <div
                        class="flex items-center gap-2 text-sm text-muted-foreground"
                    >
                        <div
                            class="h-4 w-4 animate-spin rounded-full border-2 border-muted-foreground/30 border-t-primary"
                        />
                        Loading...
                    </div>
                </div>
            </Transition>

            <ul v-if="data.length" class="divide-y">
                <li
                    v-for="(row, rowIndex) in data"
                    :key="keyFor(row, rowIndex)"
                    class="animate-appear px-4 py-3"
                    :class="rowClass?.(row, rowIndex)"
                >
                    <slot name="mobile-card" :row="row" :index="rowIndex">
                        <div class="min-w-0 text-base font-medium break-words">
                            <slot
                                :name="`cell-${titleColumn.key}`"
                                :row="row"
                                :value="row[titleColumn.key]"
                                :index="rowIndex"
                            >
                                {{ row[titleColumn.key] }}
                            </slot>
                        </div>
                        <dl class="mt-1.5 grid gap-1 text-sm">
                            <div
                                v-for="column in detailColumns"
                                :key="column.key"
                                class="flex items-start justify-between gap-4"
                            >
                                <dt class="shrink-0 text-muted-foreground">
                                    {{ column.label }}
                                </dt>
                                <dd class="min-w-0 text-right break-words">
                                    <slot
                                        :name="`cell-${column.key}`"
                                        :row="row"
                                        :value="row[column.key]"
                                        :index="rowIndex"
                                    >
                                        {{ row[column.key] }}
                                    </slot>
                                </dd>
                            </div>
                        </dl>
                        <div v-if="hasActions" class="mt-2 text-right">
                            <slot
                                name="cell-actions"
                                :row="row"
                                :value="undefined"
                                :index="rowIndex"
                            />
                        </div>
                    </slot>
                </li>
            </ul>

            <slot v-else-if="!loading" name="empty">
                <EmptyState inset :icon="Inbox" :title="emptyText" />
            </slot>

            <div v-else class="h-32" aria-hidden="true" />
        </div>

        <!-- =========================================================
             TABLE
        ========================================================== -->
        <div
            class="relative hidden overflow-x-auto sm:block print:block print:overflow-visible"
        >
            <!-- Loading overlay -->
            <Transition v-bind="overlayFade">
                <div
                    v-if="loading"
                    class="absolute inset-0 z-10 flex items-center justify-center bg-background/60 backdrop-blur-[1px]"
                    role="status"
                    aria-live="polite"
                >
                    <div
                        class="flex items-center gap-2 text-sm text-muted-foreground"
                    >
                        <div
                            class="h-4 w-4 animate-spin rounded-full border-2 border-muted-foreground/30 border-t-primary"
                        />
    
                        Loading...
                    </div>
                </div>
            </Transition>

            <table
                class="w-full text-sm"
                :class="tableClass"
                :aria-busy="loading"
            >
                <caption v-if="caption" class="sr-only">
                    {{
                        caption
                    }}
                </caption>

                <!-- Header -->
                <thead class="border-b bg-muted/60">
                    <tr>
                        <th
                            v-for="column in columns"
                            :key="column.key"
                            scope="col"
                            class="px-4 py-3 font-medium"
                            :class="[
                                headerAlign(column),
                                column.class,
                                column.headerClass,
                            ]"
                        >
                            <slot
                                :name="`header-${column.key}`"
                                :column="column"
                            >
                                {{ column.label }}
                            </slot>
                        </th>
                    </tr>
                </thead>

                <!-- Body -->
                <tbody class="divide-y">
                    <!-- Empty -->
                    <tr v-if="data.length === 0 && !loading">
                        <td :colspan="columns.length" class="p-0">
                            <slot name="empty">
                                <EmptyState
                                    inset
                                    :icon="Inbox"
                                    :title="emptyText"
                                />
                            </slot>
                        </td>
                    </tr>

                    <!-- First load: keep room for the loading overlay -->
                    <tr v-if="data.length === 0 && loading" aria-hidden="true">
                        <td :colspan="columns.length" class="h-32" />
                    </tr>

                    <!-- Rows -->
                    <tr
                        v-for="(row, rowIndex) in data"
                        :key="keyFor(row, rowIndex)"
                        class="animate-appear hover:bg-muted/20"
                        :class="rowClass?.(row, rowIndex)"
                    >
                        <td
                            v-for="column in columns"
                            :key="column.key"
                            class="px-4 py-3"
                            :class="[
                                column.align && alignClass[column.align],
                                column.class,
                            ]"
                        >
                            <slot
                                :name="`cell-${column.key}`"
                                :row="row"
                                :value="row[column.key]"
                                :index="rowIndex"
                            >
                                {{ row[column.key] }}
                            </slot>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- =========================================================
             PAGINATION
        ========================================================== -->
        <div
            v-if="showPagination && pagination && pagination.total > 0"
            class="flex flex-col gap-3 border-t px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
        >
            <!-- Results count -->
            <p class="text-sm text-muted-foreground">
                Showing

                <span class="font-medium text-foreground">
                    {{ showingFrom }}
                </span>

                to

                <span class="font-medium text-foreground">
                    {{ showingTo }}
                </span>

                of

                <span class="font-medium text-foreground">
                    {{ pagination.total }}
                </span>

                results
            </p>

            <!-- Pagination controls -->
            <div
                v-if="pagination.last_page > 1"
                class="flex items-center gap-1"
            >
                <!-- Previous -->
                <button
                    type="button"
                    class="inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2 text-sm transition-colors hover:bg-muted disabled:pointer-events-none disabled:opacity-50"
                    :disabled="loading || pagination.current_page === 1"
                    aria-label="Previous page"
                    @click="previousPage"
                >
                    <ChevronLeft class="h-4 w-4" />
                </button>

                <!-- Page numbers -->
                <template
                    v-for="(page, index) in pageNumbers"
                    :key="`${page}-${index}`"
                >
                    <!-- Ellipsis -->
                    <span
                        v-if="page === 'ellipsis'"
                        class="inline-flex h-8 min-w-8 items-center justify-center px-1 text-sm text-muted-foreground"
                    >
                        ...
                    </span>

                    <!-- Page -->
                    <button
                        v-else
                        type="button"
                        class="inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-3 text-sm transition-colors hover:bg-muted disabled:pointer-events-none disabled:opacity-50"
                        :class="{
                            'border-primary bg-primary text-primary-foreground hover:bg-primary':
                                page === pagination.current_page,
                        }"
                        :disabled="loading || page === pagination.current_page"
                        @click="changePage(page)"
                    >
                        {{ page }}
                    </button>
                </template>

                <!-- Next -->
                <button
                    type="button"
                    class="inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2 text-sm transition-colors hover:bg-muted disabled:pointer-events-none disabled:opacity-50"
                    :disabled="
                        loading ||
                        pagination.current_page === pagination.last_page
                    "
                    aria-label="Next page"
                    @click="nextPage"
                >
                    <ChevronRight class="h-4 w-4" />
                </button>
            </div>
        </div>

        <!-- =========================================================
             SINGLE PAGE
        ========================================================== -->
        <div
            v-else-if="pagination && pagination.total > 0"
            class="border-t px-4 py-3"
        >
            <p class="text-sm text-muted-foreground">
                Showing

                <span class="font-medium text-foreground">
                    {{ showingFrom }}
                </span>

                to

                <span class="font-medium text-foreground">
                    {{ showingTo }}
                </span>

                of

                <span class="font-medium text-foreground">
                    {{ pagination.total }}
                </span>

                results
            </p>
        </div>
    </div>
</template>
