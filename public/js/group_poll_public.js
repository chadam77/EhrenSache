import { formatGroupPollOption } from './group_poll_dates.js';

const byId = id => document.getElementById(id);
const token = location.hash.slice(1);
const status = byId('pollStatus');
const datesForm = byId('pollDatesForm');
const datesError = byId('pollDatesError');
const optionsList = byId('pollOptions');
const none = byId('pollNone');
const identityForm = byId('pollIdentityForm');
const identityFields = byId('pollIdentityFields');
const identityError = byId('pollIdentityError');
const groups = byId('pollGroup');
let choices = [];
let revision;

async function request(action, data = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 20000);
    try {
        const response = await fetch('./api/api.php?resource=group_poll_public', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'omit',
            cache: 'no-store',
            signal: controller.signal,
            body: JSON.stringify({ action, token, ...data })
        });
        return { ...(await response.json()), ok: response.ok, status: response.status };
    } finally {
        clearTimeout(timer);
    }
}

async function loadPoll() {
    if (!/^[0-9a-f]{64}$/.test(token)) {
        status.textContent = 'Dieser Abstimmungslink ist ungültig.';
        return;
    }
    try {
        const result = await request('read');
        if (!result.ok) {
            status.textContent = result.message || 'Die Abstimmung konnte nicht geladen werden.';
            return;
        }
        revision = result.data.revision;
        const description = byId('pollDescription');
        description.textContent = result.data.description ?? '';
        description.hidden = !result.data.description;
        byId('pollGroupLabel').textContent = result.data.group_label;
        byId('pollTitle').textContent = result.data.title;
        document.title = result.data.title + ' · EhrenSache';
        for (const [index, option] of result.data.options.entries()) {
            const label = document.createElement('label');
            label.className = 'poll-option';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.value = index;
            label.append(input, document.createTextNode(formatGroupPollOption(option)));
            optionsList.append(label);
        }
        for (const group of result.data.groups) {
            groups.add(new Option(group.name, group.id));
        }
        datesForm.hidden = false;
        status.textContent = '';
    } catch {
        status.textContent = 'Die Abstimmung konnte nicht geladen werden. Bitte lade die Seite erneut.';
    }
}

datesForm.addEventListener('change', event => {
    datesError.textContent = '';
    if (event.target === none && none.checked) {
        for (const input of optionsList.querySelectorAll('input:checked')) input.checked = false;
    } else if (optionsList.contains(event.target) && event.target.checked) {
        none.checked = false;
    }
});

datesForm.addEventListener('submit', event => {
    event.preventDefault();
    choices = [...optionsList.querySelectorAll('input:checked')].map(input => Number(input.value));
    if (!choices.length && !none.checked) {
        datesError.textContent = 'Bitte wähle passende Termine oder „Keiner der Termine passt“.';
        return;
    }
    datesForm.hidden = true;
    identityForm.hidden = false;
    groups.focus();
});

byId('pollBack').addEventListener('click', () => {
    identityError.textContent = '';
    identityForm.hidden = true;
    datesForm.hidden = false;
    datesForm.querySelector('input')?.focus();
});

identityForm.addEventListener('submit', async event => {
    event.preventDefault();
    identityError.textContent = '';
    identityFields.disabled = true;
    try {
        const result = await request('vote', {
            choices,
            revision,
            group_id: Number(groups.value),
            first_name: byId('pollFirstName').value,
            last_name: byId('pollLastName').value
        });
        if (result.ok) {
            identityForm.reset();
            identityForm.hidden = true;
            status.textContent = 'Deine Stimme wurde gespeichert.';
        } else if (result.status === 410 || result.reload) {
            identityForm.hidden = true;
            status.textContent = result.message;
        } else {
            identityError.textContent = result.message || 'Deine Stimme konnte nicht gespeichert werden.';
        }
    } catch {
        identityError.textContent = 'Der Server hat die Abgabe nicht bestätigt. Bitte versuche es erneut.';
    } finally {
        identityFields.disabled = false;
    }
});

loadPoll();
