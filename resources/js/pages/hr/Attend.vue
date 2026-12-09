<script setup lang="ts">
/**
 * Phone app for Check in / Check out (/attend). Installable from Chrome ("Install app" / "Add to Home screen").
 * Works without an ERP session: the phone keeps its own token (localStorage) until it is disconnected.
 * The location is read only when the employee slides to check in or out – never in the background.
 */
import { Head } from '@inertiajs/vue3';
import { Camera, Check, Download, KeyRound, LoaderCircle, LogIn, LogOut, MapPin, QrCode, Settings, X } from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{ company: string; enabled: boolean }>();

interface State {
    employee: { name: string; first_name: string; code: string | null };
    checked_in: boolean;
    since: string | null;
    today: { time: string; kind: 'in' | 'out' | 'refused'; note: string | null }[];
    date: string;
    shift: { name: string; start: string; end: string } | null;
    location: 'off' | 'record' | 'required';
}

const KEY = 'erp.attend.token';
const store = {
    get: () => {
        try {
            return localStorage.getItem(KEY);
        } catch {
            return null;
        }
    },
    set: (v: string | null) => {
        try {
            if (v) localStorage.setItem(KEY, v);
            else localStorage.removeItem(KEY);
        } catch {
            /* private mode */
        }
    },
};

const screen = ref<'loading' | 'connect' | 'main' | 'settings'>('loading');
const state = ref<State | null>(null);
const message = ref<{ text: string; ok: boolean } | null>(null);
const busy = ref(false);
const step = ref('');

class ApiError extends Error {
    constructor(
        public status: number,
        message: string,
        public data: any,
    ) {
        super(message);
    }
}
const api = async (method: 'GET' | 'POST', path: string, body?: unknown) => {
    const token = store.get();
    const res = await fetch(`/api/v1/attend/${path}`, {
        method,
        headers: {
            Accept: 'application/json',
            ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
        body: body !== undefined ? JSON.stringify(body) : undefined,
        cache: 'no-store',
    });
    let data: any = null;
    try {
        data = await res.json();
    } catch {
        /* no JSON */
    }
    if (!res.ok) {
        const msg = data?.message || (data?.errors ? Object.values(data.errors).flat().join(' ') : `Error ${res.status}`);
        throw new ApiError(res.status, msg, data);
    }
    return data;
};

const show = (text: string, ok: boolean) => {
    message.value = { text, ok };
    if (navigator.vibrate) navigator.vibrate(ok ? 80 : [60, 60, 60]);
};

const refresh = async (quiet = true) => {
    if (!store.get()) {
        screen.value = 'connect';
        return;
    }
    try {
        state.value = await api('GET', 'me');
        if (screen.value === 'loading' || screen.value === 'connect') screen.value = 'main';
    } catch (e) {
        if (!(e instanceof ApiError)) {
            if (screen.value === 'loading') screen.value = state.value ? 'main' : 'connect';
            return show('No connection to the server.', false);
        }
        const err = e;
        if (err.status === 401) {
            store.set(null);
            state.value = null;
            screen.value = 'connect';
            if (!quiet) show(err.message, false);
        } else {
            if (err.data?.employee) state.value = err.data;
            if (screen.value === 'loading') screen.value = state.value ? 'main' : 'connect';
            show(err.message, false);
        }
    }
};

// ---------------------------------------------------------------- connecting
const login = ref({ id: '', password: '' });
const code = ref('');
const connectMode = ref<'login' | 'code'>('login');
const deviceName = () => {
    const m = navigator.userAgent.match(/Android [\d.]+; ([^;)]+?)(?: Build|\))/);
    if (m && m[1].trim() !== 'K') return `Android – ${m[1].trim()}`;
    if (/iPhone/.test(navigator.userAgent)) return 'iPhone';
    return /Android/.test(navigator.userAgent) ? 'Android phone' : 'Browser';
};
const connected = (data: any) => {
    store.set(data.token);
    delete data.token;
    state.value = data;
    screen.value = 'main';
    login.value.password = '';
    code.value = '';
    show(`Connected as ${data.employee.name}.`, true);
};
const doLogin = async () => {
    busy.value = true;
    message.value = null;
    try {
        connected(await api('POST', 'login', { login: login.value.id, password: login.value.password, device: deviceName() }));
    } catch (e) {
        show((e as Error).message, false);
    } finally {
        busy.value = false;
    }
};
const doPair = async (value: string) => {
    busy.value = true;
    message.value = null;
    try {
        connected(await api('POST', 'pair', { code: value, device: deviceName() }));
    } catch (e) {
        show((e as Error).message, false);
    } finally {
        busy.value = false;
    }
};
const isIos = /iPhone|iPad|iPod/.test(navigator.userAgent);
const standalone = window.matchMedia('(display-mode: standalone)').matches || (navigator as any).standalone === true;
const iosPairHint = ref('');

