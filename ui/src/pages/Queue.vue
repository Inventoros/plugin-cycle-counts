<script setup>
// "My counts": the counts the viewer can count now, soonest due first; and,
// for reviewers, approvers and managers, every open count.
import { t } from '../i18n.js';
import { date, statusVariant } from '../lib/format.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button, Badge },
    Inertia: { Head, Link },
} = window.Inventoros;

defineProps({
    title: { type: String, default: 'Cycle counts' },
    myCounts: { type: Array, default: () => [] },
    openCounts: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, default: () => ({}) },
});

const where = (count) => (count.location ? count.location.code || count.location.name : t('common.allBins'));
const who = (count) => count.assignee?.name ?? count.team?.name ?? t('common.anyone');
const pct = (count) => (count.progress.total ? Math.round((count.progress.counted / count.progress.total) * 100) : 0);
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="cycle-counts-page">
            <PageHeader :title="t('queue.title')" :description="t('queue.description')">
                <template #actions>
                    <div class="cycle-counts-toolbar">
                        <Button v-if="urls.history" as="Link" :href="urls.history" variant="secondary">{{ t('queue.history') }}</Button>
                        <Button v-if="urls.settings" as="Link" :href="urls.settings" variant="secondary">{{ t('queue.settings') }}</Button>
                        <Button v-if="urls.create" as="Link" :href="urls.create">{{ t('queue.create') }}</Button>
                    </div>
                </template>
            </PageHeader>

            <section>
                <h2 class="cycle-counts-section-title">{{ t('queue.mine') }}</h2>
                <div v-if="myCounts.length" class="cycle-counts-grid">
                    <article v-for="count in myCounts" :key="count.id" class="cycle-counts-task">
                        <div class="cycle-counts-task-head">
                            <span class="cycle-counts-task-title">{{ count.number }}</span>
                            <Badge v-if="count.recounts" variant="warning" size="sm">{{ t('queue.recounts', { n: count.recounts }) }}</Badge>
                        </div>
                        <div class="cycle-counts-muted">{{ count.name }}</div>
                        <div class="cycle-counts-meta">
                            <span>{{ t('common.where') }}: <strong class="cycle-counts-code">{{ where(count) }}</strong></span>
                            <span>{{ t('queue.toCount', { n: count.to_count }) }}</span>
                            <span v-if="count.due_on" :class="{ 'cycle-counts-overdue': count.overdue }">
                                {{ count.overdue ? t('common.overdue') : t('common.due') }} {{ date(count.due_on) }}
                            </span>
                            <span v-if="count.blind">{{ t('common.blind') }}</span>
                        </div>
                        <div class="cycle-counts-toolbar">
                            <Button as="Link" :href="count.count_url" size="sm">{{ t('queue.start') }}</Button>
                            <Button as="Link" :href="count.sheet_url" size="sm" variant="ghost">{{ t('queue.sheet') }}</Button>
                        </div>
                    </article>
                </div>
                <Card v-else>
                    <p class="cycle-counts-empty">{{ t('queue.nothingMine') }}</p>
                </Card>
            </section>

            <section v-if="can.review || can.approve || can.manage">
                <h2 class="cycle-counts-section-title">{{ t('queue.open') }}</h2>
                <div v-if="openCounts.length" class="cycle-counts-table-wrap">
                    <table class="cycle-counts-table">
                        <thead>
                            <tr>
                                <th>{{ t('common.count') }}</th>
                                <th>{{ t('common.where') }}</th>
                                <th>{{ t('common.status') }}</th>
                                <th>{{ t('common.assignedTo') }}</th>
                                <th>{{ t('common.dueOn') }}</th>
                                <th>{{ t('common.progress') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="count in openCounts" :key="count.id">
                                <td>
                                    <Link :href="count.show_url" class="cycle-counts-task-title">{{ count.number }}</Link>
                                    <div class="cycle-counts-faint">{{ count.name }}</div>
                                </td>
                                <td class="cycle-counts-code">{{ where(count) }}</td>
                                <td><Badge :variant="statusVariant(count.status)" size="sm">{{ t(`status.${count.status}`) }}</Badge></td>
                                <td>{{ who(count) }}</td>
                                <td :class="['cycle-counts-nowrap', { 'cycle-counts-overdue': count.overdue }]">{{ date(count.due_on) }}</td>
                                <td style="min-width: 8rem">
                                    <div class="cycle-counts-progress" role="progressbar" :aria-valuenow="pct(count)" aria-valuemin="0" aria-valuemax="100">
                                        <span :style="{ width: `${pct(count)}%` }" />
                                    </div>
                                    <span class="cycle-counts-faint">{{ count.progress.counted }} / {{ count.progress.total }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <Card v-else>
                    <p class="cycle-counts-empty">{{ t('queue.nothingOpen') }}</p>
                </Card>
            </section>
        </div>
    </AppLayout>
</template>
