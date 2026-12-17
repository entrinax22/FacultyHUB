<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { BadgeCheck, MailCheck, ShieldCheck } from 'lucide-vue-next';
import { computed, onUnmounted, ref } from 'vue';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TwoFactorRecoveryCodes from '@/components/TwoFactorRecoveryCodes.vue';
import TwoFactorSetupModal from '@/components/TwoFactorSetupModal.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { focusFirstError } from '@/lib/focusFirstError';
import { edit } from '@/routes/security';
import { disable, enable } from '@/routes/two-factor';

type PasswordChangeStep = 'idle' | 'code_sent' | 'verified';

type Props = {
    passwordHint: string;
    canManageTwoFactor?: boolean;
    requiresPasswordCode?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
    passwordChange?: {
        status: PasswordChangeStep;
        resend_available_in: number;
    };
};

const props = withDefaults(defineProps<Props>(), {
    canManageTwoFactor: false,
    requiresPasswordCode: true,
    requiresConfirmation: false,
    twoFactorEnabled: false,
    passwordChange: () => ({ status: 'idle', resend_available_in: 0 }),
});

const jsonHeaders = { headers: { Accept: 'application/json' } };

const page = usePage();
const email = computed(() => page.props.auth.user.email);

// Without the email code there is only the last step.
const step = ref<PasswordChangeStep>(
    props.requiresPasswordCode ? props.passwordChange.status : 'verified',
);
const code = ref('');
const codeError = ref<string>();
const authorizationError = ref<string>();
const sending = ref(false);
const verifying = ref(false);
const resendIn = ref(0);
let cooldownTimer: number | undefined;

const steps: { key: PasswordChangeStep; label: string }[] = [
    { key: 'idle', label: 'Send code' },
    { key: 'code_sent', label: 'Verify code' },
    { key: 'verified', label: 'New password' },
];
const currentStepIndex = computed(() =>
    steps.findIndex((item) => item.key === step.value),
);

function startCooldown(seconds: number): void {
    window.clearInterval(cooldownTimer);
    resendIn.value = Math.max(0, Math.ceil(seconds));

    if (resendIn.value === 0) {
        return;
    }

    cooldownTimer = window.setInterval(() => {
        resendIn.value = Math.max(0, resendIn.value - 1);

        if (resendIn.value === 0) {
            window.clearInterval(cooldownTimer);
        }
    }, 1000);
}

startCooldown(props.passwordChange.resend_available_in);

function firstFieldError(error: unknown, field: string): string | undefined {
    if (!axios.isAxiosError(error) || error.response?.status !== 422) {
        return undefined;
    }

    const messages = error.response.data?.errors?.[field];

    return Array.isArray(messages) ? messages[0] : undefined;
}

async function sendCode(): Promise<void> {
    if (sending.value || resendIn.value > 0) {
        return;
    }

    sending.value = true;
    codeError.value = undefined;
    authorizationError.value = undefined;

    try {
        const response = await axios.post(
            SecurityController.sendPasswordOtp.url(),
            {},
            jsonHeaders,
        );

        showApiToast(response);
        code.value = '';
        step.value = 'code_sent';
        startCooldown(response.data?.data?.resend_available_in ?? 60);
    } catch (error) {
        showApiError(error);
    } finally {
        sending.value = false;
    }
}

async function verifyCode(): Promise<void> {
    if (verifying.value || code.value.length !== 6) {
        return;
    }

    verifying.value = true;
    codeError.value = undefined;

    try {
        const response = await axios.post(
            SecurityController.verifyPasswordOtp.url(),
            { code: code.value },
            jsonHeaders,
        );

        showApiToast(response);
        step.value = 'verified';
    } catch (error) {
        const message = firstFieldError(error, 'code');

        if (message) {
            codeError.value = message;
        } else {
            showApiError(error);
        }
    } finally {
        code.value = '';
        verifying.value = false;
    }
}

function resetPasswordChange(): void {
    step.value = props.requiresPasswordCode ? 'idle' : 'verified';
    code.value = '';
    codeError.value = undefined;
}

function onPasswordError(errors: Record<string, string>): void {
    if (errors.otp) {
        authorizationError.value = errors.otp;
        resetPasswordChange();

        return;
    }

    focusFirstError(errors);
}

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Security settings',
                href: edit(),
            },
        ],
    },
});

