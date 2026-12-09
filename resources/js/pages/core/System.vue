<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import { sendForm } from '@/lib/api';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Archive, CircleCheck, CircleX, DatabaseBackup, Download, FileText, Info, Loader2, PackageOpen, RotateCcw, Trash2, Upload } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

interface Check {
    group: string;
    label: string;
    ok: boolean | null;
    value: string;
}
interface FileRow {
    name: string;
    kind: 'backup' | 'uploaded' | 'package' | 'restore';
    size: number | null;
    time: number;
    running: boolean;
    failed: boolean;
    log: string | null;
    has_log: boolean;
}
const props = defineProps<{ checks: Check[]; files: FileRow[]; version: { commit: string | null; title: string | null; date: string | null }; domain: string | null }>();

const breadcrumbs = [{ title: 'System & backup', href: '/admin/system' }];
const files = ref<FileRow[]>(props.files);
const groups = computed(() => [...new Set(props.checks.map((c) => c.group))]);
const problems = computed(() => props.checks.filter((c) => c.ok === false).length);
const backups = computed(() => files.value.filter((f) => f.kind === 'backup' || f.kind === 'uploaded'));
const packages = computed(() => files.value.filter((f) => f.kind === 'package'));
const restores = computed(() => files.value.filter((f) => f.kind === 'restore'));
const anyRunning = computed(() => files.value.some((f) => f.running));
const size = (b: number | null) => (b === null ? '' : b > 1073741824 ? `${(b / 1073741824).toFixed(2)} GB` : b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} kB`);
const time = (t: number) => (t ? new Date(t * 1000).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');

// ---------------------------------------------------------------- polling while a job runs / during a restore
let timer: ReturnType<typeof setInterval> | undefined;
const restoring = ref(false);
const poll = async () => {
    try {
        const r = await fetch(route('admin.system.status'), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (r.status === 503) {
            restoring.value = true;
            return;
        }
        if (r.status === 401 || r.status === 419 || r.redirected) {
            window.location.href = '/login';
            return;
        }
        if (r.ok) {
            const wasRestoring = restoring.value;
            files.value = (await r.json()).files;
            restoring.value = false;
            if (wasRestoring) router.reload();
        }
    } catch {
        restoring.value = true;
    }
};
onMounted(() => {
    timer = setInterval(() => (anyRunning.value || restoring.value) && poll(), 3000);
});
onBeforeUnmount(() => clearInterval(timer));
const after = { preserveScroll: true, onSuccess: () => setTimeout(poll, 800) };

// ---------------------------------------------------------------- backup
const backup = useForm({ password: '', password_confirmation: '', files: true });
const startBackup = () => backup.post(route('admin.system.backup'), { ...after, onSuccess: () => (backup.reset(), setTimeout(poll, 800)) });
const startPackage = () => router.post(route('admin.system.package'), {}, after);
const remove = (f: FileRow) => confirm(`Delete ${f.name}?`) && router.delete(route('admin.system.destroy', f.name), after);
const logOpen = ref<FileRow | null>(null);

// ---------------------------------------------------------------- upload in pieces
const uploading = ref<number | null>(null);
const uploadError = ref<string | null>(null);
const upload = async (e: Event) => {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    uploadError.value = null;
    const size = 8 * 1024 * 1024;
    const total = Math.max(1, Math.ceil(file.size / size));
    const id = crypto.randomUUID();
    try {
        for (let i = 0; i < total; i++) {
            uploading.value = Math.round((i / total) * 100);
            const fd = new FormData();
            fd.append('upload_id', id);
            fd.append('index', String(i));
            fd.append('total', String(total));
            fd.append('name', file.name);
            fd.append('chunk', file.slice(i * size, (i + 1) * size), 'chunk');
            await sendForm(route('admin.system.upload'), fd);
        }
        await poll();
    } catch (err) {
        uploadError.value = (err as Error).message;
    } finally {
        uploading.value = null;
    }
};

// ---------------------------------------------------------------- restore
const restoreOf = ref<FileRow | null>(null);
const restore = useForm({ name: '', password: '', admin_password: '', confirm: '', files: true });
const openRestore = (f: FileRow) => {
    restore.reset();
    restore.clearErrors();
    restore.name = f.name;
    restoreOf.value = f;
};
const startRestore = () =>
    restore.post(route('admin.system.restore'), {
        preserveScroll: true,
        onSuccess: () => {
            restoreOf.value = null;
            restoring.value = true;
            setTimeout(poll, 3000);
        },
    });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="System & backup" />
        <div class="max-w-6xl space-y-6 px-4 py-6">
            <Heading title="System & backup" description="Backups of the whole system, moving to another server, server check. Only a Super Admin sees this page." />
            <FlashMessage />

            <div v-if="restoring" class="flex items-center gap-3 rounded-lg border-2 border-amber-400 bg-amber-50 p-4 text-sm dark:bg-amber-950/30">
                <Loader2 class="size-5 animate-spin" />
                <div><b>Restore in progress.</b> The system is unavailable until it finishes (usually a few minutes). This page continues by itself; then log in again.</div>
            </div>

            <!-- how to move -->
            <section class="rounded-lg border bg-muted/30 p-4 text-sm">
                <h3 class="mb-2 flex items-center gap-2 font-semibold"><Info class="size-4" /> Moving to a new server (VPS with Virtualmin)</h3>
                <ol class="list-decimal space-y-1 pl-5">
                    <li><b>Backup</b> below (with files) – choose a password and keep it. Download the <code>.erpbak</code> file.</li>
                    <li><b>Installation package</b> below – the program of exactly this version, with the installer. Download the <code>.tar.gz</code> file.</li>
                    <li>Copy both files to the new server (e.g. WinSCP / scp into <code>/root</code>). Virtualmin must be installed there.</li>
                    <li>As root: <code>tar xzf arad-erp-*.tar.gz && bash arad-erp/install.sh backup-….erpbak</code></li>
                    <li>The installer checks and installs the packages, then asks one by one: backup password, domain, Linux user, database name, SSL. Everything else is set up automatically.</li>
                    <li>Change the DNS of the domain to the new server, get the SSL certificate (Virtualmin → Let's Encrypt), set the new address in Aster Data.</li>
                </ol>
                <p class="mt-2 text-muted-foreground">
                    For a new empty system run <code>install.sh</code> without a backup file. A backup can also be restored later here, on this page (upload, then Restore).
                </p>
            </section>

            <!-- backups -->
            <section class="space-y-3 rounded-lg border p-4">
                <h3 class="flex items-center gap-2 font-semibold"><DatabaseBackup class="size-5 text-primary" /> Backup of the whole system</h3>
                <p class="text-sm text-muted-foreground">
                    Database, documents / photos (storage) and the encryption key (APP_KEY) in one file, encrypted with AES-256 with your password. Without the password the file
                    cannot be opened – also not by us.
                </p>
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="startBackup">
                    <label class="text-sm">Password (min. 10)<input v-model="backup.password" type="password" autocomplete="new-password" class="mt-1 block h-9 w-56 rounded-md border px-2" /></label>
                    <label class="text-sm">Repeat<input v-model="backup.password_confirmation" type="password" autocomplete="new-password" class="mt-1 block h-9 w-56 rounded-md border px-2" /></label>
                    <label class="flex items-center gap-2 pb-2 text-sm"><input v-model="backup.files" type="checkbox" class="size-4" /> with files (documents, photos)</label>
                    <Button type="submit" :disabled="backup.processing || anyRunning || backup.password.length < 10"><DatabaseBackup /> Make backup</Button>
                </form>
                <InputError :message="backup.errors.password || backup.errors.general" />

                <div class="flex flex-wrap items-center gap-3 border-t pt-3 text-sm">
                    <label :class="['inline-flex cursor-pointer items-center gap-2 rounded-md border px-3 py-1.5 hover:bg-muted', uploading !== null ? 'pointer-events-none opacity-60' : '']">
                        <Upload class="size-4" /> {{ uploading !== null ? `Uploading ${uploading} %` : 'Upload a backup (.erpbak)' }}
                        <input type="file" accept=".erpbak" class="hidden" @change="upload" />
                    </label>
                    <span class="text-xs text-muted-foreground">Any size – sent in pieces. Or copy the file to <code>storage/app/system-backups/</code> on the server.</span>
                    <span v-if="uploadError" class="text-sm text-red-600">{{ uploadError }}</span>
                </div>

                <table class="w-full text-sm">
                    <thead class="text-left text-xs uppercase text-muted-foreground">
                        <tr>
                            <th class="py-1">File</th>
                            <th class="py-1">Made</th>
                            <th class="py-1 text-right">Size</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!backups.length">
                            <td colspan="4" class="py-4 text-center text-muted-foreground">No backups yet.</td>
                        </tr>
                        <tr v-for="f in backups" :key="f.name" class="border-t">
                            <td class="py-1.5">
                                <span class="font-mono text-xs">{{ f.name }}</span>
                                <span v-if="f.kind === 'uploaded'" class="ml-1 rounded bg-sky-100 px-1 text-[10px] text-sky-800">uploaded</span>
                                <span v-if="f.running" class="ml-2 inline-flex items-center gap-1 text-xs text-amber-700"><Loader2 class="size-3 animate-spin" /> running…</span>
                                <span v-if="f.failed" class="ml-2 text-xs font-semibold text-red-600">failed</span>
                            </td>
                            <td class="py-1.5 text-xs">{{ time(f.time) }}</td>
                            <td class="py-1.5 text-right text-xs">{{ size(f.size) }}</td>
                            <td class="py-1.5 whitespace-nowrap text-right">
                                <a v-if="!f.running && f.size" :href="route('admin.system.download', f.name)" class="mr-3 inline-flex items-center gap-1 text-primary hover:underline"><Download class="size-4" /> Download</a>
                                <Button v-if="!f.running && f.size" size="sm" variant="outline" class="mr-2" @click="openRestore(f)"><RotateCcw /> Restore</Button>
                                <button v-if="f.has_log" type="button" class="mr-2 text-muted-foreground hover:text-foreground" title="Log" @click="logOpen = f"><FileText class="size-4" /></button>
                                <button v-if="!f.running" type="button" class="text-muted-foreground hover:text-red-600" @click="remove(f)"><Trash2 class="size-4" /></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <!-- package -->
            <section class="space-y-3 rounded-lg border p-4">
                <h3 class="flex items-center gap-2 font-semibold"><PackageOpen class="size-5 text-primary" /> Installation package (this version)</h3>
                <p class="text-sm text-muted-foreground">
                    Program files of version <b class="font-mono">{{ version.commit ?? '?' }}</b> {{ version.title ? `(${version.title})` : '' }} with PHP libraries, the built
                    screens and <code>install.sh</code>. No data and no passwords.
                </p>
                <Button :disabled="anyRunning" @click="startPackage"><Archive /> Prepare installation package</Button>
                <div v-for="f in packages" :key="f.name" class="flex items-center gap-3 border-t pt-2 text-sm">
                    <span class="flex-1 font-mono text-xs">{{ f.name }}</span>
                    <span v-if="f.running" class="inline-flex items-center gap-1 text-xs text-amber-700"><Loader2 class="size-3 animate-spin" /> preparing…</span>
                    <span v-if="f.failed" class="text-xs font-semibold text-red-600">failed</span>
                    <span class="text-xs">{{ time(f.time) }} · {{ size(f.size) }}</span>
                    <a v-if="!f.running && f.size" :href="route('admin.system.download', f.name)" class="inline-flex items-center gap-1 text-primary hover:underline"><Download class="size-4" /> Download</a>
                    <button v-if="f.has_log" type="button" class="text-muted-foreground hover:text-foreground" @click="logOpen = f"><FileText class="size-4" /></button>
                    <button v-if="!f.running" type="button" class="text-muted-foreground hover:text-red-600" @click="remove(f)"><Trash2 class="size-4" /></button>
                </div>
            </section>

            <!-- restores -->
            <section v-if="restores.length" class="space-y-2 rounded-lg border p-4">
                <h3 class="font-semibold">Restores</h3>
                <div v-for="f in restores" :key="f.name" class="flex items-center gap-3 border-t pt-2 text-sm">
                    <span class="flex-1">{{ time(f.time) }}</span>
                    <span v-if="f.running" class="text-amber-700">running…</span>
                    <span v-else-if="f.failed" class="font-semibold text-red-600">failed – nothing or only part restored, see the log</span>
                    <span v-else class="text-green-700">done</span>
                    <button type="button" class="text-primary hover:underline" @click="logOpen = f">Log</button>
                    <button v-if="!f.running" type="button" class="text-muted-foreground hover:text-red-600" @click="remove(f)"><Trash2 class="size-4" /></button>
                </div>
            </section>

            <!-- checks -->
            <section class="space-y-3 rounded-lg border p-4">
                <h3 class="font-semibold">
                    Server check
                    <span v-if="problems" class="ml-2 rounded bg-red-100 px-2 py-0.5 text-xs text-red-800">{{ problems }} problem(s)</span>
                    <span v-else class="ml-2 rounded bg-green-100 px-2 py-0.5 text-xs text-green-800">all fine</span>
                </h3>
                <div class="grid gap-4 md:grid-cols-2">
                    <div v-for="g in groups" :key="g">
                        <div class="mb-1 text-xs font-semibold uppercase text-muted-foreground">{{ g }}</div>
                        <div v-for="c in checks.filter((x) => x.group === g)" :key="c.label" class="flex items-start gap-2 border-t py-1 text-sm">
                            <CircleCheck v-if="c.ok === true" class="mt-0.5 size-4 shrink-0 text-green-600" />
                            <CircleX v-else-if="c.ok === false" class="mt-0.5 size-4 shrink-0 text-red-600" />
                            <Info v-else class="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                            <span class="w-44 shrink-0">{{ c.label }}</span>
                            <span :class="['break-all text-xs', c.ok === false ? 'text-red-700' : 'text-muted-foreground']">{{ c.value }}</span>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <Dialog :open="!!restoreOf" @update:open="(v: boolean) => !v && (restoreOf = null)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Restore {{ restoreOf?.name }}</DialogTitle>
                    <DialogDescription>
                        The database{{ restore.files ? ' and the files' : '' }} of THIS system ({{ domain }}) are replaced by the backup. A safety copy of the current state is made first
                        (in the backups folder of the server). Everybody is logged out.
                    </DialogDescription>
                </DialogHeader>
                <div class="grid gap-3">
                    <label class="text-sm">Backup password<input v-model="restore.password" type="password" autocomplete="off" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Your password (Super Admin)<input v-model="restore.admin_password" type="password" autocomplete="current-password" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="restore.files" type="checkbox" /> also restore the files (documents, photos)</label>
                    <label class="text-sm">Type <b>RESTORE</b> to confirm<input v-model="restore.confirm" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <InputError :message="Object.values(restore.errors)[0]" />
                </div>
                <DialogFooter>
                    <Button variant="ghost" @click="restoreOf = null">Cancel</Button>
                    <Button class="bg-red-600 hover:bg-red-700" :disabled="restore.processing || restore.confirm !== 'RESTORE' || !restore.password || !restore.admin_password" @click="startRestore">
                        <RotateCcw /> Restore
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="!!logOpen" @update:open="(v: boolean) => !v && (logOpen = null)">
            <DialogContent class="sm:max-w-3xl">
                <DialogHeader><DialogTitle>{{ logOpen?.name }}</DialogTitle></DialogHeader>
                <pre class="max-h-[60vh] overflow-auto rounded bg-muted p-3 text-xs whitespace-pre-wrap">{{ logOpen?.log || '(empty)' }}</pre>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
