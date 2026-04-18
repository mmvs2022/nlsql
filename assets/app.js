const state = {
    connected: false,
    connection: null,
    thread: [],
    threads: [],
    currentThreadId: null,
    currentThreadUsage: emptyUsageSummary(),
    overallUsage: emptyUsageSummary(),
    availableDrivers: [],
    loading: false,
    theme: 'light',
    drawerOpen: false,
};

let drawerHideTimer = null;
let chartInstances = [];

const els = {
    driver: document.getElementById('driver'),
    host: document.getElementById('host'),
    port: document.getElementById('port'),
    database: document.getElementById('database'),
    username: document.getElementById('username'),
    password: document.getElementById('password'),
    sqlitePath: document.getElementById('sqlitePath'),
    openaiKey: document.getElementById('openaiKey'),
    model: document.getElementById('model'),
    connectForm: document.getElementById('connectForm'),
    connectionActionButton: document.getElementById('connectionActionButton'),
    connectionStatus: document.getElementById('connectionStatus'),
    tableCount: document.getElementById('tableCount'),
    columnCount: document.getElementById('columnCount'),
    threadCost: document.getElementById('threadCost'),
    overallCost: document.getElementById('overallCost'),
    sessionMeta: document.getElementById('sessionMeta'),
    driversInfo: document.getElementById('driversInfo'),
    chatScroll: document.getElementById('chatScroll'),
    emptyState: document.getElementById('emptyState'),
    threadRoot: document.getElementById('threadRoot'),
    chatForm: document.getElementById('chatForm'),
    messageInput: document.getElementById('messageInput'),
    sendButton: document.getElementById('sendButton'),
    composerHint: document.getElementById('composerHint'),
    errorBanner: document.getElementById('errorBanner'),
    headerMeta: document.getElementById('headerMeta'),
    currentThreadTitle: document.getElementById('currentThreadTitle'),
    themeToggle: document.getElementById('themeToggle'),
    threadMenuButton: document.getElementById('threadMenuButton'),
    closeDrawerButton: document.getElementById('closeDrawerButton'),
    drawerBackdrop: document.getElementById('drawerBackdrop'),
    threadDrawer: document.getElementById('threadDrawer'),
    threadList: document.getElementById('threadList'),
    newThreadButton: document.getElementById('newThreadButton'),
};

document.querySelectorAll('[data-prompt]').forEach((button) => {
    button.addEventListener('click', () => {
        els.messageInput.value = button.dataset.prompt || '';
        els.messageInput.focus();
    });
});

els.driver.addEventListener('change', syncDriverFields);
els.connectForm.addEventListener('submit', onConnectionSubmit);
els.chatForm.addEventListener('submit', onSendMessage);
els.themeToggle.addEventListener('click', onToggleTheme);
els.threadMenuButton.addEventListener('click', () => toggleDrawer());
els.closeDrawerButton.addEventListener('click', () => toggleDrawer(false));
els.drawerBackdrop.addEventListener('click', () => toggleDrawer(false));
els.newThreadButton.addEventListener('click', onCreateThread);

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && state.drawerOpen) {
        toggleDrawer(false);
    }
});

bootstrap();

async function bootstrap() {
    applySavedTheme();
    syncDriverFields();
    await refreshStatus();
}

async function refreshStatus() {
    try {
        const data = await apiRequest('status');
        applyStatus(data);
        render();
    } catch (error) {
        showError(error.message || 'Could not load session status.');
    }
}

function applySavedTheme() {
    const savedTheme = localStorage.getItem('nlsql-theme');
    state.theme = savedTheme === 'dark' ? 'dark' : 'light';
    document.documentElement.dataset.theme = state.theme;
}

function setTheme(theme) {
    state.theme = theme === 'dark' ? 'dark' : 'light';
    document.documentElement.dataset.theme = state.theme;
    localStorage.setItem('nlsql-theme', state.theme);
}

function onToggleTheme() {
    setTheme(state.theme === 'dark' ? 'light' : 'dark');
    renderThread();
}

