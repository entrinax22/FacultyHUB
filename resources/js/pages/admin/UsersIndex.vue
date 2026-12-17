<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import axios from 'axios';

import {
    AlertCircle,
    BookOpen,
    CheckCircle,
    GraduationCap,
    Search,
    Shield,
    UserPlus,
    Users,
} from 'lucide-vue-next';
import { ref, onMounted } from 'vue';

import CreateTeacherDialog from '@/components/admin/CreateTeacherDialog.vue';
import BaseTable from '@/components/BaseTable.vue';

import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    showApiToast,
    showApiError,
} from '@/lib/flashToast';

type User = {
    id: string;
    name: string;
    email: string;
    role: string;
    created_at: string;
    email_verified_at: string | null;
};

type Pagination = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    has_more_pages: boolean;
    next_page_url: string | null;
    previous_page_url: string | null;
    first_page_url: string;
    last_page_url: string;
};

type UsersResponse = {
    success: boolean;
    message: string;
    data: User[];
    pagination: Pagination;
    filters: {
        role: string | null;
        search: string | null;
    };
};

const columns = [
    {
        key: 'user',
        label: 'User',
    },
    {
        key: 'role',
        label: 'Role',
    },
    {
        key: 'created_at',
        label: 'Joined',
        class: 'hidden sm:table-cell',
    },
    {
        key: 'email_verified_at',
        label: 'Verified',
        class: 'hidden sm:table-cell',
    },
    {
        key: 'actions',
        label: 'Actions',
        class: 'text-right',
        headerClass: 'text-right',
    },
];

const users = ref<User[]>([]);
const pagination = ref<Pagination | null>(null);

const search = ref('');
const roleFilter = ref('all');

const loading = ref(false);
const error = ref<string | null>(null);

const creatingTeacher = ref(false);
const editingId = ref<string | null>(null);
const profileEditingId = ref<string | null>(null);

const roleForm = useForm({
    role: '',
});

const profileForm = useForm({
    name: '',
    email: '',
});

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Admin panel', href: '/admin' },
            { title: 'Users', href: '/admin/users' },
        ],
    },
});

/**
 * Load users from API
 */
async function loadUsers(page = 1, perPage?: number) {
    loading.value = true;
    error.value = null;

    try {
        const response = await axios.get<UsersResponse>(
            '/admin/users/data',
            {
                params: {
                    page,
                    per_page: perPage ?? pagination.value?.per_page ?? 20,
                    search: search.value || undefined,
                    role:
                        roleFilter.value === 'all'
                            ? undefined
                            : roleFilter.value,
                },
            },
        );

        if (response.data.success) {
            users.value = response.data.data;
            pagination.value = response.data.pagination;
        } else {
            error.value =
                response.data.message || 'Failed to load users.';
        }
    } catch (err: any) {
        console.error(err);

        error.value =
            err.response?.data?.message ||
            'Failed to load users. Please try again.';
    } finally {
        loading.value = false;
    }
}

/**
 * Apply search and role filters
 */
function applyFilters() {
    loadUsers(1);
}

/**
 * Change page
 */
function changePage(page: number) {
    if (!pagination.value) {
        return;
    }

    if (
        page < 1 ||
        page > pagination.value.last_page ||
        page === pagination.value.current_page
    ) {
        return;
    }

    loadUsers(page);
}

/**
 * Change number of records per page
 */
function changePerPage(perPage: number) {
    loadUsers(1, perPage);
}

/**
 * Role icon
 */
function roleIcon(role: string) {
    return (
        {
            admin: Shield,
            faculty: BookOpen,
            student: GraduationCap,
        }[role] ?? Users
    );
}

/**
 * Role badge
 */
function roleBadgeVariant(
    role: string,
): 'default' | 'secondary' | 'outline' {
    return (
        ({
            admin: 'default',
            faculty: 'secondary',
            student: 'outline',
        }[role] as 'default' | 'secondary' | 'outline') ?? 'outline'
    );
}

/**
 * Open role editor
 */
function openEdit(user: User) {
    editingId.value = user.id;
    roleForm.role = user.role;
}

function openProfileEdit(user: User) {
    profileEditingId.value = user.id;
    profileForm.name = user.name;
    profileForm.email = user.email;
    profileForm.clearErrors();
}

async function saveProfile(userId: string) {
    try {
        const response = await axios.put(`/admin/users/${userId}`, {
            name: profileForm.name,
            email: profileForm.email,
        });

        showApiToast(response);
        profileEditingId.value = null;
        await loadUsers(pagination.value?.current_page ?? 1);
    } catch (err: any) {
        showApiError(err);
    }
}

/**
 * Save role
 */
async function saveRole(userId: string) {
    try {
        const response = await axios.put(
            `/admin/users/${userId}/role`,
            {
                role: roleForm.role,
            },
        );

        showApiToast(response);

        editingId.value = null;

        await loadUsers(
            pagination.value?.current_page ?? 1
        );

    } catch (err: any) {
        console.error('UPDATE ROLE ERROR:', err);

        showApiError(err);
    }
}

/**
 * Initial load
 */
onMounted(() => {
    loadUsers();
});
</script>

