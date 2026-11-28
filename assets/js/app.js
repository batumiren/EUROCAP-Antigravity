(function () {
    'use strict';

    const state = {
        csrfToken: '',
        user: null,
        meta: {
            rooms: [],
            conditions: [],
            statuses: [],
            responsible_persons: [],
            archive_statuses: ['აქტიური', 'არქივირებული'],
            next_code: 'EUR-000001',
            georgian_now: ''
        },
        dashboard: null,
        activeTab: 'dashboard',
        inv: {
            items: [],
            groups: [],
            grouped: false,
            total: 0,
            totalQuantity: 0,
            page: 1,
            perPage: 50,
            totalPages: 1,
            sortBy: 'item_code',
            sortDir: 'ASC',
            filters: {
                q: '',
                code_from: '',
                code_to: '',
                room: '',
                status: '',
                condition: '',
                responsible_person: '',
                checked_state: '',
                archive_status: 'აქტიური'
            }
        },
        selection: {
            ids: new Set(),
            applyToFiltered: false,
            lastClickedIndex: null
        },
        audit: {
            logs: [],
            total: 0,
            page: 1,
            totalPages: 1,
            q: '',
            actionType: ''
        },
        transfers: {
            rows: [],
            total: 0,
            page: 1,
            totalPages: 1
        },
        inspection: {
            activeSession: null,
            items: [],
            filter: 'all',
            cameraTarget: 'lookup' // lookup | inspection
        },
        currentModalItem: null,
        currentPhotos: [],
        lightboxIndex: 0,
        importPreviewId: null,
        printItems: [],
        cameraStream: null,
        scanRaf: null
    };

    const $ = (id) => document.getElementById(id);

    function esc(val) {
        const str = val === null || val === undefined ? '' : String(val);
        return str
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function toast(msg, type = 'info') {
        const box = $('toast-container');
        if (!box) return;
        const el = document.createElement('div');
        el.className = `toast toast-${type}`;
        el.textContent = msg;
        box.appendChild(el);
        setTimeout(() => {
            el.style.opacity = '0';
            el.style.transition = 'opacity 0.25s';
            setTimeout(() => el.remove(), 260);
        }, 3400);
    }

    async function apiGet(action, params = {}) {
        const qs = new URLSearchParams({ action, ...params });
        const res = await fetch(`api.php?${qs.toString()}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (res.status === 401 && data.unauthenticated) {
            showLoginScreen();
            throw new Error(data.error || 'ავტორიზაცია საჭიროა');
        }
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'მოთხოვნა ვერ შესრულდა');
        }
        return data;
    }

    async function apiPost(action, body = {}) {
        const res = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': state.csrfToken
            },
            body: JSON.stringify(body)
        });
        const data = await res.json();
        if (res.status === 401 && data.unauthenticated) {
            showLoginScreen();
            throw new Error(data.error || 'ავტორიზაცია საჭიროა');
        }
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'შეცდომა მოთხოვნისას');
        }
        return data;
    }

    function defaultBaseUrl() {
        return window.location.origin + window.location.pathname.replace(/index\.php$/i, '');
    }

    function buildInspectUrl(code, customBase) {
        const base = (customBase || defaultBaseUrl()).trim().replace(/\?.*$/, '');
        const sep = base.includes('?') ? '&' : '?';
        return `${base}${sep}inspect=${encodeURIComponent(code)}`;
    }

    // =========================================================================
    // BOOT & AUTHENTICATION
    // =========================================================================

    function showLoginScreen() {
        $('app-loader').classList.add('hidden');
        $('app-shell').classList.add('hidden');
        $('login-screen').classList.remove('hidden');
        setTimeout(() => $('login-username')?.focus(), 50);
    }

    function showAppShell() {
        $('app-loader').classList.add('hidden');
        $('login-screen').classList.add('hidden');
        $('app-shell').classList.remove('hidden');
        if (state.user) {
            $('topbar-user-name').textContent = state.user.display_name || state.user.username;
        }
    }

    function syncMeta(meta) {
        if (!meta) return;
        state.meta = meta;

        // Populate datalists
        $('datalist-rooms').innerHTML = meta.rooms.map(v => `<option value="${esc(v)}">`).join('');
        $('datalist-persons').innerHTML = meta.responsible_persons.map(v => `<option value="${esc(v)}">`).join('');
        $('datalist-conditions').innerHTML = meta.conditions.map(v => `<option value="${esc(v)}">`).join('');
        $('datalist-statuses').innerHTML = meta.statuses.map(v => `<option value="${esc(v)}">`).join('');

        // Populate filter selects preserving current selection
        const curRoom = state.inv.filters.room;
        $('filter-room').innerHTML = [
            '<option value="">ყველა ოთახი</option>',
            '<option value="__empty__">(ოთახის გარეშე)</option>',
            ...meta.rooms.map(v => `<option value="${esc(v)}">${esc(v)}</option>`)
        ].join('');
        $('filter-room').value = curRoom;

        const curStatus = state.inv.filters.status;
        $('filter-status').innerHTML = [
            '<option value="">ყველა სტატუსი</option>',
            ...meta.statuses.map(v => `<option value="${esc(v)}">${esc(v)}</option>`)
        ].join('');
        $('filter-status').value = curStatus;

        const curCond = state.inv.filters.condition;
        $('filter-condition').innerHTML = [
            '<option value="">ყველა მდგომარეობა</option>',
            ...meta.conditions.map(v => `<option value="${esc(v)}">${esc(v)}</option>`)
        ].join('');
        $('filter-condition').value = curCond;

        const curResp = state.inv.filters.responsible_person;
        $('filter-responsible').innerHTML = [
            '<option value="">ყველა პირი</option>',
            '<option value="__empty__">(პასუხისმგებლის გარეშე)</option>',
            '<option value="__assigned__">(ნებისმიერი მიბმული პირი)</option>',
            ...meta.responsible_persons.map(v => `<option value="${esc(v)}">${esc(v)}</option>`)
        ].join('');
        $('filter-responsible').value = curResp;

        // Quick-inspect selects
        $('inspect-condition').innerHTML = meta.conditions.map(v => `<option value="${esc(v)}">${esc(v)}</option>`).join('');
        $('inspect-status').innerHTML = meta.statuses.map(v => `<option value="${esc(v)}">${esc(v)}</option>`).join('');

        // Inspection & Transfers room selects
        if ($('insp-room-select')) {
            const prev = $('insp-room-select').value;
            $('insp-room-select').innerHTML = [
                '<option value="">აირჩიეთ ოთახი ინსპექტირებისთვის...</option>',
                ...meta.rooms.map(v => `<option value="${esc(v)}">${esc(v)}</option>`)
            ].join('');
            $('insp-room-select').value = prev;
        }
        if ($('tr-room')) {
            const prevTr = $('tr-room').value;
            $('tr-room').innerHTML = [
                '<option value="">ყველა ოთახი</option>',
                ...meta.rooms.map(v => `<option value="${esc(v)}">${esc(v)}</option>`)
            ].join('');
            $('tr-room').value = prevTr;
        }
    }

    async function initApp() {
        try {
            const boot = await apiGet('boot');
            state.csrfToken = boot.csrf_token || '';
            if (!boot.authenticated) {
                showLoginScreen();
                return;
            }
            onAuthenticated(boot);
        } catch (err) {
            $('app-loader').classList.add('hidden');
            showLoginScreen();
        }
    }

    async function onAuthenticated(payload) {
        state.user = payload.user;
        state.csrfToken = payload.csrf_token || state.csrfToken;
        const isInspector = (state.user?.role || 'admin') === 'inspector';
        document.body.classList.toggle('role-inspector', isInspector);
        syncMeta(payload.meta);
        state.dashboard = payload.dashboard;
        renderDashboard();
        showAppShell();

        if (isInspector) {
            switchTab('inspections');
        }

        // Check if URL has ?inspect=EUR-XXXXXX
        const urlParams = new URLSearchParams(window.location.search);
        const inspectCode = urlParams.get('inspect');
        if (inspectCode) {
            await openQuickInspectByCode(inspectCode);
        }
    }

    // =========================================================================
    // NAVIGATION & TABS
    // =========================================================================

    function switchTab(tabName, skipLoad = false) {
        state.activeTab = tabName;
        document.querySelectorAll('.nav-tab').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.tab === tabName);
        });
        document.querySelectorAll('.tab-pane').forEach(pane => {
            pane.classList.toggle('active', pane.id === `tab-${tabName}`);
        });

        if (tabName !== 'inventory') {
            $('bulk-bar').classList.add('hidden');
        } else {
            updateBulkBar();
        }

        if (!skipLoad) {
            if (tabName === 'dashboard') refreshDashboard();
            if (tabName === 'inventory') loadItems();
            if (tabName === 'inspections') loadInspectionSessions();
            if (tabName === 'transfers') loadTransfers();
            if (tabName === 'directories') loadDirectories();
            if (tabName === 'history') loadAuditLogs();
        }
    }

    // =========================================================================
    // DASHBOARD
    // =========================================================================

    async function refreshDashboard() {
        try {
            const res = await apiGet('dashboard');
            syncMeta(res.meta);
            state.dashboard = res.dashboard;
            renderDashboard();
        } catch (e) {
            toast(e.message, 'error');
        }
    }

    function renderDashboard() {
        const d = state.dashboard;
        if (!d) return;
        const k = d.kpis || {};

        $('nav-total-badge').textContent = (k.total_active || 0).toLocaleString('ka-GE');
        $('kpi-total-active').textContent = (k.total_active || 0).toLocaleString('ka-GE');
        $('kpi-active-qty').textContent = (k.active_quantity || 0).toLocaleString('ka-GE');
        $('kpi-in-use').textContent = (k.in_use || 0).toLocaleString('ka-GE');
        $('kpi-in-storage').textContent = (k.in_storage || 0).toLocaleString('ka-GE');
        $('kpi-low-value').textContent = (k.low_value || 0).toLocaleString('ka-GE');
        $('kpi-checked').textContent = (k.checked_count || 0).toLocaleString('ka-GE');
        $('kpi-assigned').textContent = (k.assigned_count || 0).toLocaleString('ka-GE');
        $('kpi-damaged').textContent = (k.damaged_or_writeoff || 0).toLocaleString('ka-GE');
        $('kpi-archived').textContent = (k.total_archived || 0).toLocaleString('ka-GE');

        // Rooms list
        const rooms = d.by_room || [];
        $('dash-room-count').textContent = `${rooms.length} მდებარეობა`;
        const maxRoom = Math.max(1, ...rooms.map(r => Number(r.count) || 0));
        $('dash-rooms-list').innerHTML = rooms.length === 0
            ? '<p class="muted-placeholder">მონაცემები არ არის</p>'
            : rooms.map(r => {
                const pct = Math.max(3, Math.round(((Number(r.count) || 0) / maxRoom) * 100));
                const rawVal = r.raw_value === '' ? '__empty__' : r.raw_value;
                return `
                    <div class="stat-row" data-jump-room="${esc(rawVal)}">
                        <div class="stat-row-main">
                            <span class="stat-row-title">${esc(r.label)}</span>
                            <div class="stat-bar-track"><div class="stat-bar-fill" style="width:${pct}%"></div></div>
                        </div>
                        <div class="stat-row-nums">
                            <strong>${Number(r.count).toLocaleString('ka-GE')}</strong> ჩანაწერი
                            <div>რაოდ: ${Number(r.total_qty).toLocaleString('ka-GE')}</div>
                        </div>
                    </div>
                `;
            }).join('');

        // Status pills
        $('dash-status-bars').innerHTML = (d.by_status || []).map(s => `
            <button type="button" class="stat-pill-btn" data-jump-status="${esc(s.label)}">
                <span>${statusBadgeHtml(s.label)}</span>
                <strong>${Number(s.count).toLocaleString('ka-GE')}</strong>
            </button>
        `).join('');

        // Condition pills
        $('dash-condition-bars').innerHTML = (d.by_condition || []).map(c => `
            <button type="button" class="stat-pill-btn" data-jump-condition="${esc(c.label)}">
                <span>${conditionBadgeHtml(c.label)}</span>
                <strong>${Number(c.count).toLocaleString('ka-GE')}</strong>
            </button>
        `).join('');

        // Top 15 item names
        const topNames = d.top_names || [];
        $('dash-top-names').innerHTML = topNames.map(n => `
            <div class="stat-row" data-jump-q="${esc(n.label)}">
                <div class="stat-row-main">
                    <span class="stat-row-title">${esc(n.label)}</span>
                </div>
                <div class="stat-row-nums">
                    <strong>${Number(n.count).toLocaleString('ka-GE')}</strong> ჩანაწერი (${Number(n.total_qty).toLocaleString('ka-GE')} ც.)
                </div>
            </div>
        `).join('');

        // Recent logs
        renderAuditFeed($('dash-recent-logs'), d.recent_logs || []);
    }

    function applyFilterAndOpenInventory(overrides = {}) {
        resetFiltersObject();
        Object.assign(state.inv.filters, overrides);
        syncFilterInputsFromState();
        state.inv.page = 1;
        clearSelection();
        switchTab('inventory', true);
        loadItems();
    }

    // =========================================================================
    // INVENTORY TABLE, FILTERS, INLINE EDIT & SELECTION
    // =========================================================================

    function resetFiltersObject() {
        state.inv.filters = {
            q: '',
            code_from: '',
            code_to: '',
            room: '',
            status: '',
            condition: '',
            responsible_person: '',
            checked_state: '',
            archive_status: 'აქტიური'
        };
    }

    function syncFilterInputsFromState() {
        const f = state.inv.filters;
        $('filter-q').value = f.q;
        $('filter-q-clear').classList.toggle('hidden', !f.q);
        $('filter-code-from').value = f.code_from;
        $('filter-code-to').value = f.code_to;
        $('filter-room').value = f.room;
        $('filter-status').value = f.status;
        $('filter-condition').value = f.condition;
        $('filter-responsible').value = f.responsible_person;
        $('filter-checked').value = f.checked_state;
        $('filter-archive').value = f.archive_status;
    }

    function hasNonDefaultFilter() {
        const f = state.inv.filters;
        return Boolean(
            f.q || f.code_from || f.code_to || f.room || f.status ||
            f.condition || f.responsible_person || f.checked_state ||
            f.archive_status !== 'აქტიური'
        );
    }

    function conditionBadgeHtml(val) {
        const v = (val || '').trim();
        let cls = 'badge-neutral';
        if (v === 'კარგი' || v === 'ახალი') cls = 'badge-good';
        else if (v === 'დაზიანებული') cls = 'badge-bad';
        else if (v === 'საშუალო' || v === 'სარემონტო') cls = 'badge-warn';
        return `<span class="badge ${cls}">${esc(v || '—')}</span>`;
    }

    function statusBadgeHtml(val) {
        const v = (val || '').trim();
        let cls = 'badge-neutral';
        if (v === 'გამოყენებაში') cls = 'badge-info';
        else if (v === 'საწყობში') cls = 'badge-warn';
        else if (v === 'მცირეფასიანი მარაგები') cls = 'badge-neutral';
        else if (v === 'ჩამოწერილი' || v === 'რემონტში') cls = 'badge-bad';
        return `<span class="badge ${cls}">${esc(v || '—')}</span>`;
    }

    async function loadItems() {
        try {
            const params = {
                ...state.inv.filters,
                grouped: state.inv.grouped ? 1 : 0,
                page: state.inv.page,
                per_page: state.inv.perPage,
                sort_by: state.inv.sortBy,
                sort_dir: state.inv.sortDir
            };
            const res = await apiGet('items', params);
            state.inv.items = res.items || [];
            state.inv.groups = res.groups || [];
            state.inv.total = res.total || 0;
            state.inv.totalQuantity = res.total_quantity || 0;
            state.inv.page = res.page || 1;
            state.inv.totalPages = res.total_pages || 1;

            renderInventoryTable();
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    function renderInventoryTable() {
        const tbody = $('inv-tbody');
        const isGrouped = state.inv.grouped;
        const rows = isGrouped ? state.inv.groups : state.inv.items;

        $('inv-total-count').textContent = state.inv.total.toLocaleString('ka-GE');
        $('inv-total-qty').textContent = state.inv.totalQuantity.toLocaleString('ka-GE');
        $('active-filter-indicator').classList.toggle('hidden', !hasNonDefaultFilter());
        $('btn-toggle-grouped')?.classList.toggle('btn-primary', isGrouped);
        $('btn-toggle-grouped')?.classList.toggle('btn-subtle', !isGrouped);

        const pageTxt = `${state.inv.page} / ${state.inv.totalPages}`;
        $('inv-page-label').textContent = pageTxt;
        $('inv-page-label-btm').textContent = pageTxt;
        $('inv-prev-page').disabled = state.inv.page <= 1;
        $('inv-prev-page-btm').disabled = state.inv.page <= 1;
        $('inv-next-page').disabled = state.inv.page >= state.inv.totalPages;
        $('inv-next-page-btm').disabled = state.inv.page >= state.inv.totalPages;

        // Update sort arrows
        document.querySelectorAll('#inv-table thead th.sortable').forEach(th => {
            const ind = th.querySelector('.sort-ind');
            if (!ind) return;
            if (th.dataset.sort === state.inv.sortBy) {
                ind.textContent = state.inv.sortDir === 'ASC' ? '▲' : '▼';
            } else {
                ind.textContent = '';
            }
        });

        $('inv-empty-state').classList.toggle('hidden', rows.length > 0);
        $('inv-thead-normal')?.classList.toggle('hidden', isGrouped);
        $('inv-thead-grouped')?.classList.toggle('hidden', !isGrouped);

        if (isGrouped) {
            tbody.innerHTML = rows.map(g => `
                <tr>
                    <td class="col-check">—</td>
                    <td><span class="code-pill">${esc(g.first_code)}..${esc(g.last_code)}</span></td>
                    <td class="item-name-cell"><strong>${esc(g.name)}</strong></td>
                    <td>${Number(g.rooms_count)} ოთახი</td>
                    <td class="col-num"><strong>${Number(g.total_quantity).toLocaleString('ka-GE')}</strong></td>
                    <td>${Number(g.damaged_count) > 0 ? `<span class="badge badge-bad">${Number(g.damaged_count)} დაზიანებული</span>` : '<span class="badge badge-good">კარგი</span>'}</td>
                    <td colspan="4">${Number(g.item_count).toLocaleString('ka-GE')} ჩანაწერი ჯგუფში</td>
                    <td class="col-actions">
                        <button type="button" class="row-btn btn-expand-group" data-name="${esc(g.name)}" title="ამ ჯგუფის ნივთების ნახვა">🔍 გაშლა</button>
                    </td>
                </tr>
            `).join('');
            $('select-all-filtered-banner').classList.add('hidden');
            updateBulkBar();
            return;
        }

        const items = state.inv.items;

        tbody.innerHTML = items.map((item, idx) => {
            const id = Number(item.id);
            const checked = state.selection.applyToFiltered || state.selection.ids.has(id);
            const isArchived = item.archive_status !== 'აქტიური';
            const rowClasses = [
                checked ? 'row-selected' : '',
                isArchived ? 'row-archived' : ''
            ].filter(Boolean).join(' ');

            return `
                <tr data-id="${id}" data-idx="${idx}" class="${rowClasses}">
                    <td class="col-check">
                        <input type="checkbox" class="row-check" data-id="${id}" data-idx="${idx}" ${checked ? 'checked' : ''}>
                    </td>
                    <td>
                        <button type="button" class="code-pill btn-open-item" data-id="${id}" title="სრული რედაქტირება და ისტორია">${esc(item.item_code)}</button>
                    </td>
                    <td class="item-name-cell">
                        <span class="cell-editable" data-inline="name" data-id="${id}" title="დააწკაპუნეთ შესაცვლელად">${esc(item.name)}</span>
                        ${isArchived ? '<span class="badge badge-neutral ml-8">არქივი</span>' : ''}
                    </td>
                    <td>
                        <span class="cell-editable" data-inline="room" data-id="${id}" title="ოთახის სწრაფი შეცვლა">
                            ${item.room ? esc(item.room) : '<span class="muted-placeholder">უთითებელი</span>'}
                        </span>
                    </td>
                    <td class="col-num">
                        <span class="cell-editable" data-inline="quantity" data-id="${id}" title="რაოდენობის შეცვლა"><strong>${Number(item.quantity)}</strong></span>
                    </td>
                    <td>
                        <span class="cell-editable" data-inline="condition" data-id="${id}" title="მდგომარეობის შეცვლა">${conditionBadgeHtml(item.condition)}</span>
                    </td>
                    <td>
                        <span class="cell-editable" data-inline="status" data-id="${id}" title="სტატუსის შეცვლა">${statusBadgeHtml(item.status)}</span>
                    </td>
                    <td>
                        <span class="cell-editable" data-inline="responsible_person" data-id="${id}" title="პასუხისმგებელი პირის მითითება">
                            ${item.responsible_person ? esc(item.responsible_person) : '<span class="muted-placeholder">+ მიბმა</span>'}
                        </span>
                    </td>
                    <td>
                        ${item.last_check_date ? `<span>${esc(item.last_check_date)}</span>` : '<span class="muted-placeholder">—</span>'}
                    </td>
                    <td class="desc-cell" title="${esc(item.description)}">
                        <span class="cell-editable" data-inline="description" data-id="${id}">
                            ${item.description ? esc(item.description) : '<span class="muted-placeholder">+ შენიშვნა</span>'}
                        </span>
                    </td>
                    <td class="col-actions">
                        <button type="button" class="row-btn check-ok btn-quick-check" data-id="${id}" title="შემოწმდა დღეს">✓</button>
                        <button type="button" class="row-btn btn-open-item" data-id="${id}" title="სრული რედაქტირება / ისტორია / QR">✏️</button>
                    </td>
                </tr>
            `;
        }).join('');

        syncHeaderCheckboxAndBanner();
        updateBulkBar();
    }

    function startInlineEdit(spanEl) {
        if (spanEl.querySelector('input, select')) return;
        const id = Number(spanEl.dataset.id);
        const field = spanEl.dataset.inline;
        const item = state.inv.items.find(x => Number(x.id) === id);
        if (!item) return;

        const currentVal = item[field] ?? '';
        let editor;

        if (field === 'quantity') {
            editor = document.createElement('input');
            editor.type = 'number';
            editor.min = '0';
            editor.value = String(currentVal);
            editor.style.width = '70px';
        } else {
            editor = document.createElement('input');
            editor.type = 'text';
            editor.value = String(currentVal);
            if (field === 'room') editor.setAttribute('list', 'datalist-rooms');
            if (field === 'responsible_person') editor.setAttribute('list', 'datalist-persons');
            if (field === 'condition') editor.setAttribute('list', 'datalist-conditions');
            if (field === 'status') editor.setAttribute('list', 'datalist-statuses');
        }
        editor.className = 'inline-editor-input';

        spanEl.innerHTML = '';
        spanEl.appendChild(editor);
        editor.focus();
        editor.select?.();

        let finished = false;
        const cancel = () => {
            if (finished) return;
            finished = true;
            renderInventoryTable();
        };

        const commit = async () => {
            if (finished) return;
            finished = true;
            const nextVal = field === 'quantity' ? Math.max(0, parseInt(editor.value || '0', 10)) : editor.value.trim();
            if (String(nextVal) === String(currentVal)) {
                renderInventoryTable();
                return;
            }
            try {
                const res = await apiPost('inline_update', { id, field, value: nextVal });
                Object.assign(item, res.item);
                syncMeta(res.meta);
                renderInventoryTable();
                toast(`განახლდა: ${item.item_code}`, 'success');
            } catch (err) {
                toast(err.message, 'error');
                renderInventoryTable();
            }
        };

        editor.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                commit();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                cancel();
            }
        });
        editor.addEventListener('blur', commit);
    }

    async function quickCheckRow(id) {
        try {
            const res = await apiPost('quick_check', { id });
            const idx = state.inv.items.findIndex(x => Number(x.id) === Number(id));
            if (idx !== -1) state.inv.items[idx] = res.item;
            syncMeta(res.meta);
            renderInventoryTable();
            toast(`✓ შემოწმდა: ${res.item.item_code}`, 'success');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    // Selection helpers
    function clearSelection() {
        state.selection.ids.clear();
        state.selection.applyToFiltered = false;
        state.selection.lastClickedIndex = null;
        syncHeaderCheckboxAndBanner();
        updateBulkBar();
    }

    function syncHeaderCheckboxAndBanner() {
        const pageIds = state.inv.items.map(i => Number(i.id));
        const allPageSelected = pageIds.length > 0 && (
            state.selection.applyToFiltered || pageIds.every(id => state.selection.ids.has(id))
        );
        $('check-all-page').checked = allPageSelected;

        const banner = $('select-all-filtered-banner');
        if (allPageSelected && state.inv.total > pageIds.length) {
            banner.classList.remove('hidden');
            if (state.selection.applyToFiltered) {
                $('select-banner-text').textContent = `მონიშნულია ფილტრის ყველა ${state.inv.total.toLocaleString('ka-GE')} ჩანაწერი.`;
                $('btn-toggle-select-filtered').textContent = 'მონიშვნის გაუქმება';
            } else {
                $('select-banner-text').textContent = `მონიშნულია ამ გვერდზე არსებული ${pageIds.length} ნივთი.`;
                $('btn-toggle-select-filtered').textContent = `მოვნიშნოთ ფილტრის ყველა ${state.inv.total.toLocaleString('ka-GE')} ჩანაწერი`;
            }
        } else {
            banner.classList.add('hidden');
        }
    }

    function updateBulkBar() {
        const count = state.selection.applyToFiltered ? state.inv.total : state.selection.ids.size;
        const bar = $('bulk-bar');
        if (state.activeTab !== 'inventory' || count === 0) {
            bar.classList.add('hidden');
            return;
        }
        bar.classList.remove('hidden');
        $('bulk-selected-count').textContent = count.toLocaleString('ka-GE');
        $('bulk-selected-label').textContent = state.selection.applyToFiltered
            ? 'ჩანაწერი მონიშნულია (მთელი ფილტრი)'
            : 'ნივთი მონიშნულია';
    }

    // =========================================================================
    // CREATE / EDIT SINGLE ITEM MODAL (+ ITEM HISTORY & SINGLE QR)
    // =========================================================================

    function openModal(id) {
        $(id)?.classList.remove('hidden');
    }

    function closeModal(id) {
        $(id)?.classList.add('hidden');
        if (id === 'modal-scanner') stopCameraScanner();
    }

    function switchItemModalTab(tabKey) {
        document.querySelectorAll('#item-modal-tabs .modal-tab').forEach(b => {
            b.classList.toggle('active', b.dataset.itab === tabKey);
        });
        document.querySelectorAll('#form-item .itab-pane').forEach(p => {
            p.classList.toggle('hidden', p.id !== `itab-${tabKey}`);
        });
    }

    function openCreateItemModal() {
        state.currentModalItem = null;
        $('modal-item-title').textContent = 'ახალი ნივთის დამატება';
        $('modal-item-subtitle').textContent = `მომდევნო თავისუფალი კოდი: ${state.meta.next_code}`;
        $('item-modal-tabs').classList.add('hidden');
        switchItemModalTab('details');

        $('batch-create-box').classList.remove('hidden');
        $('item-batch-count').value = '1';
        $('btn-delete-single').classList.add('hidden');

        $('item-id').value = '';
        $('item-code').value = state.meta.next_code;
        $('item-quantity').value = '1';
        $('item-name').value = '';
        $('item-room').value = state.inv.filters.room && state.inv.filters.room !== '__empty__' ? state.inv.filters.room : 'საწყობის ოთახი';
        $('item-responsible').value = '';
        $('item-condition').value = 'კარგი';
        $('item-status').value = 'საწყობში';
        $('item-last-check').value = '';
        $('item-reg-date').value = state.meta.georgian_now || '';
        $('item-archive').value = 'აქტიური';
        $('item-description').value = '';

        openModal('modal-item');
        setTimeout(() => $('item-name').focus(), 40);
    }

    async function openEditItemModal(id) {
        try {
            const res = await apiGet('item_detail', { id });
            const item = res.item;
            state.currentModalItem = item;

            $('modal-item-title').textContent = `${item.item_code} — ${item.name}`;
            $('modal-item-subtitle').textContent = `ბოლო განახლება: ${item.updated_at || '—'}`;
            $('item-modal-tabs').classList.remove('hidden');
            switchItemModalTab('details');

            $('batch-create-box').classList.add('hidden');
            $('btn-delete-single').classList.remove('hidden');

            $('item-id').value = item.id;
            $('item-code').value = item.item_code;
            $('item-quantity').value = item.quantity;
            $('item-name').value = item.name;
            $('item-room').value = item.room;
            $('item-responsible').value = item.responsible_person;
            $('item-condition').value = item.condition;
            $('item-status').value = item.status;
            $('item-last-check').value = item.last_check_date;
            $('item-reg-date').value = item.registration_date;
            $('item-archive').value = item.archive_status || 'აქტიური';
            $('item-description').value = item.description;

            // Render item history & photos
            renderAuditFeed($('single-item-history'), res.history || []);
            renderItemPhotos(res.photos || []);

            // Render single QR sticker preview
            const qrSvg = window.EuroQR.renderSVG(buildInspectUrl(item.item_code), { sizePx: 108, padding: 2 });
            $('single-qr-box').innerHTML = `
                ${qrSvg}
                <div class="qr-sticker-info">
                    <div class="qr-sticker-school">სკოლა ევრო-2000</div>
                    <div class="qr-sticker-code">${esc(item.item_code)}</div>
                    <div class="qr-sticker-name">${esc(item.name)}</div>
                    <div class="qr-sticker-room">${esc(item.room || '')}</div>
                </div>
            `;

            openModal('modal-item');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    // =========================================================================
    // MOBILE / QR QUICK INSPECT MODE
    // =========================================================================

    async function openQuickInspectByCode(rawCode) {
        try {
            const res = await apiGet('item_detail', { code: rawCode.trim() });
            const item = res.item;
            $('inspect-id').value = item.id;
            $('inspect-code').textContent = item.item_code;
            $('inspect-name').textContent = item.name;
            $('inspect-room').value = item.room || '';
            $('inspect-responsible').value = item.responsible_person || '';
            $('inspect-condition').value = item.condition || 'კარგი';
            $('inspect-status').value = item.status || 'საწყობში';
            $('inspect-description').value = item.description || '';
            $('inspect-qty').textContent = item.quantity;
            $('inspect-last-check').textContent = item.last_check_date || 'ჯერ არ შემოწმებულა';
            $('inspect-reg-date').textContent = item.registration_date || '—';

            $('inspect-banner').classList.remove('hidden');
            $('inspect-banner').scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (err) {
            toast(`კოდი "${rawCode}" ვერ მოიძებნა`, 'error');
        }
    }

    // =========================================================================
    // DIRECTORIES (ROOMS & PERSONS)
    // =========================================================================

    async function loadDirectories() {
        try {
            const res = await apiGet('catalog');
            renderDirectoryList('room', res.rooms || [], $('dir-rooms-list'), $('dir-rooms-count'));
            renderDirectoryList('responsible_person', res.responsible_persons || [], $('dir-persons-list'), $('dir-persons-count'));
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    function renderDirectoryList(category, list, container, badgeEl) {
        badgeEl.textContent = String(list.length);
        if (list.length === 0) {
            container.innerHTML = '<div class="empty-state">ჩანაწერები ჯერ არ არის დამატებული.</div>';
            return;
        }
        container.innerHTML = list.map(entry => {
            const isRoom = category === 'room';
            const isArch = Number(entry.archived || 0) === 1;
            return `
            <div class="dir-item ${isArch ? 'row-archived' : ''}">
                <div>
                    <span class="dir-item-name" data-dir-jump="${category}" data-val="${esc(entry.value)}">${esc(entry.value)}</span>
                    <span class="badge-muted ml-8">${Number(entry.count).toLocaleString('ka-GE')} ნივთი</span>
                    ${isArch ? '<span class="badge badge-neutral ml-8">არქივი</span>' : ''}
                </div>
                <div class="dir-item-actions">
                    ${isRoom && !isArch ? `<button type="button" class="row-btn" data-room-passport="${esc(entry.value)}" title="ოთახის პასპორტი (ბეჭდვა)">📄 პასპორტი</button>` : ''}
                    <button type="button" class="row-btn" data-dir-rename="${category}" data-val="${esc(entry.value)}" title="სახელის გადარქმევა ყველა ნივთზე">✏️</button>
                    ${isRoom && Number(entry.count) === 0 ? `<button type="button" class="row-btn" data-room-archive="${esc(entry.value)}" data-archived="${isArch ? 0 : 1}" title="${isArch ? 'არქივიდან აღდგენა' : 'ოთახის არქივაცია'}">${isArch ? '♻️' : '🗄'}</button>` : ''}
                    ${Number(entry.count) === 0 ? `<button type="button" class="row-btn" data-dir-del="${category}" data-val="${esc(entry.value)}" title="წაშლა">🗑</button>` : ''}
                </div>
            </div>
        `;
        }).join('');
    }

    // =========================================================================
    // AUDIT HISTORY FEED
    // =========================================================================

    async function loadAuditLogs() {
        try {
            const res = await apiGet('audit_logs', {
                page: state.audit.page,
                q: state.audit.q,
                action_type: state.audit.actionType
            });
            state.audit.logs = res.logs || [];
            state.audit.total = res.total || 0;
            state.audit.totalPages = res.total_pages || 1;

            $('audit-total-count').textContent = state.audit.total.toLocaleString('ka-GE');
            $('audit-page-label').textContent = `${state.audit.page} / ${state.audit.totalPages}`;
            $('audit-prev-btn').disabled = state.audit.page <= 1;
            $('audit-next-btn').disabled = state.audit.page >= state.audit.totalPages;

            renderAuditFeed($('audit-list'), state.audit.logs);
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    function renderAuditFeed(container, logs) {
        if (!logs || logs.length === 0) {
            container.innerHTML = '<div class="empty-state">ისტორიის ჩანაწერები არ მოიძებნა.</div>';
            return;
        }
        container.innerHTML = logs.map(log => {
            let changesObj = {};
            try { changesObj = JSON.parse(log.changes_json || '{}') || {}; } catch (_) {}
            const diffs = Object.entries(changesObj).map(([field, diff]) => {
                const fromTxt = diff.from ? esc(diff.from) : 'ცარიელი';
                const toTxt = diff.to ? esc(diff.to) : 'ცარიელი';
                return `<span class="diff-chip"><b>${esc(field)}:</b> <span class="diff-old">${fromTxt}</span> → <span class="diff-new">${toTxt}</span></span>`;
            }).join('');

            const hasItemJump = log.item_id && Number(log.item_id) > 0;
            const codePill = hasItemJump
                ? `<button type="button" class="code-pill btn-open-item" data-id="${Number(log.item_id)}">${esc(log.item_code)}</button>`
                : `<span class="code-pill">${esc(log.item_code || 'SYSTEM')}</span>`;

            return `
                <div class="audit-item">
                    <div class="audit-main">
                        <div class="audit-top">
                            ${codePill}
                            <span class="badge badge-info">${esc(log.action)}</span>
                            <span class="audit-summary">${esc(log.summary)}</span>
                        </div>
                        ${diffs ? `<div class="audit-diffs">${diffs}</div>` : ''}
                    </div>
                    <div class="audit-meta">
                        <div>👤 ${esc(log.user_name)}</div>
                        <div>${esc(log.created_at)}</div>
                    </div>
                </div>
            `;
        }).join('');
    }

    // =========================================================================
    // PRINTABLE QR CODE LABELS
    // =========================================================================

    async function openPrintLabels(mode) {
        try {
            let res;
            if (mode === 'single' && state.currentModalItem) {
                state.printItems = [state.currentModalItem];
            } else if (mode === 'selected' && !state.selection.applyToFiltered && state.selection.ids.size > 0) {
                const ids = Array.from(state.selection.ids).join(',');
                res = await apiGet('labels_data', { ids });
                state.printItems = res.items || [];
            } else {
                res = await apiGet('labels_data', { ...state.inv.filters, limit: 300 });
                state.printItems = res.items || [];
            }

            if (state.printItems.length === 0) {
                toast('დასაბეჭდი ნივთები არ მოიძებნა', 'error');
                return;
            }

            if (!$('print-base-url').value) {
                $('print-base-url').value = defaultBaseUrl();
            }
            renderPrintStickers();
            $('print-labels-overlay').classList.remove('hidden');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    function renderPrintStickers() {
        const sizeMode = $('print-size-select').value || 'md';
        const baseUrl = $('print-base-url').value || defaultBaseUrl();
        const grid = $('print-labels-grid');
        grid.className = `print-grid size-${sizeMode}`;

        const qrPx = sizeMode === 'sm' ? 68 : (sizeMode === 'lg' ? 110 : 84);
        $('print-count-label').textContent = String(state.printItems.length);

        grid.innerHTML = state.printItems.map(item => {
            const url = buildInspectUrl(item.item_code, baseUrl);
            const svg = window.EuroQR.renderSVG(url, { sizePx: qrPx, padding: 1 });
            return `
                <div class="qr-sticker">
                    ${svg}
                    <div class="qr-sticker-info">
                        <div class="qr-sticker-school">სკოლა ევრო-2000</div>
                        <div class="qr-sticker-code">${esc(item.item_code)}</div>
                        <div class="qr-sticker-name">${esc(item.name)}</div>
                        <div class="qr-sticker-room">${esc(item.room || '')}</div>
                    </div>
                </div>
            `;
        }).join('');
    }

    // =========================================================================
    // IN-BROWSER CAMERA QR SCANNER + MANUAL CODE LOOKUP
    // =========================================================================

    async function startCameraScanner() {
        const msgEl = $('camera-status-msg');
        stopCameraScanner();
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            msgEl.textContent = 'კამერაზე წვდომა მიუწვდომელია (საჭიროა HTTPS). გამოიყენეთ „QR ფოტოს გადაღება“ ან ჩაწერეთ კოდი ზემოთ.';
            return;
        }
        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: { ideal: 'environment' },
                    width: { ideal: 1280 },
                    height: { ideal: 720 }
                },
                audio: false
            });
            state.cameraStream = stream;
            const video = $('scanner-video');
            video.setAttribute('playsinline', 'true');
            video.setAttribute('autoplay', 'true');
            video.muted = true;
            video.srcObject = stream;
            await video.play();
            $('camera-preview-wrap').classList.remove('hidden');

            const canvas = document.createElement('canvas');
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            const hasJsQr = typeof window.jsQR === 'function';
            const detector = ('BarcodeDetector' in window)
                ? new window.BarcodeDetector({ formats: ['qr_code', 'code_128', 'code_39', 'ean_13', 'ean_8'] })
                : null;

            if (!hasJsQr && !detector) {
                msgEl.textContent = 'გამოიყენეთ „QR ფოტოს გადაღება“ ან ტელეფონის სტანდარტული კამერა.';
                return;
            }

            msgEl.textContent = 'მიუშვირეთ კამერა QR კოდს... (სკანირება უწყვეტია)';
            let lastScanAt = 0;
            let lastCode = '';
            let lastCodeAt = 0;

            const onDetected = (raw) => {
                const now = Date.now();
                if (raw === lastCode && (now - lastCodeAt) < 2200) {
                    return;
                }
                lastCode = raw;
                lastCodeAt = now;
                navigator.vibrate?.(70);
                handleScannedPayload(raw, true);
            };

            const tick = async (ts) => {
                if (!state.cameraStream) return;
                if (video.readyState >= 2 && video.videoWidth > 0 && (ts - lastScanAt) >= 140) {
                    lastScanAt = ts;
                    if (hasJsQr) {
                        const maxW = 640;
                        const scale = Math.min(1, maxW / video.videoWidth);
                        const w = Math.max(1, Math.round(video.videoWidth * scale));
                        const h = Math.max(1, Math.round(video.videoHeight * scale));
                        if (canvas.width !== w || canvas.height !== h) {
                            canvas.width = w;
                            canvas.height = h;
                        }
                        ctx.drawImage(video, 0, 0, w, h);
                        const imgData = ctx.getImageData(0, 0, w, h);
                        const qr = window.jsQR(imgData.data, w, h, { inversionAttempts: 'attemptBoth' });
                        if (qr && qr.data) {
                            onDetected(qr.data);
                        }
                    } else if (detector) {
                        try {
                            const codes = await detector.detect(video);
                            if (codes && codes.length > 0 && codes[0].rawValue) {
                                onDetected(codes[0].rawValue);
                            }
                        } catch (_) {}
                    }
                }
                if (state.cameraStream) {
                    state.scanRaf = requestAnimationFrame(tick);
                }
            };
            state.scanRaf = requestAnimationFrame(tick);
        } catch (err) {
            msgEl.textContent = 'კამერის ჩართვა ვერ მოხერხდა: ' + err.message + '. შეგიძლიათ გამოიყენოთ „QR ფოტოს გადაღება“.';
        }
    }

    async function scanQrFromPhotoFile(file) {
        const msgEl = $('camera-status-msg');
        if (!file || typeof window.jsQR !== 'function') return;
        try {
            const img = await new Promise((resolve, reject) => {
                const url = URL.createObjectURL(file);
                const i = new Image();
                i.onload = () => { URL.revokeObjectURL(url); resolve(i); };
                i.onerror = () => { URL.revokeObjectURL(url); reject(new Error('სურათის წაკითხვა ვერ მოხერხდა')); };
                i.src = url;
            });
            const maxW = 1000;
            const scale = Math.min(1, maxW / img.width);
            const w = Math.max(1, Math.round(img.width * scale));
            const h = Math.max(1, Math.round(img.height * scale));
            const canvas = document.createElement('canvas');
            canvas.width = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(img, 0, 0, w, h);
            const imgData = ctx.getImageData(0, 0, w, h);
            const qr = window.jsQR(imgData.data, w, h, { inversionAttempts: 'attemptBoth' });
            if (qr && qr.data) {
                handleScannedPayload(qr.data);
            } else {
                msgEl.textContent = 'ფოტოზე QR კოდი ვერ ამოიცნო. სცადეთ უფრო ახლოდან და მკაფიოდ.';
                toast('QR კოდი ვერ ამოიცნო', 'error');
            }
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    function stopCameraScanner() {
        if (state.scanRaf) cancelAnimationFrame(state.scanRaf);
        state.scanRaf = null;
        if (state.cameraStream) {
            state.cameraStream.getTracks().forEach(t => t.stop());
            state.cameraStream = null;
        }
        state.inspection.cameraTarget = 'lookup';
        $('camera-preview-wrap')?.classList.add('hidden');
    }

    async function handleScannedPayload(raw, keepOpen = false) {
        let code = raw.trim();
        try {
            const u = new URL(raw);
            if (u.searchParams.get('inspect')) {
                code = u.searchParams.get('inspect');
            }
        } catch (_) {}

        const resBox = $('scanner-live-result');

        if (!keepOpen) {
            stopCameraScanner();
            closeModal('modal-scanner');
            if (state.inspection.cameraTarget === 'inspection' && state.inspection.activeSession) {
                state.inspection.cameraTarget = 'lookup';
                confirmInspectionCode(code);
                return;
            }
            openQuickInspectByCode(code);
            return;
        }

        // Continuous scanning mode: keep camera open and show live result
        if (state.inspection.cameraTarget === 'inspection' && state.inspection.activeSession) {
            try {
                const res = await apiPost('inspection_confirm', {
                    session_id: Number(state.inspection.activeSession.id),
                    code
                });
                state.inspection.activeSession = res.session;
                state.inspection.items = res.items || [];
                renderInspectionWorkspace();
                resBox.classList.remove('hidden', 'is-error', 'is-warn');
                if (res.wrong_room) {
                    resBox.classList.add('is-warn');
                    resBox.innerHTML = `<strong>⚠️ ${esc(code)}</strong> — ნაპოვნია სხვა ოთახში! (დადასტურებულია: ${res.session.confirmed_count}/${res.session.total_expected})`;
                } else {
                    resBox.innerHTML = `<strong>✓ ${esc(code)}</strong> — დადასტურდა! (${res.session.confirmed_count}/${res.session.total_expected})`;
                }
            } catch (err) {
                resBox.classList.remove('hidden', 'is-warn');
                resBox.classList.add('is-error');
                resBox.innerHTML = `<strong>✕ ${esc(code)}</strong> — ${esc(err.message)}`;
            }
            return;
        }

        try {
            const res = await apiGet('item_detail', { code });
            const item = res.item;
            resBox.classList.remove('hidden', 'is-error', 'is-warn');
            resBox.innerHTML = `
                <div><span class="code-pill">${esc(item.item_code)}</span> <strong>${esc(item.name)}</strong></div>
                <div class="hint-text mt-8">ოთახი: <b>${esc(item.room || '—')}</b> · სტატუსი: <b>${esc(item.status)}</b> · ბოლო შემოწმება: <b>${esc(item.last_check_date || '—')}</b></div>
                <div class="scanner-live-actions">
                    <button type="button" class="btn btn-success btn-xs" data-scan-check="${Number(item.id)}">✓ შემოწმდა დღეს</button>
                    <button type="button" class="btn btn-subtle btn-xs" data-scan-open="${esc(item.item_code)}">სრული ბარათი</button>
                </div>
            `;
        } catch (err) {
            resBox.classList.remove('hidden', 'is-warn');
            resBox.classList.add('is-error');
            resBox.innerHTML = `<strong>✕ ${esc(code)}</strong> — ${esc(err.message)}`;
        }
    }

    // =========================================================================
    // EXPORT & IMPORT
    // =========================================================================

    function triggerExport(format, scopeOverride) {
        const scope = scopeOverride || $('export-scope').value || 'all';
        const qs = new URLSearchParams({ action: 'export', format, scope });

        if (scope === 'selected') {
            if (state.selection.applyToFiltered) {
                qs.set('scope', 'filtered');
                Object.entries(state.inv.filters).forEach(([k, v]) => qs.set(k, v));
            } else {
                if (state.selection.ids.size === 0) {
                    toast('ჯერ მონიშნეთ ნივთები ცხრილში', 'error');
                    return;
                }
                qs.set('ids', Array.from(state.selection.ids).join(','));
            }
        } else if (scope === 'filtered') {
            Object.entries(state.inv.filters).forEach(([k, v]) => qs.set(k, v));
        }

        window.location.href = `api.php?${qs.toString()}`;
    }

    // =========================================================================
    // EVENT LISTENERS
    // =========================================================================

    function bindEvents() {
        // Password visibility toggle
        $('toggle-login-pw').addEventListener('click', () => {
            const inp = $('login-password');
            inp.type = inp.type === 'password' ? 'text' : 'password';
        });

        // Login form
        $('login-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const errBox = $('login-error');
            errBox.classList.add('hidden');
            const btn = $('login-submit-btn');
            btn.disabled = true;
            try {
                const res = await apiPost('login', {
                    username: $('login-username').value.trim(),
                    password: $('login-password').value
                });
                $('login-password').value = '';
                await onAuthenticated(res);
                toast('მოგესალმებით სკოლა ევრო-2000-ის პორტალზე!', 'success');
            } catch (err) {
                errBox.textContent = err.message;
                errBox.classList.remove('hidden');
            } finally {
                btn.disabled = false;
            }
        });

        // Logout
        $('btn-logout').addEventListener('click', async () => {
            try { await apiPost('logout'); } catch (_) {}
            showLoginScreen();
        });

        // Navigation tabs
        document.querySelectorAll('.nav-tab').forEach(btn => {
            btn.addEventListener('click', () => switchTab(btn.dataset.tab));
        });
        $('brand-home-btn').addEventListener('click', () => switchTab('dashboard'));
        $('dash-goto-inv-btn').addEventListener('click', () => switchTab('inventory'));
        $('dash-refresh-btn').addEventListener('click', refreshDashboard);
        $('dash-all-logs-btn').addEventListener('click', () => switchTab('history'));

        // Topbar global modals
        $('btn-open-create').addEventListener('click', openCreateItemModal);
        $('btn-open-io').addEventListener('click', () => {
            $('export-scope').value = (state.selection.ids.size > 0 || state.selection.applyToFiltered) ? 'selected' : (hasNonDefaultFilter() ? 'filtered' : 'all');
            openModal('modal-io');
        });
        $('btn-open-scanner').addEventListener('click', () => {
            $('scanner-code-input').value = '';
            openModal('modal-scanner');
            setTimeout(() => $('scanner-code-input').focus(), 50);
        });
        $('btn-open-settings').addEventListener('click', () => {
            if (state.user) {
                $('set-username').value = state.user.username || '';
                $('set-display-name').value = state.user.display_name || '';
                $('set-email').value = state.user.email || '';
                if ((state.user.role || 'admin') === 'admin') loadUsersList();
            }
            $('set-new-password').value = '';
            $('set-current-password').value = '';
            openModal('modal-settings');
        });

        // Close modal buttons & backdrop click
        document.querySelectorAll('[data-close]').forEach(btn => {
            btn.addEventListener('click', () => closeModal(btn.dataset.close));
        });
        document.querySelectorAll('.modal-backdrop').forEach(backdrop => {
            backdrop.addEventListener('click', (e) => {
                if (e.target === backdrop) closeModal(backdrop.id);
            });
        });

        // Dashboard click-to-filter delegation
        $('tab-dashboard').addEventListener('click', (e) => {
            const kpi = e.target.closest('[data-kpi-filter]');
            if (kpi) {
                const mode = kpi.dataset.kpiFilter;
                if (mode === 'active') applyFilterAndOpenInventory({ archive_status: 'აქტიური' });
                if (mode === 'in_use') applyFilterAndOpenInventory({ status: 'გამოყენებაში' });
                if (mode === 'in_storage') applyFilterAndOpenInventory({ status: 'საწყობში' });
                if (mode === 'checked') applyFilterAndOpenInventory({ checked_state: 'checked' });
                if (mode === 'damaged') applyFilterAndOpenInventory({ condition: 'დაზიანებული' });
                return;
            }
            const roomRow = e.target.closest('[data-jump-room]');
            if (roomRow) {
                applyFilterAndOpenInventory({ room: roomRow.dataset.jumpRoom });
                return;
            }
            const statusBtn = e.target.closest('[data-jump-status]');
            if (statusBtn) {
                applyFilterAndOpenInventory({ status: statusBtn.dataset.jumpStatus });
                return;
            }
            const condBtn = e.target.closest('[data-jump-condition]');
            if (condBtn) {
                applyFilterAndOpenInventory({ condition: condBtn.dataset.jumpCondition });
                return;
            }
            const qRow = e.target.closest('[data-jump-q]');
            if (qRow) {
                applyFilterAndOpenInventory({ q: qRow.dataset.jumpQ });
                return;
            }
            const openBtn = e.target.closest('.btn-open-item');
            if (openBtn) {
                openEditItemModal(openBtn.dataset.id);
            }
        });

        // Inventory search & filters (debounced text inputs)
        let searchTimer = null;
        const triggerDebouncedFilter = () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                state.inv.filters.q = $('filter-q').value.trim();
                state.inv.filters.code_from = $('filter-code-from').value.trim();
                state.inv.filters.code_to = $('filter-code-to').value.trim();
                $('filter-q-clear').classList.toggle('hidden', !state.inv.filters.q);
                state.inv.page = 1;
                clearSelection();
                loadItems();
            }, 240);
        };
        $('filter-q').addEventListener('input', triggerDebouncedFilter);
        $('filter-code-from').addEventListener('input', triggerDebouncedFilter);
        $('filter-code-to').addEventListener('input', triggerDebouncedFilter);

        $('filter-q-clear').addEventListener('click', () => {
            $('filter-q').value = '';
            triggerDebouncedFilter();
        });

        const selectMap = {
            'filter-room': 'room',
            'filter-status': 'status',
            'filter-condition': 'condition',
            'filter-responsible': 'responsible_person',
            'filter-checked': 'checked_state',
            'filter-archive': 'archive_status'
        };
        Object.entries(selectMap).forEach(([elId, key]) => {
            $(elId).addEventListener('change', (e) => {
                state.inv.filters[key] = e.target.value;
                state.inv.page = 1;
                clearSelection();
                loadItems();
            });
        });

        const resetAllFilters = () => {
            resetFiltersObject();
            syncFilterInputsFromState();
            state.inv.page = 1;
            clearSelection();
            loadItems();
        };
        $('btn-reset-filters').addEventListener('click', resetAllFilters);
        $('empty-reset-btn').addEventListener('click', resetAllFilters);

        // Quick export & QR print from filter bar
        $('btn-export-quick').addEventListener('click', () => triggerExport('xlsx', 'filtered'));
        $('btn-print-filtered-qr').addEventListener('click', () => openPrintLabels('filtered'));

        // Sorting & Pagination
        document.querySelectorAll('#inv-table thead th.sortable').forEach(th => {
            th.addEventListener('click', () => {
                const col = th.dataset.sort;
                if (state.inv.sortBy === col) {
                    state.inv.sortDir = state.inv.sortDir === 'ASC' ? 'DESC' : 'ASC';
                } else {
                    state.inv.sortBy = col;
                    state.inv.sortDir = 'ASC';
                }
                loadItems();
            });
        });

        $('inv-per-page').addEventListener('change', (e) => {
            state.inv.perPage = parseInt(e.target.value, 10) || 50;
            state.inv.page = 1;
            loadItems();
        });
        const prevPage = () => { if (state.inv.page > 1) { state.inv.page--; loadItems(); } };
        const nextPage = () => { if (state.inv.page < state.inv.totalPages) { state.inv.page++; loadItems(); } };
        $('inv-prev-page').addEventListener('click', prevPage);
        $('inv-prev-page-btm').addEventListener('click', prevPage);
        $('inv-next-page').addEventListener('click', nextPage);
        $('inv-next-page-btm').addEventListener('click', nextPage);

        // Table checkboxes, inline edit, quick check, open modal
        $('check-all-page').addEventListener('change', (e) => {
            const checked = e.target.checked;
            state.selection.applyToFiltered = false;
            state.inv.items.forEach(item => {
                const id = Number(item.id);
                if (checked) state.selection.ids.add(id);
                else state.selection.ids.delete(id);
            });
            renderInventoryTable();
        });

        $('btn-toggle-select-filtered').addEventListener('click', () => {
            if (state.selection.applyToFiltered) {
                clearSelection();
                renderInventoryTable();
            } else {
                state.selection.applyToFiltered = true;
                syncHeaderCheckboxAndBanner();
                updateBulkBar();
            }
        });

        $('inv-tbody').addEventListener('click', (e) => {
            const chk = e.target.closest('.row-check');
            if (chk) {
                const id = Number(chk.dataset.id);
                const idx = Number(chk.dataset.idx);
                state.selection.applyToFiltered = false;

                if (e.shiftKey && state.selection.lastClickedIndex !== null) {
                    const [start, end] = [state.selection.lastClickedIndex, idx].sort((a, b) => a - b);
                    for (let i = start; i <= end; i++) {
                        const rowItem = state.inv.items[i];
                        if (rowItem) {
                            if (chk.checked) state.selection.ids.add(Number(rowItem.id));
                            else state.selection.ids.delete(Number(rowItem.id));
                        }
                    }
                } else {
                    if (chk.checked) state.selection.ids.add(id);
                    else state.selection.ids.delete(id);
                }
                state.selection.lastClickedIndex = idx;
                renderInventoryTable();
                return;
            }

            const inlineEl = e.target.closest('.cell-editable');
            if (inlineEl) {
                startInlineEdit(inlineEl);
                return;
            }

            const qcBtn = e.target.closest('.btn-quick-check');
            if (qcBtn) {
                quickCheckRow(qcBtn.dataset.id);
                return;
            }

            const openBtn = e.target.closest('.btn-open-item');
            if (openBtn) {
                openEditItemModal(openBtn.dataset.id);
                return;
            }
            const grpBtn = e.target.closest('.btn-expand-group');
            if (grpBtn) {
                state.inv.grouped = false;
                state.inv.filters.q = grpBtn.dataset.name;
                $('filter-q').value = grpBtn.dataset.name;
                $('filter-q-clear').classList.remove('hidden');
                state.inv.page = 1;
                clearSelection();
                loadItems();
            }
        });

        $('btn-toggle-grouped')?.addEventListener('click', () => {
            state.inv.grouped = !state.inv.grouped;
            state.inv.page = 1;
            clearSelection();
            loadItems();
        });

        // Item Modal tabs, stamp date, save, delete, single QR print
        document.querySelectorAll('#item-modal-tabs .modal-tab').forEach(btn => {
            btn.addEventListener('click', () => switchItemModalTab(btn.dataset.itab));
        });

        $('btn-stamp-now').addEventListener('click', () => {
            $('item-last-check').value = state.meta.georgian_now || new Date().toLocaleString('ka-GE');
        });

        $('btn-print-single-qr').addEventListener('click', () => {
            closeModal('modal-item');
            openPrintLabels('single');
        });

        $('form-item').addEventListener('submit', async (e) => {
            e.preventDefault();
            const id = $('item-id').value;
            const payload = {
                item_code: $('item-code').value.trim(),
                quantity: parseInt($('item-quantity').value || '1', 10),
                name: $('item-name').value.trim(),
                room: $('item-room').value.trim(),
                responsible_person: $('item-responsible').value.trim(),
                condition: $('item-condition').value.trim(),
                status: $('item-status').value.trim(),
                last_check_date: $('item-last-check').value.trim(),
                registration_date: $('item-reg-date').value.trim(),
                archive_status: $('item-archive').value,
                description: $('item-description').value.trim()
            };

            try {
                if (id) {
                    payload.id = Number(id);
                    const res = await apiPost('update_item', payload);
                    syncMeta(res.meta);
                    toast(`შენახულია: ${res.item.item_code}`, 'success');
                } else {
                    payload.batch_count = parseInt($('item-batch-count').value || '1', 10);
                    const res = await apiPost('create_item', payload);
                    syncMeta(res.meta);
                    toast(`დაემატა ${res.created_count} ახალი ჩანაწერი!`, 'success');
                }
                closeModal('modal-item');
                if (state.activeTab === 'inventory') loadItems();
                else refreshDashboard();
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('btn-delete-single').addEventListener('click', async () => {
            const id = Number($('item-id').value);
            if (!id) return;
            if (!confirm('ნამდვილად გსურთ ამ ნივთის სამუდამოდ წაშლა? (სასურველია გამოიყენოთ „არქივირებული“ სტატუსი)')) return;
            try {
                const res = await apiPost('delete_items', { ids: [id] });
                syncMeta(res.meta);
                closeModal('modal-item');
                toast('ნივთი წაიშალა', 'success');
                if (state.activeTab === 'inventory') loadItems();
                else refreshDashboard();
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        // Floating Bulk Action Bar & Bulk Modal
        $('bulk-btn-clear').addEventListener('click', () => {
            clearSelection();
            renderInventoryTable();
        });

        document.querySelectorAll('.bulk-enable').forEach(chk => {
            chk.addEventListener('change', () => {
                const target = $(chk.dataset.target);
                if (target) {
                    target.disabled = !chk.checked;
                    if (chk.checked) target.focus();
                }
            });
        });

        $('bulk-btn-edit').addEventListener('click', () => {
            document.querySelectorAll('.bulk-enable').forEach(chk => {
                chk.checked = false;
                const t = $(chk.dataset.target);
                if (t) { t.disabled = true; if (t.tagName === 'INPUT') t.value = ''; }
            });
            $('bulk-mark-checked').checked = false;
            openModal('modal-bulk');
        });

        $('form-bulk').addEventListener('submit', async (e) => {
            e.preventDefault();
            const updates = {};
            const map = {
                'bulk-room': 'room',
                'bulk-transfer-comment': 'transfer_comment',
                'bulk-responsible': 'responsible_person',
                'bulk-status': 'status',
                'bulk-condition': 'condition',
                'bulk-archive': 'archive_status',
                'bulk-description': 'description'
            };
            document.querySelectorAll('.bulk-enable').forEach(chk => {
                if (chk.checked) {
                    const el = $(chk.dataset.target);
                    updates[map[chk.dataset.target]] = el.value.trim();
                }
            });
            if ($('bulk-mark-checked').checked) {
                updates.mark_checked_today = true;
            }
            if (updates.description !== undefined) {
                updates.description_mode = $('bulk-desc-mode').value;
            }

            try {
                const res = await apiPost('bulk_update', {
                    apply_to_filtered: state.selection.applyToFiltered,
                    filter: state.inv.filters,
                    ids: Array.from(state.selection.ids),
                    updates
                });
                syncMeta(res.meta);
                closeModal('modal-bulk');
                clearSelection();
                loadItems();
                toast(`მასობრივად განახლდა ${res.modified_count} ჩანაწერი!`, 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('bulk-btn-check').addEventListener('click', async () => {
            try {
                const res = await apiPost('bulk_update', {
                    apply_to_filtered: state.selection.applyToFiltered,
                    filter: state.inv.filters,
                    ids: Array.from(state.selection.ids),
                    updates: { mark_checked_today: true }
                });
                syncMeta(res.meta);
                clearSelection();
                loadItems();
                toast(`✓ შემოწმდა ${res.modified_count} ნივთი!`, 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('bulk-btn-qr').addEventListener('click', () => {
            openPrintLabels(state.selection.applyToFiltered ? 'filtered' : 'selected');
        });

        $('bulk-btn-export').addEventListener('click', () => triggerExport('xlsx', 'selected'));

        $('bulk-btn-delete').addEventListener('click', async () => {
            if (state.selection.applyToFiltered) {
                toast('უსაფრთხოების მიზნით, წაშლა შესაძლებელია მხოლოდ გვერდზე მონიშნული ნივთებისთვის.', 'error');
                return;
            }
            const count = state.selection.ids.size;
            if (!confirm(`ნამდვილად გსურთ მონიშნული ${count} ნივთის სამუდამოდ წაშლა?`)) return;
            try {
                const res = await apiPost('delete_items', { ids: Array.from(state.selection.ids) });
                syncMeta(res.meta);
                clearSelection();
                loadItems();
                toast(`წაიშალა ${res.deleted_count} ნივთი`, 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        // Quick-Inspect Banner actions
        $('inspect-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const id = Number($('inspect-id').value);
            try {
                const res = await apiPost('quick_check', {
                    id,
                    room: $('inspect-room').value.trim(),
                    responsible_person: $('inspect-responsible').value.trim(),
                    condition: $('inspect-condition').value,
                    status: $('inspect-status').value,
                    description: $('inspect-description').value.trim()
                });
                syncMeta(res.meta);
                $('inspect-last-check').textContent = res.item.last_check_date;
                toast(`✓ ${res.item.item_code} წარმატებით შემოწმდა და შეინახა!`, 'success');
                if (state.activeTab === 'inventory') loadItems();
                else refreshDashboard();
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('inspect-open-full').addEventListener('click', () => {
            const id = Number($('inspect-id').value);
            if (id) openEditItemModal(id);
        });

        $('inspect-next-lookup').addEventListener('click', () => {
            $('scanner-code-input').value = '';
            openModal('modal-scanner');
            setTimeout(() => $('scanner-code-input').focus(), 50);
        });

        $('inspect-close-btn').addEventListener('click', () => {
            $('inspect-banner').classList.add('hidden');
            if (window.location.search.includes('inspect=')) {
                window.history.replaceState({}, '', window.location.pathname);
            }
        });

        // Directories actions
        $('form-add-room').addEventListener('submit', async (e) => {
            e.preventDefault();
            const val = $('input-new-room').value.trim();
            if (!val) return;
            try {
                const res = await apiPost('catalog_add', { category: 'room', value: val });
                $('input-new-room').value = '';
                syncMeta(res.meta);
                loadDirectories();
                toast(`ოთახი „${val}“ დაემატა`, 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('form-add-person').addEventListener('submit', async (e) => {
            e.preventDefault();
            const val = $('input-new-person').value.trim();
            if (!val) return;
            try {
                const res = await apiPost('catalog_add', { category: 'responsible_person', value: val });
                $('input-new-person').value = '';
                syncMeta(res.meta);
                loadDirectories();
                toast(`პასუხისმგებელი პირი „${val}“ დაემატა`, 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('tab-directories').addEventListener('click', async (e) => {
            const jump = e.target.closest('[data-dir-jump]');
            if (jump) {
                applyFilterAndOpenInventory({ [jump.dataset.dirJump]: jump.dataset.val });
                return;
            }
            const ren = e.target.closest('[data-dir-rename]');
            if (ren) {
                const oldVal = ren.dataset.val;
                const newVal = prompt('შეიყვანეთ ახალი დასახელება (ავტომატურად განახლდება ყველა შესაბამის ნივთზე):', oldVal);
                if (!newVal || newVal.trim() === '' || newVal.trim() === oldVal) return;
                try {
                    const res = await apiPost('catalog_rename', {
                        category: ren.dataset.dirRename,
                        old_value: oldVal,
                        new_value: newVal.trim()
                    });
                    syncMeta(res.meta);
                    loadDirectories();
                    toast(`განახლდა (${res.affected} ნივთზე)`, 'success');
                } catch (err) {
                    toast(err.message, 'error');
                }
                return;
            }
            const del = e.target.closest('[data-dir-del]');
            if (del) {
                try {
                    const res = await apiPost('catalog_delete', {
                        category: del.dataset.dirDel,
                        value: del.dataset.val
                    });
                    syncMeta(res.meta);
                    loadDirectories();
                    toast('ჩანაწერი წაიშალა ცნობარიდან', 'success');
                } catch (err) {
                    toast(err.message, 'error');
                }
                return;
            }
            const archBtn = e.target.closest('[data-room-archive]');
            if (archBtn) {
                try {
                    const res = await apiPost('catalog_archive', {
                        value: archBtn.dataset.roomArchive,
                        archived: Number(archBtn.dataset.archived) === 1
                    });
                    syncMeta(res.meta);
                    loadDirectories();
                    toast('ოთახის სტატუსი განახლდა', 'success');
                } catch (err) {
                    toast(err.message, 'error');
                }
                return;
            }
            const passBtn = e.target.closest('[data-room-passport]');
            if (passBtn) {
                openRoomPassport(passBtn.dataset.roomPassport);
            }
        });

        // Audit History tab actions
        let auditTimer = null;
        $('audit-q').addEventListener('input', () => {
            clearTimeout(auditTimer);
            auditTimer = setTimeout(() => {
                state.audit.q = $('audit-q').value.trim();
                state.audit.page = 1;
                loadAuditLogs();
            }, 260);
        });
        $('audit-action-type').addEventListener('change', (e) => {
            state.audit.actionType = e.target.value;
            state.audit.page = 1;
            loadAuditLogs();
        });
        $('audit-refresh-btn').addEventListener('click', loadAuditLogs);
        $('audit-prev-btn').addEventListener('click', () => {
            if (state.audit.page > 1) { state.audit.page--; loadAuditLogs(); }
        });
        $('audit-next-btn').addEventListener('click', () => {
            if (state.audit.page < state.audit.totalPages) { state.audit.page++; loadAuditLogs(); }
        });
        $('audit-list').addEventListener('click', (e) => {
            const openBtn = e.target.closest('.btn-open-item');
            if (openBtn) openEditItemModal(openBtn.dataset.id);
        });

        // Export & Import Modal
        $('btn-do-export-xlsx').addEventListener('click', () => triggerExport('xlsx'));
        $('btn-do-export-csv').addEventListener('click', () => triggerExport('csv'));

        $('form-import').addEventListener('submit', async (e) => {
            e.preventDefault();
            const fileInput = $('import-file');
            if (!fileInput.files || fileInput.files.length === 0) return;
            const fd = new FormData();
            fd.append('file', fileInput.files[0]);
            fd.append('mode', $('import-mode').value);
            fd.append('csrf_token', state.csrfToken);

            const btn = $('btn-do-import');
            btn.disabled = true;
            btn.textContent = 'მიმდინარეობს შემოწმება...';
            try {
                const res = await fetch('api.php?action=import_preview', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': state.csrfToken },
                    body: fd
                });
                const data = await res.json();
                if (!res.ok || !data.ok) throw new Error(data.error || 'შემოწმება ვერ შესრულდა');

                state.importPreviewId = data.preview_id;
                $('import-preview-summary').innerHTML = `
                    <strong>📄 ${esc(data.filename)}</strong><br>
                    ახალი დასამატებელი: <b class="diff-new">${data.to_insert}</b> ·
                    განახლდება: <b>${data.to_update}</b> ·
                    უცვლელი: ${data.unchanged} ·
                    შეცდომა: <b class="diff-old">${data.error_count}</b>
                `;
                $('import-preview-errors').innerHTML = (data.errors || []).length
                    ? `<div class="alert alert-danger">${data.errors.map(er => `<div>• ${esc(er)}</div>`).join('')}</div>`
                    : '';
                $('import-preview-samples').innerHTML = (data.sample_changes || []).length
                    ? `<div style="max-height:130px;overflow-y:auto;">${data.sample_changes.map(s => `<div><span class="badge badge-info">${esc(s.type)}</span> <b>${esc(s.code)}</b> — ${esc(s.name)} (${esc(s.detail)})</div>`).join('')}</div>`
                    : '';
                $('btn-commit-import').disabled = (data.to_insert + data.to_update) === 0;
                $('import-preview-box').classList.remove('hidden');
            } catch (err) {
                toast(err.message, 'error');
            } finally {
                btn.disabled = false;
                btn.textContent = '🔍 შემოწმება და წინასწარი ნახვა';
            }
        });

        $('btn-commit-import')?.addEventListener('click', async () => {
            if (!state.importPreviewId) return;
            try {
                const res = await apiPost('import_commit', { preview_id: state.importPreviewId });
                state.importPreviewId = null;
                $('import-preview-box').classList.add('hidden');
                $('import-file').value = '';
                syncMeta(res.meta);
                closeModal('modal-io');
                toast(`იმპორტი დასრულდა: დაემატა ${res.inserted}, განახლდა ${res.updated}`, 'success');
                refreshDashboard();
                if (state.activeTab === 'inventory') loadItems();
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('btn-cancel-import')?.addEventListener('click', () => {
            state.importPreviewId = null;
            $('import-preview-box').classList.add('hidden');
        });

        // Scanner / Quick code lookup modal
        $('form-quick-lookup').addEventListener('submit', (e) => {
            e.preventDefault();
            const val = $('scanner-code-input').value.trim();
            if (!val) return;
            handleScannedPayload(val);
        });
        $('btn-start-camera').addEventListener('click', startCameraScanner);
        $('scanner-photo-input')?.addEventListener('change', (e) => {
            const f = e.target.files && e.target.files[0];
            e.target.value = '';
            if (f) scanQrFromPhotoFile(f);
        });
        $('scanner-live-result')?.addEventListener('click', async (e) => {
            const chk = e.target.closest('[data-scan-check]');
            if (chk) {
                try {
                    const res = await apiPost('quick_check', { id: Number(chk.dataset.scanCheck) });
                    toast(`✓ ${res.item.item_code} შემოწმდა!`, 'success');
                    chk.textContent = '✓ შემოწმდა';
                    chk.disabled = true;
                } catch (err) {
                    toast(err.message, 'error');
                }
                return;
            }
            const opn = e.target.closest('[data-scan-open]');
            if (opn) {
                stopCameraScanner();
                closeModal('modal-scanner');
                openQuickInspectByCode(opn.dataset.scanOpen);
            }
        });

        // Settings, Users & Backup
        $('form-settings').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await apiPost('change_credentials', {
                    new_username: $('set-username').value.trim(),
                    new_display_name: $('set-display-name').value.trim(),
                    new_email: $('set-email').value.trim(),
                    new_password: $('set-new-password').value,
                    current_password: $('set-current-password').value
                });
                state.user = res.user;
                $('topbar-user-name').textContent = res.user.display_name;
                $('set-current-password').value = '';
                $('set-new-password').value = '';
                toast('პროფილის მონაცემები განახლდა!', 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('form-new-user')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await apiPost('user_save', {
                    username: $('nu-username').value.trim(),
                    display_name: $('nu-display').value.trim(),
                    role: $('nu-role').value,
                    password: $('nu-password').value
                });
                $('form-new-user').reset();
                renderUsersList(res.users || []);
                toast('მომხმარებელი დაემატა', 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('users-list-box')?.addEventListener('click', async (e) => {
            const delBtn = e.target.closest('[data-user-del]');
            if (!delBtn) return;
            if (!confirm('წავშალოთ ეს მომხმარებელი?')) return;
            try {
                const res = await apiPost('user_delete', { id: Number(delBtn.dataset.userDel) });
                renderUsersList(res.users || []);
                toast('მომხმარებელი წაიშალა', 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        $('btn-backup-json')?.addEventListener('click', () => {
            window.location.href = 'api.php?action=backup_json';
        });

        $('form-restore-json')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const f = $('restore-json-file');
            if (!f.files || !f.files.length) return;
            if (!confirm('ყურადღება: JSON ფაილიდან აღდგენა ჩაანაცვლებს მიმდინარე მონაცემებს. გავაგრძელოთ?')) return;
            const fd = new FormData();
            fd.append('file', f.files[0]);
            fd.append('csrf_token', state.csrfToken);
            try {
                const res = await fetch('api.php?action=restore_json', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': state.csrfToken },
                    body: fd
                });
                const data = await res.json();
                if (!res.ok || !data.ok) throw new Error(data.error || 'აღდგენა ვერ შესრულდა');
                syncMeta(data.meta);
                f.value = '';
                closeModal('modal-settings');
                toast(`ბაზა აღდგა (${data.restored_items} ნივთი)`, 'success');
                refreshDashboard();
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        // Photo Upload & Lightbox
        $('item-photo-input')?.addEventListener('change', async (e) => {
            const files = Array.from(e.target.files || []);
            if (!files.length || !state.currentModalItem) return;
            const itemId = Number(state.currentModalItem.id);
            const statusEl = $('photo-upload-status');
            let uploaded = 0;
            for (const file of files) {
                if (state.currentPhotos.length + uploaded >= 30) {
                    toast('მაქსიმუმ 30 ფოტო ერთ ნივთზე', 'error');
                    break;
                }
                statusEl.textContent = `მუშავდება და იტვირთება (${uploaded + 1}/${files.length})...`;
                try {
                    const blob = await compressImageFile(file, 800, 100 * 1024);
                    const fd = new FormData();
                    fd.append('item_id', String(itemId));
                    fd.append('photo', blob, file.name.replace(/\.[^.]+$/, '') + '.jpg');
                    fd.append('csrf_token', state.csrfToken);
                    const res = await fetch('api.php?action=upload_photo', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'X-CSRF-Token': state.csrfToken },
                        body: fd
                    });
                    const data = await res.json();
                    if (!res.ok || !data.ok) throw new Error(data.error || 'ატვირთვის შეცდომა');
                    renderItemPhotos(data.photos || []);
                    uploaded++;
                } catch (err) {
                    toast(err.message, 'error');
                }
            }
            statusEl.textContent = '';
            e.target.value = '';
            if (uploaded > 0) toast(`აიტვირთა ${uploaded} ფოტო`, 'success');
        });

        $('item-photos-grid')?.addEventListener('click', (e) => {
            const card = e.target.closest('[data-photo-idx]');
            if (card) openLightbox(Number(card.dataset.photoIdx));
        });
        $('lightbox-prev')?.addEventListener('click', () => openLightbox(state.lightboxIndex - 1));
        $('lightbox-next')?.addEventListener('click', () => openLightbox(state.lightboxIndex + 1));
        $('lightbox-delete')?.addEventListener('click', async () => {
            const p = state.currentPhotos[state.lightboxIndex];
            if (!p || !confirm('წავშალოთ ეს ფოტო?')) return;
            try {
                const res = await apiPost('delete_photo', { id: Number(p.id) });
                closeModal('modal-lightbox');
                renderItemPhotos(res.photos || []);
                toast('ფოტო წაიშალა', 'success');
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        // Inspections Tab Events
        $('btn-insp-start')?.addEventListener('click', startInspection);
        $('btn-insp-refresh-list')?.addEventListener('click', loadInspectionSessions);
        $('btn-insp-close-ws')?.addEventListener('click', () => {
            state.inspection.activeSession = null;
            $('insp-workspace').classList.add('hidden');
        });
        $('form-insp-scan')?.addEventListener('submit', (e) => {
            e.preventDefault();
            const val = $('insp-scan-input').value.trim();
            if (!val) return;
            $('insp-scan-input').value = '';
            confirmInspectionCode(val);
        });
        $('btn-insp-camera')?.addEventListener('click', () => {
            state.inspection.cameraTarget = 'inspection';
            openModal('modal-scanner');
            startCameraScanner();
        });
        $('insp-filter-pills')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-ifilter]');
            if (!btn) return;
            state.inspection.filter = btn.dataset.ifilter;
            document.querySelectorAll('#insp-filter-pills .btn').forEach(b => b.classList.toggle('active', b === btn));
            renderInspectionWorkspace();
        });
        $('insp-tbody')?.addEventListener('click', (e) => {
            const cBtn = e.target.closest('[data-insp-confirm]');
            if (!cBtn) return;
            const lid = Number(cBtn.dataset.inspConfirm);
            const row = cBtn.closest('tr');
            const qty = Number(row.querySelector('.insp-qty-inp')?.value ?? 1);
            const cond = row.querySelector('.insp-cond-sel')?.value ?? 'კარგი';
            const note = row.querySelector('.insp-note-inp')?.value ?? '';
            confirmInspectionLine(lid, qty, cond, note);
        });
        $('btn-insp-complete')?.addEventListener('click', completeInspection);
        $('insp-sessions-list')?.addEventListener('click', (e) => {
            const openSess = e.target.closest('[data-open-session]');
            if (openSess) openInspectionSession(Number(openSess.dataset.openSession));
        });

        // Transfers Tab Events
        let trTimer = null;
        $('tr-q')?.addEventListener('input', () => {
            clearTimeout(trTimer);
            trTimer = setTimeout(() => { state.transfers.page = 1; loadTransfers(); }, 250);
        });
        ['tr-room', 'tr-date-from', 'tr-date-to'].forEach(id => {
            $(id)?.addEventListener('change', () => { state.transfers.page = 1; loadTransfers(); });
        });
        $('tr-refresh-btn')?.addEventListener('click', loadTransfers);
        $('tr-prev-btn')?.addEventListener('click', () => { if (state.transfers.page > 1) { state.transfers.page--; loadTransfers(); } });
        $('tr-next-btn')?.addEventListener('click', () => { if (state.transfers.page < state.transfers.totalPages) { state.transfers.page++; loadTransfers(); } });

        // Room Passport print overlay
        $('btn-passport-print')?.addEventListener('click', () => window.print());
        $('btn-passport-close')?.addEventListener('click', () => $('print-passport-overlay').classList.add('hidden'));

        // Print overlay controls
        $('print-size-select').addEventListener('change', renderPrintStickers);
        $('print-base-url').addEventListener('change', renderPrintStickers);
        $('btn-trigger-browser-print').addEventListener('click', () => {
            renderPrintStickers();
            window.print();
        });
        $('btn-close-print').addEventListener('click', () => {
            $('print-labels-overlay').classList.add('hidden');
        });
    }

    // =========================================================================
    // HELPER MODULES: PHOTOS, USERS, PASSPORT, INSPECTIONS, TRANSFERS
    // =========================================================================

    function renderItemPhotos(photos) {
        state.currentPhotos = photos || [];
        $('item-photo-count').textContent = String(state.currentPhotos.length);
        const grid = $('item-photos-grid');
        if (!grid) return;
        if (state.currentPhotos.length === 0) {
            grid.innerHTML = '<div class="empty-state">ამ ნივთს ფოტოები ჯერ არ აქვს.</div>';
            return;
        }
        grid.innerHTML = state.currentPhotos.map((p, idx) => `
            <div class="photo-thumb-card" data-photo-idx="${idx}">
                <img src="api.php?action=photo&id=${Number(p.id)}" loading="lazy" alt="${esc(p.original_name)}">
                <div class="photo-thumb-meta">
                    <span>${Math.round((Number(p.size_bytes) || 0) / 1024)} KB</span>
                    <span>🔍</span>
                </div>
            </div>
        `).join('');
    }

    function openLightbox(idx) {
        if (!state.currentPhotos.length) return;
        const len = state.currentPhotos.length;
        state.lightboxIndex = ((idx % len) + len) % len;
        const p = state.currentPhotos[state.lightboxIndex];
        $('lightbox-img').src = `api.php?action=photo&id=${Number(p.id)}`;
        $('lightbox-title').textContent = `${p.item_code} (${state.lightboxIndex + 1} / ${len})`;
        $('lightbox-sub').textContent = `${p.original_name || 'ფოტო'} · ${Math.round((Number(p.size_bytes) || 0) / 1024)} KB · ${p.created_at}`;
        openModal('modal-lightbox');
    }

    async function compressImageFile(file, maxDim, targetBytes) {
        const img = await new Promise((resolve, reject) => {
            const url = URL.createObjectURL(file);
            const i = new Image();
            i.onload = () => { URL.revokeObjectURL(url); resolve(i); };
            i.onerror = () => { URL.revokeObjectURL(url); reject(new Error('სურათის წაკითხვა ვერ მოხერხდა')); };
            i.src = url;
        });
        let w = img.width, h = img.height;
        if (w > maxDim || h > maxDim) {
            const scale = Math.min(maxDim / w, maxDim / h);
            w = Math.round(w * scale);
            h = Math.round(h * scale);
        }
        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        canvas.getContext('2d').drawImage(img, 0, 0, w, h);

        let quality = 0.82;
        let blob = await new Promise(r => canvas.toBlob(r, 'image/jpeg', quality));
        while (blob && blob.size > targetBytes && quality > 0.35) {
            quality -= 0.12;
            blob = await new Promise(r => canvas.toBlob(r, 'image/jpeg', quality));
        }
        return blob;
    }

    async function loadUsersList() {
        try {
            const res = await apiGet('users_list');
            renderUsersList(res.users || []);
        } catch (_) {}
    }

    function renderUsersList(users) {
        const box = $('users-list-box');
        if (!box) return;
        box.innerHTML = users.map(u => `
            <div class="dir-item">
                <div>
                    <strong>${esc(u.username)}</strong> (${esc(u.display_name)})
                    <span class="badge ${u.role === 'admin' ? 'badge-info' : 'badge-warn'} ml-8">${u.role === 'admin' ? 'ადმინი' : 'ინსპექტორი'}</span>
                </div>
                <div class="dir-item-actions">
                    ${Number(u.id) !== Number(state.user?.id) ? `<button type="button" class="row-btn" data-user-del="${Number(u.id)}">🗑</button>` : '<span class="hint-text">მიმდინარე</span>'}
                </div>
            </div>
        `).join('');
    }

    async function openRoomPassport(room) {
        try {
            const res = await apiGet('room_passport', { room });
            const items = res.items || [];
            const persons = (res.responsible_persons || []).join(', ') || 'უთითებელი';
            $('print-passport-body').innerHTML = `
                <div class="passport-header">
                    <div>
                        <h2>${esc(res.school_name)} — ოთახის ინვენტარის პასპორტი</h2>
                        <div>ოთახი / სივრცე: <strong>${esc(res.room)}</strong></div>
                    </div>
                    <div>თარიღი: <strong>${esc(res.generated_at)}</strong></div>
                </div>
                <div class="passport-meta-grid">
                    <div>პასუხისმგებელი პირი: <strong>${esc(persons)}</strong></div>
                    <div>სულ ჩანაწერი: <strong>${res.total_records}</strong> · ჯამური რაოდენობა: <strong>${res.total_quantity}</strong></div>
                </div>
                <table class="passport-table">
                    <thead>
                        <tr><th>#</th><th>კოდი</th><th>დასახელება</th><th>რაოდ.</th><th>მდგომარეობა</th><th>სტატუსი</th><th>შენიშვნა</th></tr>
                    </thead>
                    <tbody>
                        ${items.map((it, i) => `
                            <tr>
                                <td>${i + 1}</td>
                                <td>${esc(it.item_code)}</td>
                                <td>${esc(it.name)}</td>
                                <td>${Number(it.quantity)}</td>
                                <td>${esc(it.condition)}</td>
                                <td>${esc(it.status)}</td>
                                <td>${esc(it.description || '')}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
                <div class="passport-signatures">
                    <div>პასუხისმგებელი პირი:<div class="passport-sig-line">სახელი, გვარი / ხელმოწერა</div></div>
                    <div>ადმინისტრაცია / დირექცია:<div class="passport-sig-line">სახელი, გვარი / ხელმოწერა</div></div>
                </div>
            `;
            $('print-passport-overlay').classList.remove('hidden');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    async function loadInspectionSessions() {
        try {
            const res = await apiGet('inspection_sessions');
            const list = res.sessions || [];
            $('insp-sessions-list').innerHTML = list.length === 0
                ? '<div class="empty-state">ინსპექტირებები ჯერ არ ჩატარებულა.</div>'
                : list.map(s => `
                    <div class="audit-item">
                        <div class="audit-main">
                            <div class="audit-top">
                                <strong>${esc(s.room)}</strong>
                                <span class="badge ${s.status === 'completed' ? 'badge-good' : 'badge-warn'}">${s.status === 'completed' ? 'დასრულებული' : 'აქტიური'}</span>
                                <span class="hint-text">დადასტურდა: <b>${s.confirmed_count}/${s.total_expected}</b> · დანაკლისი: <b>${s.missing_count}</b> · სხვა ოთახის: <b>${s.wrong_room_count}</b> · სხვაობა: <b>${s.discrepancy_count}</b></span>
                            </div>
                        </div>
                        <div class="audit-meta">
                            <div>👤 ${esc(s.inspector_name)} · ${esc(s.started_at)}</div>
                            <button type="button" class="btn btn-subtle btn-xs mt-8" data-open-session="${Number(s.id)}">გახსნა</button>
                        </div>
                    </div>
                `).join('');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    async function startInspection() {
        const room = $('insp-room-select').value;
        if (!room) { toast('აირჩიეთ ოთახი', 'error'); return; }
        try {
            const res = await apiPost('inspection_start', { room });
            state.inspection.activeSession = res.session;
            state.inspection.items = res.items || [];
            state.inspection.filter = 'all';
            renderInspectionWorkspace();
            loadInspectionSessions();
            $('insp-scan-input').focus();
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    async function openInspectionSession(id) {
        try {
            const res = await apiGet('inspection_detail', { id });
            state.inspection.activeSession = res.session;
            state.inspection.items = res.items || [];
            state.inspection.filter = 'all';
            renderInspectionWorkspace();
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    async function confirmInspectionCode(code) {
        if (!state.inspection.activeSession) return;
        try {
            const res = await apiPost('inspection_confirm', {
                session_id: Number(state.inspection.activeSession.id),
                code
            });
            state.inspection.activeSession = res.session;
            state.inspection.items = res.items || [];
            renderInspectionWorkspace();
            if (res.wrong_room) {
                toast(`⚠️ ყურადღება: ${code} სხვა ოთახშია რეგისტრირებული!`, 'error');
            } else {
                toast(`✓ დადასტურდა: ${code}`, 'success');
            }
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    async function confirmInspectionLine(lineId, qty, cond, note) {
        if (!state.inspection.activeSession) return;
        try {
            const res = await apiPost('inspection_confirm', {
                session_id: Number(state.inspection.activeSession.id),
                inspection_item_id: lineId,
                actual_qty: qty,
                actual_condition: cond,
                note
            });
            state.inspection.activeSession = res.session;
            state.inspection.items = res.items || [];
            renderInspectionWorkspace();
            toast('✓ ჩანაწერი დადასტურდა', 'success');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    async function completeInspection() {
        const s = state.inspection.activeSession;
        if (!s) return;
        if (!confirm(`დავასრულოთ „${s.room}“-ის ინვენტარიზაცია? დადასტურებულ ნივთებზე განახლდება შემოწმების თარიღი.`)) return;
        try {
            const res = await apiPost('inspection_complete', { session_id: Number(s.id) });
            state.inspection.activeSession = res.session;
            renderInspectionWorkspace();
            loadInspectionSessions();
            toast('✓ ინსპექტირება დასრულდა!', 'success');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    function renderInspectionWorkspace() {
        const s = state.inspection.activeSession;
        if (!s) return;
        $('insp-workspace').classList.remove('hidden');
        $('insp-active-title').textContent = `ინსპექტირება: ${s.room}`;
        $('insp-active-meta').textContent = `დაწყება: ${s.started_at} · ინსპექტორი: ${s.inspector_name} · სტატუსი: ${s.status === 'completed' ? 'დასრულებული' : 'მიმდინარე'}`;
        $('btn-insp-complete').classList.toggle('hidden', s.status === 'completed');

        $('insp-stats-strip').innerHTML = `
            <div class="insp-stat-box"><span>მოსალოდნელი</span><strong>${s.total_expected}</strong></div>
            <div class="insp-stat-box"><span>დადასტურებული</span><strong style="color:var(--success)">${s.confirmed_count}</strong></div>
            <div class="insp-stat-box"><span>დანაკლისი</span><strong style="color:var(--danger)">${s.missing_count}</strong></div>
            <div class="insp-stat-box"><span>სხვა ოთახის</span><strong style="color:var(--warning)">${s.wrong_room_count}</strong></div>
            <div class="insp-stat-box"><span>სხვაობა (რაოდ/მდგ)</span><strong>${s.discrepancy_count}</strong></div>
        `;

        const f = state.inspection.filter;
        const rows = state.inspection.items.filter(it => f === 'all' || it.state === f);
        const condOpts = state.meta.conditions || ['კარგი', 'დაზიანებული'];
        const isDone = s.status === 'completed';

        $('insp-tbody').innerHTML = rows.map(it => {
            let stBadge = '<span class="badge badge-warn">დარჩენილი</span>';
            if (it.state === 'confirmed') stBadge = '<span class="badge badge-good">✓ დადასტურდა</span>';
            if (it.state === 'wrong_room') stBadge = `<span class="badge badge-bad">სხვა ოთახი (${esc(it.expected_room)})</span>`;
            const opts = condOpts.map(c => `<option value="${esc(c)}" ${c === it.actual_condition ? 'selected' : ''}>${esc(c)}</option>`).join('');
            return `
                <tr>
                    <td><span class="code-pill">${esc(it.item_code)}</span></td>
                    <td>${esc(it.item_name)}</td>
                    <td>${stBadge}</td>
                    <td>${it.expected_qty} / <input type="number" class="insp-qty-inp" min="0" value="${it.actual_qty}" style="width:62px;" ${isDone ? 'disabled' : ''}></td>
                    <td><select class="insp-cond-sel select-sm" ${isDone ? 'disabled' : ''}>${opts}</select></td>
                    <td><input type="text" class="insp-note-inp" value="${esc(it.note || '')}" placeholder="შენიშვნა" ${isDone ? 'disabled' : ''}></td>
                    <td class="col-actions">
                        ${isDone ? '—' : `<button type="button" class="row-btn check-ok" data-insp-confirm="${Number(it.id)}">✓</button>`}
                    </td>
                </tr>
            `;
        }).join('');
    }

    async function loadTransfers() {
        try {
            const res = await apiGet('transfers', {
                page: state.transfers.page,
                q: $('tr-q')?.value.trim() || '',
                room: $('tr-room')?.value || '',
                date_from: $('tr-date-from')?.value || '',
                date_to: $('tr-date-to')?.value || ''
            });
            state.transfers.rows = res.transfers || [];
            state.transfers.total = res.total || 0;
            state.transfers.totalPages = res.total_pages || 1;
            $('tr-total-count').textContent = state.transfers.total.toLocaleString('ka-GE');
            $('tr-page-label').textContent = `${state.transfers.page} / ${state.transfers.totalPages}`;
            $('tr-prev-btn').disabled = state.transfers.page <= 1;
            $('tr-next-btn').disabled = state.transfers.page >= state.transfers.totalPages;

            $('tr-tbody').innerHTML = state.transfers.rows.length === 0
                ? '<tr><td colspan="7" class="empty-state">გადაადგილების ჩანაწერები არ მოიძებნა.</td></tr>'
                : state.transfers.rows.map(r => `
                    <tr>
                        <td>${esc(r.created_at)}</td>
                        <td><span class="code-pill">${esc(r.item_code)}</span></td>
                        <td>${esc(r.item_name)}</td>
                        <td>${esc(r.from_room || '—')}</td>
                        <td><strong>${esc(r.to_room || '—')}</strong></td>
                        <td>${esc(r.comment || '—')}</td>
                        <td>${esc(r.user_name)}</td>
                    </tr>
                `).join('');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        bindEvents();
        initApp();
    });
})();
