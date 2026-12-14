<script setup lang="ts">
import axios from 'axios';
import { onMounted, ref } from 'vue';
import { Checkbox } from '@/components/ui/checkbox';
import { showApiError } from '@/lib/flashToast';

type Target = {
    id: string;
    name: string;
    subject: string | null;
    semester: string | null;
    same_subject: boolean;
};

const props = defineProps<{ sectionId: string }>();
const selected = defineModel<string[]>({ required: true });

const targets = ref<Target[]>([]);
const loading = ref(true);

onMounted(async () => {
    try {
        const response = await axios.get(
            `/sections/${props.sectionId}/copy-targets`,
        );

        targets.value = response.data.data;
    } catch (error) {
        showApiError(error);
    } finally {
        loading.value = false;
    }
});

function toggle(id: string, checked: boolean | 'indeterminate'): void {
    selected.value =
        checked === true
            ? [...selected.value, id]
            : selected.value.filter((value) => value !== id);
}
</script>

<template>
    <p v-if="loading" class="text-sm text-muted-foreground">
        Loading sections...
    </p>
    <p v-else-if="!targets.length" class="text-sm text-muted-foreground">
        You have no other sections to copy to.
    </p>
    <fieldset v-else class="max-h-64 space-y-1 overflow-y-auto">
        <legend class="sr-only">Sections to copy to</legend>
        <label
            v-for="target in targets"
            :key="target.id"
            class="flex cursor-pointer items-start gap-3 rounded-md p-2 hover:bg-muted/50"
        >
            <Checkbox
                :model-value="selected.includes(target.id)"
                class="mt-0.5"
                @update:model-value="toggle(target.id, $event)"
            />
            <span class="min-w-0 text-sm">
                <span class="block font-medium">
                    {{ target.subject }} · {{ target.name }}
                </span>
                <span class="block text-xs text-muted-foreground">
                    {{ target.semester }}
                    <template v-if="target.same_subject">
                        · Same subject
                    </template>
                </span>
            </span>
        </label>
    </fieldset>
</template>
