import { apiCall } from './api.js';
import { showToast, showConfirm } from './ui.js';
import { registerActions } from './actions.js';
import { formatGroupPollDate, formatGroupPollOption } from '../group_poll_dates.js';

const resource = 'group_polls';
const maxOptions = 50;
const creationDateFormat = new Intl.DateTimeFormat('de-DE', {
    day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'Europe/Berlin'
});
let view;
let resultRequest = 0;
let listRequest = 0;
let editRequest = 0;
let availableGroups = [];
let editing = null;
let resultsTrigger = null;

function node(tag, label) {
    const element = document.createElement(tag);
    if (label !== undefined) element.textContent = label;
    return element;
}

function dateField(labelText, name, type, value, required = false) {
    const field = node('div');
    field.className = 'form-group';
    const label = node('label', labelText);
    const input = node('input');
    input.type = type;
    input.name = name;
    input.value = value ?? '';
    input.required = required;
    label.append(input);
    field.append(label);
    return field;
}

function addDateRow(option = {}) {
    const row = node('div');
    row.className = 'poll-date-row';
    const date = dateField('Datum*', 'date', 'date', option.date, true);
    const time = dateField('Startzeit (optional)', 'time', 'time', option.time);
    const end = dateField('Endzeit (optional)', 'end_time', 'time', option.end_time);
    const timeInput = time.querySelector('input');
    const endInput = end.querySelector('input');
    endInput.min = timeInput.value;
    timeInput.addEventListener('change', () => { endInput.min = timeInput.value; });
    const remove = node('button', '🗑');
    remove.type = 'button';
    remove.className = 'action-btn btn-icon btn-delete';
    remove.title = 'Terminvorschlag entfernen';
    remove.setAttribute('aria-label', remove.title);
    remove.addEventListener('click', () => {
        row.remove();
        updateDateControls();
        view.addDate.focus();
    });
    row.append(date, time, end, remove);
    view.dates.append(row);
    updateDateControls();
    return date.querySelector('input');
}

function updateDateControls() {
    const rows = [...view.dates.children];
    view.addDate.disabled = rows.length >= maxOptions;
    for (const row of rows) row.querySelector('button').disabled = rows.length === 1;
}

function setSaving(saving) {
    view.formFields.disabled = saving;
    view.publish.disabled = saving || !view.groups.querySelector('input');
    view.cancel.disabled = saving;
    view.createModal.querySelector('.close-modal').disabled = saving;
}

function renderGroups(selectedGroups = []) {
    const checked = new Set(selectedGroups.map(group => group.id));
    const groups = new Map(availableGroups.map(group => [group.id, group]));
    for (const group of selectedGroups) {
        if (!groups.has(group.id)) groups.set(group.id, group);
    }
    view.groups.replaceChildren();
    for (const group of groups.values()) {
        const label = node('label');
        const checkbox = node('input');
        checkbox.type = 'checkbox';
        checkbox.value = group.id;
        checkbox.checked = checked.has(group.id);
        label.append(checkbox, document.createTextNode(group.name));
        view.groups.append(label);
    }
    if (!groups.size) view.groups.append(node('p', 'Lege zuerst eine Gruppe im Dashboard an.'));
}

function pollButton(poll, icon, variant, label, action) {
    const button = node('button', icon);
    button.type = 'button';
    button.className = 'action-btn btn-icon ' + variant;
    button.dataset.action = action;
    button.dataset.id = poll.id;
    button.title = label;
    button.setAttribute('aria-label', label + ' für ' + poll.title);
    return button;
}

function renderListMessage(message) {
    const cell = node('td', message);
    cell.className = 'loading';
    cell.colSpan = 6;
    cell.setAttribute('role', 'status');
    const row = node('tr');
    row.append(cell);
    view.list.replaceChildren(row);
}