// QR scanning in the app (Chrome on Android has BarcodeDetector)
const scanning = ref(false);
const video = ref<HTMLVideoElement | null>(null);
let stream: MediaStream | null = null;
let scanTimer: ReturnType<typeof setTimeout> | undefined;
const canScan = 'BarcodeDetector' in window;
const stopScan = () => {
    scanning.value = false;
    clearTimeout(scanTimer);
    stream?.getTracks().forEach((t) => t.stop());
    stream = null;
};
const codeFrom = (text: string) => {
    const m = text.match(/pair=([A-Za-z0-9-]+)/);
    return (m ? m[1] : text).replace(/[^A-Za-z0-9]/g, '');
};
const startScan = async () => {
    message.value = null;
    try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        scanning.value = true;
        await nextTick();
        if (!video.value) return stopScan();
        video.value.srcObject = stream;
        await video.value.play();
        const detector = new (window as any).BarcodeDetector({ formats: ['qr_code'] });
        const tick = async () => {
            if (!scanning.value || !video.value) return;
            try {
                const found = await detector.detect(video.value);
                if (found.length) {
                    stopScan();
                    return doPair(codeFrom(found[0].rawValue));
                }
            } catch {
                /* frame not ready */
            }
            scanTimer = setTimeout(tick, 250);
        };
        tick();
    } catch {
        stopScan();
        show('The camera is not available. Type the code instead.', false);
    }
};

// ---------------------------------------------------------------- check in / out
const position = () =>
    new Promise<{ latitude?: number; longitude?: number; accuracy?: number; location_error?: string }>((resolve) => {
        if (!navigator.geolocation) return resolve({ location_error: 'no GPS in this browser' });
        navigator.geolocation.getCurrentPosition(
            (p) => resolve({ latitude: p.coords.latitude, longitude: p.coords.longitude, accuracy: p.coords.accuracy }),
            (err) => resolve({ location_error: err.code === 1 ? 'location permission denied' : err.code === 3 ? 'location timeout' : 'location not available' }),
            { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 },
        );
    });
const punch = async () => {
    if (!state.value || busy.value) return;
    const direction = state.value.checked_in ? 'out' : 'in';
    busy.value = true;
    message.value = null;
    try {
        let loc = {};
        if (state.value.location !== 'off') {
            step.value = 'Reading location…';
            loc = await position();
        }
        step.value = 'Sending…';
        const data = await api('POST', 'punch', { direction, ...loc });
        state.value = data;
        show(data.message, true);
    } catch (e) {
        const err = e as ApiError;
        if (err.data?.employee) state.value = err.data;
        if (err.status === 401) {
            store.set(null);
            screen.value = 'connect';
        }
        show(e instanceof ApiError ? err.message : 'No connection to the server – try again.', false);
    } finally {
        busy.value = false;
        step.value = '';
    }
};

// slide to confirm
const track = ref<HTMLElement | null>(null);
const progress = ref(0);
let dragging = false;
let startX = 0;
const knob = 64;
const slideDown = (ev: PointerEvent) => {
    if (busy.value) return;
    dragging = true;
    startX = ev.clientX - progress.value * ((track.value?.clientWidth ?? 300) - knob - 8);
    (ev.target as HTMLElement).setPointerCapture?.(ev.pointerId);
};
const slideMove = (ev: PointerEvent) => {
    if (!dragging || !track.value) return;
    const max = track.value.clientWidth - knob - 8;
    progress.value = Math.min(1, Math.max(0, (ev.clientX - startX) / max));
};
const slideUp = () => {
    if (!dragging) return;
    dragging = false;
    if (progress.value > 0.92) {
        progress.value = 1;
        punch().finally(() => setTimeout(() => (progress.value = 0), 400));
    } else progress.value = 0;
};

