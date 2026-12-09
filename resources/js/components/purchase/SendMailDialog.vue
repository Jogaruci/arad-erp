<script setup lang="ts">
/** "Send by e-mail" for an RFQ or PO: recipients from the vendor's contacts, editable subject and text, PDF / Excel attached. */
import { fieldClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { getJson } from '@/lib/api';
import { router } from '@inertiajs/vue3';
import { LoaderCircle, Mail, Paperclip, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{ type: 'rfq' | 'po'; uuid: string; number: string }>();

interface Compose {
    options: { email: string; label: string; primary: boolean }[];
    to: string[];
    subject: string;
    body: string;
    from: string;
    attachments: { key: string; label: string; on: boolean }[];
    markSent: boolean;
    mailReady: boolean;
}
const open = ref(false);
const loading = ref(false);
const sending = ref(false);
const error = ref('');
const data = ref<Compose | null>(null);
const to = ref<string[]>([]);
const extra = ref('');
const cc = ref('');
const subject = ref('');
const body = ref('');
const attach = ref<string[]>([]);
const markSent = ref(true);

const start = async () => {
    open.value = true;
    loading.value = true;
    error.value = '';
    try {
        const d = await getJson<Compose>(route('purchase.mail.compose', [props.type, props.uuid]));
        data.value = d;
        to.value = [...d.to];
        extra.value = '';
        cc.value = '';
        subject.value = d.subject;
        body.value = d.body;
        attach.value = d.attachments.filter((a) => a.on).map((a) => a.key);
        markSent.value = d.markSent;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        loading.value = false;
    }
};
const split = (s: string) =>
    s
        .split(/[,;\s]+/)
        .map((x) => x.trim().toLowerCase())
        .filter(Boolean);
const recipients = computed(() => Array.from(new Set([...to.value, ...split(extra.value)])));
const send = () => {
    sending.value = true;
    error.value = '';
    router.post(
        route('purchase.mail.send', [props.type, props.uuid]),
        { to: recipients.value, cc: split(cc.value), subject: subject.value, body: body.value, attachments: attach.value, mark_sent: data.value?.markSent ? markSent.value : false },
        {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
            onError: (e) => (error.value = Object.values(e).join(' ')),
            onFinish: () => (sending.value = false),
        },
    );
};
const label = computed(() => (props.type === 'rfq' ? 'RFQ' : 'PO'));
</script>

<template>
    <Button variant="outline" @click="start"><Mail /> Send by e-mail</Button>
    <Dialog :open="open" @update:open="(v: boolean) => (open = v)">
        <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>Send {{ label }} {{ number }} by e-mail</DialogTitle>
                <DialogDescription v-if="data">From the purchase mailbox: {{ data.from }}</DialogDescription>
            </DialogHeader>
            <div v-if="loading" class="flex justify-center py-8"><LoaderCircle class="size-6 animate-spin text-muted-foreground" /></div>
            <form v-else-if="data" class="space-y-3 text-sm" @submit.prevent="send">
                <p v-if="!data.mailReady" class="rounded-md bg-amber-50 p-2 text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                    No mail server is set up (Administration → E-mail → Purchase mailbox) – the e-mail would only be written to the log.
                </p>
                <div>
                    <div class="mb-1 font-medium">To</div>
                    <div v-if="data.options.length" class="grid gap-1 sm:grid-cols-2">
                        <label v-for="o in data.options" :key="o.email" class="flex items-center gap-2 rounded-md border px-2 py-1.5">
                            <input v-model="to" type="checkbox" :value="o.email" class="size-4" />
                            <span class="min-w-0 flex-1 truncate"
                                >{{ o.email }} <span class="text-xs text-muted-foreground">{{ o.label }}</span></span
                            >
                        </label>
                    </div>
                    <p v-else class="text-xs text-muted-foreground">The vendor has no e-mail address yet – type it below (and add it to the vendor's contacts later).</p>
                    <input v-model="extra" :class="[fieldClass, 'mt-2 h-9']" placeholder="Other addresses (comma separated)" />
                </div>
                <label class="block">CC<input v-model="cc" :class="[fieldClass, 'mt-1 h-9']" placeholder="e.g. a colleague (comma separated)" /></label>
                <label class="block">Subject<input v-model="subject" :class="[fieldClass, 'mt-1 h-9']" maxlength="250" /></label>
                <label class="block">Message<textarea v-model="body" rows="10" :class="[fieldClass, 'mt-1 h-auto font-[inherit]']" /></label>
                <div>
                    <div class="mb-1 flex items-center gap-1 font-medium"><Paperclip class="size-4" /> Attachments</div>
                    <label v-for="a in data.attachments" :key="a.key" class="flex items-center gap-2"><input v-model="attach" type="checkbox" :value="a.key" class="size-4" /> {{ a.label }}</label>
                </div>
                <label v-if="data.markSent" class="flex items-center gap-2"
                    ><input v-model="markSent" type="checkbox" class="size-4" /> Set the {{ label }} status to “Sent”</label
                >
                <p v-if="error" class="flex items-start gap-1 text-destructive"><X class="mt-0.5 size-4" /> {{ error }}</p>
            </form>
            <p v-else-if="error" class="text-sm text-destructive">{{ error }}</p>
            <DialogFooter>
                <Button variant="ghost" @click="open = false">Cancel</Button>
                <Button :disabled="!data || sending || !recipients.length || !subject.trim()" @click="send">
                    <LoaderCircle v-if="sending" class="animate-spin" /><Mail v-else /> Send to {{ recipients.length }} address(es)
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
