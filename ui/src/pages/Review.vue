<script setup>
// The review page: expected against counted for every line, recounts,
// reason codes, then submission, approval or rejection. Approval books the
// differences through the core stock audit.
import { computed, ref } from 'vue';
import { t } from '../i18n.js';
import { date, dateTime, money, number, percent, signed, statusVariant, varianceClass } from '../lib/format.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button, Badge, StatTile },
    Inertia: { Head, Link, router, useForm },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Cycle count' },
    count: { type: Object, required: true },
    lines: { type: Array, required: true },
    reasons: { type: Array, default: () => [] },
    counters: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({}) },
    approvalBlocker: { type: String, default: null },
    urls: { type: Object, required: true },
});

const lineUrl = (key, line) => props.urls[key].replace('__LINE__', line.id);
const post = (url, data = {}) => router.post(url, data, { preserveScroll: true });

const differences = computed(() => props.lines.filter((line) => line.variance !== null && line.variance !== 0));
const net = computed(() => props.lines.reduce((sum, line) => sum + (line.variance ?? 0), 0));
const value = computed(() => props.lines.reduce((sum, line) => sum + (line.variance_value ?? 0), 0));
const counted = computed(() => props.lines.filter((line) => line.counted !== null).length);
const missingReasons = computed(() => differences.value.filter((line) => !line.reason_id).length);

const inReview = computed(() => ['counting', 'review'].includes(props.count.status));
const canRecount = (line) => props.can.review && inReview.value && line.status === 'counted';
const canReason = (line) => props.can.review && inReview.value && line.status === 'counted' && line.variance !== 0;

const setReason = (line, reasonId) => post(lineUrl('reason', line), { reason_id: reasonId === '' ? null : Number(reasonId), note: line.review_note });

const recountFor = ref({});
const requestRecount = (line) => post(lineUrl('recount', line), { assigned_to: recountFor.value[line.id] || null });
const assignRecount = (line, userId) => post(lineUrl('assignRecount', line), { assigned_to: userId === '' ? null : Number(userId) });

const decision = useForm({ note: '' });
const approve = () => decision.post(props.urls.approve, { preserveScroll: true });
const reject = () => decision.post(props.urls.reject, { preserveScroll: true });

const assignment = useForm({
    assignee_user_id: props.count.assignee?.id ?? null,
    assignee_team_id: props.count.team?.id ?? null,
    due_on: props.count.due_on ?? '',
});
const assignTo = ref(props.count.assignee ? `u:${props.count.assignee.id}` : props.count.team ? `t:${props.count.team.id}` : '');
const saveAssignment = () =>
    assignment
        .transform((data) => ({
            assignee_user_id: assignTo.value.startsWith('u:') ? Number(assignTo.value.slice(2)) : null,
            assignee_team_id: assignTo.value.startsWith('t:') ? Number(assignTo.value.slice(2)) : null,
            due_on: data.due_on || null,
        }))
        .post(props.urls.assign, { preserveScroll: true });

const cancel = () => {
    if (window.confirm(t('review.cancelConfirm'))) post(props.urls.cancel);
};