<template>
    <Head title="User management" />

    <div class="flex h-full flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">

        <PageHeader
            title="User management"
            :description="`${pagination?.total ?? 0} total users`"
            :icon="Users"
        >
            <template #actions>
                <Button class="h-11 sm:h-9" @click="creatingTeacher = true">
                    <UserPlus class="size-4" />
                    Create teacher
                </Button>
            </template>
        </PageHeader>

        <CreateTeacherDialog
            v-model:open="creatingTeacher"
            @created="loadUsers(1)"
        />

        <!-- Error -->
        <Alert v-if="error" variant="destructive">
            <AlertCircle />
            <AlertDescription>{{ error }}</AlertDescription>
        </Alert>

        <!-- Table -->
        <BaseTable
            :columns="columns"
            :data="users"
            :pagination="pagination ?? undefined"
            empty-text="No users found."
            :per-page-options="[10, 20, 25, 50, 100]"
            :loading="loading"
            @update:page="changePage"
            @update:per-page="changePerPage"
        >
            <!-- Toolbar -->
            <template #toolbar>
                <div class="flex w-full flex-wrap gap-3">

                    <!-- Search -->
                    <div class="relative min-w-48 flex-1">
                        <Search
                            class="absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground"
                        />

                        <Input
                            v-model="search"
                            placeholder="Search name or email…"
                            aria-label="Search users"
                            class="pl-9"
                            @keydown.enter="applyFilters"
                        />
                    </div>

                    <!-- Role -->
                    <Select
                        v-model="roleFilter"
                        @update:model-value="applyFilters"
                    >
                        <SelectTrigger class="w-40" aria-label="Filter by role">
                            <SelectValue placeholder="All roles" />
                        </SelectTrigger>

                        <SelectContent>
                            <SelectItem value="all">
                                All roles
                            </SelectItem>

                            <SelectItem value="admin">
                                Admin
                            </SelectItem>

                            <SelectItem value="faculty">
                                Faculty
                            </SelectItem>

                            <SelectItem value="student">
                                Student
                            </SelectItem>
                        </SelectContent>
                    </Select>

                    <!-- Search button -->
                    <Button
                        variant="outline"
                        :disabled="loading"
                        @click="applyFilters"
                    >
                        Search
                    </Button>
                </div>
            </template>

            <!-- User -->
            <template #cell-user="{ row }">
                <div v-if="profileEditingId === row.id" class="space-y-2">
                    <Input v-model="profileForm.name" class="h-8" aria-label="Name" />
                    <Input v-model="profileForm.email" type="email" class="h-8" aria-label="Email" />
                </div>
                <template v-else>
                    <p class="font-medium">{{ row.name }}</p>
                    <p class="text-xs text-muted-foreground">{{ row.email }}</p>
                </template>
            </template>

            <!-- Role -->
            <template #cell-role="{ row }">
                <div
                    v-if="editingId === row.id"
                    class="flex items-center gap-2"
                >
                    <Select v-model="roleForm.role">
                        <SelectTrigger class="h-8 w-32 text-xs">
                            <SelectValue />
                        </SelectTrigger>

                        <SelectContent>
                            <SelectItem value="admin">
                                Admin
                            </SelectItem>

                            <SelectItem value="faculty">
                                Faculty
                            </SelectItem>

                            <SelectItem value="student">
                                Student
                            </SelectItem>
                        </SelectContent>
                    </Select>

                    <Button
                        size="sm"
                        class="h-7 px-2 text-xs"
                        :disabled="roleForm.processing"
                        aria-label="Save role"
                        @click="saveRole(row.id)"
                    >
                        <CheckCircle class="h-3.5 w-3.5" />
                    </Button>

                    <Button
                        size="sm"
                        variant="ghost"
                        class="h-7 px-2 text-xs"
                        aria-label="Cancel role change"
                        @click="editingId = null"
                    >
                        ✕
                    </Button>
                </div>

                <Badge
                    v-else
                    :variant="roleBadgeVariant(row.role)"
                    class="text-xs capitalize"
                >
                    <component
                        :is="roleIcon(row.role)"
                        class="mr-1 h-3 w-3"
                    />

                    {{ row.role }}
                </Badge>
            </template>

            <!-- Joined -->
            <template #cell-created_at="{ row }">
                <span class="text-muted-foreground">
                    {{ row.created_at }}
                </span>
            </template>

            <!-- Verified -->
            <template #cell-email_verified_at="{ row }">
                <span v-if="row.email_verified_at" class="text-xs text-success">
                    Verified
                </span>

                <span
                    v-else
                    class="text-xs text-warning"
                >
                    Unverified
                </span>
            </template>

            <!-- Actions -->
            <template #cell-actions="{ row }">
                <template v-if="profileEditingId === row.id">
                    <Button size="sm" class="h-7 text-xs" :disabled="profileForm.processing" aria-label="Save profile" @click="saveProfile(row.id)">
                        <CheckCircle class="h-3.5 w-3.5" />
                    </Button>
                    <Button size="sm" variant="ghost" class="h-7 text-xs" @click="profileEditingId = null">Cancel</Button>
                </template>
                <Button v-else size="sm" variant="ghost" class="h-7 text-xs" @click="openProfileEdit(row)">
                    Edit
                </Button>
                <Button
                    size="sm"
                    variant="ghost"
                    class="h-7 text-xs"
                    @click="openEdit(row)"
                >
                    Change role
                </Button>
            </template>
        </BaseTable>
    </div>
</template>
