<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

interface Money {
    nano: number;
    usd: string;
    display: string;
}
interface Usage {
    input_text_tokens: number;
    input_image_tokens: number;
    output_tokens: number;
    reasoning_tokens: number;
    total_tokens: number;
}
interface Generation {
    id: string;
    provider_id: string | null;
    status: 'submitting' | 'queued' | 'processing' | 'succeeded' | 'failed';
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
    estimate: Money;
    max_price: Money;
    charge: Money | null;
    usage: Usage | null;
    image_url: string | null;
    image_expired: boolean;
    error: string | null;
    created_at: string;
    completed_at: string | null;
}
interface Estimate {
    typical: Money;
    max: Money;
    can_afford: boolean;
}

const props = defineProps<{
    balance: Money;
    sizes: string[];
    qualities: string[];
    creditPacks: number[];
    generations: Generation[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Generate', href: '/dashboard' }];

const form = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});

const sizeLabels: Record<string, string> = {
    '1024x1024': 'Square 1024×1024',
    '1536x1024': 'Landscape 1536×1024',
    '1024x1536': 'Portrait 1024×1536',
};

// Live price estimate. Computed on the server by the same code that sets the hold,
// so the page never does money math in JavaScript floats.
const estimate = ref<Estimate | null>(null);
const estimating = ref(false);
let estimateTimer: ReturnType<typeof setTimeout> | undefined;

function xsrf(): string {
    const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

async function refreshEstimate() {
    estimating.value = true;
    try {
        const res = await fetch('/generations/estimate', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            credentials: 'same-origin',
            body: JSON.stringify({ ...form.data(), prompt: form.prompt || ' ' }),
        });
        estimate.value = res.ok ? await res.json() : null;
    } catch {
        estimate.value = null;
    } finally {
        estimating.value = false;
    }
}

watch(
    () => [form.prompt, form.size, form.quality, form.reference_images.join('\n'), props.balance.nano],
    () => {
        clearTimeout(estimateTimer);
        estimateTimer = setTimeout(refreshEstimate, 300);
    },
);

function addReference() {
    if (form.reference_images.length < 4) form.reference_images.push('');
}
function removeReference(i: number) {
    form.reference_images.splice(i, 1);
}

function submit() {
    form.post('/generations', {
        preserveScroll: true,
        onSuccess: () => form.reset('prompt', 'reference_images'),
    });
}

function buy(usd: number) {
    router.post('/credits', { usd }, { preserveScroll: true });
}

// Live status: while something is pending, reload just the data every 2.5 s.
const pending = computed(() => props.generations.some((g) => ['submitting', 'queued', 'processing'].includes(g.status)));
let poll: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    refreshEstimate();
    poll = setInterval(() => {
        if (pending.value && !form.processing) {
            router.reload({ only: ['generations', 'balance'] });
        }
    }, 2500);
});
onBeforeUnmount(() => clearInterval(poll));

const statusStyle: Record<string, string> = {
    submitting: 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
    queued: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    processing: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
    succeeded: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300',
    failed: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
};
const statusText: Record<string, string> = {
    submitting: 'Sending…',
    queued: 'Queued',
    processing: 'Generating…',
    succeeded: 'Done',
    failed: 'Failed',
};

function time(iso: string) {
    return new Date(iso).toLocaleString();
}
</script>

