<script setup lang="ts">
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, X } from 'lucide-vue-next';
import { ref, watch } from 'vue';

/** Shows the success / error message of the last action (and "general" validation errors). */
const page = usePage<SharedData>();
const hidden = ref(false);

watch(
    () => [page.props.flash?.success, page.props.flash?.error, page.props.errors?.general],
    () => (hidden.value = false),
);
</script>

<template>
    <div v-if="!hidden" class="space-y-2">
        <div
            v-if="page.props.errors?.general || page.props.flash?.error"
            class="flex items-start gap-2 rounded-md border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200"
        >
            <CircleAlert class="mt-0.5 size-4 shrink-0" />
            <span class="flex-1">{{ page.props.errors?.general || page.props.flash?.error }}</span>
            <button type="button" class="opacity-60 hover:opacity-100" @click="hidden = true"><X class="size-4" /></button>
        </div>
        <div
            v-else-if="page.props.flash?.success"
            class="flex items-start gap-2 rounded-md border border-green-300 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-200"
        >
            <CircleCheck class="mt-0.5 size-4 shrink-0" />
            <span class="flex-1">{{ page.props.flash.success }}</span>
            <button type="button" class="opacity-60 hover:opacity-100" @click="hidden = true"><X class="size-4" /></button>
        </div>
    </div>
</template>