const { hasSetupData, clearTwoFactorAuthData } = useTwoFactorAuth();
const showSetupModal = ref<boolean>(false);

onUnmounted(() => {
    clearTwoFactorAuthData();
    window.clearInterval(cooldownTimer);
});
</script>

<template>
    <Head title="Security settings" />

    <h1 class="sr-only">Security settings</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Update password"
            :description="
                requiresPasswordCode
                    ? 'Confirm it\'s you with a code sent to your email, then choose a long, random password.'
                    : 'Enter your current password, then choose a long, random password.'
            "
        />

        <div v-if="requiresPasswordCode" class="grid gap-2">
            <Label for="password_change_email">Registered email address</Label>
            <Input
                id="password_change_email"
                type="email"
                :model-value="email"
                readonly
                disabled
                aria-describedby="password_change_email_hint"
            />
            <p
                id="password_change_email_hint"
                class="text-xs text-muted-foreground"
            >
                Verification codes are sent only to this address.
            </p>
        </div>

        <ol
            v-if="requiresPasswordCode"
            class="flex flex-wrap gap-x-5 gap-y-2 text-xs"
            aria-label="Password change progress"
        >
            <li
                v-for="(item, index) in steps"
                :key="item.key"
                class="flex items-center gap-2"
                :class="
                    index <= currentStepIndex
                        ? 'font-medium text-foreground'
                        : 'text-muted-foreground'
                "
                :aria-current="index === currentStepIndex ? 'step' : undefined"
            >
                <span
                    class="flex size-5 items-center justify-center rounded-full border text-[0.7rem]"
                    :class="
                        index <= currentStepIndex
                            ? 'border-primary bg-primary text-primary-foreground'
                            : 'border-border'
                    "
                    aria-hidden="true"
                    >{{ index + 1 }}</span
                >
                {{ item.label }}
            </li>
        </ol>

        <!-- Step 1: request a code -->
        <div v-if="step === 'idle'" class="space-y-4">
            <p
                v-if="authorizationError"
                class="text-sm text-destructive"
                role="alert"
            >
                {{ authorizationError }}
            </p>
            <p class="text-sm text-muted-foreground">
                We'll email a 6-digit verification code to your registered
                address. The code expires in 10 minutes.
            </p>
            <Button
                type="button"
                :disabled="sending || resendIn > 0"
                :aria-busy="sending"
                data-test="send-password-otp-button"
                @click="sendCode"
            >
                <Spinner v-if="sending" aria-hidden="true" />
                <MailCheck v-else aria-hidden="true" />
                {{
                    sending
                        ? 'Sending code...'
                        : resendIn > 0
                          ? `Send code again in ${resendIn}s`
                          : 'Send verification code'
                }}
            </Button>
        </div>

        <!-- Step 2: verify the code -->
        <form
            v-else-if="step === 'code_sent'"
            class="space-y-4"
            @submit.prevent="verifyCode"
        >
            <div class="grid gap-2">
                <Label for="password_otp">Verification code</Label>
                <p
                    id="password_otp_hint"
                    class="text-sm break-words text-muted-foreground"
                >
                    Enter the 6-digit code sent to {{ email }}.
                </p>
                <InputOTP
                    id="password_otp"
                    v-model="code"
                    :maxlength="6"
                    :disabled="verifying"
                    aria-describedby="password_otp_hint"
                    autocomplete="one-time-code"
                    inputmode="numeric"
                    @complete="verifyCode"
                >
                    <InputOTPGroup>
                        <InputOTPSlot
                            v-for="index in 6"
                            :key="index"
                            :index="index - 1"
                        />
                    </InputOTPGroup>
                </InputOTP>
                <InputError :message="codeError" />
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <Button
                    type="submit"
                    :disabled="verifying || code.length !== 6"
                    :aria-busy="verifying"
                    data-test="verify-password-otp-button"
                >
                    <Spinner v-if="verifying" aria-hidden="true" />
                    {{ verifying ? 'Verifying...' : 'Verify code' }}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    :disabled="sending || verifying || resendIn > 0"
                    @click="sendCode"
                >
                    {{
                        resendIn > 0
                            ? `Resend code in ${resendIn}s`
                            : sending
                              ? 'Sending...'
                              : 'Resend code'
                    }}
                </Button>
            </div>
        </form>

        <!-- Step 3: choose the new password -->
        <Form
            v-else
            v-bind="SecurityController.update.form()"
            :options="{
                preserveScroll: true,
            }"
            reset-on-success
            :reset-on-error="[
                'password',
                'password_confirmation',
                'current_password',
            ]"
            class="space-y-6"
            v-slot="{ errors, processing }"
            @success="resetPasswordChange"
            @error="onPasswordError"
        >
            <p
                v-if="requiresPasswordCode"
                class="flex items-center gap-2 text-sm font-medium text-success"
                role="status"
            >
                <BadgeCheck class="size-4 shrink-0" aria-hidden="true" />
                Email verified. Confirm your current password and choose a new
                one.
            </p>

            <div class="grid gap-2">
                <Label for="current_password">Current password</Label>
                <PasswordInput
                    id="current_password"
                    name="current_password"
                    class="mt-1 block w-full"
                    autocomplete="current-password"
                    placeholder="Current password"
                    required
                    :aria-invalid="errors.current_password ? true : undefined"
                    :aria-describedby="errors.current_password ? 'current_password-error' : undefined"
                />
                <InputError
                    id="current_password-error"
                    :message="errors.current_password"
                />
            </div>

            <div class="grid gap-2">
                <Label for="password">New password</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    placeholder="New password"
                    :aria-invalid="errors.password ? true : undefined"
                    :aria-describedby="
                        errors.password
                            ? 'password-hint password-error'
                            : 'password-hint'
                    "
                />
                <p id="password-hint" class="text-sm text-muted-foreground">
                    {{ passwordHint }}
                </p>
                <InputError
                    id="password-error"
                    :message="errors.password"
                />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">Confirm password</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    placeholder="Confirm password"
                    :aria-invalid="errors.password_confirmation ? true : undefined"
                    :aria-describedby="errors.password_confirmation ? 'password_confirmation-error' : undefined"
                />
                <InputError
                    id="password_confirmation-error"
                    :message="errors.password_confirmation"
                />
            </div>

            <InputError :message="errors.otp" />

            <div class="flex flex-wrap items-center gap-3">
                <Button
                    :disabled="processing"
                    :aria-busy="processing"
                    data-test="update-password-button"
                >
                    <Spinner v-if="processing" aria-hidden="true" />
                    {{ processing ? 'Saving...' : 'Save password' }}
                </Button>
                <Button
                    v-if="requiresPasswordCode"
                    type="button"
                    variant="ghost"
                    :disabled="processing"
                    @click="resetPasswordChange"
                >
                    Cancel
                </Button>
            </div>
        </Form>
    </div>

    <div v-if="canManageTwoFactor" class="space-y-6">
        <Heading
            variant="small"
            title="Two-factor authentication"
            description="Manage your two-factor authentication settings"
        />

        <div
            v-if="!twoFactorEnabled"
            class="flex flex-col items-start justify-start space-y-4"
        >
            <p class="text-sm text-muted-foreground">
                When you enable two-factor authentication, you will be prompted
                for a secure pin during login. This pin can be retrieved from a
                TOTP-supported application on your phone.
            </p>

            <div>
                <Button v-if="hasSetupData" @click="showSetupModal = true">
                    <ShieldCheck />Continue setup
                </Button>
                <Form
                    v-else
                    v-bind="enable.form()"
                    @success="showSetupModal = true"
                    #default="{ processing }"
                >
                    <Button type="submit" :disabled="processing">
                        Enable 2FA
                    </Button>
                </Form>
            </div>
        </div>

        <div v-else class="flex flex-col items-start justify-start space-y-4">
            <p class="text-sm text-muted-foreground">
                You will be prompted for a secure, random pin during login,
                which you can retrieve from the TOTP-supported application on
                your phone.
            </p>

            <div class="relative inline">
                <Form v-bind="disable.form()" #default="{ processing }">
                    <Button
                        variant="destructive"
                        type="submit"
                        :disabled="processing"
                    >
                        Disable 2FA
                    </Button>
                </Form>
            </div>

            <TwoFactorRecoveryCodes />
        </div>

        <TwoFactorSetupModal
            v-model:isOpen="showSetupModal"
            :requiresConfirmation="requiresConfirmation"
            :twoFactorEnabled="twoFactorEnabled"
        />
    </div>
</template>