function toggleDrawer(forceState) {
    const nextState = typeof forceState === 'boolean' ? forceState : !state.drawerOpen;
    state.drawerOpen = nextState;

    if (drawerHideTimer !== null) {
        clearTimeout(drawerHideTimer);
        drawerHideTimer = null;
    }

    if (nextState) {
        els.drawerBackdrop.hidden = false;
    }

    els.threadDrawer.classList.toggle('show', nextState);
    els.threadDrawer.setAttribute('aria-hidden', nextState ? 'false' : 'true');
    els.threadMenuButton.setAttribute('aria-expanded', nextState ? 'true' : 'false');

    requestAnimationFrame(() => {
        els.drawerBackdrop.classList.toggle('show', nextState);
    });

    if (!nextState) {
        drawerHideTimer = window.setTimeout(() => {
            els.drawerBackdrop.hidden = true;
            drawerHideTimer = null;
        }, 220);
    }
}

function applyStatus(data) {
    state.connected = !!data.connected;
    state.connection = data.connection || null;
    state.thread = Array.isArray(data.thread) ? data.thread : [];
    state.threads = Array.isArray(data.threads) ? data.threads : [];
    state.currentThreadId = data.current_thread_id || null;
    state.currentThreadUsage = normalizeUsageSummary(data.usage_totals?.current_thread);
    state.overallUsage = normalizeUsageSummary(data.usage_totals?.overall);
    state.availableDrivers = Array.isArray(data.available_pdo_drivers) ? data.available_pdo_drivers : [];
}

function syncDriverFields() {
    const driver = els.driver.value;
    const networkGroup = document.querySelector('[data-driver-group="network"]');
    const sqliteGroup = document.querySelector('[data-driver-group="sqlite"]');

    if (driver === 'sqlite') {
        networkGroup.hidden = true;
        sqliteGroup.hidden = false;
        els.port.value = '';
    } else {
        networkGroup.hidden = false;
        sqliteGroup.hidden = true;
        if (!els.port.value) {
            els.port.value = defaultPortForDriver(driver);
        }
    }
}

function defaultPortForDriver(driver) {
    switch (driver) {
        case 'mysql':
            return '3306';
        case 'pgsql':
            return '5432';
        case 'sqlsrv':
            return '1433';
        default:
            return '';
    }
}

async function onConnectionSubmit(event) {
    event.preventDefault();
    if (state.connected) {
        await onDisconnect();
        return;
    }

    clearError();
    setBusy(true);

    const payload = {
        action: 'connect',
        driver: els.driver.value,
        host: els.host.value.trim(),
        port: els.port.value.trim(),
        database: els.database.value.trim(),
        username: els.username.value.trim(),
        password: els.password.value,
        sqlite_path: els.sqlitePath.value.trim(),
        openai_key: els.openaiKey.value.trim(),
        model: els.model.value.trim(),
    };

    try {
        const data = await apiRequest('connect', payload);
        applyStatus(data);
        els.messageInput.value = '';
        toggleDrawer(false);
        render();
    } catch (error) {
        showError(error.message || 'Connection failed.');
    } finally {
        setBusy(false);
    }
}

async function onDisconnect() {
    clearError();
    setBusy(true);

    try {
        const data = await apiRequest('disconnect', { action: 'disconnect' });
        applyStatus(data);
        toggleDrawer(false);
        render();
    } catch (error) {
        showError(error.message || 'Disconnect failed.');
    } finally {
        setBusy(false);
    }
}

async function onCreateThread() {
    if (!state.connected) {
        showError('Connect to a database before creating threads.');
        return;
    }

    clearError();
    setBusy(true);

    try {
        const data = await apiRequest('create_thread', { action: 'create_thread' });
        applyStatus(data);
        els.messageInput.value = '';
        render();
        toggleDrawer(false);
    } catch (error) {
        showError(error.message || 'Could not create a new thread.');
    } finally {
        setBusy(false);
    }
}

