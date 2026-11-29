<?php
/**
 * Customer slide-over.
 *
 * Clicking a control marked with data-customer-drawer opens this panel instead
 * of navigating to the profile page. Data comes from customer_summary.php
 * (JSON, organisation-scoped); the link keeps its href so the page still works
 * without JavaScript.
 *
 * Place it once per page, just before </body>.
 */

function renderCustomerDrawer(): void
{
    ?>
    <div class="cora-drawer" id="coraCustomerDrawer" hidden>
        <div class="cora-drawer-scrim" data-customer-close></div>
        <aside class="cora-drawer-panel" role="dialog" aria-modal="true"
               aria-labelledby="coraCustomerDrawerTitle" tabindex="-1">
            <header class="cora-drawer-head">
                <div class="cora-drawer-heading">
                    <p class="cora-drawer-eyebrow" id="coraCustomerDrawerRef">Customer</p>
                    <h2 class="cora-drawer-title" id="coraCustomerDrawerTitle">Loading…</h2>
                    <p class="cora-drawer-sub" id="coraCustomerDrawerSub"></p>
                </div>
                <button type="button" class="cora-drawer-close" data-customer-close aria-label="Close profile">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <path d="m7 7 10 10M17 7 7 17"/>
                    </svg>
                </button>
            </header>

            <div class="cora-drawer-body" id="coraCustomerDrawerBody">
                <p class="cora-drawer-empty">Loading customer…</p>
            </div>

            <footer class="cora-drawer-foot">
                <a class="cora-drawer-link" id="coraCustomerOpen" href="#">Open full profile</a>
                <a class="cora-drawer-primary" id="coraCustomerAdd" href="#">Add account</a>
            </footer>
        </aside>
    </div>

    <script>
    (function () {
        var drawer = document.getElementById('coraCustomerDrawer');
        if (!drawer || drawer.dataset.ready === '1') { return; }
        drawer.dataset.ready = '1';

        var panel   = drawer.querySelector('.cora-drawer-panel');
        var body    = document.getElementById('coraCustomerDrawerBody');
        var titleEl = document.getElementById('coraCustomerDrawerTitle');
        var refEl   = document.getElementById('coraCustomerDrawerRef');
        var subEl   = document.getElementById('coraCustomerDrawerSub');
        var openEl  = document.getElementById('coraCustomerOpen');
        var addEl   = document.getElementById('coraCustomerAdd');
        var lastFocus = null;
        var requestId = 0;

        function money(n) {
            return 'UGX ' + Number(n || 0).toLocaleString('en-UG', { maximumFractionDigits: 0 });
        }

        function day(value) {
            if (!value) { return '—'; }
            var d = new Date(String(value).replace(' ', 'T'));
            if (isNaN(d.getTime())) { return String(value); }
            return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
        }

        function el(tag, className, text) {
            var node = document.createElement(tag);
            if (className) { node.className = className; }
            if (text !== undefined && text !== null) { node.textContent = String(text); }
            return node;
        }

        function stat(label, value, hint) {
            var box = el('div', 'cora-drawer-stat');
            box.appendChild(el('span', 'cora-drawer-stat-label', label));
            box.appendChild(el('div', 'cora-drawer-stat-value', value));
            if (hint) { box.appendChild(el('span', 'cora-drawer-stat-hint', hint)); }
            return box;
        }

        function tagKey(priority) {
            var key = String(priority || '').toLowerCase();
            return ['critical', 'high', 'medium', 'low'].indexOf(key) >= 0 ? key : 'low';
        }

        function section(title, rows) {
            var wrap = el('section', 'cora-drawer-section');
            wrap.appendChild(el('h3', 'cora-drawer-section-title', title));
            if (!rows.length) {
                wrap.appendChild(el('p', 'cora-drawer-empty', 'Nothing recorded yet.'));
                return wrap;
            }
            var list = el('ul', 'cora-drawer-list');
            rows.forEach(function (row) { list.appendChild(row); });
            wrap.appendChild(list);
            return wrap;
        }

        function render(data) {
            var c = data.customer, t = data.totals;

            titleEl.textContent = c.name;
            refEl.textContent = 'Customer since ' + day(c.created_at);
            subEl.textContent = c.phone + (c.do_not_contact ? ' · Do not contact' : '');

            body.textContent = '';

            var stats = el('div', 'cora-drawer-stats');
            stats.appendChild(stat('Outstanding', money(t.outstanding),
                t.accounts + (t.accounts === 1 ? ' account' : ' accounts')));
            stats.appendChild(stat('Overdue', String(t.overdue),
                t.overdue > 0 ? 'Accounts past due' : 'Nothing past due'));
            stats.appendChild(stat('Recovered', t.recovered + '%',
                t.payments + (t.payments === 1 ? ' payment · ' : ' payments · ') + money(t.paid)));
            stats.appendChild(stat('Phone', c.phone || '—', c.do_not_contact ? 'Do not contact' : 'Contactable'));
            body.appendChild(stats);

            var accountRows = (data.accounts || []).map(function (a) {
                var li = el('li', 'cora-drawer-row');
                var left = el('div', 'cora-drawer-row-main');
                var title = el('span', 'cora-drawer-row-title', money(a.outstanding));
                left.appendChild(title);
                left.appendChild(el('span', 'cora-drawer-row-sub',
                    a.reference + ' · due ' + day(a.due_date) + (a.days_overdue > 0 ? ' · ' + a.days_overdue + ' days late' : '')));
                li.appendChild(left);
                li.appendChild(el('span', 'cora-drawer-tag fy-tag fy-tag-' + tagKey(a.priority),
                    a.priority || 'Unscored'));
                return li;
            });
            body.appendChild(section('Accounts', accountRows));

            var paymentRows = (data.payments || []).map(function (p) {
                var li = el('li', 'cora-drawer-row');
                var left = el('div', 'cora-drawer-row-main');
                left.appendChild(el('span', 'cora-drawer-row-title', money(p.amount)));
                left.appendChild(el('span', 'cora-drawer-row-sub', day(p.date) + ' · ' + p.method));
                li.appendChild(left);
                li.appendChild(el('span', 'cora-drawer-tag fy-tag ' + (p.status === 'voided' ? 'fy-tag-critical' : 'fy-tag-medium'),
                    p.status === 'voided' ? 'Voided' : 'Valid'));
                return li;
            });
            body.appendChild(section('Recent payments', paymentRows));

            var promiseRows = (data.promises || []).map(function (p) {
                var li = el('li', 'cora-drawer-row');
                var left = el('div', 'cora-drawer-row-main');
                left.appendChild(el('span', 'cora-drawer-row-title', day(p.date)));
                if (p.note) { left.appendChild(el('span', 'cora-drawer-row-sub', p.note)); }
                li.appendChild(left);
                var key = p.status === 'fulfilled' ? 'medium' : (p.status === 'broken' ? 'critical' : 'high');
                li.appendChild(el('span', 'cora-drawer-tag fy-tag fy-tag-' + key, p.status));
                return li;
            });
            body.appendChild(section('Promises to pay', promiseRows));

            openEl.href = 'customer_view.php?id=' + encodeURIComponent(c.id);
            addEl.href  = 'account_add.php?customer_id=' + encodeURIComponent(c.id);
        }

        function showError(message) {
            body.textContent = '';
            body.appendChild(el('p', 'cora-drawer-empty', message));
        }

        function open(trigger) {
            lastFocus = trigger || document.activeElement;
            drawer.hidden = false;
            document.documentElement.classList.add('cora-drawer-open');
            titleEl.textContent = 'Loading…';
            refEl.textContent = 'Customer';
            subEl.textContent = '';
            body.textContent = '';
            body.appendChild(el('p', 'cora-drawer-empty', 'Loading customer…'));

            requestAnimationFrame(function () {
                drawer.classList.add('is-open');
                panel.focus();
            });
        }

        function close() {
            drawer.classList.remove('is-open');
            document.documentElement.classList.remove('cora-drawer-open');
            var done = function () {
                drawer.hidden = true;
                drawer.removeEventListener('transitionend', done);
                if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
            };
            drawer.addEventListener('transitionend', done);
            setTimeout(done, 260);
        }

        document.addEventListener('click', function (event) {
            var trigger = event.target.closest('[data-customer-drawer]');
            if (trigger) {
                if (event.metaKey || event.ctrlKey || event.shiftKey || event.button === 1) { return; }
                event.preventDefault();
                var id = trigger.getAttribute('data-customer-drawer');
                if (!id) { return; }
                open(trigger);
                var mine = ++requestId;
                fetch('customer_summary.php?id=' + encodeURIComponent(id), {
                    headers: { 'X-Requested-With': 'fetch' },
                    credentials: 'same-origin'
                })
                    .then(function (response) {
                        if (!response.ok) { throw new Error('HTTP ' + response.status); }
                        return response.json();
                    })
                    .then(function (payload) {
                        if (mine !== requestId) { return; }
                        if (!payload || !payload.ok) { throw new Error((payload && payload.error) || 'Not found'); }
                        render(payload);
                    })
                    .catch(function () {
                        if (mine !== requestId) { return; }
                        showError('Could not load this customer. Open the full profile instead.');
                    });
                return;
            }

            if (event.target.closest('[data-customer-close]')) {
                event.preventDefault();
                close();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !drawer.hidden) { close(); }
        });
    })();
    </script>
    <?php
}
