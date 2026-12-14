<script setup lang="ts">
import axios from 'axios';
import { Copy } from 'lucide-vue-next';
import { ref } from 'vue';
import SectionPicker from '@/components/sections/SectionPicker.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { showApiError, showApiToast } from '@/lib/flashToast';

type Result = {
    section: string;
    added: string[];
    existing: string[];
    over_limit: string[];
};

const props = defineProps<{ sectionId: string; disabled?: boolean }>();

const open = ref(false);
const selected = ref<string[]>([]);
const results = ref<Result[] | null>(null);
const copying = ref(false);

function onOpenChange(value: boolean): void {
    open.value = value;
    selected.value = [];
    results.value = null;
}

async function copy(): Promise<void> {
    copying.value = true;

    try {
        const response = await axios.post(
            `/sections/${props.sectionId}/components/copy`,
            { section_ids: selected.value },
        );

        showApiToast(response);
        results.value = response.data.data;
    } catch (error) {
        showApiError(error);
    } finally {
        copying.value = false;
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogTrigger as-child>
            <Button variant="outline" size="sm" :disabled="disabled">
                <Copy aria-hidden="true" />
                Copy setup to sections
            </Button>
        </DialogTrigger>

        <DialogContent class="max-h-[85vh] overflow-y-auto sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>Copy grading setup</DialogTitle>
                <DialogDescription>
                    Adds the components a section is missing. Existing
                    components and scores are not changed.
                </DialogDescription>
            </DialogHeader>

            <ul v-if="results" class="space-y-3 text-sm" role="status">
                <li v-for="result in results" :key="result.section">
                    <p class="font-medium">{{ result.section }}</p>
                    <p v-if="result.added.length">
                        Added: {{ result.added.join(', ') }}
                    </p>
                    <p
                        v-if="result.existing.length"
                        class="text-muted-foreground"
                    >
                        Already there: {{ result.existing.join(', ') }}
                    </p>
                    <p v-if="result.over_limit.length" class="text-destructive">
                        Not added, weight would pass 100%:
                        {{ result.over_limit.join(', ') }}
                    </p>
                </li>
            </ul>

            <SectionPicker v-else v-model="selected" :section-id="sectionId" />

            <DialogFooter>
                <Button v-if="results" @click="onOpenChange(false)">
                    Done
                </Button>
                <Button
                    v-else
                    :disabled="copying || selected.length === 0"
                    @click="copy"
                >
                    <Spinner v-if="copying" aria-hidden="true" />
                    Copy to {{ selected.length }}
                    {{ selected.length === 1 ? 'section' : 'sections' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