async function onSwitchThread(threadId) {
    if (!threadId || threadId === state.currentThreadId) {
        toggleDrawer(false);
        return;
    }

    clearError();
    setBusy(true);

    try {
        const data = await apiRequest('switch_thread', {
            action: 'switch_thread',
            thread_id: threadId,
        });
        applyStatus(data);
        render();
        toggleDrawer(false);
        scrollThreadToBottom();
    } catch (error) {
        showError(error.message || 'Could not switch threads.');
    } finally {
        setBusy(false);
    }
}

async function onSendMessage(event) {
    event.preventDefault();
    if (!state.connected) {
        showError('Connect to a database first.');
        return;
    }

    const message = els.messageInput.value.trim();
    if (!message) {
        return;
    }

    clearError();
    setBusy(true);

    const optimisticTurn = {
        id: 'pending_' + Date.now(),
        user_message: message,
        assistant_message: 'Working on that request...',
        action: 'pending',
        sql: null,
        result: null,
        pending: true,
        meta: {},
    };

    state.thread = [...state.thread, optimisticTurn];
    renderThread();
    scrollThreadToBottom();

    try {
        const data = await apiRequest('chat', {
            action: 'chat',
            message,
        });

        applyStatus(data);
        els.messageInput.value = '';
        render();
        scrollThreadToBottom();
    } catch (error) {
        state.thread = state.thread.filter((turn) => turn.id !== optimisticTurn.id);
        renderThread();
        showError(error.message || 'Could not process the chat turn.');
    } finally {
        setBusy(false);
    }
}

function setBusy(isBusy) {
    state.loading = isBusy;
    els.connectionActionButton.disabled = isBusy;
    els.sendButton.disabled = isBusy || !state.connected;
    els.messageInput.disabled = isBusy || !state.connected;
    els.newThreadButton.disabled = isBusy || !state.connected;
    els.threadMenuButton.disabled = isBusy || !state.connected;
    toggleConnectionFields(state.connected || isBusy);

    els.connectionActionButton.textContent = state.connected ? 'Disconnect' : 'Connect';
}

function render() {
    renderConnectionState();
    renderThread();
    renderThreadList();
}

function renderConnectionState() {
    const connected = state.connected && state.connection;
    els.connectionStatus.classList.toggle('offline', !connected);
    els.connectionStatus.innerHTML = connected
        ? '<span class="status-dot"></span><span>Connected</span>'
        : '<span class="status-dot"></span><span>Disconnected</span>';

    els.connectionActionButton.textContent = connected ? 'Disconnect' : 'Connect';
    els.connectionActionButton.classList.toggle('danger-button', connected);

    toggleConnectionFields(connected || state.loading);

    els.tableCount.textContent = connected ? String(state.connection.schema_stats.table_count) : '0';
    els.columnCount.textContent = connected ? String(state.connection.schema_stats.column_count) : '0';
    els.threadCost.textContent = formatUsd(state.currentThreadUsage);
    els.overallCost.textContent = formatUsd(state.overallUsage);

    els.sessionMeta.innerHTML = '';
    if (connected) {
        addMetaPill(state.connection.display_name);
        addMetaPill('Model: ' + (state.connection.model || 'n/a'));
        addMetaPill('Cached at: ' + formatDate(state.connection.connected_at));
        addMetaPill('Threads: ' + String(state.threads.length));
        els.headerMeta.textContent = `${state.connection.display_name} | Thread ${formatUsd(state.currentThreadUsage)} | Total ${formatUsd(state.overallUsage)}`;
        els.composerHint.textContent = 'Ask follow-up questions, refine filters, or start a fresh thread from the menu.';
    } else {
        addMetaPill('No active session');
        els.headerMeta.textContent = 'Connect to start.';
        els.composerHint.textContent = 'Connect and cache a schema snapshot before sending messages.';
    }

    const activeThread = getCurrentThreadSummary();
    els.currentThreadTitle.textContent = activeThread ? activeThread.title : 'New thread';

    const driverList = state.availableDrivers.length
        ? state.availableDrivers.join(', ')
        : 'No PDO drivers detected.';
    els.driversInfo.textContent = `Available PDO drivers on this PHP install: ${driverList}`;

    els.sendButton.disabled = !connected || state.loading;
    els.messageInput.disabled = !connected || state.loading;
    els.newThreadButton.disabled = !connected || state.loading;
    els.threadMenuButton.disabled = !connected;
}

