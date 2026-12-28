'use strict';
(() => {
    const form = document.getElementById('yt-template-form');
    if (!form) return;
    const field = name => form.elements.namedItem(name);
    const channel = field('channel'), agent = field('agent'), stream = field('stream'),
        profile = field('profile'), playlist = field('playlist'), confirm = field('confirm_mapping'),
        token = field('catalog_token'), submit = document.getElementById('yt-template-submit'),
        status = document.getElementById('yt-catalog-status'), reload = document.getElementById('yt-catalog-reload');
    let sequence = 0, controller, loaded = null;
    const options = (select, placeholder, items = []) => {
        select.replaceChildren(new Option(placeholder, ''), ...items.map(item => new Option(item.title, item.id)));
        select.value = '';
    };
    const reset = () => {
        loaded = null;
        token.value = '';
        for (const control of [stream, profile, playlist, confirm, submit]) control.disabled = true;
        options(stream, 'Scegli'); options(profile, 'Scegli'); options(playlist, 'Nessuna');
        confirm.checked = false;
    };
    const matches = data => data && data.channel === channel.value && data.agent === agent.value;
    const validOptions = items => Array.isArray(items) && items.every(item =>
        item && typeof item.id === 'string' && typeof item.title === 'string');
    async function load() {
        const request = ++sequence;
        controller?.abort();
        const abort = new AbortController();
        controller = abort;
        reset();
        status.textContent = 'Caricamento cataloghi…';
        const chosen = {channel: channel.value, agent: agent.value};
        const timeout = setTimeout(() => abort.abort(), 10000);
        try {
            const response = await fetch(form.dataset.catalogUrl, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: abort.signal,
                body: new URLSearchParams({csrf: field('csrf').value, ...chosen})
            });
            if (request !== sequence || !matches(chosen)) return;
            if (response.status === 401 || response.redirected) throw new Error('Sessione scaduta. Ricarica la pagina e accedi nuovamente.');
            if (!response.ok) throw new Error('Cataloghi non disponibili. Verifica le autorizzazioni e riprova.');
            const data = await response.json();
            if (request !== sequence || !matches(chosen)) return;
            if (abort.signal.aborted) throw new Error('Caricamento scaduto. Riprova.');
            if (!matches(data) || !validOptions(data.streams) || !validOptions(data.playlists) ||
                !Array.isArray(data.profiles) || !data.profiles.every(name => typeof name === 'string') ||
                typeof data.ready !== 'boolean' || typeof data.token !== 'string' || !/^[0-9a-f]{64}$/.test(data.token))
                throw new Error('Cataloghi non corrispondenti. Riprova.');
            if (!data.ready || !data.streams.length || !data.profiles.length) {
                status.textContent = [
                    !data.streams.length ? 'Sincronizza le chiavi e playlist del canale selezionato.' : '',
                    !data.profiles.length ? 'Apri OBS sulla regia selezionata per rilevare i profili.' : '',
                    'Poi ricarica i cataloghi.'
                ].filter(Boolean).join(' ');
                return;
            }
            options(stream, 'Scegli', data.streams);
            options(profile, 'Scegli', data.profiles.map(name => ({id: name, title: name})));
            options(playlist, 'Nessuna', data.playlists);
            token.value = data.token;
            loaded = chosen;
            for (const control of [stream, profile, playlist, confirm, submit]) control.disabled = false;
            status.textContent = 'Cataloghi aggiornati: ' + data.streams.length + ' chiavi, ' + data.playlists.length +
                ' playlist, ' + data.profiles.length + ' profili OBS.';
        } catch (error) {
            if (request !== sequence || !matches(chosen)) return;
            reset();
            status.textContent = error.name === 'AbortError' ? 'Caricamento scaduto. Riprova.' :
                'Impossibile caricare i cataloghi. ' + (error.name === 'Error' ? error.message : 'Riprova.');
        } finally {
            clearTimeout(timeout);
        }
    }
    channel.addEventListener('change', load);
    agent.addEventListener('change', load);
    reload.addEventListener('click', load);
    for (const select of [stream, profile]) select.addEventListener('change', () => { confirm.checked = false; });
    form.addEventListener('submit', event => {
        if (!matches(loaded) || !token.value || submit.disabled) {
            event.preventDefault();
            load();
        }
    });
    window.addEventListener('pageshow', event => { if (event.persisted) load(); });
    load();
})();
