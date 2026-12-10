<script setup lang="ts">
/** Writing an e-mail from a lead (or a reply): attachments, documents of the catalogue, quotation / PI as PDF. */
import { fieldClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import DocumentPicker from '@/components/sales/crm/DocumentPicker.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { getJson } from '@/lib/api';
import { useForm } from '@inertiajs/vue3';
import { FileText, LoaderCircle, Paperclip, Send, X } from 'lucide-vue-next';
import { ref, watch } from 'vue';

interface Compose {
    ready: boolean;
    from: string | null;
    to: string;
    cc: string;
    subject: string;
    body: string;
    reply: string | null;
    number: string | null;
    quotes: { uuid: string; label: string; status: string; total: string }[];
    mode: string;
}

const props = defineProps<{ open: boolean; leadUuid: string; reply?: string | null }>();
const emit = defineEmits<{ (e: 'update:open', v: boolean): void }>();

const data = ref<Compose | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);
const form = useForm({
    to: '',
    cc: '',
    subject: '',
    body: '',
    reply: null as string | null,
    files: [] as File[],
    documents: [] as string[],
    documents_as: 'attach' as 'attach' | 'link',
    quotes: [] as string[],
    mark_sent: true,
});
const docs = ref<{ uuid: string; title: string }[]>([]);
const picking = ref(false);
const showCc = ref(false);

watch(
    () => props.open,
    async (v) => {
        if (!v) return;
        loading.value = true;
        error.value = null;
        form.reset();
        form.clearErrors();
        docs.value = [];
        try {
            const d = await getJson<Compose>(route('sales.crm.mail.compose', props.leadUuid), props.reply ? { reply: props.reply } : {});
            data.value = d;
            Object.assign(form, { to: d.to, cc: d.cc, subject: d.subject, body: d.body, reply: d.reply });
            showCc.value = d.cc !== '';
        } catch (e) {
            error.value = (e as Error).message;
        } finally {
            loading.value = false;
        }
    },
);
function pickFiles(e: Event) {
    form.files = [...form.files, ...Array.from((e.target as HTMLInputElement).files ?? [])].slice(0, 10);
    (e.target as HTMLInputElement).value = '';
}
function chosen(list: { uuid: string; title: string }[]) {
    for (const d of list) if (!docs.value.some((x) => x.uuid === d.uuid)) docs.value.push(d);
}
function send() {
    form.documents = docs.value.map((d) => d.uuid);
    form.post(route('sales.crm.mail.send', props.leadUuid), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
    });
}
const draftChosen = () => data.value?.quotes.some((q) => q.status === 'draft' && form.quotes.includes(q.uuid));
const errors = () => form.errors as Record<string, string>;
</script>