function toggleConnectionFields(disabled) {
    [
        els.driver,
        els.host,
        els.port,
        els.database,
        els.username,
        els.password,
        els.sqlitePath,
        els.openaiKey,
        els.model,
    ].forEach((field) => {
        field.disabled = disabled;
    });
}

function addMetaPill(text) {
    const pill = document.createElement('div');
    pill.className = 'mini-pill';
    pill.textContent = text;
    els.sessionMeta.appendChild(pill);
}

function renderThread() {
    const turns = Array.isArray(state.thread) ? state.thread : [];
    const hasTurns = turns.length > 0;

    destroyCharts();
    els.emptyState.hidden = hasTurns;
    els.threadRoot.hidden = !hasTurns;
    els.threadRoot.innerHTML = '';

    if (!hasTurns) {
        return;
    }

    for (const turn of turns) {
        const wrapper = document.createElement('section');
        wrapper.className = 'turn';

        const userBubble = document.createElement('article');
        userBubble.className = 'bubble user';
        userBubble.innerHTML = `
            <div class="bubble-title">You</div>
            <pre>${escapeHtml(turn.user_message || '')}</pre>
        `;
        wrapper.appendChild(userBubble);

        const assistantBubble = document.createElement('article');
        assistantBubble.className = 'bubble assistant';
        assistantBubble.innerHTML = `
            <div class="bubble-title">Assistant</div>
            <pre>${escapeHtml(turn.assistant_message || '')}</pre>
        `;
        wrapper.appendChild(assistantBubble);

        if (turn.sql) {
            wrapper.appendChild(buildSqlAccordion(turn));
        }

        const result = turn.result && typeof turn.result === 'object' ? turn.result : null;
        const chart = typeof Chart === 'undefined' ? null : getChartPayload(result);
        let chartRender = null;

        if (chart) {
            chartRender = buildChartCard(chart, result);
            wrapper.appendChild(chartRender.card);
        }

        if (result && Array.isArray(result.columns) && Array.isArray(result.rows)) {
            wrapper.appendChild(buildTableAccordion(result, !chart));
        }

        els.threadRoot.appendChild(wrapper);

        if (chartRender && chartRender.canvas) {
            renderChart(chartRender.canvas, chart);
        }
    }
}

function renderThreadList() {
    els.threadList.innerHTML = '';

    if (!state.connected) {
        const empty = document.createElement('div');
        empty.className = 'thread-empty';
        empty.textContent = 'Connect to create and switch between threads.';
        els.threadList.appendChild(empty);
        return;
    }

    if (!state.threads.length) {
        const empty = document.createElement('div');
        empty.className = 'thread-empty';
        empty.textContent = 'No threads yet.';
        els.threadList.appendChild(empty);
        return;
    }

    for (const thread of state.threads) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'thread-item';
        if (thread.id === state.currentThreadId) {
            button.classList.add('active');
        }

        const metaParts = [];
        metaParts.push(`${thread.turn_count} turn${thread.turn_count === 1 ? '' : 's'}`);
        metaParts.push(formatUsd(thread.openai_usage));
        if (thread.updated_at) {
            metaParts.push(formatDate(thread.updated_at));
        }

        button.innerHTML = `
            <strong>${escapeHtml(thread.title || 'New thread')}</strong>
            <span>${escapeHtml(metaParts.join(' | '))}</span>
        `;
        button.addEventListener('click', () => onSwitchThread(thread.id));
        els.threadList.appendChild(button);
    }
}

function getCurrentThreadSummary() {
    return state.threads.find((thread) => thread.id === state.currentThreadId) || null;
}