function renderPollList(polls) {
    if (!polls.length) {
        renderListMessage('Es gibt noch keine Gruppenabstimmungen.');
        return;
    }
    const rows = document.createDocumentFragment();
    for (const poll of polls) {
        const row = node('tr');
        const title = node('td', poll.title);
        const created = node('td');
        if (poll.created_at) {
            const date = node('time', creationDateFormat.format(new Date(poll.created_at)));
            date.dateTime = poll.created_at;
            created.append(date);
        } else {
            created.textContent = 'Unbekannt';
        }
        const creator = node('td', poll.creator_name || 'Unbekannt');
        const status = node('td');
        const expired = Boolean(Number(poll.expired));
        const badge = node('span', expired ? 'Beendet' : 'Offen');
        badge.className = 'status-badge ' + (expired ? 'poll-ended' : 'status-approved');
        status.append(badge);
        const actions = node('td');
        actions.className = 'actions-cell';
        actions.append(pollButton(poll, '📊', 'btn-view', 'Auswertung', 'open-group-poll-results'));
        if (!Number(poll.edit_locked)) {
            actions.append(pollButton(poll, '✏️', 'btn-edit', 'Bearbeiten', 'open-group-poll-edit'));
        }
        const remove = pollButton(poll, '🗑', 'btn-delete', 'Löschen', 'delete-group-poll');
        remove.dataset.title = poll.title;
        actions.append(remove);
        const responses = node('td', String(poll.response_count ?? '–'));
        row.append(title, created, creator, status, responses, actions);
        rows.append(row);
    }
    view.list.replaceChildren(rows);
}

function selectResultTab(tab) {
    for (const candidate of view.resultTabs) {
        const selected = candidate === tab;
        candidate.setAttribute('aria-selected', String(selected));
        candidate.tabIndex = selected ? 0 : -1;
        document.getElementById(candidate.getAttribute('aria-controls')).hidden = !selected;
    }
}

function handleResultTabKeys(event) {
    const index = view.resultTabs.indexOf(event.target);
    if (index < 0) return;
    let target;
    if (event.key === 'Home') {
        target = view.resultTabs[0];
    } else if (event.key === 'End') {
        target = view.resultTabs.at(-1);
    } else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        const step = event.key === 'ArrowLeft' ? -1 : 1;
        const length = view.resultTabs.length;
        target = view.resultTabs[(index + step + length) % length];
    } else {
        return;
    }
    event.preventDefault();
    selectResultTab(target);
    target.focus();
}

function renderPollNames(poll) {
    const list = document.createDocumentFragment();
    for (const group of poll.groups) {
        const panel = node('section');
        panel.className = 'data-table poll-result-group';
        panel.append(node('h2', group.name));

        const responses = group.responses ?? [];
        if (!responses.length) {
            panel.append(node('p', 'Keine Rückmeldungen'));
            list.append(panel);
            continue;
        }

        const dates = poll.options.map(option => ({ label: formatGroupPollOption(option), names: [] }));
        const none = { label: 'Keiner der Termine passt', names: [] };
        for (const response of responses) {
            for (const index of response.choices) {
                dates[index]?.names.push(response.name);
            }
            if (!response.choices.length) none.names.push(response.name);
        }
        dates.push(none);
        for (const date of dates) {
            if (!date.names.length) continue;
            const section = node('section');
            section.className = 'poll-result-date';
            const names = node('ul');
            names.append(...date.names.map(name => node('li', name)));
            section.append(node('h3', date.label), names);
            panel.append(section);
        }
        list.append(panel);
    }
    view.namesList.replaceChildren(list);
}

function responseCountLabel(count) {
    return count + (count === 1 ? ' Rückmeldung' : ' Rückmeldungen');
}

function renderPollResults(poll) {
    renderPollNames(poll);
    selectResultTab(view.resultTabs[0]);
    const total = poll.groups.reduce((sum, group) => sum + Number(group.answered), 0);
    view.responseTotal.textContent = responseCountLabel(total) + ' insgesamt';
    const url = new URL('./gruppenabstimmung.html', window.location.href);
    url.search = '';
    url.hash = poll.token;
    view.heading.textContent = 'Auswertung · ' + poll.title;
    view.resultDescription.textContent = poll.description ?? '';
    view.resultDescription.hidden = !poll.description;
    const date = formatGroupPollDate(poll.last_date);
    view.status.textContent = poll.expired ? 'Beendet am ' + date : 'Offen bis einschließlich ' + date;
    view.linkBox.hidden = poll.expired;
    view.link.value = poll.expired ? '' : url.href;

    const table = node('table');
    const head = node('thead');
    const header = node('tr');
    const proposalHeader = node('th', 'Terminvorschlag');
    proposalHeader.scope = 'col';
    header.append(proposalHeader);
    const maxima = poll.groups.map(group => Math.max(...group.counts));
    for (const group of poll.groups) {
        const groupHeader = node('th', group.name);
        groupHeader.scope = 'col';
        const answered = node('small', responseCountLabel(group.answered));
        answered.className = 'poll-count-label';
        groupHeader.append(answered);
        header.append(groupHeader);
    }
    head.append(header);
    const body = node('tbody');
    for (const [index, option] of poll.options.entries()) {
        const row = node('tr');
        const proposal = node('th', formatGroupPollOption(option));
        proposal.scope = 'row';
        row.append(proposal);
        for (const [groupIndex, group] of poll.groups.entries()) {
            const count = group.counts[index];
            const cell = node('td', String(count));
            if (count > 0 && count === maxima[groupIndex]) {
                cell.className = 'poll-best-result';
                cell.setAttribute('aria-label', count + ' Zusagen, höchste Anzahl in dieser Gruppe');
            }
            row.append(cell);
        }
        body.append(row);
    }
    table.append(head, body);
    view.results.replaceChildren(table);
    view.message.hidden = true;
    view.detail.hidden = false;
}