<template>
    <Head title="Generate" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid gap-6 p-4 lg:grid-cols-[minmax(0,420px)_1fr]">
            <div class="space-y-6">
                <section class="rounded-xl border p-4">
                    <div class="flex items-baseline justify-between">
                        <span class="text-sm text-muted-foreground">Credits</span>
                        <span class="text-2xl font-semibold tabular-nums" :title="`$${balance.usd}`">{{ balance.display }}</span>
                    </div>
                    <div class="mt-3 flex gap-2">
                        <Button v-for="usd in creditPacks" :key="usd" variant="outline" size="sm" @click="buy(usd)">Buy ${{ usd }}</Button>
                    </div>
                    <p class="mt-2 text-xs text-muted-foreground">Demo purchase: no real payment.</p>
                </section>

                <form class="space-y-4 rounded-xl border p-4" @submit.prevent="submit">
                    <div class="grid gap-2">
                        <Label for="prompt">Prompt</Label>
                        <textarea
                            id="prompt"
                            v-model="form.prompt"
                            rows="4"
                            maxlength="4000"
                            class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                            placeholder="A lighthouse on a cliff at dawn, oil painting"
                        />
                        <div class="flex justify-between text-xs text-muted-foreground">
                            <InputError :message="form.errors.prompt" />
                            <span class="ml-auto">{{ form.prompt.length }}/4000</span>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div class="grid gap-2">
                            <Label for="size">Size</Label>
                            <select id="size" v-model="form.size" class="h-9 rounded-md border border-input bg-transparent px-2 text-sm">
                                <option v-for="s in sizes" :key="s" :value="s">{{ sizeLabels[s] ?? s }}</option>
                            </select>
                        </div>
                        <div class="grid gap-2">
                            <Label for="quality">Quality</Label>
                            <select id="quality" v-model="form.quality" class="h-9 rounded-md border border-input bg-transparent px-2 text-sm capitalize">
                                <option v-for="q in qualities" :key="q" :value="q">{{ q }}</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <div class="flex items-center justify-between">
                            <Label>Reference images <span class="font-normal text-muted-foreground">(optional, up to 4)</span></Label>
                            <Button type="button" variant="ghost" size="sm" :disabled="form.reference_images.length >= 4" @click="addReference">+ Add URL</Button>
                        </div>
                        <div v-for="(_, i) in form.reference_images" :key="i" class="flex gap-2">
                            <Input v-model="form.reference_images[i]" type="url" placeholder="https://example.com/style.png" />
                            <Button type="button" variant="ghost" size="sm" @click="removeReference(i)">✕</Button>
                        </div>
                        <template v-for="(msg, key) in form.errors" :key="key">
                            <InputError v-if="String(key).startsWith('reference_images')" :message="msg" />
                        </template>
                    </div>

                    <div class="rounded-lg bg-muted/50 p-3 text-sm">
                        <template v-if="estimate">
                            <div class="flex justify-between">
                                <span>Estimated cost</span>
                                <span class="font-medium tabular-nums">~{{ estimate.typical.display }}</span>
                            </div>
                            <div class="flex justify-between text-muted-foreground">
                                <span>At most</span>
                                <span class="tabular-nums">{{ estimate.max.display }}</span>
                            </div>
                            <p class="mt-2 text-xs text-muted-foreground">
                                The exact price is known when the image is ready (prompt and "thinking" tokens vary). We hold the maximum while it runs and
                                charge only the real cost. Failed images are free.
                            </p>
                            <p v-if="!estimate.can_afford" class="mt-2 text-xs font-medium text-red-600">Not enough credits for this one. Buy credits above.</p>
                        </template>
                        <span v-else class="text-muted-foreground">{{ estimating ? 'Calculating…' : 'Price estimate unavailable' }}</span>
                    </div>

                    <Button type="submit" class="w-full" :disabled="form.processing || !form.prompt.trim() || (estimate !== null && !estimate.can_afford)">
                        Generate
                    </Button>
                </form>
            </div>

            <section class="space-y-3">
                <h2 class="text-lg font-semibold">Your generations</h2>
                <p v-if="generations.length === 0" class="text-sm text-muted-foreground">Nothing yet. Write a prompt to make your first image.</p>

                <article v-for="g in generations" :key="g.id" class="flex gap-4 rounded-xl border p-3">
                    <div class="flex h-28 w-28 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-muted text-center text-xs text-muted-foreground">
                        <a v-if="g.image_url && !g.image_expired" :href="g.image_url" target="_blank" rel="noopener">
                            <img :src="g.image_url" :alt="g.prompt" class="h-28 w-28 object-cover" />
                        </a>
                        <span v-else-if="g.status === 'succeeded'">Image link expired</span>
                        <span v-else-if="g.status === 'failed'">No image</span>
                        <span v-else class="animate-pulse">{{ statusText[g.status] }}</span>
                    </div>

                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="statusStyle[g.status]">{{ statusText[g.status] }}</span>
                            <span class="text-xs text-muted-foreground">{{ g.size }} · {{ g.quality }} · {{ time(g.created_at) }}</span>
                        </div>
                        <p class="line-clamp-2 text-sm">{{ g.prompt }}</p>

                        <div class="flex flex-wrap gap-x-4 text-xs text-muted-foreground tabular-nums">
                            <span>Estimate ~{{ g.estimate.display }} (max {{ g.max_price.display }})</span>
                            <span v-if="g.charge && g.status === 'succeeded'" class="font-medium text-foreground" :title="`$${g.charge.usd}`">
                                Charged {{ g.charge.display }}
                            </span>
                            <span v-else-if="g.status === 'failed'" class="font-medium text-foreground">Not charged</span>
                        </div>
                        <p v-if="g.usage" class="text-xs text-muted-foreground tabular-nums">
                            Tokens: {{ g.usage.input_text_tokens }} text · {{ g.usage.input_image_tokens }} image · {{ g.usage.output_tokens }} output ·
                            {{ g.usage.reasoning_tokens }} reasoning
                        </p>
                        <p v-if="g.error" class="text-xs text-red-600">{{ g.error }}</p>
                    </div>
                </article>
            </section>
        </div>
    </AppLayout>
</template>