<template>
    <Dialog :open="open" @update:open="(v: boolean) => emit('update:open', v)">
        <DialogContent class="max-h-[94vh] overflow-y-auto sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>{{ reply ? 'Reply' : 'New e-mail' }}</DialogTitle>
                <DialogDescription v-if="data?.from">From {{ data.from }}</DialogDescription>
            </DialogHeader>
            <div v-if="loading" class="flex items-center gap-2 text-sm text-muted-foreground"><LoaderCircle class="size-4 animate-spin" /> Loading…</div>
            <p v-else-if="error" class="text-sm text-destructive">{{ error }}</p>
            <div v-else-if="data && !data.ready" class="space-y-2 text-sm">
                <p>Sending e-mails from CRM is not possible for you yet.</p>
                <p v-if="data.mode === 'personal'">Connect your mailbox in <a :href="route('sales.crm.mailbox')" class="text-primary underline">CRM → My e-mail</a>.</p>
                <p v-else-if="data.mode === 'shared'">The shared sales mailbox is not set up yet (Sales → Settings → E-mail).</p>
                <p v-else>E-mail from CRM is switched off – paste e-mails with "E-mail" on the lead.</p>
            </div>
            <form v-else-if="data" class="space-y-2" @submit.prevent="send">
                <div class="grid grid-cols-[60px_1fr] items-center gap-2 text-sm">
                    <span class="text-muted-foreground">To</span>
                    <div class="flex gap-2">
                        <input v-model="form.to" :class="fieldClass" placeholder="name@company.com, …" required />
                        <button v-if="!showCc" type="button" class="text-xs text-primary hover:underline" @click="showCc = true">Cc</button>
                    </div>
                    <template v-if="showCc">
                        <span class="text-muted-foreground">Cc</span>
                        <input v-model="form.cc" :class="fieldClass" />
                    </template>
                    <span class="text-muted-foreground">Subject</span>
                    <input v-model="form.subject" :class="fieldClass" maxlength="300" required />
                </div>
                <InputError :message="errors().to || errors().subject" />
                <p v-if="data.number && !form.subject.includes(data.number)" class="text-xs text-muted-foreground">[{{ data.number }}] is added to the subject, so the answer finds the lead.</p>
                <textarea v-model="form.body" rows="12" :class="fieldClass" class="font-sans" required></textarea>
                <InputError :message="errors().body" />

                <!-- attachments -->
                <div class="space-y-2 rounded-md border p-2 text-sm">
                    <div class="flex flex-wrap items-center gap-3">
                        <label class="inline-flex cursor-pointer items-center gap-1 text-primary hover:underline">
                            <Paperclip class="size-4" /> Attach files
                            <input type="file" multiple class="hidden" @change="pickFiles" />
                        </label>
                        <button type="button" class="inline-flex items-center gap-1 text-primary hover:underline" @click="picking = true"><FileText class="size-4" /> Documents from the catalogue</button>
                    </div>
                    <div v-if="form.files.length || docs.length" class="flex flex-wrap gap-1">
                        <span v-for="(f, i) in form.files" :key="'f' + i" class="inline-flex items-center gap-1 rounded bg-muted px-2 py-0.5 text-xs">
                            {{ f.name }} <button type="button" @click="form.files.splice(i, 1)"><X class="size-3" /></button>
                        </span>
                        <span v-for="(d, i) in docs" :key="d.uuid" class="inline-flex items-center gap-1 rounded bg-blue-50 px-2 py-0.5 text-xs text-blue-900 dark:bg-blue-950 dark:text-blue-200">
                            {{ d.title }} <button type="button" @click="docs.splice(i, 1)"><X class="size-3" /></button>
                        </span>
                    </div>
                    <div v-if="docs.length" class="flex gap-4 text-xs">
                        <label class="flex items-center gap-1"><input v-model="form.documents_as" type="radio" value="attach" /> documents as attachments</label>
                        <label class="flex items-center gap-1"><input v-model="form.documents_as" type="radio" value="link" /> as a link (big files; you see when it is opened)</label>
                    </div>
                    <div v-if="data.quotes.length" class="space-y-1">
                        <div class="text-xs text-muted-foreground">Quotation / PI as PDF:</div>
                        <label v-for="q in data.quotes" :key="q.uuid" class="flex items-center gap-2 text-sm">
                            <input v-model="form.quotes" type="checkbox" :value="q.uuid" class="size-4" />
                            {{ q.label }} · {{ q.total }} <span class="rounded bg-muted px-1 text-xs">{{ q.status }}</span>
                        </label>
                        <label v-if="draftChosen()" class="flex items-center gap-2 text-xs">
                            <input v-model="form.mark_sent" type="checkbox" class="size-4" /> mark the draft as sent (the PDF is then without "DRAFT")
                        </label>
                    </div>
                </div>
                <InputError :message="errors().general" />
                <div class="flex justify-end gap-2">
                    <Button type="button" variant="outline" @click="emit('update:open', false)">Cancel</Button>
                    <Button type="submit" :disabled="form.processing"><Send /> {{ form.processing ? 'Sending…' : 'Send' }}</Button>
                </div>
            </form>
            <DocumentPicker v-model:open="picking" select-only title="Documents for the e-mail" @chosen="chosen" />
        </DialogContent>
    </Dialog>
</template>
