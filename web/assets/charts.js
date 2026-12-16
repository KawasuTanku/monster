// Chart tooltips for the Report page. Any element with a data-tip attribute
// ({"title": "...", "rows": [[label, value, seriesClass], ...]}) shows one on
// hover, tap or keyboard focus. Text goes in with textContent only: labels
// come from user data (item and category names).
(function () {
    'use strict';
    if (!document.querySelector('[data-tip]')) return;

    const tip = document.createElement('div');
    tip.className = 'chart-tip';
    tip.setAttribute('role', 'tooltip');
    tip.hidden = true;
    document.body.appendChild(tip);
    let current = null;

    function render(el) {
        let d;
        try { d = JSON.parse(el.getAttribute('data-tip')); } catch (e) { return false; }
        tip.replaceChildren();
        const title = document.createElement('div');
        title.className = 'tip-title';
        title.textContent = d.title || '';
        tip.appendChild(title);
        (d.rows || []).forEach(function (r) {
            const row = document.createElement('div');
            row.className = 'tip-row';
            const key = document.createElement('span');
            key.className = 'tip-key ' + (r[2] || 'none');
            const value = document.createElement('strong');
            value.textContent = r[1];
            const label = document.createElement('span');
            label.className = 'tip-label';
            label.textContent = r[0];
            row.append(key, value, label);
            tip.appendChild(row);
        });
        return true;
    }

    function place(x, y) {
        const pad = 12;
        const w = tip.offsetWidth, h = tip.offsetHeight;
        let left = x + pad, top = y - h - pad;
        if (left + w > window.innerWidth - 8) left = x - w - pad;
        if (left < 8) left = 8;
        if (top < 8) top = y + pad;
        tip.style.left = (left + window.scrollX) + 'px';
        tip.style.top = (top + window.scrollY) + 'px';
    }

    function show(el, x, y) {
        if (current !== el) {
            hide();
            if (!render(el)) return;
            current = el;
            el.classList.add('on');
            tip.hidden = false;
        }
        place(x, y);
    }

    function hide() {
        if (current) current.classList.remove('on');
        current = null;
        tip.hidden = true;
    }

    document.addEventListener('pointermove', function (e) {
        const el = e.target.closest && e.target.closest('[data-tip]');
        if (el) show(el, e.clientX, e.clientY);
        else if (current && e.pointerType === 'mouse') hide();
    });
    document.addEventListener('pointerdown', function (e) {
        const el = e.target.closest && e.target.closest('[data-tip]');
        if (el) show(el, e.clientX, e.clientY);
        else hide();
    });
    document.addEventListener('focusin', function (e) {
        const el = e.target.closest && e.target.closest('[data-tip]');
        if (!el) return;
        const r = el.getBoundingClientRect();
        show(el, r.left + r.width / 2, r.top + Math.min(r.height / 2, 40));
    });
    document.addEventListener('focusout', hide);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hide(); });
    window.addEventListener('scroll', function () { if (current && document.activeElement !== current) hide(); }, { passive: true });
})();
