<script setup>
// Defaults for new counts, reason codes and counting teams.
import { ref } from 'vue';
import { t } from '../i18n.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button, Badge },
    Inertia: { Head, router, useForm },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Cycle count settings' },
    settings: { type: Object, required: true },
    reasons: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    counters: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
});

const defaults = useForm({
    tolerance_percent: props.settings.tolerance_percent ?? 5,
    tolerance_value: props.settings.tolerance_value ?? '',
    require_second_counter: Boolean(props.settings.require_second_counter),
    max_recounts: props.settings.max_recounts ?? 1,
    blind_by_default: Boolean(props.settings.blind_by_default),
});
const saveDefaults = () =>
    defaults.transform((data) => ({ ...data, tolerance_value: data.tolerance_value === '' ? null : data.tolerance_value })).post(props.urls.settings, { preserveScroll: true });

const newReason = useForm({ label: '' });
const addReason = () => newReason.post(props.urls.reasons, { preserveScroll: true, onSuccess: () => newReason.reset() });
const updateReason = (reason, changes) => router.post(`${props.urls.reasons}/${reason.id}`, { label: reason.label, is_active: reason.is_active, ...changes }, { preserveScroll: true });

const newTeam = useForm({ name: '', member_ids: [] });
const addTeam = () => newTeam.post(props.urls.teams, { preserveScroll: true, onSuccess: () => newTeam.reset() });
const editing = ref({});
const editTeam = (team) => {
    editing.value = { ...editing.value, [team.id]: { name: team.name, member_ids: team.members.map((m) => m.id) } };
};
const saveTeam = (team) => router.post(`${props.urls.teams}/${team.id}`, editing.value[team.id], { preserveScroll: true, onSuccess: () => delete editing.value[team.id] });
const deleteTeam = (team) => {
    if (window.confirm(t('settings.deleteTeamConfirm', { name: team.name }))) router.post(`${props.urls.teams}/${team.id}/delete`, {}, { preserveScroll: true });
};
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="cycle-counts-page">
            <PageHeader :title="t('settings.title')" :description="t('settings.description')">
                <template #actions>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                </template>
            </PageHeader>

            <Card>
                <h2 class="cycle-counts-section-title">{{ t('settings.defaults') }}</h2>
                <form class="cycle-counts-form" @submit.prevent="saveDefaults">
                    <div class="cycle-counts-form-row">
                        <div class="cycle-counts-field">
                            <label for="cc-tol" class="cycle-counts-label">{{ t('settings.tolerancePercent') }}</label>
                            <input id="cc-tol" v-model="defaults.tolerance_percent" class="cycle-counts-input" type="number" min="0" max="1000" step="0.01" required />
                        </div>
                        <div class="cycle-counts-field">
                            <label for="cc-tolv" class="cycle-counts-label">{{ t('settings.toleranceValue') }}</label>
                            <input id="cc-tolv" v-model="defaults.tolerance_value" class="cycle-counts-input" type="number" min="0" step="0.01" :placeholder="t('settings.off')" />
                        </div>
                        <div class="cycle-counts-field">
                            <label for="cc-max" class="cycle-counts-label">{{ t('settings.maxRecounts') }}</label>
                            <input id="cc-max" v-model="defaults.max_recounts" class="cycle-counts-input" type="number" min="0" max="5" required />
                        </div>
                    </div>
                    <p class="cycle-counts-help">{{ t('settings.toleranceHelp') }}</p>
                    <label class="cycle-counts-check"><input v-model="defaults.require_second_counter" type="checkbox" /> <span>{{ t('settings.secondCounter') }}</span></label>
                    <label class="cycle-counts-check"><input v-model="defaults.blind_by_default" type="checkbox" /> <span>{{ t('settings.blindByDefault') }}</span></label>
                    <p v-for="(message, field) in defaults.errors" :key="field" class="cycle-counts-error">{{ message }}</p>
                    <div><Button type="submit" :disabled="defaults.processing">{{ t('settings.save') }}</Button></div>
                </form>
            </Card>

            <Card>
                <h2 class="cycle-counts-section-title">{{ t('settings.reasons') }}</h2>
                <p class="cycle-counts-help">{{ t('settings.reasonsHelp') }}</p>
                <div class="cycle-counts-table-wrap" style="margin: 0.75rem 0">
                    <table class="cycle-counts-table">
                        <tbody>
                            <tr v-for="reason in reasons" :key="reason.id">
                                <td>
                                    <label :for="`cc-reason-${reason.id}`" class="cycle-counts-visually-hidden">{{ t('settings.reasonLabel') }}</label>
                                    <input
                                        :id="`cc-reason-${reason.id}`"
                                        class="cycle-counts-input"
                                        style="width: 100%"
                                        :value="reason.label"
                                        maxlength="120"
                                        @change="updateReason(reason, { label: $event.target.value })"
                                    />
                                </td>
                                <td class="cycle-counts-code cycle-counts-faint">{{ reason.code }}</td>
                                <td>
                                    <Badge :variant="reason.is_active ? 'success' : 'neutral'" size="sm">{{ reason.is_active ? t('settings.active') : t('settings.inactive') }}</Badge>
                                </td>
                                <td class="cycle-counts-num">
                                    <Button size="xs" variant="ghost" @click="updateReason(reason, { is_active: !reason.is_active })">
                                        {{ reason.is_active ? t('settings.deactivate') : t('settings.activate') }}
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <form class="cycle-counts-inline-form" @submit.prevent="addReason">
                    <label for="cc-new-reason" class="cycle-counts-visually-hidden">{{ t('settings.newReason') }}</label>
                    <input id="cc-new-reason" v-model="newReason.label" class="cycle-counts-input" maxlength="120" :placeholder="t('settings.newReason')" required />
                    <Button type="submit" variant="secondary" :disabled="newReason.processing">{{ t('settings.add') }}</Button>
                </form>
            </Card>

            <Card>
                <h2 class="cycle-counts-section-title">{{ t('settings.teams') }}</h2>
                <p class="cycle-counts-help">{{ t('settings.teamsHelp') }}</p>
                <div v-for="team in teams" :key="team.id" class="cycle-counts-task" style="margin-top: 0.75rem">
                    <template v-if="editing[team.id]">
                        <input v-model="editing[team.id].name" class="cycle-counts-input" maxlength="80" :aria-label="t('settings.teamName')" />
                        <fieldset class="cycle-counts-chips">
                            <legend class="cycle-counts-visually-hidden">{{ t('settings.members') }}</legend>
                            <label v-for="person in counters" :key="person.id" class="cycle-counts-chip" style="padding-right: 0.5rem">
                                <input v-model="editing[team.id].member_ids" type="checkbox" :value="person.id" /> {{ person.name }}
                            </label>
                        </fieldset>
                        <div class="cycle-counts-toolbar">
                            <Button size="sm" @click="saveTeam(team)">{{ t('settings.save') }}</Button>
                        </div>
                    </template>
                    <template v-else>
                        <div class="cycle-counts-task-head">
                            <span class="cycle-counts-task-title">{{ team.name }}</span>
                            <div class="cycle-counts-toolbar">
                                <Button size="xs" variant="ghost" @click="editTeam(team)">{{ t('settings.edit') }}</Button>
                                <Button size="xs" variant="ghost" @click="deleteTeam(team)">{{ t('settings.delete') }}</Button>
                            </div>
                        </div>
                        <div class="cycle-counts-muted">{{ team.members.map((m) => m.name).join(', ') || t('settings.noMembers') }}</div>
                    </template>
                </div>
                <form class="cycle-counts-form" style="margin-top: 1rem" @submit.prevent="addTeam">
                    <div class="cycle-counts-field">
                        <label for="cc-team" class="cycle-counts-label">{{ t('settings.newTeam') }}</label>
                        <input id="cc-team" v-model="newTeam.name" class="cycle-counts-input" maxlength="80" required />
                    </div>
                    <fieldset class="cycle-counts-chips">
                        <legend class="cycle-counts-label">{{ t('settings.members') }}</legend>
                        <label v-for="person in counters" :key="person.id" class="cycle-counts-chip" style="padding-right: 0.5rem">
                            <input v-model="newTeam.member_ids" type="checkbox" :value="person.id" /> {{ person.name }}
                        </label>
                    </fieldset>
                    <p v-if="newTeam.errors.name" class="cycle-counts-error">{{ newTeam.errors.name }}</p>
                    <div><Button type="submit" variant="secondary" :disabled="newTeam.processing">{{ t('settings.addTeam') }}</Button></div>
                </form>
            </Card>
        </div>
    </AppLayout>
</template>