// ---------------------------------------------------------------- settings, clock, install
const disconnect = async () => {
    if (!confirm('Disconnect this phone from the ERP?')) return;
    try {
        await api('POST', 'logout');
    } catch {
        /* already disconnected */
    }
    store.set(null);
    state.value = null;
    screen.value = 'connect';
    message.value = null;
};
const now = ref(new Date());
const clock = computed(() => now.value.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }));
let clockTimer: ReturnType<typeof setInterval> | undefined;
let refreshTimer: ReturnType<typeof setInterval> | undefined;
const installEvent = ref<any>(null);
const install = async () => {
    installEvent.value?.prompt();
    installEvent.value = null;
};
const onVisible = () => {
    if (document.visibilityState === 'visible' && screen.value === 'main') refresh();
};
const onInstallPrompt = (e: Event) => {
    e.preventDefault();
    installEvent.value = e;
};

onMounted(async () => {
    clockTimer = setInterval(() => (now.value = new Date()), 1000);
    refreshTimer = setInterval(() => screen.value === 'main' && !busy.value && refresh(), 60000);
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('beforeinstallprompt', onInstallPrompt);
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/attend-sw.js', { scope: '/attend' }).catch(() => {});

    const pair = new URLSearchParams(location.hash.slice(1)).get('pair');
    if (pair) {
        history.replaceState(null, '', '/attend');
        if (isIos && !standalone) {
            // iPhone: the home-screen app has its own storage – connect there, not in Safari
            iosPairHint.value = pair.replace(/^(.{4})(.{4})$/, '$1-$2');
            screen.value = 'connect';
            connectMode.value = 'code';
            return;
        }
        if (!store.get()) {
            screen.value = 'connect';
            return doPair(pair);
        }
    }
    await refresh(false);
});
onBeforeUnmount(() => {
    clearInterval(clockTimer);
    clearInterval(refreshTimer);
    stopScan();
    document.removeEventListener('visibilitychange', onVisible);
    window.removeEventListener('beforeinstallprompt', onInstallPrompt);
});

const host = window.location.host;
const inputCls = 'h-12 w-full rounded-xl border border-white/30 bg-white/10 px-4 text-base text-white placeholder:text-white/50 focus:border-white focus:outline-none';
</script>

