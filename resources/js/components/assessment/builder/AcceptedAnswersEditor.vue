<script setup lang="ts">
import { Plus, X } from 'lucide-vue-next';
import { nextTick, ref } from 'vue';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/**
 * Editable list of accepted answers. Matching ignores case and extra
 * spaces but keeps accents, so "Manila" and "  manila " are the same
 * answer while "Señor" and "Senor" are not.
 */
const answers = defineModel<string[]>({ required: true });

const props = defineProps<{
    label: string;
    idPrefix: string;
    invalid?: boolean;
    max?: number;
}>();

const inputs = ref<InstanceType<typeof Input>[]>([]);

async function add() {
    answers.value.push('');
    await nextTick();
    const last = inputs.value[inputs.value.length - 1] as unknown as
        | { $el?: HTMLInputElement }
        | undefined;
    last?.$el?.focus?.();
}

function remove(index: number) {
    answers.value.splice(index, 1);
}
</script>

<template>
    <div class="space-y-2">
        <div
            v-for="(_, index) in answers"
            :key="index"
            class="flex items-center gap-2"
        >
            <Input
                :id="`${props.idPrefix}-${index}`"
                ref="inputs"
                v-model="answers[index]"
                maxlength="255"
                :placeholder="index === 0 ? 'Accepted answer' : 'Also accept'"
                :aria-label="`${props.label}, accepted answer ${index + 1}`"
                :aria-invalid="props.invalid && answers[index].trim() === ''"
                class="min-w-0 flex-1"
            />
            <Button
                v-if="answers.length > 1"
                type="button"
                variant="ghost"
                size="icon"
                class="size-8 shrink-0 text-muted-foreground"
                :aria-label="`Remove accepted answer ${index + 1}`"
                @click="remove(index)"
            >
                <X class="size-4" />
            </Button>
        </div>
        <Button
            v-if="answers.length < (props.max ?? 20)"
            type="button"
            variant="ghost"
            size="sm"
            class="h-8 px-2 text-xs"
            @click="add"
        >
            <Plus class="mr-1 size-3.5" />
            Add another accepted answer
        </Button>
    </div>
</template>