function buildCardHead(title, subtitle) {
    const head = document.createElement('div');
    head.className = 'card-head';

    const strong = document.createElement('strong');
    strong.textContent = title;
    head.appendChild(strong);

    const meta = document.createElement('span');
    meta.className = 'mono';
    meta.textContent = subtitle || '';
    head.appendChild(meta);

    return head;
}

function buildSqlAccordion(turn) {
    const pre = document.createElement('pre');
    pre.textContent = turn.sql || '';

    return buildAccordionCard({
        title: 'Generated SQL',
        subtitle: turn.meta?.repaired ? 'auto-repaired' : 'first pass',
        open: false,
        className: 'sql-card',
        bodyClass: 'sql-body',
        content: pre,
    });
}

function buildTableAccordion(result, open) {
    return buildAccordionCard({
        title: 'Result Set',
        subtitle: buildResultMeta(result),
        open,
        className: 'table-card',
        bodyClass: 'flush-body',
        content: buildTableWrap(result),
    });
}

function buildResultMeta(result) {
    const rowLabel = result.truncated
        ? `Showing ${result.returned_rows}+ rows`
        : `${result.returned_rows} row${result.returned_rows === 1 ? '' : 's'}`;

    return `${rowLabel} | ${String(result.duration_ms || 0)} ms`;
}

