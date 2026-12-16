(function() {
    'use strict';

    // Confirm prompts for destructive buttons: <button data-confirm="message">.
    // The message is read as plain text from the attribute and never placed in
    // JS source, so names containing quotes cannot break out (no inline onclick).
    // Capture phase + delegation so it also covers forms cloned into the sheet.
    document.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-confirm]');
        if (btn && !window.confirm(btn.getAttribute('data-confirm'))) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

    // Active tab highlighting
    function highlightTab() {
        const path = window.location.pathname;
        document.querySelectorAll('.tabbar a').forEach(a => {
            const route = a.getAttribute('data-route');
            if (route && path.startsWith('/' + route)) {
                a.classList.add('active');
            }
        });
    }
    
    // Bottom sheet
    const sheet = document.getElementById('sheet');
    const backdrop = document.getElementById('sheet-backdrop');
    const content = document.getElementById('sheet-content');
    
    function openSheet(html) {
        content.innerHTML = html;
        sheet.classList.add('open');
        backdrop.classList.add('open');
        content.querySelectorAll('script').forEach(oldScript => {
            const newScript = document.createElement('script');
            Array.from(oldScript.attributes).forEach(attr => newScript.setAttribute(attr.name, attr.value));
            newScript.textContent = oldScript.textContent;
            oldScript.parentNode.replaceChild(newScript, oldScript);
        });
    }
    
    function closeSheet() {
        sheet.classList.remove('open');
        backdrop.classList.remove('open');
    }
    
    backdrop.addEventListener('click', closeSheet);
    
    window.openFormInSheet = function(formId) {
        const form = document.getElementById(formId);
        if (!form) return;
        openSheet(form.outerHTML);
    };
    
    content.addEventListener('submit', function(e) {
        const form = e.target;
        if (form.tagName !== 'FORM') return;
        e.preventDefault();
        const formData = new FormData(form);
        fetch(form.action, {
            method: form.method || 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(r => {
            closeSheet();
            // Go where the save redirected (e.g. /transactions), not back to
            // an ?edit= page that would open the form again.
            if (r.redirected && r.url) window.location.href = r.url;
            else window.location.reload();
        }).catch(err => {
            alert('Error: ' + err);
        });
    });
    
    // Editing on a phone: the form is hidden behind the + button there, so
    // open it straight away when the page was opened to edit something.
    // (getAttribute, not .id: the edit forms have a field named "id", which
    // the browser would return for form.id instead.)
    const autoOpen = document.querySelector('[data-autoopen]');
    const autoOpenId = autoOpen ? autoOpen.getAttribute('id') : null;
    if (autoOpenId && window.matchMedia('(max-width: 700px)').matches) {
        openFormInSheet(autoOpenId);
    }

    document.querySelectorAll('.fab').forEach(fab => {
        fab.addEventListener('click', function() {
            const target = this.getAttribute('data-form');
            if (target) openFormInSheet(target);
        });
    });
    
    // Tab bar links load straight away (they used to wait 0.2s for a fade).
    
    // Pull-to-refresh
    let startY = 0;
    let isPulling = false;
    const indicator = document.createElement('div');
    indicator.className = 'ptr-indicator';
    indicator.textContent = '↓ Pull to refresh';
    
    document.addEventListener('touchstart', e => {
        if (window.scrollY === 0) {
            startY = e.touches[0].clientY;
            isPulling = true;
        }
    });
    
    document.addEventListener('touchmove', e => {
        if (!isPulling) return;
        const diff = e.touches[0].clientY - startY;
        if (diff > 80 && window.scrollY === 0) {
            indicator.textContent = '↓ Release to refresh';
            document.querySelector('.container').prepend(indicator);
        }
    });
    
    document.addEventListener('touchend', () => {
        if (isPulling && indicator.parentNode) {
            indicator.textContent = 'Refreshing...';
            setTimeout(() => window.location.reload(), 300);
        }
        isPulling = false;
    });
    
    highlightTab();
})();
