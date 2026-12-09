<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{ to: string; canResendIn: number; error?: string | null }>();

const form = useForm({ code: '', trust: true });
const submit = () => form.post(route('two-factor.store'), { onError: () => form.reset('code') });
const wait = ref(props.canResendIn);
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => (timer = setInterval(() => (wait.value = Math.max(0, wait.value - 1)), 1000)));
onBeforeUnmount(() => clearInterval(timer));
const resend = () => router.post(route('two-factor.resend'), {}, { onSuccess: () => (wait.value = 60) });
</script>

<template>
    <AuthLayout title="Enter the login code" :description="to ? `We sent a 6-digit code to ${to}.` : 'We sent a 6-digit code to the e-mail of your account.'">
        <Head title="Login code" />

        <div v-if="error" class="mb-4 rounded-md bg-red-50 p-3 text-center text-sm text-red-700 dark:bg-red-950/40 dark:text-red-300">{{ error }}</div>

        <form class="space-y-5" @submit.prevent="submit">
            <div class="grid gap-2">
                <Label for="code">Code from the e-mail</Label>
                <Input
                    id="code"
                    v-model="form.code"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    maxlength="8"
                    autofocus
                    placeholder="123456"
                    class="text-center font-mono text-2xl tracking-[0.4em]"
                />
                <InputError :message="form.errors.code" />
            </div>
            <label class="flex items-center gap-2 text-sm"><input v-model="form.trust" type="checkbox" class="size-4" /> Do not ask again in this browser for a while</label>
            <Button type="submit" class="w-full" :disabled="form.processing || form.code.replace(/\D/g, '').length < 6">
                <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" /> Log in
            </Button>
        </form>

        <div class="mt-4 flex items-center justify-between text-sm">
            <button type="button" class="text-primary hover:underline disabled:text-muted-foreground disabled:no-underline" :disabled="wait > 0" @click="resend">
                {{ wait > 0 ? `Send a new code in ${wait} s` : 'Send a new code' }}
            </button>
            <button type="button" class="text-muted-foreground hover:underline" @click="router.post(route('two-factor.cancel'))">Back to login</button>
        </div>
    </AuthLayout>
</template>