const where = computed(() => (props.count.location ? `${props.count.location.code} - ${props.count.location.name}` : t('common.allBins')));
const openRecount = (line) => line.recounts.find((r) => r.status === 'open');
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="cycle-counts-page">
            <PageHeader :title="`${count.number} ${count.name ?? ''}`" :eyebrow="t('review.eyebrow')">
                <template #actions>
                    <Badge :variant="statusVariant(count.status)">{{ t(`status.${count.status}`) }}</Badge>
                    <Button v-if="count.status === 'counting'" as="Link" :href="urls.count" variant="secondary">{{ t('review.openCounting') }}</Button>
                    <Button as="a" :href="urls.sheet" variant="secondary" target="_blank" rel="noopener">{{ t('queue.sheet') }}</Button>
                    <Button v-if="urls.audit" as="a" :href="urls.audit" variant="ghost">{{ t('review.coreAudit') }}</Button>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                </template>
            </PageHeader>

            <div class="cycle-counts-meta">
                <span>{{ t('common.where') }}: <strong>{{ where }}</strong></span>
                <span>{{ t('common.assignedTo') }}: <strong>{{ count.assignee?.name ?? count.team?.name ?? t('common.anyone') }}</strong></span>
                <span v-if="count.due_on" :class="{ 'cycle-counts-overdue': count.overdue }">{{ t('common.dueOn') }}: {{ date(count.due_on) }}</span>
                <span>{{ count.blind ? t('common.blind') : t('common.notBlind') }}</span>
                <span>{{ t('review.tolerance', { percent: count.tolerance_percent }) }}<template v-if="count.tolerance_value !== null">{{ ' ' + t('review.toleranceValue', { value: money(count.tolerance_value) }) }}</template></span>
                <span v-if="count.require_second_counter">{{ t('review.secondCounter') }}</span>
            </div>

            <div class="cycle-counts-tiles">
                <StatTile :label="t('review.tiles.lines')" :value="`${counted} / ${lines.length}`" />
                <StatTile :label="t('review.tiles.differences')" :value="differences.length" />
                <StatTile :label="t('review.tiles.net')" :value="signed(net)" />
                <StatTile :label="t('review.tiles.value')" :value="money(value)" />
            </div>

            <p v-if="count.status === 'pending_approval'" class="cycle-counts-notice">
                {{ t('review.submittedBy', { name: count.submitted_by ?? '', when: dateTime(count.submitted_at) }) }}
            </p>
            <p v-if="count.status === 'review' && count.decision_note" class="cycle-counts-notice cycle-counts-notice--warning">
                {{ t('review.sentBack', { name: count.decided_by ?? '' }) }} {{ count.decision_note }}
            </p>
            <p v-if="count.status === 'completed'" class="cycle-counts-notice cycle-counts-notice--success">
                {{ t('review.completed', { name: count.decided_by ?? '', when: dateTime(count.decided_at), n: count.adjustments_posted }) }}
            </p>
            <p v-if="count.status === 'closed_in_core'" class="cycle-counts-notice cycle-counts-notice--warning">{{ t('review.closedInCore') }}</p>

            <div class="cycle-counts-table-wrap">
                <table class="cycle-counts-table">
                    <thead>
                        <tr>
                            <th>{{ t('common.bin') }}</th>
                            <th>{{ t('common.product') }}</th>
                            <th class="cycle-counts-num">{{ t('common.expected') }}</th>
                            <th class="cycle-counts-num">{{ t('common.counted') }}</th>
                            <th class="cycle-counts-num">{{ t('common.difference') }}</th>
                            <th class="cycle-counts-num">%</th>
                            <th class="cycle-counts-num">{{ t('common.value') }}</th>
                            <th>{{ t('review.rounds') }}</th>
                            <th>{{ t('common.status') }}</th>
                            <th>{{ t('review.reason') }}</th>
                            <th v-if="can.review || can.manage"><span class="cycle-counts-visually-hidden">{{ t('review.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="line in lines" :key="line.id">
                            <td class="cycle-counts-code">{{ line.location?.code ?? t('common.unbinned') }}</td>
                            <td class="cycle-counts-product">
                                <span class="cycle-counts-code">{{ line.product.sku }}</span>
                                <div class="cycle-counts-faint">{{ line.product.name }}</div>
                            </td>
                            <td class="cycle-counts-num">{{ number(line.expected) }}</td>
                            <td class="cycle-counts-num">{{ number(line.counted) }}</td>
                            <td :class="['cycle-counts-num', varianceClass(line.variance)]">{{ signed(line.variance) }}</td>
                            <td class="cycle-counts-num">{{ line.variance_percent === null && line.variance ? t('review.infinite') : percent(line.variance_percent) }}</td>
                            <td class="cycle-counts-num">{{ money(line.variance_value) }}</td>
                            <td>
                                <div class="cycle-counts-rounds">
                                    <span v-for="entry in line.entries" :key="entry.round">#{{ entry.round }}: {{ number(entry.quantity) }} ({{ entry.user ?? '?' }})</span>
                                </div>
                            </td>
                            <td><Badge :variant="statusVariant(line.status)" size="sm">{{ t(`lineStatus.${line.status}`) }}</Badge></td>
                            <td style="min-width: 12rem">
                                <select
                                    v-if="canReason(line)"
                                    class="cycle-counts-select"
                                    :value="line.reason_id ?? ''"
                                    :aria-label="t('review.reasonFor', { sku: line.product.sku })"
                                    @change="setReason(line, $event.target.value)"
                                >
                                    <option value="">{{ t('review.chooseReason') }}</option>
                                    <option v-for="reason in reasons" :key="reason.id" :value="reason.id">{{ reason.label }}</option>
                                </select>
                                <span v-else class="cycle-counts-muted">{{ line.reason ?? '' }}</span>
                            </td>
                            <td v-if="can.review || can.manage" class="cycle-counts-nowrap">
                                <div v-if="canRecount(line)" class="cycle-counts-inline-form">
                                    <select v-if="counters.length" v-model="recountFor[line.id]" class="cycle-counts-select" :aria-label="t('review.recountBy')">
                                        <option :value="undefined">{{ t('common.anyone') }}</option>
                                        <option v-for="person in counters" :key="person.id" :value="person.id">{{ person.name }}</option>
                                    </select>
                                    <Button size="xs" variant="secondary" @click="requestRecount(line)">{{ t('review.recount') }}</Button>
                                </div>
                                <div v-else-if="line.status === 'recount' && can.manage && counters.length" class="cycle-counts-inline-form">
                                    <select
                                        class="cycle-counts-select"
                                        :value="openRecount(line)?.assigned_to ?? ''"
                                        :aria-label="t('review.recountBy')"
                                        @change="assignRecount(line, $event.target.value)"
                                    >
                                        <option value="">{{ t('common.anyone') }}</option>
                                        <option v-for="person in counters" :key="person.id" :value="person.id">{{ person.name }}</option>
                                    </select>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Card v-if="can.review && count.status === 'review'">
                <div class="cycle-counts-toolbar">
                    <Button :disabled="missingReasons > 0" @click="post(urls.submit)">{{ t('review.submit') }}</Button>
                    <span v-if="missingReasons" class="cycle-counts-muted">{{ t('review.reasonsMissing', { n: missingReasons }) }}</span>
                </div>
            </Card>

            <Card v-if="count.status === 'pending_approval' && (can.approve || approvalBlocker)">
                <p v-if="approvalBlocker" class="cycle-counts-notice cycle-counts-notice--warning">{{ approvalBlocker }}</p>
                <form v-else class="cycle-counts-form" @submit.prevent="approve">
                    <div class="cycle-counts-field">
                        <label for="cc-note" class="cycle-counts-label">{{ t('review.note') }}</label>
                        <input id="cc-note" v-model="decision.note" class="cycle-counts-input" type="text" maxlength="1000" />
                        <p class="cycle-counts-help">{{ t('review.approveHelp') }}</p>
                        <p v-if="decision.errors.note" class="cycle-counts-error">{{ decision.errors.note }}</p>
                    </div>
                    <div class="cycle-counts-toolbar">
                        <Button type="submit" :disabled="decision.processing">{{ t('review.approve') }}</Button>
                        <Button variant="danger" :disabled="decision.processing" @click="reject">{{ t('review.reject') }}</Button>
                    </div>
                </form>
            </Card>

            <Card v-if="can.manage && ['counting', 'review', 'pending_approval'].includes(count.status)">
                <h2 class="cycle-counts-section-title">{{ t('review.manage') }}</h2>
                <form class="cycle-counts-form-row" @submit.prevent="saveAssignment">
                    <div class="cycle-counts-field">
                        <label for="cc-assign" class="cycle-counts-label">{{ t('common.assignedTo') }}</label>
                        <select id="cc-assign" v-model="assignTo" class="cycle-counts-select">
                            <option value="">{{ t('common.anyone') }}</option>
                            <option v-for="person in counters" :key="`u${person.id}`" :value="`u:${person.id}`">{{ person.name }}</option>
                            <option v-for="team in teams" :key="`t${team.id}`" :value="`t:${team.id}`">{{ team.name }}</option>
                        </select>
                    </div>
                    <div class="cycle-counts-field">
                        <label for="cc-due" class="cycle-counts-label">{{ t('common.dueOn') }}</label>
                        <input id="cc-due" v-model="assignment.due_on" class="cycle-counts-input" type="date" />
                    </div>
                    <div class="cycle-counts-toolbar" style="align-self: end">
                        <Button type="submit" variant="secondary">{{ t('review.saveAssignment') }}</Button>
                        <Button variant="danger" @click="cancel">{{ t('review.cancel') }}</Button>
                    </div>
                </form>
            </Card>
        </div>
    </AppLayout>
</template>
