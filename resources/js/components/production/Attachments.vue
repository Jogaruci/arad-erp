<script setup lang="ts">
/**
 * List of attached files. Pictures open in a window on the page, PDF in a new tab, other files download.
 * Files may carry the date they were added and "added later" (e.g. sales order files added during production).
 */
import { router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, FileText, ImageIcon, Paperclip, Trash2, X } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

interface FileRow {
    uuid: string;
    name: string;
    mime: string;
    size: number;
    added?: string;
    late?: boolean;
    by?: string | null;
}

const props = defineProps<{
    title: string;
    files: FileRow[];
    uploadUrl?: string | null;
    removeUrl?: ((uuid: string) => string) | null;
    fileUrl?: ((uuid: string) => string) | null;
    lateLabel?: string;
}>();

const ACCEPT =
    '.pdf,.jpg,.jpeg,.png,.webp,.gif,.bmp,.tif,.tiff,.txt,.csv,.xlsx,.xls,.docx,.doc,.odt,.ods,.odp,.rtf,.pptx,.ppt,.zip,.rar,.7z,.gz,.tgz,.tar,.dxf,.dwg,.step,.stp,.stl';

const uploading = ref(false);
const error = ref<string | null>(null);
function upload(url: string, e: Event) {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    uploading.value = true;
    error.value = null;
    router.post(
        url,
        { file },
        {
            forceFormData: true,
            preserveScroll: true,
            onError: (errs) => (error.value = Object.values(errs)[0] ?? 'Upload failed'),
            onFinish: () => {
                uploading.value = false;
                input.value = '';
            },
        },
    );
}
function remove(url: string, name: string) {
    if (confirm(`Remove ${name}?`)) router.delete(url, { preserveScroll: true });
}
const size = (b: number) => (b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const url = (f: FileRow) => (props.fileUrl ? props.fileUrl(f.uuid) : route('production.files.show', f.uuid));
const isImage = (f: FileRow) => /^image\/(jpeg|png|webp|gif|bmp)$/.test(f.mime);

// --- picture viewer ---
const images = computed(() => props.files.filter(isImage));
const shown = ref<number | null>(null);
const current = computed(() => (shown.value === null ? null : (images.value[shown.value] ?? null)));
function open(f: FileRow, e: MouseEvent) {
    if (!isImage(f)) return; // PDF: new tab, others: download
    e.preventDefault();
    shown.value = images.value.findIndex((x) => x.uuid === f.uuid);
}
const step = (d: number) => {
    if (shown.value !== null && images.value.length) shown.value = (shown.value + d + images.value.length) % images.value.length;
};
function key(e: KeyboardEvent) {
    if (shown.value === null) return;
    if (e.key === 'Escape') shown.value = null;
    if (e.key === 'ArrowRight') step(1);
    if (e.key === 'ArrowLeft') step(-1);
}
watch(shown, (v) => (v === null ? window.removeEventListener('keydown', key) : window.addEventListener('keydown', key)));
onBeforeUnmount(() => window.removeEventListener('keydown', key));
</script>

<template>
    <div class="space-y-2">
        <div class="flex items-center justify-between">
            <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">{{ title }}</h4>
            <label v-if="uploadUrl" class="inline-flex cursor-pointer items-center gap-1 text-xs text-primary hover:underline">
                <Paperclip class="size-3.5" /> {{ uploading ? 'Uploading…' : 'Attach file' }}
                <input type="file" class="hidden" :accept="ACCEPT" @change="upload(uploadUrl, $event)" />
            </label>
        </div>
        <ul v-if="files.length" class="divide-y rounded-lg border text-sm">
            <li v-for="f in files" :key="f.uuid" :class="['flex flex-wrap items-center gap-2 px-3 py-1.5', f.late ? 'bg-amber-50 dark:bg-amber-950/30' : '']">
                <component :is="isImage(f) ? ImageIcon : FileText" class="size-4 shrink-0 text-muted-foreground" />
                <a
                    :href="url(f)"
                    :target="isImage(f) ? undefined : '_blank'"
                    rel="noopener"
                    class="min-w-0 flex-1 truncate text-primary hover:underline"
                    :title="isImage(f) ? 'Show the picture' : f.mime === 'application/pdf' ? 'Open in a new tab' : 'Download'"
                    @click="open(f, $event)"
                    >{{ f.name }}</a
                >
                <span v-if="f.late" class="rounded bg-amber-200 px-1.5 text-[11px] text-amber-900 dark:bg-amber-900 dark:text-amber-100">{{ lateLabel ?? 'added later' }}</span>
                <span v-if="f.added" class="text-xs text-muted-foreground">{{ f.added }}<template v-if="f.by"> · {{ f.by }}</template></span>
                <span class="text-xs text-muted-foreground">{{ size(f.size) }}</span>
                <button v-if="removeUrl" type="button" class="text-muted-foreground hover:text-red-600" title="Remove" @click="remove(removeUrl(f.uuid), f.name)">
                    <Trash2 class="size-3.5" />
                </button>
            </li>
        </ul>
        <p v-else class="text-xs text-muted-foreground">No files.</p>
        <p v-if="error" class="text-xs text-red-600">{{ error }}</p>

        <Teleport to="body">
            <div v-if="current" class="fixed inset-0 z-[100] flex flex-col bg-black/85 p-4" @click.self="shown = null">
                <div class="flex items-center gap-3 text-sm text-white">
                    <span class="min-w-0 flex-1 truncate">{{ current.name }}<template v-if="current.added"> · {{ current.added }}</template></span>
                    <a :href="url(current)" target="_blank" rel="noopener" class="underline">Open in a new tab</a>
                    <button type="button" class="rounded p-1 hover:bg-white/20" title="Close (Esc)" @click="shown = null"><X class="size-6" /></button>
                </div>
                <div class="relative flex min-h-0 flex-1 items-center justify-center" @click.self="shown = null">
                    <button v-if="images.length > 1" type="button" class="absolute left-0 rounded-full bg-white/10 p-2 text-white hover:bg-white/25" @click="step(-1)">
                        <ChevronLeft class="size-7" />
                    </button>
                    <img :src="url(current)" :alt="current.name" class="max-h-full max-w-full object-contain" />
                    <button v-if="images.length > 1" type="button" class="absolute right-0 rounded-full bg-white/10 p-2 text-white hover:bg-white/25" @click="step(1)">
                        <ChevronRight class="size-7" />
                    </button>
                </div>
            </div>
        </Teleport>
    </div>
</template>