<template>
    <Head title="Attendance">
        <meta name="theme-color" content="#0e7c86" />
    </Head>
    <div class="attend flex min-h-[100dvh] flex-col bg-gradient-to-b from-[#0e7c86] to-[#0a5560] text-white select-none">
        <!-- header -->
        <header class="flex items-center gap-3 px-5 pb-2 pt-[max(1rem,env(safe-area-inset-top))]">
            <div class="min-w-0 flex-1">
                <div class="truncate text-xs uppercase tracking-widest text-white/60">{{ company }}</div>
                <div class="truncate text-lg font-semibold">{{ state?.employee.name ?? 'Attendance' }}</div>
            </div>
            <button v-if="installEvent" type="button" class="rounded-full bg-white/15 p-2.5" title="Install the app" @click="install"><Download class="size-5" /></button>
            <button
                v-if="screen === 'main' || screen === 'settings'"
                type="button"
                class="rounded-full bg-white/15 p-2.5"
                :title="screen === 'settings' ? 'Close' : 'Settings'"
                @click="screen = screen === 'settings' ? 'main' : 'settings'"
            >
                <X v-if="screen === 'settings'" class="size-5" /><Settings v-else class="size-5" />
            </button>
        </header>

        <!-- loading -->
        <div v-if="screen === 'loading'" class="flex flex-1 items-center justify-center"><LoaderCircle class="size-10 animate-spin text-white/70" /></div>

        <!-- connect -->
        <main v-else-if="screen === 'connect'" class="flex flex-1 flex-col gap-5 px-5 py-6">
            <div>
                <h1 class="text-2xl font-semibold">Connect this phone</h1>
                <p class="mt-1 text-sm text-white/70">Once connected, the app stays signed in. You can disconnect it in My HR or in the app settings.</p>
            </div>
            <p v-if="!enabled" class="rounded-xl bg-amber-400/20 p-3 text-sm">The phone app is switched off in HR settings. Ask HR to switch it on.</p>
            <div v-if="iosPairHint" class="rounded-xl bg-white/15 p-3 text-sm">
                iPhone: first tap <b>Share → Add to Home Screen</b>, open the app from the home screen and type the code
                <b class="font-mono tracking-widest">{{ iosPairHint }}</b> (valid 10 minutes).
            </div>
            <div class="flex rounded-xl bg-white/10 p-1 text-sm">
                <button
                    type="button"
                    :class="['flex-1 rounded-lg py-2', connectMode === 'login' ? 'bg-white text-[#0a5560]' : 'text-white/80']"
                    @click="connectMode = 'login'"
                >
                    ID and password
                </button>
                <button type="button" :class="['flex-1 rounded-lg py-2', connectMode === 'code' ? 'bg-white text-[#0a5560]' : 'text-white/80']" @click="connectMode = 'code'">
                    QR / code from My HR
                </button>
            </div>
            <form v-if="connectMode === 'login'" class="space-y-3" @submit.prevent="doLogin">
                <input v-model="login.id" :class="inputCls" autocomplete="username" autocapitalize="none" placeholder="E-mail, username or employee code" required />
                <input v-model="login.password" :class="inputCls" type="password" autocomplete="current-password" placeholder="Password" required />
                <button type="submit" :disabled="busy" class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-white font-semibold text-[#0a5560] disabled:opacity-60">
                    <LoaderCircle v-if="busy" class="size-5 animate-spin" /><KeyRound v-else class="size-5" /> Connect
                </button>
            </form>
            <div v-else class="space-y-3">
                <p class="text-sm text-white/70">In the ERP open <b>My HR → Phone app → Connect a phone</b>. Scan the QR code or type the code.</p>
                <button
                    v-if="canScan && !scanning"
                    type="button"
                    :disabled="busy"
                    class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-white font-semibold text-[#0a5560]"
                    @click="startScan"
                >
                    <Camera class="size-5" /> Scan QR
                </button>
                <div v-if="scanning" class="relative overflow-hidden rounded-xl bg-black">
                    <video ref="video" class="aspect-square w-full object-cover" playsinline muted />
                    <div class="pointer-events-none absolute inset-[18%] rounded-xl border-4 border-white/80" />
                    <button type="button" class="absolute right-2 top-2 rounded-full bg-black/60 p-2" @click="stopScan"><X class="size-5" /></button>
                </div>
                <form class="flex gap-2" @submit.prevent="doPair(code)">
                    <input v-model="code" :class="[inputCls, 'font-mono uppercase tracking-widest']" placeholder="XXXX-XXXX" autocapitalize="characters" maxlength="12" />
                    <button type="submit" :disabled="busy || code.replace(/[^A-Za-z0-9]/g, '').length < 8" class="h-12 shrink-0 rounded-xl bg-white px-5 font-semibold text-[#0a5560] disabled:opacity-60">
                        <LoaderCircle v-if="busy" class="size-5 animate-spin" /><QrCode v-else class="size-5" />
                    </button>
                </form>
            </div>
            <p v-if="message" :class="['rounded-xl p-3 text-sm', message.ok ? 'bg-emerald-400/25' : 'bg-red-500/30']">{{ message.text }}</p>
        </main>

        <!-- settings -->
        <main v-else-if="screen === 'settings'" class="flex flex-1 flex-col gap-4 px-5 py-6">
            <h1 class="text-2xl font-semibold">Settings</h1>
            <div class="space-y-1 rounded-xl bg-white/10 p-4 text-sm">
                <div>
                    Connected as <b>{{ state?.employee.name }}</b><span v-if="state?.employee.code"> ({{ state.employee.code }})</span>
                </div>
                <div class="text-white/70">Server: {{ host }}</div>
                <div v-if="state?.shift" class="text-white/70">Shift today: {{ state.shift.name }} {{ state.shift.start }}–{{ state.shift.end }}</div>
                <div class="text-white/70">
                    Location:
                    {{
                        state?.location === 'off'
                            ? 'not used'
                            : state?.location === 'required'
                              ? 'read at check in / out – you must be at a work location'
                              : 'read only at check in / out and sent to HR'
                    }}
                </div>
            </div>
            <p class="text-xs text-white/60">The app does not track you. The location is read only at the moment you slide to check in or check out.</p>
            <button type="button" class="mt-auto flex h-12 items-center justify-center gap-2 rounded-xl bg-red-500/80 font-semibold" @click="disconnect">
                <LogOut class="size-5" /> Disconnect this phone
            </button>
        </main>

        <!-- main -->
        <main v-else-if="state" class="flex flex-1 flex-col px-5 pb-[max(1.25rem,env(safe-area-inset-bottom))]">
            <div class="text-center">
                <div class="text-sm text-white/70">{{ state.date }}</div>
                <div class="text-5xl font-light tabular-nums">{{ clock }}</div>
                <div v-if="state.shift" class="text-xs text-white/60">Shift {{ state.shift.start }}–{{ state.shift.end }}</div>
            </div>

            <div class="my-6 flex flex-1 flex-col items-center justify-center">
                <div
                    :class="[
                        'flex size-48 flex-col items-center justify-center rounded-full border-8 shadow-2xl transition-colors',
                        state.checked_in ? 'border-emerald-300 bg-emerald-500' : 'border-white/30 bg-white/10',
                    ]"
                >
                    <component :is="state.checked_in ? LogIn : LogOut" class="mb-1 size-8 opacity-80" />
                    <div class="text-4xl font-bold">{{ state.checked_in ? 'IN' : 'OUT' }}</div>
                    <div class="mt-1 text-sm opacity-80">{{ state.checked_in ? `since ${state.since}` : 'not at work' }}</div>
                </div>
                <div v-if="state.today.length" class="mt-5 flex flex-wrap justify-center gap-2 text-sm">
                    <span
                        v-for="(p, i) in state.today"
                        :key="i"
                        :class="['rounded-full px-3 py-1', p.kind === 'in' ? 'bg-emerald-400/25' : p.kind === 'out' ? 'bg-orange-400/25' : 'bg-red-500/30 line-through']"
                        :title="p.note ?? ''"
                        >{{ p.kind === 'refused' ? '✕' : p.kind.toUpperCase() }} {{ p.time }}</span
                    >
                </div>
            </div>

            <p v-if="message" :class="['mb-3 rounded-xl p-3 text-center text-sm', message.ok ? 'bg-emerald-400/25' : 'bg-red-500/30']">{{ message.text }}</p>
            <p v-if="state.location !== 'off'" class="mb-2 flex items-center justify-center gap-1 text-xs text-white/60">
                <MapPin class="size-3.5" /> Your location is read only when you slide.
            </p>

            <!-- slider -->
            <div
                ref="track"
                :class="[
                    'relative h-[72px] w-full touch-none overflow-hidden rounded-full p-1 transition-colors',
                    state.checked_in ? 'bg-orange-500/90' : 'bg-emerald-500/90',
                    busy ? 'opacity-80' : '',
                ]"
                @pointermove="slideMove"
                @pointerup="slideUp"
                @pointercancel="slideUp"
            >
                <div class="pointer-events-none absolute inset-0 flex items-center justify-center pl-12 text-lg font-semibold tracking-wide" :style="{ opacity: 1 - progress }">
                    <template v-if="busy">{{ step || 'Working…' }}</template>
                    <template v-else>Slide to {{ state.checked_in ? 'CHECK OUT' : 'CHECK IN' }} →</template>
                </div>
                <div
                    class="absolute top-1 flex items-center justify-center rounded-full bg-white text-[#0a5560] shadow-lg"
                    :style="{
                        width: `${knob}px`,
                        height: `${knob}px`,
                        left: `calc(4px + ${progress} * (100% - ${knob + 8}px))`,
                        transition: progress === 0 ? 'left 0.25s' : 'none',
                    }"
                    @pointerdown="slideDown"
                >
                    <LoaderCircle v-if="busy" class="size-7 animate-spin" />
                    <Check v-else-if="progress > 0.92" class="size-8" />
                    <component :is="state.checked_in ? LogOut : LogIn" v-else class="size-7" />
                </div>
            </div>
        </main>
    </div>
</template>

<style scoped>
.attend {
    -webkit-tap-highlight-color: transparent;
    overscroll-behavior: none;
}
</style>
