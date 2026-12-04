<script>
(function () {
    const csrfToken = document.body.dataset.csrf || '';
    const toastEl = document.getElementById('status-toast');
    const workspaceEl = document.getElementById('ahmWorkspace');
    const deviceTabsEl = document.getElementById('ahmDeviceTabs');
    const connDot = document.getElementById('ahmConnectionDot');

    const state = { devices: [], activeLocationId: '0', activeDeviceId: 0, activeSection: 'all', activePresetNum: 0, activeSnapshotId: 0, isDragging: false, lockUntil: 0, pollCount: 0 };

    const showToast = (msg, isError = false) => {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.style.borderColor = isError ? '#ef4444' : '#38bdf8';
        toastEl.style.display = 'block';
        clearTimeout(toastEl._timer);
        toastEl._timer = setTimeout(() => { toastEl.style.display = 'none'; }, isError ? 5000 : 2400);
    };
    const esc = (s) => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    const formatDb = (db) => { const n = Number(db); return n <= -85 ? '-∞ dB' : (n > 0 ? '+' : '') + n.toFixed(1) + ' dB'; };
    const ahmDbOffset = Number(window.AHM_DB_OFFSET || 0);
    const calibratePanelDbToAhm = (panelDb) => {
        const p = Number(panelDb);
        if (!Number.isFinite(p) || p <= -85) return -90;
        if (p <= -69.4) {
            const ahm = -59.0 + ((p - (-69.4)) / (-58.9 - (-69.4))) * (-40.0 - (-59.0));
            return Math.max(-90, ahm);
        }
        if (p <= -58.9) {
            return -40.0 + ((p - (-58.9)) / (-1.3 - (-58.9))) * (0.0 - (-40.0));
        }
        if (p <= -1.3) {
            return 0.0 + ((p - (-1.3)) / (10.0 - (-1.3))) * (10.0 - 0.0);
        }
        return Math.min(10.0, p);
    };
    const percentToDb = (pct) => {
        const m = Math.round((Math.max(0, Math.min(100, pct)) / 100) * 127);
        if (m <= 0) return -90;
        const rawDb = m >= 107 ? ((m - 107) / 20) * 10 : ((m - 107) / 107) * 70;
        return calibratePanelDbToAhm(rawDb);
    };
    function applyAhmViewMode(mode) {
        const m = (mode === 'list') ? 'list' : 'grid';
        localStorage.setItem('ahm_view_mode', m);
        workspaceEl?.classList.toggle('is-list-view', m === 'list');
        document.querySelectorAll('[data-view-mode]').forEach(b => b.classList.toggle('active', b.dataset.viewMode === m));
    }

    async function parseJsonSafe(res) {
        const text = await res.text();
        try {
            return JSON.parse(text);
        } catch (e) {
            throw new Error(`HTTP ${res.status}: ${text.replace(/<[^>]*>/g, ' ').trim().slice(0, 120) || 'Invalid server response'}`);
        }
    }

    async function ahmPost(payload) {
        const res = await fetch('/panel/ahm/api', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify(payload)
        });
        const data = await parseJsonSafe(res);
        if (!res.ok || !data.success) throw new Error(data.error || `HTTP ${res.status}`);
        return data;
    }

    const getVisibleDevices = () => state.devices.filter(d => state.activeLocationId === '0' || String(d.locationId || '0') === state.activeLocationId);
    const getActiveDevice = () => { const v = getVisibleDevices(); return v.find(d => d.id === state.activeDeviceId) || v[0] || null; };

    function renderStripCard(item, targetType, badgePrefix) {
        const isSend = targetType === 'send' || targetType === 'crosspoint' || (item.input !== undefined && item.zone !== undefined);
        const idAttr = isSend ? `data-send-key="${esc(item.key)}" data-input="${item.input}" data-zone="${item.zone}"` : `data-target-type="${targetType}" data-num="${item.num}"`;
        const fallbackLabel = isSend ? `In ${item.input} → Zone ${item.zone}` : `${badgePrefix} ${item.num}`;
        const primaryLabel = (item.label && String(item.label).trim() !== '') ? String(item.label).trim() : fallbackLabel;
        return `<div class="ahm-strip-card" ${idAttr}>
            <div class="ahm-strip-top">
                <div class="ahm-strip-name">${esc(primaryLabel)}</div>
                <div class="ahm-db-readout">${formatDb(item.db)}</div>
            </div>
            <div class="ahm-fader-row">
                <input type="range" class="ahm-slider" min="0" max="100" step="1" value="${item.percent}">
                <button type="button" class="ahm-mute-btn ${item.muted ? 'is-muted' : ''}">${item.muted ? 'MUTED' : 'MUTE'}</button>
            </div>
        </div>`;
    }

    function layoutAhmOverflowRows() {
        if (!workspaceEl) return;
        workspaceEl.querySelectorAll('.ahm-button-row').forEach(row => {
            const wrap = row.querySelector('.ahm-overflow-wrap');
            const menu = wrap?.querySelector('.ahm-overflow-menu');
            const moreBtn = wrap?.querySelector('.ahm-overflow-btn');
            if (!wrap || !menu || !moreBtn) return;

            while (menu.firstChild) row.insertBefore(menu.firstChild, wrap);
            wrap.classList.remove('open');
            wrap.style.display = 'none';
            moreBtn.classList.remove('active');

            const rowWidth = row.clientWidth;
            if (rowWidth <= 0) return;

            const gap = 10;
            const pinned = Array.from(row.children).filter(el => el !== wrap && !el.classList.contains('ahm-overflow-item'));
            const items = Array.from(row.children).filter(el => el.classList.contains('ahm-overflow-item'));
            if (!items.length) return;

            const pinnedWidth = pinned.reduce((sum, el) => sum + el.offsetWidth + gap, 0);
            const totalItemsWidth = items.reduce((sum, el, idx) => sum + el.offsetWidth + (idx > 0 ? gap : 0), 0);
            if (pinnedWidth + totalItemsWidth <= rowWidth) return;

            wrap.style.display = 'block';
            const moreWidth = moreBtn.offsetWidth || 110;
            const available = rowWidth - pinnedWidth - moreWidth - gap;
            let used = 0;
            let overflowed = [];
            items.forEach((el, idx) => {
                const w = el.offsetWidth + (idx > 0 ? gap : 0);
                if (overflowed.length === 0 && used + w <= available) {
                    used += w;
                } else {
                    overflowed.push(el);
                }
            });

            if (!overflowed.length) {
                wrap.style.display = 'none';
                return;
            }
            overflowed.forEach(el => menu.appendChild(el));
            moreBtn.textContent = `More (${overflowed.length}) ▾`;
            if (overflowed.some(el => el.classList.contains('active'))) {
                moreBtn.classList.add('active');
            }
        });
    }

    function renderWorkspace() {
        const visible = getVisibleDevices();
        deviceTabsEl.innerHTML = '';
        visible.forEach(dev => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'device-tab' + (dev.id === getActiveDevice()?.id ? ' active' : '');
            btn.textContent = dev.title;
            btn.addEventListener('click', () => { state.activeDeviceId = dev.id; renderWorkspace(); });
            deviceTabsEl.appendChild(btn);
        });

        const dev = getActiveDevice();
        if (!dev) {
            connDot.style.backgroundColor = '#94a3b8';
            workspaceEl.innerHTML = `<div class="ahm-strip-card" style="text-align:center; padding:26px;"><p style="margin:0;">No active Allen &amp; Heath AHM processors configured for this room. Add one in <strong>/admin/ahm</strong>.</p></div>`;
            return;
        }

        state.activeDeviceId = dev.id;
        connDot.style.backgroundColor = dev.online ? '#22c55e' : '#ef4444';

        const xpoints = Array.isArray(dev.crosspoints) && dev.crosspoints.length
            ? dev.crosspoints
            : (Array.isArray(dev.sends) ? dev.sends : []);
        const categorySections = [
            { id: 'xpoints', label: `Crosspoints (${xpoints.length})`, count: xpoints.length },
            { id: 'zones', label: `Zones (${dev.zones.length})`, count: dev.zones.length },
            { id: 'inputs', label: `Input Sliders (${dev.inputs.length})`, count: dev.inputs.length },
            { id: 'groups', label: `Groups (${dev.groups.length})`, count: dev.groups.length }
        ].filter(s => s.count > 0);
        const sections = categorySections.length > 1
            ? [...categorySections, { id: 'all', label: 'All Controls' }]
            : categorySections;
        if (sections.length && !sections.some(s => s.id === state.activeSection)) {
            state.activeSection = sections.some(s => s.id === 'all') ? 'all' : sections[0].id;
        }

        let html = sections.length
            ? `<div class="ahm-subtabs">${sections.map(s => `<button type="button" class="nav-pill ${state.activeSection === s.id ? 'active' : ''}" data-sec="${s.id}">${esc(s.label)}</button>`).join('')}</div>`
            : '';
        html += `<div class="ahm-controls" data-scrollable="1">`;

        const presetMode = dev.presetDisplayMode || 'both';
        const showPresets = (presetMode === 'presets' || presetMode === 'both') && dev.presets?.length;
        const showSnapshots = (presetMode === 'snapshots' || presetMode === 'both');
        const snapshots = Array.isArray(dev.snapshots) ? dev.snapshots : [];

        if (showPresets) {
            html += `<div class="ahm-section-title">AHM Presets / Scenes</div><div class="ahm-button-row" data-overflow-row="presets">` +
                dev.presets.map(p => `<button type="button" class="ahm-preset-btn ahm-overflow-item ${state.activePresetNum === p.num ? 'active' : ''}" data-preset="${p.num}" data-label="${esc(p.label)}"><div style="font-size:0.72rem; opacity:0.65;">PRESET ${p.num}</div><div>${esc(p.label)}</div></button>`).join('') +
                `<div class="ahm-overflow-wrap"><button type="button" class="ahm-preset-btn ahm-overflow-btn">More ▾</button><div class="ahm-overflow-menu"></div></div></div>`;
        }
        if (showSnapshots) {
            html += `<div class="ahm-section-title">Stored Snapshots</div><div class="ahm-button-row" data-overflow-row="snapshots">` +
                `<button type="button" class="ahm-preset-btn ahm-new-snapshot-btn" id="btnSaveAhmSnapshot">+ New Snapshot</button>` +
                snapshots.map(s => `
                    <div class="ahm-preset-btn ahm-overflow-item ${state.activeSnapshotId === s.id ? 'active' : ''}" data-snapshot-recall="${s.id}" data-label="${esc(s.title)}" style="display:flex; flex-direction:column; gap:8px;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:6px;">
                            <div>
                                <div style="font-size:0.72rem; opacity:0.65;">SNAPSHOT</div>
                                <div>${esc(s.title)}</div>
                            </div>
                            <div style="display:flex; gap:4px;">
                                <button type="button" class="nav-pill" data-snapshot-update="${s.id}" data-label="${esc(s.title)}" title="Overwrite with current mix" style="padding:3px 7px; font-size:0.7rem;">Save</button>
                                <button type="button" class="nav-pill" data-snapshot-delete="${s.id}" data-label="${esc(s.title)}" title="Delete snapshot" style="padding:3px 7px; font-size:0.7rem; border-color:rgba(239,68,68,0.5); color:#f87171;">×</button>
                            </div>
                        </div>
                    </div>`).join('') +
                `<div class="ahm-overflow-wrap"><button type="button" class="ahm-preset-btn ahm-overflow-btn">More ▾</button><div class="ahm-overflow-menu"></div></div></div>`;
        }
        if ((state.activeSection === 'all' || state.activeSection === 'xpoints') && xpoints.length) {
            html += `<div class="ahm-section-title">Crosspoints (Input → Zone)</div><div class="ahm-strips-grid">${xpoints.map(xp => renderStripCard(xp, xp.kind || 'crosspoint', xp.badge || 'X-Point')).join('')}</div>`;
        }
        if ((state.activeSection === 'all' || state.activeSection === 'zones') && dev.zones.length) {
            html += `<div class="ahm-section-title">Zone Outputs</div><div class="ahm-strips-grid">${dev.zones.map(z => renderStripCard(z, 'zone', 'Zone')).join('')}</div>`;
        }
        if ((state.activeSection === 'all' || state.activeSection === 'groups') && dev.groups.length) {
            html += `<div class="ahm-section-title">Control Groups / DCAs</div><div class="ahm-strips-grid">${dev.groups.map(g => renderStripCard(g, 'group', 'Group')).join('')}</div>`;
        }
        if ((state.activeSection === 'all' || state.activeSection === 'inputs') && dev.inputs.length) {
            html += `<div class="ahm-section-title">Input Channel Sliders</div><div class="ahm-strips-grid">${dev.inputs.map(i => renderStripCard(i, 'input', 'Input')).join('')}</div>`;
        }

        html += `</div>`;
        const prevScrollTop = workspaceEl.querySelector('.ahm-controls')?.scrollTop || 0;
        workspaceEl.innerHTML = html;
        const controlsEl = workspaceEl.querySelector('.ahm-controls');
        if (controlsEl) {
            if (prevScrollTop > 0) controlsEl.scrollTop = prevScrollTop;
            controlsEl.addEventListener('scroll', () => { state.lockUntil = Math.max(state.lockUntil, Date.now() + 1200); }, { passive: true });
            controlsEl.addEventListener('touchstart', () => { state.lockUntil = Math.max(state.lockUntil, Date.now() + 1500); }, { passive: true });
        }

        workspaceEl.querySelectorAll('[data-sec]').forEach(btn => btn.addEventListener('click', () => { state.activeSection = btn.dataset.sec; renderWorkspace(); }));
        workspaceEl.querySelectorAll('[data-preset]').forEach(btn => btn.addEventListener('click', async () => {
            const presetNum = parseInt(btn.dataset.preset, 10);
            state.lockUntil = Date.now() + 2000;
            state.activePresetNum = presetNum;
            state.activeSnapshotId = 0;
            renderWorkspace();
            try {
                await ahmPost({ device_id: dev.id, action: 'preset', value: presetNum });
                showToast(`${dev.title}: Recalled "${btn.dataset.label}"`);
                setTimeout(() => loadAhmStatus(true), 300);
            } catch (e) { showToast(e.message, true); }
        }));

        workspaceEl.querySelector('#btnSaveAhmSnapshot')?.addEventListener('click', async () => {
            const title = window.prompt('Enter a name for this snapshot:');
            if (!title || !title.trim()) return;
            state.lockUntil = Date.now() + 2000;
            try {
                const resp = await ahmPost({ device_id: dev.id, action: 'snapshot_save', title: title.trim() });
                state.activeSnapshotId = resp.snapshot?.id || 0;
                showToast(`${dev.title}: Saved snapshot "${title.trim()}"`);
                state.lockUntil = 0;
                await loadAhmStatus(false);
            } catch (e) { showToast(e.message, true); }
        });

        workspaceEl.querySelectorAll('[data-snapshot-recall]').forEach(card => card.addEventListener('click', async () => {
            const snapId = parseInt(card.dataset.snapshotRecall, 10);
            state.lockUntil = Date.now() + 2500;
            state.activeSnapshotId = snapId;
            state.activePresetNum = 0;
            renderWorkspace();
            try {
                await ahmPost({ device_id: dev.id, action: 'snapshot_recall', snapshot_id: snapId });
                showToast(`${dev.title}: Recalled snapshot "${card.dataset.label}"`);
                setTimeout(() => { state.lockUntil = 0; loadAhmStatus(false); }, 400);
            } catch (e) { showToast(e.message, true); }
        }));

        workspaceEl.querySelectorAll('[data-snapshot-update]').forEach(btn => btn.addEventListener('click', async (ev) => {
            ev.stopPropagation();
            const snapId = parseInt(btn.dataset.snapshotUpdate, 10);
            if (!window.confirm(`Overwrite snapshot "${btn.dataset.label}" with the current AHM mix?`)) return;
            state.lockUntil = Date.now() + 2000;
            try {
                await ahmPost({ device_id: dev.id, action: 'snapshot_save', snapshot_id: snapId });
                showToast(`${dev.title}: Updated snapshot "${btn.dataset.label}"`);
                state.lockUntil = 0;
                await loadAhmStatus(false);
            } catch (e) { showToast(e.message, true); }
        }));

        workspaceEl.querySelectorAll('[data-snapshot-delete]').forEach(btn => btn.addEventListener('click', async (ev) => {
            ev.stopPropagation();
            const snapId = parseInt(btn.dataset.snapshotDelete, 10);
            if (!window.confirm(`Delete snapshot "${btn.dataset.label}"?`)) return;
            state.lockUntil = Date.now() + 2000;
            try {
                await ahmPost({ device_id: dev.id, action: 'snapshot_delete', snapshot_id: snapId });
                if (state.activeSnapshotId === snapId) state.activeSnapshotId = 0;
                showToast(`${dev.title}: Deleted snapshot "${btn.dataset.label}"`);
                state.lockUntil = 0;
                await loadAhmStatus(false);
            } catch (e) { showToast(e.message, true); }
        }));

        workspaceEl.querySelectorAll('.ahm-overflow-btn').forEach(btn => btn.addEventListener('click', (ev) => {
            ev.stopPropagation();
            const wrap = btn.closest('.ahm-overflow-wrap');
            const willOpen = !wrap.classList.contains('open');
            workspaceEl.querySelectorAll('.ahm-overflow-wrap.open').forEach(w => w.classList.remove('open'));
            if (willOpen) {
                wrap.classList.add('open');
                state.lockUntil = Math.max(state.lockUntil, Date.now() + 5000);
            }
        }));
        layoutAhmOverflowRows();

        workspaceEl.querySelectorAll('.ahm-strip-card').forEach(card => {
            const slider = card.querySelector('.ahm-slider');
            const muteBtn = card.querySelector('.ahm-mute-btn');
            const dbEl = card.querySelector('.ahm-db-readout');
            const isSend = card.hasAttribute('data-send-key');
            let throttleTimer = null;

            const updateLocalItem = (patch) => {
                const listKey = isSend ? 'sends' : ({ zone: 'zones', input: 'inputs', group: 'groups' }[card.dataset.targetType]);
                if (!listKey || !Array.isArray(dev[listKey])) return;
                const item = isSend
                    ? dev[listKey].find(x => x.key === card.dataset.sendKey)
                    : dev[listKey].find(x => String(x.num) === String(card.dataset.num));
                if (item) Object.assign(item, patch);
            };

            const pushLevel = async (val) => {
                state.lockUntil = Date.now() + 2000;
                updateLocalItem({ percent: val, db: percentToDb(val) });
                try {
                    const payload = isSend
                        ? { device_id: dev.id, action: 'send_level', input: parseInt(card.dataset.input, 10), zone: parseInt(card.dataset.zone, 10), value: val }
                        : { device_id: dev.id, action: 'level', target_type: card.dataset.targetType, number: parseInt(card.dataset.num, 10), value: val };
                    const resp = await ahmPost(payload);
                    if (dbEl && resp.db !== undefined) dbEl.textContent = formatDb(resp.db);
                    updateLocalItem({ percent: val, db: resp.db });
                } catch (e) { showToast(e.message, true); }
            };

            const endDrag = () => { state.isDragging = false; };
            slider.addEventListener('pointerdown', () => { state.isDragging = true; state.lockUntil = Date.now() + 2000; });
            slider.addEventListener('pointerup', endDrag);
            slider.addEventListener('pointercancel', endDrag);
            slider.addEventListener('input', () => {
                const v = parseInt(slider.value, 10);
                state.lockUntil = Date.now() + 2000;
                if (dbEl) dbEl.textContent = formatDb(percentToDb(v));
                clearTimeout(throttleTimer);
                throttleTimer = setTimeout(() => pushLevel(v), 75);
            });
            slider.addEventListener('change', () => {
                state.isDragging = false;
                state.lockUntil = Date.now() + 2000;
                clearTimeout(throttleTimer);
                pushLevel(parseInt(slider.value, 10));
            });

            muteBtn.addEventListener('click', async () => {
                const prevMuted = muteBtn.classList.contains('is-muted');
                const nextMuted = !prevMuted;
                state.lockUntil = Date.now() + 2000;
                muteBtn.classList.toggle('is-muted', nextMuted);
                muteBtn.textContent = nextMuted ? 'MUTED' : 'MUTE';
                updateLocalItem({ muted: nextMuted });
                try {
                    const payload = isSend
                        ? { device_id: dev.id, action: 'send_mute', input: parseInt(card.dataset.input, 10), zone: parseInt(card.dataset.zone, 10), value: nextMuted }
                        : { device_id: dev.id, action: 'mute', target_type: card.dataset.targetType, number: parseInt(card.dataset.num, 10), value: nextMuted };
                    const resp = await ahmPost(payload);
                    muteBtn.classList.toggle('is-muted', !!resp.muted);
                    muteBtn.textContent = resp.muted ? 'MUTED' : 'MUTE';
                    updateLocalItem({ muted: !!resp.muted });
                } catch (e) {
                    muteBtn.classList.toggle('is-muted', prevMuted);
                    muteBtn.textContent = prevMuted ? 'MUTED' : 'MUTE';
                    updateLocalItem({ muted: prevMuted });
                    showToast(e.message, true);
                }
            });
        });
    }

    async function loadAhmStatus(forceNames = false) {
        if (state.isDragging || Date.now() < state.lockUntil || document.hidden) return;
        const reqStartedAt = Date.now();
        const includeNames = forceNames || (state.pollCount % 5 === 0);
        state.pollCount++;
        try {
            const res = await fetch(includeNames ? '/panel/ahm/status?names=1' : '/panel/ahm/status', { credentials: 'same-origin' });
            if (res.status === 401 || res.status === 403) return;
            const data = await parseJsonSafe(res);
            if (!data.success) throw new Error(data.error || 'Failed to load AHM status');
            if (state.isDragging || state.lockUntil > reqStartedAt) return;
            state.devices = data.devices || [];
            renderWorkspace();
        } catch (e) { connDot.style.backgroundColor = '#ef4444'; showToast(e.message || 'AHM status error', true); }
    }

    document.querySelectorAll('.unified-room-tabs .room-tab').forEach(btn => btn.addEventListener('click', () => {
        state.activeLocationId = btn.dataset.locationId || '0';
        document.querySelectorAll('.unified-room-tabs .room-tab').forEach(b => b.classList.toggle('active', b === btn));
        renderWorkspace();
    }));

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) loadAhmStatus(true);
    });

    document.querySelectorAll('[data-view-mode]').forEach(b => b.addEventListener('click', () => applyAhmViewMode(b.dataset.viewMode)));
    applyAhmViewMode(localStorage.getItem('ahm_view_mode') || 'grid');

    document.addEventListener('click', () => {
        workspaceEl?.querySelectorAll('.ahm-overflow-wrap.open').forEach(w => w.classList.remove('open'));
    });
    window.addEventListener('resize', () => layoutAhmOverflowRows());

    loadAhmStatus(true);
    setInterval(() => loadAhmStatus(false), 3000);
})();
</script>