function showList(restoreFocus = false) {
    ++resultRequest;
    view.resultsPage.hidden = true;
    view.listPage.hidden = false;
    if (restoreFocus) {
        const button = resultsTrigger?.isConnected ? resultsTrigger : view.openCreate;
        button.focus();
    }
}

async function openResults(id, trigger = null) {
    const request = ++resultRequest;
    resultsTrigger = trigger;
    view.listPage.hidden = true;
    view.resultsPage.hidden = false;
    view.heading.textContent = 'Auswertung';
    view.detail.hidden = true;
    view.link.value = '';
    view.message.hidden = false;
    view.message.textContent = 'Auswertung wird geladen …';
    view.heading.focus();
    const result = await apiCall(resource, 'GET', null, { id });
    if (request !== resultRequest) return;
    if (!result?.success) {
        view.message.textContent = result?.message || 'Die Auswertung konnte nicht geladen werden.';
        return;
    }
    renderPollResults(result.data);
}

function showEditor(poll = null) {
    editing = poll;
    view.form.reset();
    view.editorHeading.textContent = poll ? 'Gruppenabstimmung bearbeiten' : 'Neue Gruppenabstimmung';
    view.title.value = poll?.title ?? '';
    view.description.value = poll?.description ?? '';
    view.createError.textContent = '';
    renderGroups(poll?.groups);
    view.dates.replaceChildren();
    const options = poll?.options ?? [{}];
    for (const option of options) addDateRow(option);
    view.legacyDateHint.hidden = !options.some(option => option.end_date);
    setSaving(false);
    if (!view.createModal.open) view.createModal.showModal();
}

async function openEditor(id, button) {
    const request = ++editRequest;
    button.disabled = true;
    try {
        const result = await apiCall(resource, 'GET', null, { id });
        if (request === editRequest && result?.success && view.section.classList.contains('active')) {
            if (result.data.edit_locked) {
                showToast('Diese Abstimmung ist nach der ersten Rückmeldung für Änderungen gesperrt.', 'info');
                await loadList();
                return;
            }
            showEditor(result.data);
        }
    } finally {
        button.disabled = false;
    }
}

async function publishPoll(event) {
    event.preventDefault();
    if (view.formFields.disabled) return;
    const groupIds = [...view.groups.querySelectorAll('input:checked')].map(input => Number(input.value));
    if (!groupIds.length) {
        view.createError.textContent = 'Bitte wähle mindestens eine Gruppe aus.';
        view.groups.querySelector('input')?.focus();
        return;
    }
    const options = [...view.dates.children].map(row => ({
        date: row.querySelector('[name="date"]').value,
        time: row.querySelector('[name="time"]').value || null,
        end_time: row.querySelector('[name="end_time"]').value || null
    }));
    const poll = editing;
    const data = { title: view.title.value, description: view.description.value, group_ids: groupIds, options };
    setSaving(true);
    view.createError.textContent = '';
    let result;
    try {
        result = poll
            ? await apiCall(resource, 'PUT', { ...data, revision: poll.revision }, { id: poll.id })
            : await apiCall(resource, 'POST', data);
    } finally {
        setSaving(false);
    }
    if (!result?.success) {
        view.createError.textContent = result?.message || 'Die Abstimmung konnte nicht gespeichert werden.';
        return;
    }
    view.createModal.close();
    showToast(poll ? 'Änderungen gespeichert' : 'Gruppenabstimmung angelegt', 'success');
    const loadingList = loadList();
    await openResults(result.id);
    await loadingList;
}

