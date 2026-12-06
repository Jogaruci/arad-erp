<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { FileText, Paperclip, Trash2 } from 'lucide-vue-next';
import { ref } from 'vue';

const props = defineProps<{
    title: string;
    files: { uuid: string; name: string; mime: string; size: number }[];
    uploadUrl?: string | null;
    removeUrl?: ((uuid: string) => string) | null;
    fileUrl?: ((uuid: string) => string) | null;
}>();

const uploading = ref(false);
const error = ref<string | null>(null);
function upload(url: string, e: Event) {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    uploading.value = true;
    error.value = null;
    router.post(url, { file }, {
        forceFormData: true,
        preserveScroll: true,
        onError: (errs) => (error.value = Object.values(errs)[0] ?? 'Upload failed'),
        onFinish: () => {
            uploading.value = false;
            input.value = '';
        },
    });
}
function remove(url: string, name: string) {
    if (confirm(`Remove ${name}?`)) router.delete(url, { preserveScroll: true });
}
const size = (b: number) => (b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
</script>

<template>
    <div class="space-y-2">
        <div class="flex items-center justify-between">
            <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">{{ title }}</h4>
            <label v-if="uploadUrl" class="inline-flex cursor-pointer items-center gap-1 text-xs text-primary hover:underline">
                <Paperclip class="size-3.5" /> {{ uploading ? 'Uploading…' : 'Attach file' }}
                <input type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp,.gif,.txt,.csv,.xlsx,.xls,.docx,.doc,.zip" @change="upload(uploadUrl, $event)" />
            </label>
        </div>
        <ul v-if="files.length" class="divide-y rounded-lg border text-sm">
            <li v-for="f in files" :key="f.uuid" class="flex items-center gap-2 px-3 py-1.5">
                <FileText class="size-4 shrink-0 text-muted-foreground" />
                <a :href="props.fileUrl ? props.fileUrl(f.uuid) : route('production.files.show', f.uuid)" target="_blank" rel="noopener" class="flex-1 truncate text-primary hover:underline">{{ f.name }}</a>
                <span class="text-xs text-muted-foreground">{{ size(f.size) }}</span>
                <button v-if="removeUrl" type="button" class="text-muted-foreground hover:text-red-600" title="Remove" @click="remove(removeUrl(f.uuid), f.name)">
                    <Trash2 class="size-3.5" />
                </button>
            </li>
        </ul>
        <p v-else class="text-xs text-muted-foreground">No files.</p>
        <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
    </div>
</template>
