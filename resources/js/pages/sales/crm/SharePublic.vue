<script setup lang="ts">
/** Page for the customer (no login): the documents a salesperson chose. */
import { fileSize } from '@/lib/crm';
import { Head } from '@inertiajs/vue3';
import { Download, FileText, Globe, Mail, Phone } from 'lucide-vue-next';

defineProps<{
    company: { name: string; logo: string; email: string; phone: string; website: string };
    valid: boolean;
    expires: string;
    token: string;
    documents: { uuid: string; title: string; category: string | null; language: string; version_label: string | null; description: string | null; size: number; ext: string }[];
}>();
</script>

<template>
    <Head :title="`Documents – ${company.name}`" />
    <div class="min-h-screen bg-muted/40 px-4 py-8 text-foreground">
        <div class="mx-auto max-w-2xl space-y-5">
            <header class="flex items-center gap-4">
                <img v-if="company.logo" :src="company.logo" alt="" class="h-12 max-w-40 object-contain" />
                <div>
                    <h1 class="text-xl font-semibold">{{ company.name }}</h1>
                    <p class="text-sm text-muted-foreground">Documents for you</p>
                </div>
            </header>

            <div v-if="!valid" class="rounded-xl border bg-background p-6 text-center">
                <p class="font-medium">This link has expired ({{ expires }}).</p>
                <p class="mt-1 text-sm text-muted-foreground">Please ask us for the documents again.</p>
            </div>

            <template v-else>
                <div class="overflow-hidden rounded-xl border bg-background">
                    <a
                        v-for="d in documents"
                        :key="d.uuid"
                        :href="route('crm.share.file', [token, d.uuid])"
                        target="_blank"
                        class="flex items-center gap-3 border-b px-4 py-3 last:border-b-0 hover:bg-muted/50"
                    >
                        <FileText class="size-8 shrink-0 text-red-600" />
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ d.title }}</span>
                            <span class="block text-xs text-muted-foreground">
                                {{ [d.category, d.language, d.version_label ? `version ${d.version_label}` : null, `${d.ext} ${fileSize(d.size)}`].filter(Boolean).join(' · ') }}
                            </span>
                            <span v-if="d.description" class="block text-sm text-muted-foreground">{{ d.description }}</span>
                        </span>
                        <Download class="size-5 shrink-0 text-muted-foreground" />
                    </a>
                    <p v-if="!documents.length" class="p-4 text-sm text-muted-foreground">The documents are not available any more.</p>
                </div>
                <div v-if="documents.length > 1" class="flex justify-center">
                    <a :href="route('crm.share.zip', token)" class="inline-flex items-center gap-2 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:bg-primary/90">
                        <Download class="size-4" /> Download all (ZIP)
                    </a>
                </div>
                <p class="text-center text-xs text-muted-foreground">This link is valid until {{ expires }}.</p>
            </template>

            <footer class="flex flex-wrap justify-center gap-4 text-sm text-muted-foreground">
                <a v-if="company.email" :href="`mailto:${company.email}`" class="inline-flex items-center gap-1 hover:underline"><Mail class="size-4" /> {{ company.email }}</a>
                <a v-if="company.phone" :href="`tel:${company.phone}`" class="inline-flex items-center gap-1 hover:underline"><Phone class="size-4" /> {{ company.phone }}</a>
                <a v-if="company.website" :href="company.website.startsWith('http') ? company.website : `https://${company.website}`" target="_blank" class="inline-flex items-center gap-1 hover:underline">
                    <Globe class="size-4" /> {{ company.website }}
                </a>
            </footer>
        </div>
    </div>
</template>
