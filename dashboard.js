(() => {
    const observation = window.wpbbRenderObservation;
    if (observation) {
        let errors = 0;
        const countError = () => { errors = Math.min(100, errors + 1); };
        window.addEventListener('error', countError);
        window.addEventListener('unhandledrejection', countError);
        const record = async () => {
            const navigation = performance.getEntriesByType('navigation')[0];
            const body = new URLSearchParams({
                action: 'wpbb_browser_record',
                _wpnonce: observation.nonce,
                ticket: observation.ticket,
                route: observation.page,
                load_ms: Math.min(180000, Math.round(navigation?.loadEventEnd || 0)),
                status: navigation?.responseStatus || 0,
                main: Number(Boolean(document.querySelector('main, [role="main"]'))),
                title: Number(Boolean(document.title.trim())),
                errors,
            });
            try {
                await fetch(observation.endpoint, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' });
            } finally {
                window.location.replace(observation.returnTo);
            }
        };
        window.addEventListener('load', () => window.setTimeout(record, 0), { once: true });
        return;
    }

    const root = document.querySelector('.wpbb-wrap');
    if (!root) return;
    const plugins = root.querySelector('[data-wpbb-plugins]');
    if (plugins) {
        const search = plugins.querySelector('[data-wpbb-plugin-search]');
        const filter = plugins.querySelector('[data-wpbb-plugin-filter]');
        const sort = plugins.querySelector('[data-wpbb-plugin-sort]');
        const list = plugins.querySelector('[data-wpbb-plugin-list]');
        const update = () => {
            const name = search.value.trim().toLocaleLowerCase();
            const items = [...list.children];
            items.sort((a, b) => (sort.value === 'cost' ? Number(b.dataset.cost) - Number(a.dataset.cost) : 0)
                || a.dataset.wpbbPlugin.localeCompare(b.dataset.wpbbPlugin));
            for (const item of items) {
                item.hidden = !item.dataset.wpbbPlugin.toLocaleLowerCase().includes(name)
                    || Boolean(filter.value && !item.dataset.flags.split(' ').includes(filter.value));
                list.append(item);
            }
        };
        search.addEventListener('input', update);
        filter.addEventListener('change', update);
        sort.addEventListener('change', update);
    }

    const operations = [...root.querySelectorAll('[data-wpbb-operation]')];
    const primary = operations[0];
    const view = root.querySelector('[data-wpbb-live]')?.dataset.wpbbLive;
    const sleep = (delay) => new Promise(resolve => window.setTimeout(resolve, delay));
    const submitControl = '[type="submit"]';
    let working = false;
    let refreshing = false;
    let runningOperation = null;
    let activityRevision = 0;
    const inspectedRoutes = new Set();

    const send = async (form, command, id = '', includeView = false, signal) => {
        if (command !== 'status') activityRevision += 1;
        const body = new URLSearchParams(new FormData(form));
        body.set('wpbb_json', '1');
        body.set('command', command);
        if (id) body.set('job_id', id);
        if (includeView && view) body.set('wpbb_view', view);
        const response = await fetch(form.getAttribute('action'), { method: 'POST', body, credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal });
        const result = await response.json();
        if (!response.ok && !(response.status === 409 && result.state === 'running' && result.id)) {
            throw new Error(response.status === 403 ? 'Your session could not be verified. Reopen this page and try again.'
                : 'The server could not continue this check. Review the current status and try again.');
        }
        return result;
    };

    const activityBar = root.querySelector('[data-wpbb-activity]');
    const statusForm = activityBar?.querySelector('form');
    const paintActivity = (line, activity) => {
        if (!line || !activity) return;
        line.dataset.activityState = activity.state;
        const text = line.lastElementChild;
        if (text.textContent !== activity.text) text.textContent = activity.text;
    };
    const paintActivityBox = (box, rows) => {
        if (!box || !Array.isArray(rows)) return;
        const active = rows.find(row => row.state === 'working');
        const list = box.firstElementChild;
        const entries = new Map(Array.from(list.children, node => [node.dataset.activityId, node]));
        const labels = JSON.parse(box.dataset.activityLabels);
        const completed = rows.filter(row => ['complete', 'warning', 'failed'].includes(row.state));
        const visible = active ? [active, ...completed] : completed;
        for (const [id, node] of entries) {
            if (node.dataset.activityState === 'working' && !visible.some(row => row.id === id)) {
                node.remove();
                entries.delete(id);
            }
        }
        let next = list.firstElementChild;
        let changed = false;
        for (const row of visible) {
            let entry = entries.get(row.id);
            if (entry?.dataset.activityState === 'complete' && row.state === 'working') continue;
            if (!entry) {
                entry = document.createElement('li');
                entry.className = 'wpbb-activity-entry';
                entry.dataset.activityId = row.id;
                const icon = document.createElement('span');
                icon.className = 'wpbb-activity-icon';
                icon.setAttribute('aria-hidden', 'true');
                const state = document.createElement('span');
                state.className = 'screen-reader-text';
                entry.append(icon, state, document.createElement('span'));
            }
            const text = row.text + (row.state === 'working' ? labels.workingSuffix : '');
            if (entry.dataset.activityState !== row.state || entry.lastElementChild.textContent !== text) {
                entry.dataset.activityState = row.state;
                entry.children[1].textContent = (labels[row.state] || '') + ': ';
                entry.lastElementChild.textContent = text;
                changed = true;
            }
            if (entry !== next) list.insertBefore(entry, next);
            next = entry.nextElementSibling;
        }
        if (changed) box.scrollTop = 0;
    };

    const pauseActivity = (box) => {
        for (const row of box?.querySelectorAll('[data-activity-state="working"]') || []) {
            row.remove();
        }
    };
    const syncExport = (result) => {
        const control = root.querySelector('[data-wpbb-scan-export]');
        if (!control || result.type !== 'scan') return;
        const enabled = result.state === 'complete';
        control.hidden = false;
        const active = control.querySelector('[data-wpbb-export-enabled]');
        const disabled = control.querySelector('[data-wpbb-export-disabled]');
        if (active) { active.hidden = !enabled; if (!enabled) active.open = false; }
        if (disabled) disabled.hidden = enabled;
    };

    const paintStatus = (result, panel = runningOperation?.panel || primary?.querySelector('[data-wpbb-job]')) => {
        paintActivity(activityBar?.querySelector('[data-wpbb-global-activity]'), result.headerActivity || result.activity);
        if (panel?.dataset.jobId !== result.id) return;
        syncExport(result);
        const plan = panel.querySelector('[data-wpbb-scan-plan]');
        if (plan) plan.textContent = result.planText || '';
        const progress = panel.querySelector('progress');
        if (result.done < progress.value) return;
        progress.max = Math.max(1, result.total);
        progress.value = result.done;
        panel.querySelector('[data-wpbb-progress-counts]').textContent = result.total > 0
            ? `${result.done} of ${result.total} checks complete` : '';
        paintActivityBox(panel.querySelector('[data-wpbb-local-activity]'), result.activityRows);
    };
    const activePollInterval = 850;
    let activityPollTimer;
    const pollActivity = async () => {
        activityPollTimer = undefined;
        let delay = 4000;
        if (!document.hidden) {
            const revision = activityRevision;
            const controller = new AbortController();
            const timer = window.setTimeout(() => controller.abort(), 4500);
            try {
                const result = await send(statusForm, 'status', '', false, controller.signal);
                if (revision === activityRevision) paintStatus(result);
                if (result.state === 'running' || result.headerActivity?.state === 'working') delay = activePollInterval;
            } catch {
                if (revision === activityRevision) {
                    const line = activityBar.querySelector('[data-wpbb-global-activity]');
                    paintActivity(line, { state: 'warning', text: activityBar.dataset.wpbbUnavailable });
                    const panel = runningOperation?.panel || primary?.querySelector('[data-wpbb-job]');
                    pauseActivity(panel?.querySelector('[data-wpbb-local-activity]'));
                    for (const box of root.querySelectorAll('[data-wpbb-native-activity]')) pauseActivity(box);
                }
            } finally {
                window.clearTimeout(timer);
            }
        }
        activityPollTimer = window.setTimeout(pollActivity, runningOperation ? activePollInterval : delay);
    };
    if (statusForm) pollActivity();

    const paint = (panel, result, intervene = false) => {
        activityRevision += 1;
        const checking = result.state === 'running';
        const saving = result.state === 'save_failed';
        const messages = {
            running: result.type === 'optimize' ? 'Investigating eligible improvements…' : 'Analyzing your website…',
            complete: result.type === 'optimize' ? 'Investigation complete.' : 'Analysis complete.',
            save_failed: 'The results could not be saved. Retry saving to recover them.',
            cancelled: 'The check was cancelled. Your last completed results are still available.',
            interrupted: 'The check stopped. Your last completed results are still available.',
            expired: 'The check expired. Start a new analysis to get current results.',
            idle: 'Ready to analyze your website.',
        };
        panel.hidden = false;
        panel.dataset.state = result.state;
        panel.dataset.kind = result.type;
        if (result.type === 'scan') {
            syncExport(result);
        }
        const stoppedDownload = panel.querySelector('[data-wpbb-stopped-download]');
        if (stoppedDownload) {
            stoppedDownload.hidden = !result.stoppedScanUrl;
            stoppedDownload.querySelector('a').href = result.stoppedScanUrl || '';
        }
        const progress = panel.querySelector('progress');
        if (panel.dataset.jobId !== result.id) {
            progress.value = 0;
            if (result.type === 'scan') {
                panel.querySelector('[data-wpbb-local-activity] > ol')?.replaceChildren();
            }
        }
        panel.dataset.jobId = result.id;
        const stage = root.querySelector('[data-wpbb-flow]');
        if (stage && checking) stage.textContent = result.type === 'optimize' ? 'Investigation' : 'Analyzing';
        const message = panel.querySelector('[data-wpbb-progress-message]');
        const restarted = checking && result.done === 0 && result.message?.startsWith('A scan input changed during sampling.');
        message.hidden = !intervene && !restarted && (checking || result.state === 'complete');
        message.textContent = intervene && !saving
            ? 'The check needs your help to continue. Choose Resume.' : (result.state === 'interrupted' && result.message)
                || (restarted && result.message) || messages[result.state] || messages.interrupted;
        progress.hidden = !checking;
        paintStatus(result, panel);
        const actions = panel.querySelector('.wpbb-job-actions');
        actions.hidden = !checking && !saving;
        actions.querySelector('[data-wpbb-resume]').hidden = !intervene && !saving;
        for (const input of actions.querySelectorAll('[name="job_id"]')) input.value = result.id;
        actions.querySelector('[data-wpbb-command="step"] input[type="submit"]').value = saving ? 'Retry saving' : 'Resume';
        actions.querySelector('[data-wpbb-command="cancel"] input[type="submit"]').value = saving ? 'Discard pending results' : 'Cancel';
    };

    const updateRegion = (next) => {
        const current = root.querySelector('[data-wpbb-live]');
        if (!current || !next || current.dataset.wpbbLive !== next.dataset.wpbbLive) return false;
        const restoreFocus = current.contains(document.activeElement);
        const open = [...current.querySelectorAll('details')].filter(item => item.open)
            .map(item => item.querySelector('summary')?.textContent);
        next.querySelectorAll('details').forEach(item => {
            if (open.includes(item.querySelector('summary')?.textContent)) item.open = true;
        });
        const serialize = (node) => {
            const copy = node.cloneNode(true);
            copy.querySelectorAll('[name="_wpnonce"]').forEach(input => input.remove());
            return copy.innerHTML;
        };
        if (serialize(current) === serialize(next)) return true;
        if (restoreFocus && document.activeElement.matches('input:not([type="submit"]), select, textarea')) return false;
        if (next.querySelector('.wpbb-analysis-result')) {
            const assessment = current.closest('.wpbb-owner-scan');
            const heading = assessment?.querySelector('h2');
            if (heading) heading.textContent = 'Website assessment';
            assessment?.querySelector('[data-wpbb-welcome]')?.remove();
        }
        const activityBoxes = new Map([...next.querySelectorAll('[data-wpbb-item-activity]')].map(box =>
            [box.closest('[data-wpbb-opportunity-key]')?.dataset.wpbbOpportunityKey, box]));
        const scroll = new Map();
        for (const box of current.querySelectorAll('[data-wpbb-item-activity]')) {
            const incoming = activityBoxes.get(box.closest('[data-wpbb-opportunity-key]')?.dataset.wpbbOpportunityKey);
            if (incoming && box.innerHTML === incoming.innerHTML) scroll.set(incoming, box.scrollTop);
        }
        const focusedKey = document.activeElement?.matches('[data-wpbb-item-activity]')
            ? document.activeElement.closest('[data-wpbb-opportunity-key]')?.dataset.wpbbOpportunityKey : null;
        current.replaceWith(next);
        for (const [box, position] of scroll) box.scrollTop = position;
        if (focusedKey && activityBoxes.has(focusedKey)) {
            activityBoxes.get(focusedKey).focus({ preventScroll: true });
        } else if (restoreFocus) {
            const heading = next.querySelector('h2');
            if (heading) {
                heading.tabIndex = -1;
                heading.focus({ preventScroll: true });
            }
        }
        return true;
    };

    const refresh = async (form = primary?.querySelector('form'), force = false) => {
        if (!view || !form || refreshing || (working && !force)) return;
        refreshing = true;
        try {
            const result = await send(form, 'status', '', true);
            paintStatus(result);
            const page = new DOMParser().parseFromString(result.html || '', 'text/html');
            updateRegion(page.querySelector('[data-wpbb-live]'));
        } finally {
            refreshing = false;
        }
    };

    const run = async (form, panel, command, id = '') => {
        if (working || refreshing) return;
        working = true;
        if (command === 'scan') {
            syncExport({type: 'scan', state: 'running'});
        }
        const operation = { panel, stop: null };
        runningOperation = operation;
        const cancelControl = panel.querySelector('[data-wpbb-command="cancel"] input[type="submit"]');
        const controls = [...root.querySelectorAll('[data-wpbb-operation] ' + submitControl)]
            .filter(control => control !== cancelControl);
        controls.forEach(control => { control.disabled = true; });
        panel.hidden = false;
        let last = id ? { id, type: panel.dataset.kind, state: 'running', done: 0, total: 0 } : null;
        try {
            last = await send(form, command, id);
            paint(panel, last);
            if (last.state === 'running' && activityPollTimer !== undefined) {
                window.clearTimeout(activityPollTimer);
                activityPollTimer = window.setTimeout(pollActivity, activePollInterval);
            }
            let stalls = 0;
            while (last.state === 'running' && command !== 'cancel') {
                const previous = last;
                await sleep(550);
                if (operation.stop) {
                    last = await send(operation.stop, 'cancel', previous.id);
                    paint(panel, last, last.state === 'running');
                    break;
                }
                try {
                    last = await send(form, 'step', previous.id);
                } catch (error) {
                    const current = await send(form, 'status');
                    if (current.id === previous.id || !current.activityRows?.some(row => row.id.startsWith(previous.id + ':'))) throw error;
                    last = current;
                }
                stalls = last.id === previous.id && last.done === previous.done ? stalls + 1 : 0;
                paint(panel, last);
                if (last.type !== previous.type) await refresh(form, true);
                if (!operation.stop && stalls >= 28) {
                    paint(panel, last, true);
                    return;
                }
            }
            await refresh(form, true);
            if (command === 'cancel' && last.state === 'running') paint(panel, last, true);
            if (last.state === 'complete' && view !== 'assessment') {
                const result = panel.querySelector('[data-wpbb-inline-result]');
                result.textContent = last.verified ? `${last.verified} changes verified.`
                    : last.awaiting ? `${last.awaiting} changes need browser verification.` : 'Results are ready below.';
            }
        } catch (error) {
            if (last?.id && last.state === 'running') paint(panel, last, true);
            else {
                panel.querySelector('.wpbb-job-actions').hidden = true;
                const message = panel.querySelector('[data-wpbb-progress-message]');
                message.hidden = false;
                message.textContent = error.message || 'The check stopped. Try again.';
            }
        } finally {
            controls.forEach(control => { control.disabled = false; });
            cancelControl.disabled = false;
            runningOperation = null;
            working = false;
        }
    };

    const checkPendingPolicies = async () => {
        let checked = false;
        for (const marker of root.querySelectorAll('[data-wpbb-policy-check]')) {
            const target = new URL(marker.dataset.wpbbPolicyCheck, location.origin);
            if (target.origin !== location.origin || inspectedRoutes.has(target.pathname)) continue;
            inspectedRoutes.add(target.pathname);
            try {
                const result = await fetch(target, { credentials: 'omit', cache: 'no-store', redirect: 'error' });
                if (!result.ok) throw new Error();
                checked = true;
            } catch {
                marker.textContent = 'The page check stopped. Review or undo the change in this panel.';
            }
        }
        return checked;
    };

    const checkRendering = (form) => {
        const route = form.elements.route.value;
        const result = form.nextElementSibling;
        if (working || refreshing || result?.dataset.wpbbBrowserResult !== route) return;
        const control = form.querySelector(submitControl);
        const frame = document.createElement('iframe');
        frame.name = 'wpbb-rendering-check';
        frame.title = 'Website browser check';
        frame.className = 'wpbb-check-frame';
        frame.setAttribute('aria-hidden', 'true');
        frame.tabIndex = -1;
        const box = result.querySelector('[data-wpbb-browser-activity]');
        const browserActivity = (state, text) => paintActivityBox(box, [{id: 'render-check', state, text}]);
        browserActivity('waiting', 'Waiting for the browser check to start.');
        const previousTarget = form.getAttribute('target');
        let started = false;
        const cleanup = () => {
            window.clearTimeout(timeout);
            frame.remove();
            if (previousTarget === null) form.removeAttribute('target');
            else form.setAttribute('target', previousTarget);
            control.disabled = false;
            working = false;
        };
        const timeout = window.setTimeout(() => {
            paintActivityBox(box, []);
            const notice = document.createElement('p');
            notice.setAttribute('role', 'status');
            notice.textContent = 'This browser check did not finish. You can try again.';
            result.replaceChildren(box, notice);
            cleanup();
        }, 30000);
        frame.addEventListener('load', () => {
            if (!started) {
                started = true;
                form.target = frame.name;
                browserActivity('working', 'Checking page rendering in your browser');
                HTMLFormElement.prototype.submit.call(form);
                return;
            }
            try {
                const url = new URL(frame.contentWindow.location.href);
                if (url.origin !== location.origin || url.pathname !== location.pathname
                    || url.searchParams.get('page') !== 'wpblackbox' || url.searchParams.get('tab') !== 'performance') return;
                const updated = [...frame.contentDocument.querySelectorAll('[data-wpbb-browser-result]')]
                    .find(item => item.dataset.wpbbBrowserResult === route && item.querySelector('[data-wpbb-browser-outcome]'));
                if (!updated) return;
                result.replaceWith(updated.cloneNode(true));
                cleanup();
            } catch {
                // Unavailable or cross-origin pages never supply a result to the dashboard.
            }
        });
        working = true;
        control.disabled = true;
        root.append(frame);
    };

    const inlineActions = new Set([
        'wpbb_policy_activate', 'wpbb_policy_disable', 'wpbb_adaptive_toggle', 'wpbb_native_correction',
        'wpbb_startup', 'wpbb_uninstall_retention',
        'wpbb_database_maintenance', 'wpbb_scoped_browser_queue',
    ]);

    root.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!form.matches('form')) return;
        if (form.matches('[data-wpbb-command]')) {
            event.preventDefault();
            const panel = form.closest('[data-wpbb-operation]')?.querySelector('[data-wpbb-job]');
            if (form.dataset.wpbbCommand === 'cancel' && runningOperation?.panel === panel) {
                runningOperation.stop = form;
                form.querySelector(submitControl).disabled = true;
                panel.querySelector('[data-wpbb-progress-message]').textContent = 'Stopping after the current check…';
            } else if (panel) {
                await run(form, panel, form.dataset.wpbbCommand, form.elements.job_id?.value);
            }
            return;
        }
        if (form.hasAttribute('data-wpbb-browser-check')) {
            event.preventDefault();
            checkRendering(form);
            return;
        }
        if (!inlineActions.has(form.elements.action?.value)) return;
        event.preventDefault();
        if (working || refreshing) return;
        working = true;
        const body = new URLSearchParams(new FormData(form));
        const buttons = [...form.querySelectorAll(submitControl)];
        buttons.forEach(button => { button.disabled = true; });
        let notice = form.nextElementSibling;
        if (!notice?.matches('[data-wpbb-action-result]')) {
            notice = document.createElement('p');
            notice.dataset.wpbbActionResult = '';
            notice.setAttribute('role', 'status');
            form.after(notice);
        }
        notice.textContent = 'Working…';
        const card = form.closest('.wpbb-opportunity, .wpbb-panel[id]');
        const cardTitle = card?.querySelector('h2,h3')?.textContent;
        const opportunity = card?.dataset.wpbbOpportunityKey;
        const outcome = (message) => {
            if (!notice.isConnected) {
                const updated = opportunity
                    ? root.querySelector('[data-wpbb-opportunity-key="' + CSS.escape(opportunity) + '"]')
                    : [...root.querySelectorAll('.wpbb-panel[id]')].find(item =>
                        item.querySelector('h2,h3')?.textContent === cardTitle);
                const fallback = root.querySelector('[data-wpbb-live]') || root;
                (updated || fallback).append(notice);
            }
            notice.textContent = message;
        };
        try {
            const response = await fetch(form.getAttribute('action'), { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) throw new Error();
            const url = new URL(response.url);
            if (url.origin !== location.origin) throw new Error();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const result = page.querySelector('[data-wpbb-decision], .wpbb-panel p[role="status"]');
            const message = url.searchParams.get('policy') === 'rejected'
                ? 'The change could not be applied. Review the current verification status.'
                : result?.textContent || 'Your request finished. Review the result below.';
            if (!form.closest('[data-wpbb-live]')) {
                const current = form.closest('.wpbb-panel');
                const panels = [...root.querySelectorAll('.wpbb-panel')];
                const next = [...page.querySelectorAll('.wpbb-wrap .wpbb-panel')].find(panel =>
                    panel.querySelector('h2,h3')?.textContent === current?.querySelector('h2,h3')?.textContent);
                if (next && panels.includes(current)) {
                    current.replaceWith(next);
                    notice = document.createElement('p');
                    notice.setAttribute('role', 'status');
                    notice.dataset.wpbbActionResult = '';
                    next.prepend(notice);
                }
            }
            if (view) {
                inspectedRoutes.clear();
                await refresh(undefined, true);
                if (await checkPendingPolicies()) await refresh(undefined, true);
            }
            outcome(message);
        } catch {
            outcome('The request did not finish. Review the current status before trying again.');
        } finally {
            buttons.forEach(button => { button.disabled = false; });
            working = false;
        }
    });

    const recovery = () => {
        if (!['#wpbb-adaptive-recovery', '#wpbb-verifier-connection'].includes(location.hash)) return;
        const section = root.querySelector(location.hash);
        if (section) {
            for (let container = section.parentElement; container && container !== root; container = container.parentElement) {
                if (container.tagName === 'DETAILS') container.open = true;
            }
        }
    };
    recovery();
    window.addEventListener('hashchange', recovery);
    // Opening the dashboard is observational. Resume only on explicit form submission.
    if (view) {
        const maintain = async () => {
            if (working || refreshing || document.hidden) return;
            try {
                if (await checkPendingPolicies() || root.querySelector('[data-wpbb-watching]')) await refresh();
            } catch {
                // A failed status refresh must not resubmit an administrator decision.
            }
        };
        maintain();
        window.setInterval(maintain, 6000);
    }
})();