async function deletePoll(button) {
    button.disabled = true;
    try {
        const confirmed = await showConfirm(
            `„${button.dataset.title}“ endgültig löschen? Alle Rückmeldungen werden gelöscht und der Link wird ungültig.`,
            'Gruppenabstimmung löschen'
        );
        if (!confirmed) return;

        ++editRequest;
        const result = await apiCall(resource, 'DELETE', null, { id: Number(button.dataset.id) });
        if (result?.success) {
            showToast('Gruppenabstimmung gelöscht', 'success');
            await loadList();
        }
    } finally {
        button.disabled = false;
    }
}

async function copyLink() {
    if (!view.link.value) return;
    try {
        await navigator.clipboard.writeText(view.link.value);
        showToast('Abstimmungslink kopiert', 'success');
    } catch {
        view.link.select();
        showToast('Der Link ist markiert und kann kopiert werden.', 'info');
    }
}

function initialize() {
    const byId = id => document.getElementById(id);
    view = {
        section: byId('gruppenabstimmungen'),
        list: byId('groupPollList'), refresh: byId('groupPollRefresh'), openCreate: byId('groupPollOpenCreate'),
        listPage: byId('groupPollListPage'), resultsPage: byId('groupPollResultsPage'),
        createModal: byId('groupPollCreateModal'), editorHeading: byId('groupPollCreateTitle'),
        form: byId('groupPollForm'), formFields: byId('groupPollFormFields'), title: byId('groupPollTitle'),
        description: byId('groupPollDescription'), resultDescription: byId('groupPollResultDescription'),
        groups: byId('groupPollGroups'),
        dates: byId('groupPollDates'), addDate: byId('groupPollAddDate'),
        legacyDateHint: byId('groupPollLegacyDateHint'),
        publish: byId('groupPollPublish'), cancel: byId('groupPollCancel'),
        createError: byId('groupPollCreateError'), detail: byId('groupPollDetail'), message: byId('groupPollMessage'),
        heading: byId('groupPollHeading'), status: byId('groupPollStatus'), linkBox: byId('groupPollLinkBox'),
        link: byId('groupPollLink'), results: byId('groupPollResults'),
        responseTotal: byId('groupPollResponseTotal'),
        resultTabs: [...byId('groupPollResultTabs').querySelectorAll('[role="tab"]')],
        namesList: byId('groupPollNamesList')
    };
    for (const tab of view.resultTabs) {
        tab.addEventListener('click', () => selectResultTab(tab));
    }
    byId('groupPollResultTabs').addEventListener('keydown', handleResultTabKeys);
    view.form.addEventListener('submit', publishPoll);
    view.createModal.addEventListener('cancel', event => {
        if (view.formFields.disabled) event.preventDefault();
    });
}

async function loadList() {
    const request = ++listRequest;
    view.refresh.disabled = true;
    view.openCreate.disabled = true;
    renderListMessage('Gruppenabstimmungen werden geladen …');
    const result = await apiCall(resource);
    if (request !== listRequest) return;
    view.refresh.disabled = false;
    if (!result?.success) {
        renderListMessage(result?.message || 'Die Gruppenabstimmungen konnten nicht geladen werden.');
        return;
    }
    const { groups, polls } = result.data;
    availableGroups = groups;
    renderPollList(polls);
    view.openCreate.disabled = false;
}

export async function showGroupPollSection() {
    if (!view) initialize();
    ++editRequest;
    showList();
    await loadList();
}

registerActions({
    'refresh-group-polls': () => showGroupPollSection(),
    'open-group-poll-create': () => {
        ++editRequest;
        showEditor();
    },
    'open-group-poll-edit': button => openEditor(Number(button.dataset.id), button),
    'delete-group-poll': deletePoll,
    'close-group-poll-create': () => {
        if (!view.formFields.disabled) view.createModal.close();
    },
    'add-group-poll-date': () => addDateRow().focus(),
    'open-group-poll-results': button => {
        ++editRequest;
        return openResults(Number(button.dataset.id), button);
    },
    'close-group-poll-results': () => showList(true),
    'copy-group-poll-link': () => copyLink()
});
