<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ChevronDown,
    LayoutDashboard,
    LayoutGrid,
    LogIn,
    LogOut,
    Menu,
    Rocket,
    UserPlus,
    X,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import BrandLogo from '@/components/BrandLogo.vue';
import FloatingBar from '@/components/FloatingBar.vue';
import FloatingBarNav from '@/components/FloatingBarNav.vue';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useActiveSection } from '@/composables/useActiveSection';
import { getInitials } from '@/composables/useInitials';
import { login, register } from '@/routes';
import type { User as AuthUser } from '@/types';

const props = defineProps<{
    user: AuthUser | null;
    canRegister: boolean;
    dashboardUrl: string;
    dashboardLabel: string;
}>();

const emit = defineEmits<{
    logout: [];
}>();

const activeSection = useActiveSection(['features', 'how-to-start']);
const links = computed(() => [
    {
        href: '#features',
        title: 'Features',
        icon: LayoutGrid,
        active: activeSection.value === 'features',
    },
    {
        href: '#how-to-start',
        title: 'How to start',
        icon: Rocket,
        active: activeSection.value === 'how-to-start',
    },
]);

const open = ref(false);

function onKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        open.value = false;
    }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <FloatingBar class="fixed inset-x-0 animate-drop">
        <Link
            href="/"
            aria-label="FacultyHUB home"
            class="h-9 w-32 shrink-0 rounded-full outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
        >
            <BrandLogo
                variant="dark"
                class-name="h-full w-full [&_img]:object-left"
            />
        </Link>

        <FloatingBarNav label="Page sections" :items="links" />

        <div class="flex items-center gap-1 justify-self-end">
            <template v-if="props.user">
                <Button
                    variant="ghost"
                    size="lg"
                    class="hidden rounded-full sm:inline-flex"
                    as-child
                >
                    <Link :href="props.dashboardUrl">
                        <LayoutDashboard aria-hidden="true" />
                        {{ props.dashboardLabel }}
                    </Link>
                </Button>
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <Button
                            variant="ghost"
                            size="lg"
                            class="rounded-full px-1.5!"
                            aria-label="Open account menu"
                        >
                            <Avatar>
                                <AvatarFallback
                                    class="bg-primary text-xs font-semibold text-primary-foreground"
                                >
                                    {{ getInitials(props.user.name) }}
                                </AvatarFallback>
                            </Avatar>
                            <ChevronDown aria-hidden="true" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="w-60">
                        <DropdownMenuLabel class="grid gap-1 font-normal">
                            <span class="truncate text-sm font-semibold">{{
                                props.user.name
                            }}</span>
                            <span
                                class="truncate text-xs text-muted-foreground"
                                >{{ props.user.email }}</span
                            >
                            <Badge
                                variant="secondary"
                                class="mt-1 capitalize"
                                >{{ props.user.role }}</Badge
                            >
                        </DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuGroup>
                            <DropdownMenuItem as-child>
                                <Link
                                    :href="props.dashboardUrl"
                                    class="cursor-pointer"
                                >
                                    <LayoutDashboard aria-hidden="true" />
                                    {{ props.dashboardLabel }}
                                </Link>
                            </DropdownMenuItem>
                        </DropdownMenuGroup>
                        <DropdownMenuSeparator />
                        <DropdownMenuGroup>
                            <DropdownMenuItem
                                variant="destructive"
                                class="cursor-pointer"
                                @click="emit('logout')"
                            >
                                <LogOut aria-hidden="true" /> Log out
                            </DropdownMenuItem>
                        </DropdownMenuGroup>
                    </DropdownMenuContent>
                </DropdownMenu>
            </template>
            <template v-else>
                <Button
                    variant="ghost"
                    size="lg"
                    class="rounded-full"
                    as-child
                >
                    <Link :href="login()">
                        <LogIn aria-hidden="true" /> Log in
                    </Link>
                </Button>
                <Button
                    v-if="props.canRegister"
                    size="lg"
                    class="hidden rounded-full sm:inline-flex"
                    as-child
                >
                    <Link :href="register()">
                        <UserPlus aria-hidden="true" /> Student sign-up
                    </Link>
                </Button>
            </template>

            <Button
                type="button"
                variant="secondary"
                size="icon-lg"
                class="rounded-full md:hidden"
                :aria-expanded="open"
                aria-controls="island-menu"
                :aria-label="open ? 'Close menu' : 'Open menu'"
                @click="open = !open"
            >
                <X v-if="open" aria-hidden="true" />
                <Menu v-else aria-hidden="true" />
            </Button>
        </div>

        <!-- Phones: the bar grows downward to show its links -->
        <template #below>
            <div
                id="island-menu"
                class="island-panel md:hidden"
                :data-open="open"
            >
                <nav aria-label="Menu" class="min-h-0 overflow-hidden">
                    <div class="grid gap-1 px-2 pt-1 pb-3">
                        <Button
                            v-for="link in links"
                            :key="link.href"
                            variant="ghost"
                            class="h-12 justify-start gap-3 rounded-full"
                            as-child
                        >
                            <a :href="link.href" @click="open = false">
                                <component
                                    :is="link.icon"
                                    aria-hidden="true"
                                />
                                {{ link.title }}
                            </a>
                        </Button>
                        <Button
                            v-if="props.user"
                            variant="ghost"
                            class="h-12 justify-start gap-3 rounded-full"
                            as-child
                        >
                            <Link :href="props.dashboardUrl">
                                <LayoutDashboard aria-hidden="true" />
                                {{ props.dashboardLabel }}
                            </Link>
                        </Button>
                        <Button
                            v-else-if="props.canRegister"
                            class="mt-1 h-12 rounded-full"
                            as-child
                        >
                            <Link :href="register()">
                                <UserPlus aria-hidden="true" /> Student sign-up
                            </Link>
                        </Button>
                    </div>
                </nav>
            </div>
        </template>
    </FloatingBar>
</template>
