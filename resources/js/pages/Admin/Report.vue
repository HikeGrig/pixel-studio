<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';

interface UserRow {
    name: string;
    email: string;
    generations: number;
    charged: string;
    provider: string;
    profit: string;
}
interface Day {
    date: string;
    generations: number;
    charged: string;
    provider: string;
    profit: string;
    pixelforge_generations: number | null;
    pixelforge_cost: string | null;
    matches: boolean | null;
    users: UserRow[];
}

const props = defineProps<{
    start: string;
    end: string;
    days: Day[];
    totals: { charged: string; provider: string; profit: string };
    usageError: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Admin report', href: '/admin/report' }];

const start = ref(props.start);
const end = ref(props.end);
function apply() {
    router.get('/admin/report', { start: start.value, end: end.value }, { preserveState: true });
}

// Amounts are exact 9-decimal USD strings from the server; show them as-is.
const usd = (s: string | null) => (s === null ? '–' : `$${s}`);
</script>

<template>
    <Head title="Admin report" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-6 p-4">
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <h1 class="text-xl font-semibold">Credit spend, provider cost and profit</h1>
                    <p class="text-sm text-muted-foreground">
                        Per UTC day of completion (the day Pixelforge bills). Provider cost is checked against Pixelforge's <code>GET /v1/usage</code> for
                        this app's API key.
                    </p>
                </div>
                <div class="ml-auto flex items-end gap-2">
                    <Input v-model="start" type="date" class="w-40" />
                    <Input v-model="end" type="date" class="w-40" />
                    <Button size="sm" @click="apply">Show</Button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-3">
                <div class="rounded-xl border p-4">
                    <div class="text-sm text-muted-foreground">Charged to users</div>
                    <div class="text-lg font-semibold tabular-nums">{{ usd(totals.charged) }}</div>
                </div>
                <div class="rounded-xl border p-4">
                    <div class="text-sm text-muted-foreground">Paid to Pixelforge</div>
                    <div class="text-lg font-semibold tabular-nums">{{ usd(totals.provider) }}</div>
                </div>
                <div class="rounded-xl border p-4">
                    <div class="text-sm text-muted-foreground">Profit</div>
                    <div class="text-lg font-semibold tabular-nums">{{ usd(totals.profit) }}</div>
                </div>
            </div>

            <p v-if="usageError" class="text-sm text-red-600">Could not load Pixelforge usage: {{ usageError }}</p>
            <p v-if="days.length === 0" class="text-sm text-muted-foreground">No completed generations in this range.</p>

            <div v-for="day in days" :key="day.date" class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm tabular-nums">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="px-3 py-2 font-semibold">{{ day.date }}</th>
                            <th class="px-3 py-2 text-right font-normal">Images</th>
                            <th class="px-3 py-2 text-right font-normal">Charged</th>
                            <th class="px-3 py-2 text-right font-normal">Provider cost</th>
                            <th class="px-3 py-2 text-right font-normal">Profit</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="u in day.users" :key="u.email" class="border-t">
                            <td class="px-3 py-1.5">
                                {{ u.name }} <span class="text-muted-foreground">{{ u.email }}</span>
                            </td>
                            <td class="px-3 py-1.5 text-right">{{ u.generations }}</td>
                            <td class="px-3 py-1.5 text-right">{{ usd(u.charged) }}</td>
                            <td class="px-3 py-1.5 text-right">{{ usd(u.provider) }}</td>
                            <td class="px-3 py-1.5 text-right">{{ usd(u.profit) }}</td>
                        </tr>
                        <tr class="border-t font-medium">
                            <td class="px-3 py-1.5">Day total</td>
                            <td class="px-3 py-1.5 text-right">{{ day.generations }}</td>
                            <td class="px-3 py-1.5 text-right">{{ usd(day.charged) }}</td>
                            <td class="px-3 py-1.5 text-right">{{ usd(day.provider) }}</td>
                            <td class="px-3 py-1.5 text-right">{{ usd(day.profit) }}</td>
                        </tr>
                        <tr class="border-t text-muted-foreground">
                            <td class="px-3 py-1.5">Pixelforge /v1/usage</td>
                            <td class="px-3 py-1.5 text-right">{{ day.pixelforge_generations ?? '–' }}</td>
                            <td></td>
                            <td class="px-3 py-1.5 text-right">{{ usd(day.pixelforge_cost) }}</td>
                            <td class="px-3 py-1.5 text-right">
                                <span v-if="day.matches === true" class="text-emerald-600">✓ matches</span>
                                <span v-else-if="day.matches === false" class="font-medium text-red-600">✗ differs</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