function buildAccordionCard({ title, subtitle, content, open = false, className = '', bodyClass = '' }) {
    const details = document.createElement('details');
    details.className = ['accordion-card', className].filter(Boolean).join(' ');
    details.open = !!open;

    const summary = document.createElement('summary');
    summary.className = 'accordion-summary';

    const copy = document.createElement('span');
    copy.className = 'accordion-copy';

    const strong = document.createElement('strong');
    strong.textContent = title;
    copy.appendChild(strong);

    const meta = document.createElement('span');
    meta.className = 'mono';
    meta.textContent = subtitle || '';
    copy.appendChild(meta);

    const icon = document.createElement('span');
    icon.className = 'accordion-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.innerHTML = `
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M5 7.5l5 5 5-5"></path>
        </svg>
    `;

    summary.appendChild(copy);
    summary.appendChild(icon);

    const body = document.createElement('div');
    body.className = ['accordion-body', bodyClass].filter(Boolean).join(' ');
    body.appendChild(content);

    details.appendChild(summary);
    details.appendChild(body);

    return details;
}

function getChartPayload(result) {
    if (!result || typeof result !== 'object') {
        return null;
    }

    const chart = result.chart;
    if (!chart || typeof chart !== 'object') {
        return null;
    }

    if (!Array.isArray(chart.labels) || !Array.isArray(chart.datasets) || !chart.type) {
        return null;
    }

    return chart;
}

function buildChartCard(chart, result) {
    const card = document.createElement('section');
    card.className = 'chart-card';
    card.appendChild(buildCardHead(chart.title || 'Chart', buildChartMeta(chart, result)));

    const body = document.createElement('div');
    body.className = 'chart-body';

    const canvasWrap = document.createElement('div');
    canvasWrap.className = 'chart-canvas-wrap';

    const canvas = document.createElement('canvas');
    canvasWrap.appendChild(canvas);
    body.appendChild(canvasWrap);

    card.appendChild(body);

    return { card, canvas };
}

function buildChartMeta(chart, result) {
    const parts = [
        formatChartType(chart.type),
        `${Number(result?.returned_rows || chart.row_count || 0)} points`,
    ];

    if (Array.isArray(chart.datasets) && chart.datasets.length > 0) {
        parts.push(chart.datasets.length === 1 ? chart.datasets[0].label || '1 series' : `${chart.datasets.length} series`);
    }

    return parts.join(' | ');
}

function formatChartType(type) {
    switch (type) {
        case 'line':
            return 'Line chart';
        case 'pie':
            return 'Pie chart';
        case 'doughnut':
            return 'Doughnut chart';
        default:
            return 'Bar chart';
    }
}

function destroyCharts() {
    for (const instance of chartInstances) {
        if (instance && typeof instance.destroy === 'function') {
            instance.destroy();
        }
    }

    chartInstances = [];
}

function renderChart(canvas, chartPayload) {
    if (typeof Chart === 'undefined' || !canvas || !chartPayload) {
        return;
    }

    const type = ['bar', 'line', 'pie', 'doughnut'].includes(chartPayload.type) ? chartPayload.type : 'bar';
    const labels = Array.isArray(chartPayload.labels)
        ? chartPayload.labels.map((label) => (label === null || label === undefined ? '' : String(label)))
        : [];

    if (labels.length < 2) {
        return;
    }

    const datasets = (Array.isArray(chartPayload.datasets) ? chartPayload.datasets : [])
        .map((dataset, index) => buildChartDataset(dataset, index, type, labels.length))
        .filter(Boolean);

    if (!datasets.length) {
        return;
    }

    const styles = getComputedStyle(document.documentElement);
    const textColor = styles.getPropertyValue('--text').trim() || '#2f2418';
    const mutedColor = styles.getPropertyValue('--muted').trim() || '#6d5a48';
    const gridColor = styles.getPropertyValue('--line-strong').trim() || 'rgba(87, 56, 32, 0.22)';

    const options = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: {
                display: datasets.length > 1 || type === 'pie' || type === 'doughnut',
                labels: {
                    color: textColor,
                },
            },
            title: {
                display: Boolean(chartPayload.title),
                text: chartPayload.title || '',
                color: textColor,
                font: {
                    size: 14,
                    weight: '600',
                },
            },
        },
    };

    if (type !== 'pie' && type !== 'doughnut') {
        options.scales = {
            x: {
                stacked: Boolean(chartPayload.stacked),
                ticks: {
                    color: mutedColor,
                },
                title: {
                    display: Boolean(chartPayload.x_axis_label),
                    text: chartPayload.x_axis_label || '',
                    color: mutedColor,
                },
                border: {
                    color: gridColor,
                },
                grid: {
                    display: false,
                },
            },
            y: {
                stacked: Boolean(chartPayload.stacked),
                beginAtZero: true,
                ticks: {
                    color: mutedColor,
                },
                title: {
                    display: Boolean(chartPayload.y_axis_label),
                    text: chartPayload.y_axis_label || '',
                    color: mutedColor,
                },
                border: {
                    color: gridColor,
                },
                grid: {
                    color: gridColor,
                },
            },
        };
    }

    const instance = new Chart(canvas.getContext('2d'), {
        type,
        data: {
            labels,
            datasets,
        },
        options,
    });

    chartInstances.push(instance);
}

function buildChartDataset(dataset, index, type, labelCount) {
    if (!dataset || typeof dataset !== 'object' || !Array.isArray(dataset.data)) {
        return null;
    }

    const values = dataset.data.map((value) => {
        if (value === null || value === '') {
            return null;
        }

        const number = Number(value);
        return Number.isFinite(number) ? number : null;
    });

    if (!values.some((value) => typeof value === 'number')) {
        return null;
    }

    if (type === 'pie' || type === 'doughnut') {
        return {
            label: dataset.label || 'Value',
            data: values,
            backgroundColor: Array.from({ length: labelCount }, (_, colorIndex) => paletteColor(colorIndex, 0.72)),
            borderColor: Array.from({ length: labelCount }, (_, colorIndex) => paletteColor(colorIndex, 1)),
            borderWidth: 1.2,
        };
    }

    return {
        label: dataset.label || `Series ${index + 1}`,
        data: values,
        borderColor: paletteColor(index, 0.92),
        backgroundColor: paletteColor(index, type === 'line' ? 0.18 : 0.34),
        borderWidth: type === 'line' ? 3 : 1.2,
        pointRadius: type === 'line' ? 3 : 0,
        pointHoverRadius: type === 'line' ? 4 : 0,
        fill: false,
        tension: type === 'line' ? 0.28 : 0,
    };
}

function paletteColor(index, alpha) {
    const palette = [
        '15, 118, 110',
        '217, 119, 6',
        '37, 99, 235',
        '220, 38, 38',
        '124, 58, 237',
        '5, 150, 105',
        '234, 88, 12',
        '14, 165, 233',
    ];

    return `rgba(${palette[index % palette.length]}, ${alpha})`;
}

function buildTableWrap(result) {
    const wrap = document.createElement('div');
    wrap.className = 'table-wrap';

    const table = document.createElement('table');
    const thead = document.createElement('thead');
    const headRow = document.createElement('tr');

    for (const column of result.columns) {
        const th = document.createElement('th');
        th.textContent = column;
        headRow.appendChild(th);
    }

    thead.appendChild(headRow);
    table.appendChild(thead);

    const tbody = document.createElement('tbody');
    for (const row of result.rows) {
        const tr = document.createElement('tr');
        for (const column of result.columns) {
            const td = document.createElement('td');
            const value = row && Object.prototype.hasOwnProperty.call(row, column) ? row[column] : null;
            td.textContent = value === null ? 'NULL' : String(value);
            tr.appendChild(td);
        }
        tbody.appendChild(tr);
    }

    table.appendChild(tbody);
    wrap.appendChild(table);
    return wrap;
}

async function apiRequest(action, payload) {
    const options = payload
        ? {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        }
        : { method: 'GET' };

    const url = payload ? 'api.php' : `api.php?action=${encodeURIComponent(action)}`;
    const response = await fetch(url, options);
    const data = await response.json().catch(() => ({}));

    if (!response.ok || data.ok === false) {
        throw new Error(data.error || 'Request failed.');
    }

    return data;
}

function showError(message) {
    els.errorBanner.textContent = message;
    els.errorBanner.classList.add('show');
}

function clearError() {
    els.errorBanner.textContent = '';
    els.errorBanner.classList.remove('show');
}

function scrollThreadToBottom() {
    requestAnimationFrame(() => {
        els.chatScroll.scrollTop = els.chatScroll.scrollHeight;
    });
}

function emptyUsageSummary() {
    return {
        request_count: 0,
        input_tokens: 0,
        cached_input_tokens: 0,
        billable_input_tokens: 0,
        output_tokens: 0,
        total_tokens: 0,
        estimated_cost_usd: 0,
        pricing_known_calls: 0,
        pricing_unknown_calls: 0,
        pricing_complete: true,
    };
}

function normalizeUsageSummary(summary) {
    const base = emptyUsageSummary();
    if (!summary || typeof summary !== 'object') {
        return base;
    }

    base.request_count = Number(summary.request_count || 0);
    base.input_tokens = Number(summary.input_tokens || 0);
    base.cached_input_tokens = Number(summary.cached_input_tokens || 0);
    base.billable_input_tokens = Number(summary.billable_input_tokens || 0);
    base.output_tokens = Number(summary.output_tokens || 0);
    base.total_tokens = Number(summary.total_tokens || 0);
    base.estimated_cost_usd = Number(summary.estimated_cost_usd || 0);
    base.pricing_known_calls = Number(summary.pricing_known_calls || 0);
    base.pricing_unknown_calls = Number(summary.pricing_unknown_calls || 0);
    base.pricing_complete = base.pricing_unknown_calls === 0;

    return base;
}

function formatUsd(summary) {
    const usage = normalizeUsageSummary(summary);

    if (usage.pricing_unknown_calls > 0) {
        if (usage.estimated_cost_usd > 0) {
            return `$${usage.estimated_cost_usd.toFixed(4)}+`;
        }
        return 'n/a';
    }

    return `$${usage.estimated_cost_usd.toFixed(4)}`;
}

function formatDate(isoString) {
    if (!isoString) {
        return 'n/a';
    }

    const date = new Date(isoString);
    if (Number.isNaN(date.getTime())) {
        return isoString;
    }

    return date.toLocaleString();
}

function escapeHtml(value) {
    return String(value)
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');
}
