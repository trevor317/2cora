<?php
/**
 * Shared visual theme.
 *
 * Two visual systems live here:
 *  - the original CORA orange/sky theme (officers, login, public pages)
 *  - the "glassy" admin theme (admins + super admins) matching the React
 *    workspace on the dashboard: warm scene photo, cream glass panels,
 *    Manrope type, ink/coral/teal accents.
 *
 * Pages pass page-specific rules as $extraCss.
 */

require_once __DIR__ . '/icons.php';

/**
 * Renders a number that counts up from zero to its real value on load.
 * The final formatted value is in the markup, so it is correct without JS.
 */
function coraCountUp($value, string $prefix = '', string $suffix = '', int $decimals = 0): string
{
    $decimals = max(0, min(2, $decimals));
    $value    = (float)$value;
    $text     = $prefix . number_format($value, $decimals) . $suffix;

    return sprintf(
        '<span data-countup="%s" data-countup-prefix="%s" data-countup-suffix="%s" data-countup-decimals="%d">%s</span>',
        htmlspecialchars((string)$value, ENT_QUOTES),
        htmlspecialchars($prefix, ENT_QUOTES),
        htmlspecialchars($suffix, ENT_QUOTES),
        $decimals,
        htmlspecialchars($text, ENT_QUOTES)
    );
}

/**
 * Client-side behaviour shared by every page: animated counters and tables
 * that scroll horizontally on small screens. Output once per page from the
 * theme functions below.
 */
function renderCoraClientScripts(): void
{
    ?>
    <script>
    (function () {
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        function format(value, decimals) {
            var n = Number(value);
            if (!isFinite(n)) { n = 0; }
            return n.toLocaleString('en-US', {
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals
            });
        }

        function settle(el) {
            var target = parseFloat(el.getAttribute('data-countup') || '0');
            var prefix = el.getAttribute('data-countup-prefix') || '';
            var suffix = el.getAttribute('data-countup-suffix') || '';
            var decimals = parseInt(el.getAttribute('data-countup-decimals') || '0', 10) || 0;
            el.textContent = prefix + format(target, decimals) + suffix;
        }

        function animate(el) {
            var target = parseFloat(el.getAttribute('data-countup') || '0');
            var prefix = el.getAttribute('data-countup-prefix') || '';
            var suffix = el.getAttribute('data-countup-suffix') || '';
            var decimals = parseInt(el.getAttribute('data-countup-decimals') || '0', 10) || 0;

            if (!isFinite(target)) { return settle(el); }
            if (reduce) { return settle(el); }

            var started = null;
            var duration = 900;
            var finished = false;

            function finish() {
                if (finished) { return; }
                finished = true;
                settle(el);
            }

            function step(now) {
                if (started === null) { started = now; }
                var progress = Math.min(1, (now - started) / duration);
                var eased = 1 - Math.pow(1 - progress, 3);
                el.textContent = prefix + format(target * eased, decimals) + suffix;
                if (progress < 1) {
                    window.requestAnimationFrame(step);
                } else {
                    finish();
                }
            }

            el.textContent = prefix + format(0, decimals) + suffix;
            window.requestAnimationFrame(step);
            // Safety net for throttled/background tabs where rAF may stall.
            window.setTimeout(finish, duration + 400);
        }

        function startCounters() {
            var nodes = document.querySelectorAll('[data-countup]');
            if (!nodes.length) { return; }

            if (reduce || !('IntersectionObserver' in window)) {
                Array.prototype.forEach.call(nodes, animate);
                return;
            }

            var seen = new WeakSet();
            var observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting || seen.has(entry.target)) { return; }
                    seen.add(entry.target);
                    observer.unobserve(entry.target);
                    animate(entry.target);
                });
            }, { threshold: 0.2 });

            Array.prototype.forEach.call(nodes, function (node) {
                if (seen.has(node)) { return; }
                observer.observe(node);
            });
        }

        function wrapTables() {
            var tables = document.querySelectorAll('table');
            Array.prototype.forEach.call(tables, function (table) {
                var parent = table.parentElement;
                if (!parent) { return; }
                if (parent.classList.contains('cora-table-scroll')) { return; }
                if (parent.classList.contains('overflow-x-auto') || parent.classList.contains('overflow-auto')) { return; }
                var wrap = document.createElement('div');
                wrap.className = 'cora-table-scroll';
                parent.insertBefore(wrap, table);
                wrap.appendChild(table);
            });
        }

        function startBars() {
            var bars = document.querySelectorAll('[data-cora-bar]');
            if (!bars.length) { return; }

            Array.prototype.forEach.call(bars, function (bar) {
                var target = bar.getAttribute('data-cora-bar');
                if (!target) { return; }
                if (reduce) { bar.style.width = target; return; }

                bar.style.width = '0%';
                bar.style.transition = 'width 900ms cubic-bezier(.22,.61,.36,1)';
                var filled = false;

                function fill() {
                    if (filled) { return; }
                    filled = true;
                    window.requestAnimationFrame(function () { bar.style.width = target; });
                }

                if ('IntersectionObserver' in window) {
                    var io = new IntersectionObserver(function (entries) {
                        entries.forEach(function (entry) {
                            if (!entry.isIntersecting) { return; }
                            io.disconnect();
                            fill();
                        });
                    }, { threshold: 0.35 });
                    io.observe(bar);
                    window.setTimeout(function () { io.disconnect(); fill(); }, 2500);
                } else {
                    window.setTimeout(fill, 150);
                }
            });
        }

        function enhanceSelects() {
            var selects = document.querySelectorAll('select');
            Array.prototype.forEach.call(selects, function (sel) {
                if (sel.dataset.coraSelect === '1' || sel.multiple) { return; }
                sel.dataset.coraSelect = '1';

                var wrap = document.createElement('div');
                wrap.className = 'cora-select';
                sel.parentNode.insertBefore(wrap, sel);
                wrap.appendChild(sel);

                var baseClass = sel.className;
                sel.className = baseClass + ' cora-select-native';
                sel.tabIndex = -1;

                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = baseClass + ' cora-select-btn';
                btn.setAttribute('aria-haspopup', 'listbox');
                btn.setAttribute('aria-expanded', 'false');
                if (sel.getAttribute('aria-label')) {
                    btn.setAttribute('aria-label', sel.getAttribute('aria-label'));
                }
                var value = document.createElement('span');
                value.className = 'cora-select-value';
                // The chevron is drawn here rather than by an icon font, so the
                // select keeps working with no external stylesheet.
                var chev = document.createElement('span');
                chev.className = 'cora-select-chev';
                chev.setAttribute('aria-hidden', 'true');
                chev.innerHTML = '<svg class="cora-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
                    + ' stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">'
                    + '<path d="m6 9.6 6 6 6-6"/></svg>';
                btn.appendChild(value);
                btn.appendChild(chev);
                wrap.appendChild(btn);

                var menu = null;
                var items = [];
                var active = -1;

                function label() {
                    var opt = sel.options[sel.selectedIndex];
                    value.textContent = opt ? opt.textContent.trim() : '';
                }

                function highlight() {
                    items.forEach(function (item, i) {
                        item.classList.toggle('is-active', i === active);
                    });
                    if (items[active]) {
                        items[active].scrollIntoView({ block: 'nearest' });
                    }
                }

                function choose(index) {
                    sel.selectedIndex = index;
                    label();
                    close();
                    sel.dispatchEvent(new Event('change', { bubbles: true }));
                }

                function place() {
                    if (!menu) { return; }
                    var r = btn.getBoundingClientRect();
                    var width = Math.max(r.width, 168);
                    menu.style.minWidth = width + 'px';
                    menu.style.left = Math.max(8, Math.min(r.left, window.innerWidth - width - 8)) + 'px';
                    var top = r.bottom + 6;
                    if (top + menu.offsetHeight > window.innerHeight - 8) {
                        top = Math.max(8, r.top - menu.offsetHeight - 6);
                    }
                    menu.style.top = top + 'px';
                }

                function close() {
                    if (!menu) { return; }
                    menu.remove();
                    menu = null;
                    items = [];
                    btn.setAttribute('aria-expanded', 'false');
                    document.removeEventListener('mousedown', onDocDown, true);
                    document.removeEventListener('keydown', onKey, true);
                    window.removeEventListener('scroll', place, true);
                    window.removeEventListener('resize', place);
                }

                function onDocDown(e) {
                    if (menu && !menu.contains(e.target) && !btn.contains(e.target)) { close(); }
                }

                function onKey(e) {
                    if (e.key === 'Escape') { e.preventDefault(); close(); btn.focus(); return; }
                    if (e.key === 'Tab') { close(); return; }
                    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                        e.preventDefault();
                        var step = e.key === 'ArrowDown' ? 1 : -1;
                        active = Math.max(0, Math.min(items.length - 1, active + step));
                        highlight();
                        return;
                    }
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        if (active >= 0) { choose(active); }
                    }
                }

                function open() {
                    if (menu) { close(); return; }
                    menu = document.createElement('div');
                    menu.className = 'cora-select-menu';
                    menu.setAttribute('role', 'listbox');

                    items = [];
                    Array.prototype.forEach.call(sel.options, function (opt, i) {
                        var item = document.createElement('div');
                        item.className = 'cora-select-option'
                            + (opt.selected ? ' is-selected' : '')
                            + (i === sel.selectedIndex ? ' is-active' : '');
                        item.setAttribute('role', 'option');
                        item.setAttribute('aria-selected', opt.selected ? 'true' : 'false');
                        item.textContent = opt.textContent.trim();
                        item.addEventListener('mousedown', function (e) {
                            e.preventDefault();
                            choose(i);
                        });
                        item.addEventListener('mouseenter', function () {
                            active = i;
                            highlight();
                        });
                        menu.appendChild(item);
                        items.push(item);
                    });

                    document.body.appendChild(menu);
                    active = sel.selectedIndex;
                    btn.setAttribute('aria-expanded', 'true');
                    place();
                    highlight();
                    document.addEventListener('mousedown', onDocDown, true);
                    document.addEventListener('keydown', onKey, true);
                    window.addEventListener('scroll', place, true);
                    window.addEventListener('resize', place);
                }

                btn.addEventListener('click', function (e) { e.preventDefault(); open(); });
                sel.addEventListener('change', label);
                label();
            });
        }

        /* Ugandan mobile numbers: 10 digits as 07XXXXXXXX, or 12 when dialled
           in full as +2567XXXXXXXX. Typing stops there rather than letting
           someone commit a 15-digit number and bounce off the validator. */
        function capPhoneDigits(input) {
            var raw = input.value;
            if (!raw) { return; }

            // letters and other junk have no place in a phone field
            var cleaned = raw.replace(/[^+0-9()\s.\-]/g, '');
            if (cleaned !== raw) {
                input.value = cleaned;
                raw = cleaned;
            }

            var digits = raw.replace(/\D/g, '');
            var max = digits.slice(0, 3) === '256' ? 12 : 10;
            if (digits.length <= max) { return; }

            var hadPlus = raw.trim().charAt(0) === '+';
            input.value = (hadPlus ? '+' : '') + digits.slice(0, max);
            try { input.setSelectionRange(input.value.length, input.value.length); } catch (e) {}
            input.dispatchEvent(new Event('cora:phone-capped'));
        }

        function isPhoneInput(el) {
            if (!el || el.tagName !== 'INPUT') { return false; }
            return el.name === 'phone' || el.type === 'tel' || el.getAttribute('inputmode') === 'tel';
        }

        function watchPhoneInputs() {
            // captured on the document so fields added later (the customer
            // dialog, for instance) are covered without extra wiring
            document.addEventListener('input', function (e) {
                if (isPhoneInput(e.target)) { capPhoneDigits(e.target); }
            }, true);
            document.addEventListener('paste', function (e) {
                if (isPhoneInput(e.target)) { setTimeout(function () { capPhoneDigits(e.target); }, 0); }
            }, true);
        }

        function boot() {
            wrapTables();
            enhanceSelects();
            startCounters();
            startBars();
            watchPhoneInputs();
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', boot);
        } else {
            boot();
        }
    })();
    </script>
    <?php
}

/**
 * The glassy design system is used by every signed-in account — admins,
 * supervisors and officers — so all roles share one visual language. Public
 * screens (login, setup) keep the original theme because no session exists yet.
 */
function coraGlassyTheme(): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        return false;
    }

    return !empty($_SESSION['user_id']);
}

/** Kept for callers written before the skin applied to every role. */
function coraGlassyAdmin(): bool
{
    return coraGlassyTheme();
}

/**
 * True when the signed-in account is the platform owner (super admin).
 * Used to give that role its own brand surface (var(--color-primary)) while every other
 * role keeps the warm studio scene.
 */
function coraSuperAdminSurface(): bool
{
    if (session_status() === PHP_SESSION_NONE || empty($_SESSION['user_id'])) {
        return false;
    }

    $role      = (string)($_SESSION['role_id'] ?? '');
    $superRole = defined('ROLE_SUPER_ADMIN') ? ROLE_SUPER_ADMIN : 'super_admin';

    return $role === $superRole;
}

/**
 * Layout rules for the fixed left navigation rail. Shared by both skins so the
 * rail inherits whichever glass-card / orange-gradient tokens are active.
 */
function coraSidebarCss(): string
{
    return <<<'CSS'
        html.cora-has-sidebar body { padding-left: 292px; }
        html.cora-has-sidebar .w-\[1400px\] { width: 100% !important; max-width: 1400px; }

        .cora-sidebar {
            position: fixed;
            inset-block: 16px;
            inset-inline-start: 16px;
            width: 256px;
            z-index: 70;
            display: flex;
            flex-direction: column;
            padding: 14px 12px;
            border-radius: 26px;
            overflow: hidden;
            color: inherit;
        }
        .cora-sidebar-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 4px 6px 14px;
            margin-bottom: 4px;
            border-bottom: 1px solid currentColor;
            border-bottom-color: color-mix(in srgb, currentColor 12%, transparent);
        }
        /* The company cover is the banner of this block — a photograph strip with
           CORA and the company name underneath it, on solid rail. Stacking the
           text on the picture meant either an unreadable wordmark or an invisible
           picture; two bands keep both. The strip stops inside the brand block,
           so it never reaches the Workspace group. */
        .cora-sidebar-brand.has-cover {
            position: relative;
            isolation: isolate;
            display: flex;
            align-items: flex-end;
            gap: 10px;
            min-height: 104px;
            overflow: hidden;
            /* full-bleed to the rail edges: the rail itself clips the corners, so
               the photograph reads as part of the panel instead of a framed
               picture sitting inside it */
            padding: 18px 16px 13px;
            margin: -14px -12px 10px;
            border-radius: 26px 26px 14px 14px;
            border-bottom: 0;
        }
        .cora-sidebar-cover {
            position: absolute;
            inset: 0;
            z-index: -2;
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: 50% 38%;
            filter: saturate(0.74) contrast(1.04) brightness(1.02);
        }
        /* fades the photograph into the rail so the seam is not a hard line */
        /* Two scrims, not one: a vertical wash that darkens towards the bottom
           so the picture still reads at the top, and a left-to-right wash that
           anchors the wordmark. The wordmark sits at about 0.93 combined alpha —
           white on that is 11:1 over the brightest possible photo pixel — while
           the top-right of the block keeps the photograph almost untouched. */
        .cora-sidebar-brand.has-cover::after {
            content: '';
            position: absolute;
            inset: 0;
            z-index: -1;
            background:
                linear-gradient(100deg,
                    rgba(13, 53, 33, 0.88) 0%,
                    rgba(13, 53, 33, 0.72) 42%,
                    rgba(13, 53, 33, 0.30) 72%,
                    rgba(13, 53, 33, 0.06) 100%),
                linear-gradient(180deg,
                    rgba(13, 53, 33, 0.10) 0%,
                    rgba(13, 53, 33, 0.34) 48%,
                    rgba(13, 53, 33, 0.78) 84%,
                    #0D3521 100%);
        }
        /* the words belong to the picture now, so they lose their own box */
        .cora-sidebar-brand.has-cover .cora-sidebar-name,
        .cora-sidebar-brand.has-cover .cora-sidebar-meta {
            position: relative;
            text-shadow: 0 1px 3px rgba(9, 38, 23, 0.72);
        }
        .cora-sidebar-brand.has-cover .cora-sidebar-logo {
            position: relative;
            box-shadow: 0 2px 10px rgba(9, 38, 23, 0.45), inset 0 1px 0 rgba(255, 255, 255, 0.28);
        }
        .cora-sidebar-brand.has-cover .cora-sidebar-meta { color: rgba(238, 246, 241, 0.92); }
        .cora-sidebar-logo {
            width: 38px;
            height: 38px;
            border-radius: 13px;
            display: grid;
            place-items: center;
            color: var(--color-surface);
            font-size: 15px;
            flex: none;
        }
        .cora-sidebar-name {
            display: block;
            font-size: 17px;
            font-weight: 800;
            letter-spacing: -0.01em;
            line-height: 1.1;
        }
        .cora-sidebar-meta {
            display: block;
            max-width: 168px;
            margin-top: 3px;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.12em;
            opacity: 0.62;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .cora-sidebar-nav {
            flex: 1;
            display: flex;
            flex-direction: column;
            gap: 2px;
            padding: 4px 0;
            overflow-y: auto;
            scrollbar-width: thin;
        }
        .cora-side-group {
            padding: 12px 10px 4px;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            opacity: 0.5;
        }
        .cora-side-link {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 11px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.2;
            text-decoration: none;
            color: inherit;
            transition: background-color 0.15s ease, color 0.15s ease;
        }
        .cora-side-link i {
            width: 16px;
            flex: none;
            text-align: center;
            font-size: 12px;
            opacity: 0.72;
        }
        .cora-side-link:hover { background-color: rgba(255, 255, 255, 0.10); }
        .cora-side-link.is-active { color: var(--color-primary); font-weight: 700; }
        .cora-side-link.is-active i { opacity: 1; }

        .cora-sidebar-foot {
            display: flex;
            align-items: center;
            gap: 8px;
            padding-top: 10px;
            border-top: 1px solid color-mix(in srgb, currentColor 12%, transparent);
        }
        /* Read-only presence line. There is no control here any more: signing in
           is what makes someone available. */
        .cora-availability {
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            margin-top: 6px;
            padding: 6px 10px 2px;
            color: inherit;
            font-size: 10.5px;
            font-weight: 700;
            text-align: left;
        }
        .cora-availability-text {
            flex: 1;
            min-width: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .cora-availability-text strong { font-weight: 800; }
        .cora-availability-dot {
            width: 8px;
            height: 8px;
            flex: none;
            border-radius: 50%;
            display: inline-block;
            background: var(--color-text-muted);
            box-shadow: 0 0 0 2px rgba(92, 101, 95, 0.22);
        }
        .cora-availability-dot.is-available { background: var(--color-success); box-shadow: 0 0 0 2px rgba(29, 115, 71, 0.24); }
        .cora-availability-dot.is-offline   { background: transparent; box-shadow: inset 0 0 0 1.5px var(--color-text-muted); }

        .cora-sidebar-user {
            flex: 1;
            min-width: 0;
            display: flex;
            align-items: center;
            gap: 9px;
            text-decoration: none;
            color: inherit;
        }
        .cora-sidebar-avatar {
            width: 32px;
            height: 32px;
            flex: none;
            display: grid;
            place-items: center;
            border-radius: 50%;
            font-size: 11px;
            font-weight: 800;
            color: var(--color-primary);
        }
        .cora-sidebar-username {
            display: block;
            font-size: 11px;
            font-weight: 700;
            line-height: 1.25;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .cora-sidebar-userrole {
            display: block;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            opacity: 0.6;
        }
        .cora-sidebar-logout {
            width: 32px;
            height: 32px;
            flex: none;
            display: grid;
            place-items: center;
            border-radius: 10px;
            text-decoration: none;
            color: var(--color-link);
            background-color: rgba(255, 255, 255, 0.10);
            border: 1px solid color-mix(in srgb, currentColor 10%, transparent);
        }

        .cora-sidebar-toggle {
            display: none;
            position: fixed;
            top: 14px;
            left: 14px;
            z-index: 80;
            width: 42px;
            height: 42px;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            color: inherit;
        }
        .cora-sidebar-scrim {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 65;
            background-color: rgba(13, 53, 33, 0.5);
            backdrop-filter: blur(2px);
        }

        @media (max-width: 1023px) {
            .cora-sidebar {
                inset-block: 12px;
                inset-inline-start: 12px;
                width: min(280px, 84vw);
                transform: translateX(-120%);
                transition: transform 0.25s ease;
            }
            html.cora-sidebar-open .cora-sidebar { transform: none; }
            html.cora-sidebar-open .cora-sidebar-scrim { display: block; }
            .cora-sidebar-toggle { display: flex; }
            html.cora-has-sidebar body { padding-left: 24px; padding-top: 76px; }
            html.cora-has-sidebar .w-\[1400px\] { max-width: 100%; }
        }

        @media print {
            .cora-sidebar, .cora-sidebar-toggle, .cora-sidebar-scrim { display: none !important; }
            html.cora-has-sidebar body { padding-left: 0 !important; padding-top: 0 !important; }
        }

        /* ---------- Responsive layout (all signed-in pages) ---------- */
        .w-\[1400px\] { width: 100% !important; max-width: 1400px; }

        @media (max-width: 1240px) {
            .grid-cols-12 { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; }
            .grid-cols-4 { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; }
            .grid-cols-5 { grid-template-columns: repeat(3, minmax(0, 1fr)) !important; }
            .col-span-3, .col-span-4 { grid-column: span 1 / span 1 !important; }
            .col-span-5, .col-span-6, .col-span-7, .col-span-8, .col-span-9, .col-span-12 { grid-column: span 2 / span 2 !important; }
            .glass-card.h-\[240px\], .glass-card.h-\[310px\] { height: auto !important; min-height: 190px; }
            img.h-\[240px\] { height: 240px !important; }
        }

        @media (max-width: 760px) {
            .grid-cols-12, .grid-cols-4, .grid-cols-3, .grid-cols-5, .grid-cols-2 {
                grid-template-columns: minmax(0, 1fr) !important;
            }
            .col-span-3, .col-span-4, .col-span-5, .col-span-6,
            .col-span-7, .col-span-8, .col-span-9, .col-span-12 {
                grid-column: span 1 / span 1 !important;
            }
            .glass-card.h-\[240px\], .glass-card.h-\[310px\] { height: auto !important; min-height: 0; }
            img.h-\[240px\] { height: 180px !important; }
            .w-\[1400px\], .w-\[600px\], .w-\[500px\], .w-\[420px\], .w-\[360px\] { max-width: 100% !important; }

            /* Flex rows (title + actions, tab bars) wrap instead of pushing the page wider. */
            [class*="space-x-"] { flex-wrap: wrap; row-gap: 0.5rem; }
            .whitespace-nowrap { white-space: normal; }
        }

        /* Tables scroll inside their card instead of being clipped. */
        .cora-table-scroll { max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }

        /* Dropdowns: the native option list is replaced by a glass menu that
           matches the page. The real <select> stays in the form for submits. */
        .cora-select { position: relative; display: inline-block; width: 100%; }
        .cora-select-btn {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: .5rem;
            width: 100%;
            text-align: left;
            cursor: pointer;
            font: inherit;
            color: inherit;
        }
        .cora-select-value { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cora-select-chev { display: inline-flex; font-size: 12px; opacity: .55; flex: 0 0 auto; transition: transform .18s ease; }
        .cora-select-chev .cora-icon { width: 12px; height: 12px; }
        .cora-select-btn[aria-expanded="true"] .cora-select-chev { transform: rotate(180deg); }
        .cora-select-native {
            position: absolute !important;
            width: 1px !important;
            height: 1px !important;
            opacity: 0 !important;
            pointer-events: none !important;
            overflow: hidden !important;
            inset-inline-start: 0;
            bottom: 0;
        }
        .cora-select-native option { background: var(--color-surface); color: var(--color-text-muted); }
        .cora-select-menu {
            position: fixed;
            z-index: 2000;
            max-height: 288px;
            overflow-y: auto;
            padding: 6px;
            border-radius: 16px;
            background: var(--color-surface);
            color: var(--color-text-muted);
            border: 1px solid rgba(122, 92, 66, .16);
            box-shadow: 0 22px 48px rgba(19, 26, 21, 0.16), 0 2px 6px rgba(19, 26, 21, 0.06);
            backdrop-filter: blur(10px);
        }
        .cora-select-option {
            padding: 8px 11px;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.35;
            cursor: pointer;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .cora-select-option.is-active { background: var(--color-tint); }
        .cora-select-option.is-selected { color: var(--color-link); font-weight: 800; }
        .cora-select-option.is-selected.is-active { background: var(--color-tint-strong); }
        .cora-table-scroll > table { min-width: 640px; }

        /* ---------- Add-customer dialog ---------- */
        .cora-modal {
            position: fixed;
            inset: 0;
            z-index: 120;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .cora-modal[hidden] { display: none; }
        .cora-modal-backdrop {
            position: absolute;
            inset: 0;
            background-color: rgba(13, 53, 33, 0.55);
            backdrop-filter: blur(4px);
        }
        .cora-modal-card {
            position: relative;
            z-index: 1;
            width: min(460px, 100%);
            max-height: calc(100vh - 32px);
            overflow-y: auto;
            padding: 24px;
            border-radius: 26px;
            background: var(--color-surface);
        }
        .cora-modal-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 18px;
        }
        .cora-modal-title { font-size: 18px; font-weight: 800; letter-spacing: -0.01em; }
        .cora-modal-sub { margin-top: 2px; font-size: 11px; font-weight: 600; opacity: 0.62; }
        .cora-modal-close {
            display: grid;
            place-items: center;
            flex: none;
            width: 34px;
            height: 34px;
            border: 0;
            border-radius: 10px;
            font-size: 13px;
            cursor: pointer;
        }
        .cora-modal-form { display: flex; flex-direction: column; gap: 14px; }
        .cora-field { display: flex; flex-direction: column; gap: 4px; }
        .cora-field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        @media (max-width: 420px) { .cora-field-grid { grid-template-columns: 1fr; } }
        .cora-field label { font-size: 11px; font-weight: 700; }
        .cora-field input {
            width: 100%;
            padding: 10px 12px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
            outline: none;
        }
        .cora-modal-error {
            padding: 8px 10px;
            border-radius: 10px;
            font-size: 11px;
            font-weight: 700;
            color: var(--color-danger-ink);
            background-color: var(--color-danger-tint);
            border: 1px solid var(--color-danger-border);
        }
        .cora-modal-actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 4px; }
        .cora-btn-ghost {
            padding: 10px 18px;
            border: 1px solid rgba(0, 0, 0, 0.06);
            border-radius: 12px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }
        .cora-btn-primary {
            padding: 10px 20px;
            border: 0;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 700;
            color: var(--color-surface);
            cursor: pointer;
        }
        .cora-btn-primary:disabled { opacity: 0.7; cursor: default; }
        /* ---------- presentation deck ----------
           One slide visible at a time, letterboxed inside a 16:9 stage so a
           1920x1080 export is never stretched. Dark stage on purpose: the deck
           is projected or shown on a shared screen. */
        .cora-deck { outline: none; }
        .cora-deck-stage {
            position: relative;
            display: grid;
            place-items: center;
            aspect-ratio: 16 / 9;
            max-height: calc(100vh - 260px);
            margin: 0 auto;
            border-radius: 20px;
            overflow: hidden;
            background: #0D1B14;
            box-shadow: 0 18px 48px -24px rgba(13, 38, 23, 0.55), 0 2px 6px rgba(13, 38, 23, 0.12);
        }
        .cora-deck-slide {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            object-fit: contain;
            opacity: 0;
            transition: opacity .22s ease;
            pointer-events: none;
        }
        .cora-deck-slide.is-active { opacity: 1; }

        /* invisible click halves, the way a slide remote behaves */
        .cora-deck-zone {
            position: absolute;
            top: 0;
            bottom: 0;
            width: 18%;
            border: 0;
            background: transparent;
            cursor: pointer;
            z-index: 2;
        }
        .cora-deck-zone.is-prev { left: 0; }
        .cora-deck-zone.is-next { right: 0; }

        .cora-deck-bar {
            position: absolute;
            left: 50%;
            bottom: 14px;
            transform: translateX(-50%);
            display: flex;
            align-items: center;
            gap: 6px;
            padding: 5px 8px;
            border-radius: 999px;
            background: rgba(13, 27, 20, 0.72);
            border: 1px solid rgba(241, 248, 243, 0.16);
            color: #F1F8F3;
            z-index: 3;
            opacity: 0;
            transition: opacity .18s ease;
        }
        .cora-deck:hover .cora-deck-bar,
        .cora-deck-stage:focus-within .cora-deck-bar { opacity: 1; }
        .cora-deck-btn {
            width: 26px;
            height: 26px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            border: 0;
            background: rgba(241, 248, 243, 0.12);
            color: inherit;
            font-size: 16px;
            line-height: 1;
            cursor: pointer;
        }
        .cora-deck-btn:hover { background: rgba(241, 248, 243, 0.24); }
        .cora-deck-count { font-size: 11px; font-weight: 700; letter-spacing: .04em; padding: 0 4px; }

        .cora-deck-progress {
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            height: 3px;
            background: rgba(241, 248, 243, 0.10);
            z-index: 3;
        }
        .cora-deck-progress span {
            display: block;
            height: 100%;
            width: 0;
            background: #A9D8BD;
            transition: width .2s ease;
        }

        .cora-deck-hint {
            margin-top: 10px;
            text-align: center;
            font-size: 10.5px;
            font-weight: 600;
            color: var(--color-text-muted);
        }
        .cora-deck-hint kbd {
            display: inline-block;
            padding: 1px 5px;
            border-radius: 5px;
            border: 1px solid var(--color-border);
            background: var(--color-surface);
            font: inherit;
            font-weight: 700;
        }

        /* full screen: the stage takes the whole viewport */
        .cora-deck:fullscreen { background: #0D1B14; display: grid; place-items: center; }
        .cora-deck:fullscreen .cora-deck-stage {
            width: 100vw;
            height: 100vh;
            max-height: none;
            aspect-ratio: auto;
            border-radius: 0;
            box-shadow: none;
        }
        .cora-deck:fullscreen .cora-deck-hint { display: none; }

        /* ---------- "message sent" receipt ---------- */
        .cora-sms-card {
            width: min(420px, 100%);
            padding: 28px 26px 22px;
            text-align: center;
        }
        .cora-sms-mark {
            width: 54px;
            height: 54px;
            margin: 0 auto 14px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--color-success-tint);
            color: var(--color-success-ink);
        }
        .cora-sms-mark .cora-icon { width: 24px; height: 24px; }
        .cora-sms-title {
            font-size: 17px;
            font-weight: 800;
            letter-spacing: -0.01em;
            color: var(--color-text);
            margin-bottom: 6px;
        }
        .cora-sms-sub {
            font-size: 12px;
            font-weight: 600;
            line-height: 1.55;
            color: var(--color-text-muted);
        }
        .cora-sms-sub strong { color: var(--color-text); font-weight: 800; }
        .cora-sms-facts {
            display: flex;
            justify-content: center;
            gap: 22px;
            margin: 16px 0 14px;
            padding: 10px 0;
            border-block: 1px solid var(--color-border);
        }
        .cora-sms-facts div { display: grid; gap: 2px; }
        .cora-sms-facts dt {
            font-size: 9px;
            font-weight: 700;
            letter-spacing: .12em;
            text-transform: uppercase;
            color: var(--color-text-muted);
        }
        .cora-sms-facts dd { font-size: 12px; font-weight: 800; color: var(--color-text); }
        .cora-sms-preview {
            margin: 0 0 12px;
            padding: 11px 13px;
            border-radius: 12px;
            background: var(--color-muted-fill);
            border: 1px solid var(--color-border);
            font-size: 11.5px;
            font-weight: 600;
            line-height: 1.55;
            color: var(--color-text-muted);
            text-align: left;
        }
        .cora-sms-note {
            font-size: 10.5px;
            font-weight: 600;
            line-height: 1.5;
            color: var(--color-warning-ink);
            background: var(--color-warning-bg);
            border: 1px solid var(--color-warning-border);
            border-radius: 10px;
            padding: 8px 10px;
            margin-bottom: 14px;
        }
        .cora-sms-actions { display: grid; gap: 8px; }
        .cora-sms-actions .cora-btn-primary,
        .cora-sms-actions .cora-btn-ghost { width: 100%; padding: 11px 14px; font-size: 12px; text-align: center; }

        @media (max-width: 760px) { .cora-modal-card { width: 100%; } }
CSS;
}



/**
 * The app's design tokens — the Fernly palette.
 *
 * Every colour in CORA resolves to one of these variables, so the palette lives
 * in exactly one place. The "derived" values are the smallest step needed to
 * keep WCAG AA (4.5:1) on the light surfaces:
 *   - the accent #1D7347 is 5.74:1 on a card and 4.87:1 on the page, so it can
 *     carry text itself; on a filled accent surface the ink flips to #F2F8F4
 *     (5.43:1) because white would only reach 5.84:1 by losing the tint.
 *   - amber #B06D0A is 4.10:1 on a card, just under AA, so amber TEXT uses
 *     --color-accent-ink (#8A550A, 6.10:1) while the pure amber stays on
 *     fills, bars and borders.
 *   - the rose #C23B3B is 5.18:1 on a card but 4.40:1 on the page, so error
 *     text uses --color-danger-ink (#A83232, 6.51:1 / 5.53:1).
 *   - form controls use --color-field-border (#8A958D) rather than the card
 *     border, because a control outline needs 3:1 against its own fill.
 */
function coraCanopyTokensCss(): string
{
    return <<<'CSS'
        :root {
            /* ---- the Fernly palette ----
               One accent (#1D7347) with the component's own derivation: the
               900-level shades mix it toward black, the 100-600 levels toward
               white. Every page and the sign-in screen read these tokens. */
            --color-primary: #0D3521;        /* fy-950 — rail, darkest ink */
            --color-secondary: #1D7347;      /* fy-700 — the accent */
            --color-accent: #B06D0A;         /* fy-amber — warnings, overdue */
            --color-bg: #E9EBE9;             /* fy page */
            --color-surface: #FDFDFC;        /* fy card */
            --color-border: #E3E7E4;         /* fy border */
            /* sign-in only: a stronger outline than the palette border */
            --color-border-strong: #628577; /* 4.09 on white · 3.77 page · 3.52 glass */
            --color-text: #131A15;           /* 17.39 on card */
            --color-text-muted: #5C655F;     /* 5.03 on page · 5.66 on card */

            /* ---- derived (contrast-checked) ----
               White on #1D7347 is 5.84:1, so the accent carries light ink
               (#F2F8F4, 5.43:1). Amber #B06D0A is 4.10:1 on card, so amber
               TEXT uses --color-accent-ink (#8A550A, 6.10:1) while the pure
               amber stays a fill. */
            --color-secondary-ink: #165736;   /* 7.15 on page · 8.42 on card */
            --color-secondary-hover: #165736;
            --color-accent-ink: #8A550A;      /* 5.18 on page · 6.10 on card */
            --color-primary-hover: #165736;
            --color-link: #165736;
            --color-muted-on-bg: var(--color-text-muted);
            --color-tint: #E2ECE5;
            --color-tint-strong: #C9E0D2;
            /* neutral fills (chips, table headers, quiet buttons) */
            --color-muted-fill: #F5F6F5;
            --color-muted-fill-strong: #EDF1EE;
            /* form controls need a 3:1 boundary against their own fill, so the
               field outline is darker than the decorative card border:
               3.10 on white · 3.05 on card */
            --color-field-border: #8A958D;
            --color-shadow: rgba(19, 26, 21, 0.06);
            --color-shadow-strong: rgba(19, 26, 21, 0.14);

            /* ---- glass (sign-in) ----
               Fernly cards are opaque; the sign-in card keeps a light frost
               over the page washes. */
            --color-glass: rgba(253, 253, 252, 0.62);
            --color-glass-strong: rgba(253, 253, 252, 0.78);
            --color-glass-border: rgba(255, 255, 255, 0.72);
            --color-glass-edge: rgba(227, 231, 228, 0.75);
            --color-glass-highlight: rgba(255, 255, 255, 0.90);
            --glass-blur: 22px;
            --wash-strong: rgba(29, 115, 71, 0.22);
            --wash-mid: rgba(29, 115, 71, 0.16);
            --wash-soft: rgba(29, 115, 71, 0.10);

            /* ---- status ---- */
            --color-success: #1D7347;
            --color-success-ink: #165736;
            --color-success-tint: rgba(29, 115, 71, 0.14);
            --color-warning: #B06D0A;
            --color-warning-ink: #8A550A;
            --color-warning-bg: #FDF3E2;              /* warning ink reads 6.10 here */
            --color-warning-border: rgba(176, 109, 10, 0.34);
            --color-warning-tint: rgba(176, 109, 10, 0.16);
            /* destructive + error: Fernly's rose, never the amber */
            --color-danger: #C23B3B;         /* 5.18 on card */
            --color-danger-ink: #A83232;     /* 6.51 on card · 5.53 on page · 5.80 on tint */
            --color-danger-tint: rgba(194, 59, 59, 0.10);
            --color-danger-border: rgba(194, 59, 59, 0.32);
        }
CSS;
}

function coraCanopyBackdropCss(string $scope): string
{
    return str_replace('%SCOPE%', $scope, <<<'CSS'
        %SCOPE% { background: var(--color-bg); }
        %SCOPE% body { background: var(--color-bg); color: var(--color-text); }
        /* Light green washes: the page stays var(--color-bg), but the blurred glass
           now has something to refract instead of a flat field. */
        %SCOPE% body::before {
            background:
                radial-gradient(760px 560px at 6% -8%, var(--wash-strong), transparent 60%),
                radial-gradient(700px 540px at 102% 0%, var(--wash-mid), transparent 64%),
                radial-gradient(900px 700px at 50% 120%, var(--wash-soft), transparent 70%),
                var(--color-bg);
            filter: none;
        }
        %SCOPE% body::after  { background: none; }
CSS
    );
}

/**
 * The Canopy surface rules, reusable on any page scope via $scope
 * ('html.cora-admin.cora-teal' for the app, 'html.cora-auth' for sign-in).
 */
function coraCanopyPaletteCss(string $scope): string
{
    return str_replace('%SCOPE%', $scope, <<<'CSS'
        /* ============ surfaces: white cards, 1px border ============ */
        %SCOPE% .glass-card {
            background: var(--color-glass);
            border: 1px solid var(--color-glass-border);
            box-shadow:
                inset 0 1px 0 var(--color-glass-highlight),
                inset 0 0 0 1px var(--color-glass-edge),
                0 10px 30px var(--color-shadow);
            backdrop-filter: blur(var(--glass-blur)) saturate(1.06);
            -webkit-backdrop-filter: blur(var(--glass-blur)) saturate(1.06);
            color: var(--color-text);
        }
        %SCOPE% .glass-pill {
            background: var(--color-glass-strong);
            border: 1px solid var(--color-glass-border);
            box-shadow: inset 0 1px 0 var(--color-glass-highlight), 0 1px 2px var(--color-shadow);
            backdrop-filter: blur(14px) saturate(1.05);
            -webkit-backdrop-filter: blur(14px) saturate(1.05);
            color: var(--color-text);
        }
        %SCOPE% .cora-topbar {
            background: var(--color-glass-strong);
            border: 1px solid var(--color-glass-border);
            box-shadow: inset 0 1px 0 var(--color-glass-highlight), 0 2px 10px var(--color-shadow);
            backdrop-filter: blur(16px) saturate(1.05);
            -webkit-backdrop-filter: blur(16px) saturate(1.05);
        }
        %SCOPE% .cora-modal-card {
            background: rgba(255, 255, 255, 0.90);
            border: 1px solid var(--color-glass-border);
            box-shadow: inset 0 1px 0 var(--color-glass-highlight), 0 26px 60px var(--color-shadow-strong);
            backdrop-filter: blur(24px) saturate(1.06);
            -webkit-backdrop-filter: blur(24px) saturate(1.06);
            color: var(--color-text);
        }
        %SCOPE% .card-shadow { box-shadow: 0 18px 40px var(--color-shadow-strong); }

        /* ============ navigation rail: Egyptian Blue + white text ============
           The rail also carries .glass-card, so these are scoped deeper than the
           card rule above to win without !important. */
        %SCOPE% .cora-sidebar {
            background: var(--color-primary);
            border: 1px solid var(--color-primary);
            box-shadow: 0 18px 40px var(--color-shadow-strong);
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            color: var(--color-surface);
        }
        %SCOPE% .cora-sidebar .cora-sidebar-brand { border-bottom-color: rgba(255, 255, 255, 0.14); }
        %SCOPE% .cora-sidebar .cora-sidebar-brand.has-cover { border-bottom: 0; }
        %SCOPE% .cora-sidebar .cora-sidebar-name { color: var(--color-surface); }
        %SCOPE% .cora-sidebar .cora-sidebar-meta { color: rgba(255, 255, 255, 0.74); opacity: 1; }
        %SCOPE% .cora-sidebar .cora-sidebar-logo {
            background: var(--color-secondary);
            color: var(--color-primary);
            box-shadow: none;
        }
        %SCOPE% .cora-sidebar .cora-side-group { color: rgba(255, 255, 255, 0.14); opacity: 1; }
        %SCOPE% .cora-sidebar .cora-side-link { color: rgba(255, 255, 255, 0.88); }
        %SCOPE% .cora-sidebar .cora-side-link:hover {
            background-color: rgba(255, 255, 255, 0.10);
            color: var(--color-surface);
        }
        %SCOPE% .cora-sidebar .cora-side-link.is-active {
            background: var(--color-secondary);
            color: var(--color-primary) !important;
            font-weight: 700;
            box-shadow: none;
        }
        %SCOPE% .cora-sidebar .cora-sidebar-foot { border-top-color: rgba(255, 255, 255, 0.14); }
        %SCOPE% .cora-sidebar .cora-sidebar-avatar {
            background: var(--color-secondary);
            color: var(--color-primary);
        }
        %SCOPE% .cora-sidebar .cora-sidebar-username { color: var(--color-surface); }
        %SCOPE% .cora-sidebar .cora-sidebar-userrole { color: rgba(255, 255, 255, 0.72); opacity: 1; }
        %SCOPE% .cora-sidebar .cora-availability {
            background: none;
            border: 0;
            color: rgba(241, 248, 243, 0.86);
            cursor: default;
        }
        %SCOPE% .cora-sidebar .cora-availability-dot.is-offline {
            box-shadow: inset 0 0 0 1.5px rgba(241, 248, 243, 0.62);
        }
        %SCOPE% .cora-sidebar .cora-sidebar-logout {
            color: var(--color-secondary);
            background-color: rgba(255, 255, 255, 0.08);
            border-color: rgba(255, 255, 255, 0.16);
        }
        %SCOPE% .cora-sidebar .cora-sidebar-logout:hover {
            color: var(--color-accent-ink);
            background-color: rgba(255, 255, 255, 0.14);
        }
        %SCOPE% .cora-sidebar-scrim { background-color: rgba(13, 53, 33, 0.55); }
        %SCOPE% .cora-sidebar-toggle { color: var(--color-primary); }

        /* ============ text: Egyptian Blue + muted ============ */
        %SCOPE% body { color: var(--color-text); }
        %SCOPE% .text-slate-950,
        %SCOPE% .text-slate-900,
        %SCOPE% .text-slate-800,
        %SCOPE% .text-slate-700 { color: var(--color-text) !important; }
        %SCOPE% .text-slate-600,
        %SCOPE% .text-slate-500 { color: var(--color-text-muted) !important; }
        %SCOPE% .text-slate-400,
        %SCOPE% .text-slate-300 { color: var(--color-muted-on-bg) !important; }
        %SCOPE% .text-orange-600,
        %SCOPE% .text-orange-700,
        %SCOPE% .text-orange-500,
        %SCOPE% .text-sky-600,
        %SCOPE% .text-sky-700,
        %SCOPE% .text-sky-500 { color: var(--color-text-muted) !important; }

        /* Links (incl. visited, to replace the browser purple) */
        %SCOPE% a { color: var(--color-primary); }
        %SCOPE% a:hover { color: var(--color-secondary-ink); }
        %SCOPE% a:visited { color: var(--color-primary); }

        /* ============ fills ============ */
        %SCOPE% .bg-white,
        %SCOPE% .bg-white\/90,
        %SCOPE% .bg-white\/85,
        %SCOPE% .bg-white\/80,
        %SCOPE% .bg-white\/70,
        %SCOPE% .bg-white\/60,
        %SCOPE% .bg-white\/50,
        %SCOPE% .bg-white\/40,
        %SCOPE% .bg-white\/95,
        %SCOPE% .bg-slate-50,
        %SCOPE% .bg-slate-100,
        %SCOPE% .bg-slate-50\/80,
        %SCOPE% .bg-slate-100\/80 { background-color: var(--color-surface) !important; }

        %SCOPE% .bg-orange-50,
        %SCOPE% .bg-orange-100,
        %SCOPE% .bg-sky-50,
        %SCOPE% .bg-sky-100 { background-color: var(--color-tint) !important; }

        %SCOPE% .hover\:bg-white:hover,
        %SCOPE% .hover\:bg-white\/80:hover,
        %SCOPE% .hover\:bg-slate-50:hover,
        %SCOPE% .hover\:bg-orange-50:hover { background-color: var(--color-tint) !important; }

        /* Status / risk badges: rose for Critical, amber for High, green for
           Medium, neutral for Low — each a 10–16% tint of its own colour with
           the matching ink on top (all ≥ 5.1:1). Compound selectors so the
           generic fills above do not swallow them. */
        %SCOPE% .bg-red-100.text-red-700 {
            background-color: var(--color-danger-tint) !important;
            color: var(--color-danger-ink) !important;
        }
        %SCOPE% .bg-orange-100.text-orange-700 {
            background-color: var(--color-warning-tint) !important;
            color: var(--color-warning-ink) !important;
        }
        %SCOPE% .bg-amber-100.text-amber-700 {
            background-color: var(--color-warning-tint) !important;
            color: var(--color-warning-ink) !important;
        }
        %SCOPE% .bg-sky-100.text-sky-700 {
            background-color: var(--color-secondary) !important;
            color: var(--color-primary) !important;
        }
        %SCOPE% .bg-red-500 { background-color: var(--color-danger) !important; }
        %SCOPE% .bg-orange-500 { background-color: var(--color-warning) !important; }
        %SCOPE% .bg-amber-400 { background-color: var(--color-secondary-ink) !important; }
        %SCOPE% .bg-sky-400 { background-color: var(--color-secondary) !important; }

        /* Alerts: error = accent tints, success = minimal green */
        %SCOPE% .bg-red-50 { background-color: var(--color-danger-tint) !important; }
        %SCOPE% .text-red-700,
        %SCOPE% .text-red-600 { color: var(--color-danger-ink) !important; }
        %SCOPE% .border-red-200 { border-color: var(--color-danger-border) !important; }
        %SCOPE% .bg-emerald-50 { background-color: var(--color-success-tint) !important; }
        %SCOPE% .text-emerald-700,
        %SCOPE% .text-emerald-600 { color: var(--color-primary) !important; }

        /* ---- remaining legacy utilities, re-pointed at the palette ---- */
        %SCOPE% .text-amber-700,
        %SCOPE% .text-amber-800 { color: var(--color-accent-ink) !important; }
        %SCOPE% .bg-amber-50 { background-color: var(--color-warning-tint) !important; }
        %SCOPE% .bg-emerald-100 { background-color: var(--color-success-tint) !important; }
        %SCOPE% .text-blue-700,
        %SCOPE% .text-blue-600 { color: var(--color-text-muted) !important; }
        %SCOPE% .bg-blue-100,
        %SCOPE% .bg-blue-50 { background-color: var(--color-tint) !important; }
        %SCOPE% .bg-slate-200 { background-color: var(--color-border) !important; }
        %SCOPE% .bg-black { background-color: var(--color-primary) !important; }
        %SCOPE% .bg-slate-900\/40 { background-color: rgba(1, 43, 29, 0.45) !important; }
        %SCOPE% .bg-slate-950\/45 { background-color: rgba(1, 43, 29, 0.50) !important; }
        %SCOPE% .bg-orange-50\/60,
        %SCOPE% .bg-orange-50\/50 { background-color: var(--color-warning-tint) !important; }
        %SCOPE% .bg-red-50\/40 { background-color: rgba(194, 59, 59, 0.07) !important; }
        %SCOPE% .bg-red-600 { background-color: var(--color-danger) !important; }
        %SCOPE% .text-red-500\/25 { color: rgba(194, 59, 59, 0.45) !important; }
        %SCOPE% .border-red-500\/25 { border-color: var(--color-danger-border) !important; }
        %SCOPE% .border-orange-500\/15,
        %SCOPE% .border-orange-400\/12,
        %SCOPE% .border-sky-400\/10,
        %SCOPE% .border-orange-200\/60 { border-color: var(--color-border) !important; }
        %SCOPE% .border-white { border-color: var(--color-surface) !important; }
        %SCOPE% .from-orange-50\/70 { --tw-gradient-from: var(--color-bg); }
        %SCOPE% .to-sky-50\/30 { --tw-gradient-to: var(--color-bg); }
        %SCOPE% .via-white { --tw-gradient-to: var(--color-surface); }
        %SCOPE% .ring-orange-300,
        %SCOPE% .ring-orange-400 { --tw-ring-color: rgba(29, 115, 71, 0.55); }

        /* ============ borders ============ */
        %SCOPE% .border-orange-100,
        %SCOPE% .border-orange-200,
        %SCOPE% .border-slate-100,
        %SCOPE% .border-slate-200,
        %SCOPE% .border-gray-100,
        %SCOPE% .border-gray-200,
        %SCOPE% .border-white\/20,
        %SCOPE% .border-white\/30 { border-color: var(--color-border) !important; }

        %SCOPE% .divide-slate-100 > :not([hidden]) ~ :not([hidden]),
        %SCOPE% .divide-slate-200 > :not([hidden]) ~ :not([hidden]),
        %SCOPE% .divide-orange-100 > :not([hidden]) ~ :not([hidden]),
        %SCOPE% .divide-orange-200 > :not([hidden]) ~ :not([hidden]) { border-color: var(--color-border) !important; }

        /* ============ tables ============ */
        %SCOPE% thead tr { background-color: var(--color-bg); }
        %SCOPE% th { color: var(--color-text-muted); }
        %SCOPE% tbody tr { border-color: var(--color-border); }
        %SCOPE% tbody tr:hover { background-color: var(--color-bg); }
        %SCOPE% table { border-color: var(--color-border); }

        /* ============ form fields ============ */
        %SCOPE% input,
        %SCOPE% select,
        %SCOPE% textarea {
            background-color: var(--color-surface);
            color: var(--color-text);
            border-color: var(--color-field-border);
        }
        %SCOPE% input:focus,
        %SCOPE% select:focus,
        %SCOPE% textarea:focus {
            border-color: var(--color-secondary);
            box-shadow: 0 0 0 3px rgba(29, 115, 71, 0.22);
            outline: none;
        }
        %SCOPE% input::placeholder,
        %SCOPE% textarea::placeholder { color: var(--color-text-muted); }
        %SCOPE% select option { background: var(--color-surface); color: var(--color-text); }
        %SCOPE% .cora-select-native option { background: var(--color-surface); color: var(--color-text); }
        %SCOPE% .cora-select-menu {
            background: var(--color-glass-strong);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            color: var(--color-text);
            border-color: var(--color-border);
            box-shadow: 0 18px 40px var(--color-shadow-strong);
        }
        %SCOPE% .cora-select-option.is-active { background: var(--color-tint); }
        %SCOPE% .cora-select-option.is-selected { color: var(--color-link); }
        %SCOPE% .cora-select-option.is-selected.is-active { background: var(--color-tint-strong); }
        %SCOPE% .cora-field-note {
            display: block;
            margin-top: 5px;
            font-size: 10px;
            font-weight: 600;
            line-height: 1.45;
            color: var(--color-text-muted);
        }
        %SCOPE% .cora-modal-error {
            color: var(--color-danger-ink);
            background-color: var(--color-danger-tint);
            border-color: var(--color-danger-border);
        }

        /* ============ icons ============
           The app's own SVG set replaces the Font Awesome glyphs. Sized in em
           so the existing text-xs / text-2xl / text-3xl utilities keep working. */
        %SCOPE% .cora-icon {
            display: inline-block;
            width: 1em;
            height: 1em;
            flex: none;
            vertical-align: -0.14em;
        }

        /* ============ buttons ============ */
        %SCOPE% .orange-gradient {
            background: var(--color-secondary);
            /* the markup also carries text-white, which would be 2.74:1 here */
            color: var(--color-primary) !important;
            font-weight: 700;
            box-shadow: 0 1px 2px var(--color-shadow);
        }
        %SCOPE% .orange-gradient:hover { background: var(--color-secondary-hover); }
        %SCOPE% .orange-dominant-gradient {
            background: var(--color-secondary);
            color: var(--color-primary);
        }
        %SCOPE% .stripe-bg {
            background: repeating-linear-gradient(-45deg,
                var(--color-primary), var(--color-primary) 6px,
                var(--color-secondary), var(--color-secondary) 12px);
        }
        %SCOPE% .cora-btn-primary {
            background: var(--color-secondary);
            color: var(--color-primary) !important;
        }
        %SCOPE% .cora-btn-primary:hover { background: var(--color-secondary-hover); }
        %SCOPE% .cora-btn-ghost { color: var(--color-link); border-color: var(--color-border); }

        /* ============ misc ============ */
        %SCOPE% .cora-hero-illustration { mix-blend-mode: multiply; opacity: 1; }
        %SCOPE% ::-webkit-scrollbar-thumb { background: var(--color-border); border-radius: 99px; }
        %SCOPE% ::-webkit-scrollbar-track  { background: var(--color-bg); }
CSS
    );
}

/**
 * Full Canopy surface for every signed-in page (all roles share one design).
 */
function coraPlatformPaletteCss(): string
{
    return coraCanopyTokensCss()
         . coraCanopyBackdropCss('html.cora-admin.cora-teal')
         . coraCanopyPaletteCss('html.cora-admin.cora-teal');
}

/**
 * Sign-in / public surface: same tokens, no fixed backdrop (the page paints its
 * own split panels) plus the panel and field-icon rules that page uses.
 */
function coraAuthPaletteCss(): string
{
    return coraCanopyPaletteCss('html.cora-auth') . <<<'CSS'
        /* ============ sign-in ============
           The same language as every signed-in page: flat canvas, one white
           card on a 20px radius with the soft two-layer shadow, a forest hero
           half and a light-ink accent button. No glass, so the sign-in screen
           cannot drift away from the app behind it. */
        @font-face {
            font-family: 'Plus Jakarta Sans CA';
            src: url('assets/fonts/plus-jakarta-sans-latin-wght.woff2') format('woff2');
            font-weight: 400 800;
            font-style: normal;
            font-display: swap;
        }

        html.cora-auth body {
            background: var(--color-bg);
            color: var(--color-text);
            font-family: 'Plus Jakarta Sans CA', 'Plus Jakarta Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            font-variant-numeric: tabular-nums;
            -webkit-font-smoothing: antialiased;
        }
        html.cora-auth h1,
        html.cora-auth h2 { letter-spacing: -0.025em; }

        /* Full-bleed canvas behind the card. */
        /* ---- page canvas: the brand photograph, breathing ----
           Three layers on one element so the markup does not grow:
             ::before  drifting cloud light (the part that moves)
             the photo (slow pan/zoom, so the frame never feels frozen)
             ::after   the pale Fernly veil that blends it into the app
           Nothing here touches the card: it stays an opaque surface. */
        html.cora-auth .cora-auth-canvas {
            position: fixed;
            inset: 0;
            overflow: hidden;
            background-color: var(--color-bg);
            background-image: url('assets/login-background.jpg');
            background-size: cover;
            background-position: 50% 42%;
            background-repeat: no-repeat;
            /* The pan is done with background-position, not transform: the
               photo never gets scaled beyond its cover size, so it stays as
               sharp as the source allows. */
            animation: coraLoginDrift 34s ease-in-out infinite alternate;
        }


        /* The veil keeps the app's palette in charge of the page colour. */
        html.cora-auth .cora-auth-canvas::after {
            content: '';
            position: absolute;
            inset: 0;
            pointer-events: none;
            /* An even veil with a soft vignette: the same amount of blend on
               every side, a little more where the card shadow falls. */
            background:
                /* a cool cast over the sky: without it, white cloud on a
                   blown-out sky is invisible */
                linear-gradient(180deg,
                    rgba(74, 104, 122, 0.22) 0%,
                    rgba(74, 104, 122, 0.08) 34%,
                    rgba(74, 104, 122, 0) 58%),
                radial-gradient(115% 85% at 50% 45%,
                    rgba(233, 235, 233, 0.26) 0%,
                    rgba(233, 235, 233, 0.64) 100%),
                linear-gradient(180deg,
                    rgba(226, 238, 231, 0.26) 0%,
                    rgba(233, 235, 233, 0.46) 100%);
        }

        /* A slow window over the skyline. Travel stays inside the cover
           overflow, so no edge is ever exposed. */
        @keyframes coraLoginDrift {
            from { background-position: 44% 38%; }
            to   { background-position: 56% 47%; }
        }

        /* ---- clouds that actually move ----
           Two bands of soft cumulus at different distances and speeds. Each
           band is twice the viewport wide with a repeating tile, and travels
           exactly two tiles per cycle, so the loop has no seam.
           Far band: 72s. Near band: 44s — the parallax is what reads as
           weather rather than a drifting wallpaper. */
        html.cora-auth .cora-auth-clouds {
            position: fixed;
            inset: 0 0 auto 0;
            height: 72vh;
            z-index: 0;
            overflow: hidden;
            pointer-events: none;
            -webkit-mask-image: linear-gradient(180deg, #000 0%, #000 58%, transparent 100%);
            mask-image: linear-gradient(180deg, #000 0%, #000 58%, transparent 100%);
        }
        html.cora-auth .cora-auth-clouds span {
            position: absolute;
            top: 0;
            left: 0;
            width: 200%;
            height: 100%;
            background-repeat: repeat-x;
            background-size: 34% 100%;
            filter: blur(14px);
            animation: coraClouds linear infinite;
            will-change: transform;
        }
        html.cora-auth .cora-auth-clouds .is-far {
            opacity: 0.62;
            animation-duration: 46s;
            background-size: 34% 88%;
            background-image:
                radial-gradient(46% 30% at 14% 36%, rgba(255, 255, 255, 0.98), transparent 66%),
                radial-gradient(50% 14% at 14% 46%, rgba(108, 132, 152, 0.30), transparent 72%),
                radial-gradient(38% 26% at 40% 58%, rgba(255, 255, 255, 0.92), transparent 68%),
                radial-gradient(42% 12% at 40% 66%, rgba(108, 132, 152, 0.26), transparent 74%),
                radial-gradient(32% 22% at 64% 32%, rgba(255, 255, 255, 0.86), transparent 70%),
                radial-gradient(34% 11% at 64% 41%, rgba(108, 132, 152, 0.22), transparent 74%),
                radial-gradient(30% 20% at 86% 54%, rgba(255, 255, 255, 0.82), transparent 70%),
                radial-gradient(32% 10% at 86% 62%, rgba(108, 132, 152, 0.22), transparent 74%);
        }
        html.cora-auth .cora-auth-clouds .is-near {
            opacity: 0.9;
            animation-duration: 26s;
            background-size: 34% 100%;
            background-image:
                radial-gradient(52% 36% at 22% 50%, rgba(255, 255, 255, 1), transparent 64%),
                radial-gradient(58% 16% at 22% 61%, rgba(96, 122, 144, 0.34), transparent 72%),
                radial-gradient(42% 30% at 50% 28%, rgba(253, 255, 254, 0.97), transparent 66%),
                radial-gradient(46% 13% at 50% 38%, rgba(96, 122, 144, 0.30), transparent 74%),
                radial-gradient(34% 26% at 74% 62%, rgba(255, 255, 255, 0.94), transparent 68%),
                radial-gradient(38% 12% at 74% 72%, rgba(96, 122, 144, 0.26), transparent 74%),
                radial-gradient(27% 21% at 92% 34%, rgba(255, 255, 255, 0.88), transparent 70%),
                radial-gradient(30% 10% at 92% 43%, rgba(96, 122, 144, 0.22), transparent 74%);
        }
        @keyframes coraClouds {
            from { transform: translate3d(0, 0, 0); }
            to   { transform: translate3d(-50%, 0, 0); }
        }

        @media (prefers-reduced-motion: reduce) {
            html.cora-auth .cora-auth-canvas,
            html.cora-auth .cora-auth-clouds span { animation: none; }
        }

        html.cora-auth .cora-auth-backdrop-tint { background: transparent; }

        /* One card, flat, with the app's radius and shadow. */
        html.cora-auth .cora-auth-card {
            background: var(--color-surface);
            border: 1px solid var(--color-border);
            border-radius: 20px;
            box-shadow: 0 1px 2px rgb(19 26 21 / 0.05), 0 18px 44px -22px rgb(19 26 21 / 0.28);
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            overflow: hidden;
        }

        html.cora-auth .cora-auth-form { background: transparent; }

        /* Brand half: the hero photograph, held inside the brand colour.
           The forest scrim never drops below 72% opacity, so the light copy
           keeps at least 5.2:1 even over the brightest sky in the frame.
           The file is used at its native size (832x1248 for a ~400x520 panel),
           so nothing is upscaled or recompressed. */
        html.cora-auth .cora-auth-brand {
            position: relative;
            background-color: #0D3521;
            background-image:
                linear-gradient(160deg,
                    rgba(13, 53, 33, 0.88) 0%,
                    rgba(13, 53, 33, 0.74) 38%,
                    rgba(13, 53, 33, 0.82) 70%,
                    rgba(13, 53, 33, 0.92) 100%),
                url('assets/login-brand.jpg');
            background-size: cover, cover;
            background-position: center, center 42%;
            background-repeat: no-repeat, no-repeat;
            color: #F1F8F3;
        }
        html.cora-auth .cora-auth-brand > * { position: relative; z-index: 1; }
        html.cora-auth .cora-auth-brand::after {
            content: '';
            position: absolute;
            inset: 0;
            pointer-events: none;
            background: radial-gradient(90% 80% at 100% 100%, rgba(125, 170, 141, 0.34), transparent 62%);
        }
        html.cora-auth .cora-auth-brand .bg-white\/20 {
            background-color: rgba(241, 248, 243, 0.14) !important;
            border: 1px solid rgba(241, 248, 243, 0.26);
            border-radius: 16px;
            box-shadow: none;
        }
        html.cora-auth .cora-auth-brand h1 { color: #F4FAF6; }

        /* Brand mark and the three feature points, all from includes/icons.php
           so the stroke weight matches the field icons exactly. */
        html.cora-auth .cora-auth-mark-icon { display: block; width: 26px; height: 26px; }
        html.cora-auth .cora-auth-points {
            margin: 32px 0 0;
            padding: 0;
            list-style: none;
            display: grid;
            gap: 12px;
        }
        html.cora-auth .cora-auth-points li {
            display: flex;
            align-items: center;
            gap: 11px;
            font-size: 13px;
            font-weight: 600;
            color: rgba(241, 248, 243, 0.94);
        }
        html.cora-auth .cora-auth-point-icon {
            flex: none;
            width: 18px;
            height: 18px;
            opacity: 0.86;
        }

        /* Fields: white on the card with a 3:1 outline, 12px radius. */
        html.cora-auth .glass-pill {
            background: #FFFFFF;
            border: 1px solid var(--color-field-border);
            border-radius: 12px;
            box-shadow: none;
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            color: var(--color-text);
        }
        html.cora-auth .glass-pill:focus-within { border-color: var(--color-secondary); }
        html.cora-auth input:focus {
            border-color: var(--color-secondary);
            box-shadow: 0 0 0 3px rgba(29, 115, 71, 0.22);
            outline: none;
        }

        /* The accent button carries light ink, like every other primary action. */
        html.cora-auth .orange-gradient {
            background: linear-gradient(180deg, var(--color-secondary), var(--color-primary));
            color: #F2F8F4 !important;
            border-radius: 999px;
            box-shadow: 0 1px 2px rgb(19 26 21 / 0.10), 0 10px 22px -14px rgba(13, 53, 33, 0.7);
        }
        html.cora-auth .orange-gradient:hover { background: linear-gradient(180deg, #165736, #0D3521); }

        /* Field icons: geometry restored, colour from tokens. */
        html.cora-auth .cora-field-icon {
            position: absolute;
            left: 14px;
            top: 50%;
            width: 18px;
            height: 18px;
            transform: translateY(-50%);
            display: flex;
            align-items: center;
            color: var(--color-secondary-ink);
            pointer-events: none;
            z-index: 2;
        }
        html.cora-auth .cora-field-icon svg { width: 18px; height: 18px; display: block; }

        html.cora-auth .cora-field-toggle {
            position: absolute;
            right: 8px;
            top: 50%;
            width: 32px;
            height: 32px;
            transform: translateY(-50%);
            display: grid;
            place-items: center;
            border: 0;
            border-radius: 9px;
            background: transparent;
            color: var(--color-text-muted);
            cursor: pointer;
            z-index: 2;
            transition: color 0.15s ease, background-color 0.15s ease;
        }
        html.cora-auth .cora-field-toggle:hover { color: var(--color-secondary-ink); background: var(--color-tint); }
        html.cora-auth .cora-field-toggle:focus-visible { outline: 2px solid var(--color-secondary); outline-offset: 1px; }
        html.cora-auth .cora-field-toggle svg { width: 18px; height: 18px; display: block; }
        html.cora-auth .cora-field-toggle .cora-eye-off { display: none; }
        html.cora-auth .cora-field-toggle.is-visible .cora-eye { display: none; }
        html.cora-auth .cora-field-toggle.is-visible .cora-eye-off { display: block; }

        /* Helper line under a field */
        html.cora-auth .cora-field-note {
            display: block;
            margin-top: 5px;
            font-size: 10px;
            font-weight: 600;
            line-height: 1.45;
            color: var(--color-text-muted);
        }

        /* The markup still names Tailwind ring utilities. The field gets ONE
           ring (the 3px accent glow below), so the utility rings are switched
           off here rather than stacked on top of it. */
        html.cora-auth .focus\:ring-2:focus,
        html.cora-auth .focus\:ring-orange-300:focus,
        html.cora-auth .focus\:ring-orange-400:focus {
            --tw-ring-shadow: 0 0 #0000 !important;
            --tw-ring-offset-shadow: 0 0 #0000 !important;
        }

        /* Keep browser autofill from repainting the fields yellow. */
        html.cora-auth input:-webkit-autofill {
            -webkit-text-fill-color: var(--color-text);
            -webkit-box-shadow: inset 0 0 0 1000px #FFFFFF;
        }
CSS;
}

/**
 * Fernly design language — the palette the dashboard was redesigned around.
 *
 * Everything is derived from one accent (#1D7347) exactly as the Fernly
 * component does: --fy-950/800 are the accent mixed toward black, --fy-600/400/100
 * toward white. Solid hex fallbacks are declared first so a browser without
 * color-mix() still paints the right colour.
 *
 * Contrast (measured):
 *   #131A15 ink on card 17.39 · #5C655F muted on page 5.03 · #1D7347 on card 5.74
 *   #1D7347 on page 4.87 · white on #1D7347 5.84 · #165736 on page 7.15
 *   #8A550A amber text on its tint 5.64 · #A83232 rose text on its tint 5.80
 * #B06D0A (the component's amber) is 4.10 on card, so it stays a fill and the
 * darker --fy-amber-ink carries amber TEXT.
 */
function coraFernlyTokensCss(): string
{
    return <<<'CSS'
        html.cora-admin.cora-fernly {
            --fy-a: #1D7347;
            --fy-950: #0D3521;
            --fy-950: color-mix(in srgb, var(--fy-a) 46%, #000);
            --fy-800: #165736;
            --fy-800: color-mix(in srgb, var(--fy-a) 76%, #000);
            --fy-700: var(--fy-a);
            --fy-600: #43865F;
            --fy-600: color-mix(in oklab, var(--fy-a) 86%, #fff);
            --fy-400: #7DAA8D;
            --fy-400: color-mix(in oklab, var(--fy-a) 60%, #fff);
            --fy-100: #E2ECE5;
            --fy-100: color-mix(in oklab, var(--fy-a) 13%, #fff);

            --fy-bg: #E9EBE9;
            --fy-card: #FDFDFC;
            --fy-muted: #F5F6F5;
            --fy-border: #E3E7E4;
            --fy-ink: #131A15;
            --fy-ink-muted: #5C655F;
            --fy-faint: #6C756F;
            --fy-hatch: #8D9A92;

            --fy-amber: #B06D0A;
            --fy-amber-ink: #8A550A;
            --fy-amber-bg: #FDF3E2;
            --fy-rose: #C23B3B;
            --fy-rose-ink: #A83232;
            --fy-rose-bg: #FDECEB;

            --fy-shadow: 0 1px 2px rgb(19 26 21 / 0.04), 0 8px 24px -12px rgb(19 26 21 / 0.10);
            --fy-shadow-lift: 0 1px 2px rgb(19 26 21 / 0.05), 0 16px 36px -18px rgb(19 26 21 / 0.22);
            --fy-swirl: rgba(125, 170, 141, 0.22);
            --fy-deep: #071C11;

            /* Re-point the app tokens so the rail, links and form controls on
               this page read Fernly instead of the Canopy green. */
            --color-primary: #0D3521;
            --color-primary-hover: #165736;
            --color-secondary: #1D7347;
            --color-secondary-ink: #165736;
            --color-secondary-hover: #165736;
            --color-accent: #B06D0A;
            --color-accent-ink: #8A550A;
            --color-bg: #E9EBE9;
            --color-surface: #FDFDFC;
            --color-border: #E3E7E4;
            --color-text: #131A15;
            --color-text-muted: #5C655F;
            --color-muted-on-bg: #5C655F;
            --color-link: #165736;
            --color-tint: #E2ECE5;
            --color-tint-strong: #C9E0D2;
            --color-shadow: rgb(19 26 21 / 0.06);
            --color-shadow-strong: rgb(19 26 21 / 0.14);
            --color-glass: #FDFDFC;
            --color-glass-strong: #FDFDFC;
            --color-glass-border: #E3E7E4;
            --color-glass-edge: #EDF1EE;
            --color-glass-highlight: #FFFFFF;
            --color-success: #1D7347;
            --color-success-ink: #165736;
            --color-warning: #B06D0A;
            --color-warning-ink: #8A550A;
            --color-warning-bg: #FDF3E2;              /* warning ink reads 6.10 here */
            --color-warning-border: rgba(176, 109, 10, 0.34);
        }
CSS;
}

/**
 * The app surface in Fernly's language, emitted last for every signed-in page:
 * calm #E9EBE9 canvas, flat #FDFDFC cards on 20px radii with a soft two-layer
 * shadow, pill controls, an accent gradient for primary actions and hatched
 * fills for anything still pending.
 */
function coraFernlyAppCss(): string
{
    return <<<'CSS'
        /* Fernly's typeface, self-hosted so no page waits on Google Fonts. */
        @font-face {
            font-family: 'Plus Jakarta Sans CA';
            src: url('assets/fonts/plus-jakarta-sans-latin-wght.woff2') format('woff2');
            font-weight: 400 800;
            font-style: normal;
            font-display: swap;
        }
CSS
    . coraFernlyTokensCss() . <<<'CSS'
        /* ---------- page ---------- */
        html.cora-admin.cora-fernly body {
            font-family: 'Plus Jakarta Sans CA', 'Plus Jakarta Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            background: var(--fy-bg);
            color: var(--fy-ink);
            font-variant-numeric: tabular-nums;
            /* The page centres its column with `items-center`; on a viewport
               shorter than the dashboard that clips the top of the page and
               makes it unreachable. Anchor the column to the top instead. */
            align-items: flex-start;
        }
        /* Fernly is a flat canvas — no warm studio scene behind it. */
        html.cora-admin.cora-fernly body::before {
            background: var(--fy-bg);
            filter: none;
        }
        html.cora-admin.cora-fernly body::after {
            background:
                radial-gradient(70% 55% at 100% 0%, rgba(125, 170, 141, 0.16), transparent 62%),
                radial-gradient(60% 50% at 0% 100%, rgba(29, 115, 71, 0.10), transparent 64%);
        }

        /* ---------- cards ---------- */
        html.cora-admin.cora-fernly .glass-card {
            background: var(--fy-card);
            border: 1px solid var(--fy-border);
            border-radius: 20px;
            box-shadow: var(--fy-shadow);
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            color: var(--fy-ink);
        }
        html.cora-admin.cora-fernly .glass-card.rounded-3xl { border-radius: 20px; }
        html.cora-admin.cora-fernly .rounded-3xl { border-radius: 20px; }
        html.cora-admin.cora-fernly .rounded-2xl { border-radius: 16px; }

        /* ---------- pills + controls ---------- */
        html.cora-admin.cora-fernly .glass-pill {
            background: var(--fy-muted);
            border: 1px solid var(--fy-border);
            box-shadow: none;
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            color: var(--fy-ink);
            transition: background-color 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
        }
        /* the radius stays whatever the markup asks for (rounded-full chips and
           round icon buttons must not become squares) */
        html.cora-admin.cora-fernly a.glass-pill:hover,
        html.cora-admin.cora-fernly button.glass-pill:hover {
            background: #FFFFFF;
            border-color: var(--fy-400);
            box-shadow: var(--fy-shadow);
        }

        /* every control is a pill in Fernly; round icon buttons stay round */
        html.cora-admin.cora-fernly a.glass-pill,
        html.cora-admin.cora-fernly button.glass-pill,
        html.cora-admin.cora-fernly .cora-btn-ghost,
        html.cora-admin.cora-fernly .cora-btn-primary { border-radius: 999px; }

        /* ---------- accent ---------- */
        html.cora-admin.cora-fernly .orange-gradient {
            background: linear-gradient(180deg, var(--fy-700), var(--fy-950));
            color: #F2F8F4 !important;
            box-shadow: 0 1px 2px rgb(19 26 21 / 0.10), 0 10px 22px -14px color-mix(in srgb, var(--fy-950) 70%, transparent);
        }
        html.cora-admin.cora-fernly .orange-dominant-gradient {
            background: linear-gradient(135deg, var(--fy-800) 0%, var(--fy-950) 100%);
            color: #F2F8F4;
        }
        html.cora-admin.cora-fernly a.orange-gradient,
        html.cora-admin.cora-fernly button.orange-gradient { border-radius: 999px; }        /* hairlines and tinted labels */
        html.cora-admin.cora-fernly .text-orange-500,
        html.cora-admin.cora-fernly .text-orange-600,
        html.cora-admin.cora-fernly .text-orange-700 { color: var(--fy-700) !important; }
        html.cora-admin.cora-fernly .bg-orange-50,
        html.cora-admin.cora-fernly .bg-orange-100 { background-color: var(--fy-100) !important; }
        html.cora-admin.cora-fernly .border-orange-100,
        html.cora-admin.cora-fernly .border-orange-200 { border-color: var(--fy-border) !important; }
        html.cora-admin.cora-fernly .divide-orange-100 > :not([hidden]) ~ :not([hidden]) { border-color: var(--fy-border) !important; }
        html.cora-admin.cora-fernly .hover\:text-orange-600:hover,
        html.cora-admin.cora-fernly .hover\:text-orange-700:hover { color: var(--fy-800) !important; }

        /* ---------- ink ---------- */
        html.cora-admin.cora-fernly .text-slate-950,
        html.cora-admin.cora-fernly .text-slate-900 { color: var(--fy-ink) !important; }
        html.cora-admin.cora-fernly .text-slate-800 { color: var(--fy-ink) !important; }
        html.cora-admin.cora-fernly .text-slate-700 { color: var(--fy-800) !important; }
        html.cora-admin.cora-fernly .text-slate-600,
        html.cora-admin.cora-fernly .text-slate-500,
        html.cora-admin.cora-fernly .text-slate-400 { color: var(--fy-ink-muted) !important; }

        /* ---------- neutral fills + hairlines ---------- */
        html.cora-admin.cora-fernly .bg-white,
        html.cora-admin.cora-fernly .bg-white\/90,
        html.cora-admin.cora-fernly .bg-slate-50,
        html.cora-admin.cora-fernly .bg-slate-100 { background-color: var(--fy-muted) !important; }
        html.cora-admin.cora-fernly .hover\:bg-white:hover { background-color: #FFFFFF !important; }
        html.cora-admin.cora-fernly .border-slate-100,
        html.cora-admin.cora-fernly .border-slate-200,
        html.cora-admin.cora-fernly .border-gray-100,
        html.cora-admin.cora-fernly .border-gray-200 { border-color: var(--fy-border) !important; }
        html.cora-admin.cora-fernly .divide-slate-100 > :not([hidden]) ~ :not([hidden]),
        html.cora-admin.cora-fernly .divide-slate-200 > :not([hidden]) ~ :not([hidden]) { border-color: var(--fy-border) !important; }

        /* ---------- striped "still pending" fill ---------- */
        html.cora-admin.cora-fernly .stripe-bg {
            background: repeating-linear-gradient(-45deg, var(--fy-hatch) 0 2.4px, transparent 2.4px 8px);
            box-shadow: inset 0 0 0 1.5px color-mix(in srgb, var(--fy-hatch) 35%, transparent);
        }

        /* ---------- table search ---------- */
        html.cora-admin.cora-fernly .cora-table-search {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 4px;
        }
        html.cora-admin.cora-fernly .cora-table-search-box {
            position: relative;
            display: inline-flex;
            align-items: center;
        }
        html.cora-admin.cora-fernly .cora-table-search-icon {
            position: absolute;
            left: 12px;
            width: 14px;
            height: 14px;
            color: var(--fy-ink-muted);
            pointer-events: none;
        }
        html.cora-admin.cora-fernly .cora-table-search-box input {
            width: 240px;
            height: 38px;
            padding: 0 34px;
            border-radius: 999px;
            border: 1px solid var(--color-field-border);
            background: #FFFFFF;
            font-family: inherit;
            font-size: 12px;
            font-weight: 600;
            color: var(--fy-ink);
            outline: none;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        html.cora-admin.cora-fernly .cora-table-search-box input::placeholder { color: var(--fy-ink-muted); font-weight: 500; }
        html.cora-admin.cora-fernly .cora-table-search-box input:focus {
            border-color: var(--fy-700);
            box-shadow: 0 0 0 3px rgba(29, 115, 71, 0.20);
        }
        html.cora-admin.cora-fernly .cora-table-search-clear {
            position: absolute;
            right: 8px;
            display: grid;
            place-items: center;
            width: 22px;
            height: 22px;
            border-radius: 999px;
            color: var(--fy-ink-muted);
            background: var(--color-muted-fill);
            text-decoration: none;
        }
        html.cora-admin.cora-fernly .cora-table-search-clear:hover { color: var(--fy-ink); background: var(--color-border); }
        html.cora-admin.cora-fernly .cora-table-search-clear svg { width: 12px; height: 12px; }
        html.cora-admin.cora-fernly .cora-table-search-go {
            height: 38px;
            padding: 0 16px;
            border: 0;
            border-radius: 999px;
            background: linear-gradient(180deg, var(--fy-700), var(--fy-950));
            color: #F2F8F4;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }
        html.cora-admin.cora-fernly .cora-table-search-go:hover { background: var(--fy-950); }
        @media (max-width: 520px) {
            html.cora-admin.cora-fernly .cora-table-search { flex-wrap: wrap; }
            html.cora-admin.cora-fernly .cora-table-search-box { flex: 1 1 100%; }
            html.cora-admin.cora-fernly .cora-table-search-box input { width: 100%; }
        }

        /* ---------- table ----------
           One table treatment for the whole app: airy rows, a quiet header and
           consistent gutters, so a wide 8-column book reads like the 5-column
           ones instead of looking cramped. */
        html.cora-admin.cora-fernly .cora-data-table thead th {
            padding-bottom: 10px;
            padding-left: 14px;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.06em;
            white-space: nowrap;
            color: var(--fy-ink-muted);
        }
        html.cora-admin.cora-fernly .cora-data-table tbody td {
            padding-left: 14px;
            vertical-align: middle;
        }
        html.cora-admin.cora-fernly .cora-data-table th:first-child,
        html.cora-admin.cora-fernly .cora-data-table td:first-child { padding-left: 0; }
        html.cora-admin.cora-fernly .cora-data-table tbody td:first-child { padding-top: 13px; padding-bottom: 13px; }
        /* an overdue row is flagged by its badge, not by a pink wash across the
           whole book — a 100%-overdue portfolio would otherwise be solid pink */
        html.cora-admin.cora-fernly .cora-data-table tbody tr.bg-red-50\/40,
        html.cora-admin.cora-fernly .cora-data-table tbody tr.bg-orange-50\/60 {
            background-color: transparent !important;
        }

        html.cora-admin.cora-fernly thead tr { background-color: transparent; }
        html.cora-admin.cora-fernly th { color: var(--fy-ink-muted); font-weight: 600; }
        html.cora-admin.cora-fernly tbody tr { border-color: var(--fy-border); }
        html.cora-admin.cora-fernly tbody tr:hover { background-color: var(--fy-muted); }

        /* ---------- Fernly status tags ----------
           The component tints a chip with 13% of its own colour and keeps the
           text at that colour; here the text steps one shade darker so the
           small print still clears AA. */
        html.cora-admin.cora-fernly .fy-tag {
            background: color-mix(in srgb, var(--fy-tag-c) 13%, transparent);
            color: var(--fy-tag-ink);
            font-weight: 700;
        }
        html.cora-admin.cora-fernly .fy-tag-critical { --fy-tag-c: #C23B3B; --fy-tag-ink: #A83232; }
        html.cora-admin.cora-fernly .fy-tag-high     { --fy-tag-c: #B06D0A; --fy-tag-ink: #8A550A; }
        html.cora-admin.cora-fernly .fy-tag-medium   { --fy-tag-c: #1D7347; --fy-tag-ink: #165736; }
        html.cora-admin.cora-fernly .fy-tag-low      { --fy-tag-c: #6C756F; --fy-tag-ink: #4A524C; }
        html.cora-admin.cora-fernly .fy-band-critical { --fy-band-c: #C23B3B; }
        html.cora-admin.cora-fernly .fy-band-high     { --fy-band-c: #B06D0A; }
        html.cora-admin.cora-fernly .fy-band-medium   { --fy-band-c: #1D7347; }
        html.cora-admin.cora-fernly .fy-band-low      { --fy-band-c: #7DAA8D; }
        html.cora-admin.cora-fernly .fy-band-bar { background: var(--fy-band-c); }

        /* ---------- Fernly hero panel (dark gradient + swirl) ----------
           The component's signature surface: a forest-green gradient card with
           a mint radial glow in the corner and light type on top. Ink here is
           8.1–12.8:1, the mint eyebrow 5.4–8.6:1. */
        html.cora-admin.cora-fernly .glass-card.fy-hero {
            position: relative;
            overflow: hidden;
            border-color: transparent !important;
            background: linear-gradient(135deg, var(--fy-800) 0%, var(--fy-950) 100%) !important;
            box-shadow: 0 14px 30px -16px color-mix(in srgb, var(--fy-950) 70%, transparent) !important;
            color: #F1F8F3;
        }
        html.cora-admin.cora-fernly .fy-hero > * { position: relative; z-index: 1; }
        html.cora-admin.cora-fernly .fy-hero::after {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: inherit;
            pointer-events: none;
            background: radial-gradient(90% 80% at 100% 100%, color-mix(in srgb, var(--fy-400) 30%, transparent), transparent 62%);
        }
        html.cora-admin.cora-fernly .fy-hero .fy-hero-eyebrow { color: #A9D8BD; }
        html.cora-admin.cora-fernly .fy-hero .text-slate-950 { color: #F4FAF6 !important; }
        html.cora-admin.cora-fernly .fy-hero .text-slate-800,
        html.cora-admin.cora-fernly .fy-hero .text-slate-700 { color: #E4F1E8 !important; }
        html.cora-admin.cora-fernly .fy-hero .text-slate-600,
        html.cora-admin.cora-fernly .fy-hero .text-slate-500 { color: rgba(244, 250, 246, 0.80) !important; }
        html.cora-admin.cora-fernly .fy-hero-track {
            background-color: rgba(241, 248, 243, 0.18) !important;
            box-shadow: none;
        }
        html.cora-admin.cora-fernly .fy-hero-fill { background: #F1F8F3; }
        html.cora-admin.cora-fernly .fy-hero-hatch {
            background: repeating-linear-gradient(-45deg, rgba(241, 248, 243, 0.55) 0 2.4px, transparent 2.4px 8px);
        }

        /* ---------- hero photo ----------
           A real photograph replaces the watermarked stock illustration. The
           wash pulls the cool stock grading into the Fernly greens without
           calling attention to itself. */
        html.cora-admin.cora-fernly .cora-hero-photo {
            background: var(--fy-950);
            box-shadow: var(--fy-shadow);
        }
        html.cora-admin.cora-fernly .cora-hero-photo img {
            filter: saturate(0.62) contrast(1.04) brightness(0.99);
        }
        html.cora-admin.cora-fernly .cora-hero-photo::after {
            content: '';
            position: absolute;
            inset: 0;
            pointer-events: none;
            background: linear-gradient(
                118deg,
                rgba(13, 53, 33, 0.58) 0%,
                rgba(13, 53, 33, 0.12) 46%,
                rgba(29, 115, 71, 0.36) 100%
            );
        }

        /* ---------- read-only mode (company deactivated) ----------
           Amber, not rose: a lapsed account is an administrative state, not an
           error. Ink on tint measures 6.10:1. */
        html.cora-admin.cora-fernly .cora-readonly-bar {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 80;
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 18px;
            background: var(--color-warning-bg);
            border-bottom: 1px solid var(--color-warning-border);
            color: var(--color-warning-ink);
            font-size: 11.5px;
            font-weight: 600;
            line-height: 1.45;
        }
        html.cora-admin.cora-fernly .cora-readonly-bar-icon {
            width: 15px;
            height: 15px;
            flex: none;
            opacity: .85;
        }
        html.cora-admin.cora-fernly .cora-readonly-bar a {
            color: inherit;
            font-weight: 800;
            text-decoration: underline;
        }
        /* make room for the strip: the rail and the page both start below it.
           The strip wraps to two lines once the viewport narrows, so the offset
           grows with it rather than letting it overlap the page. */
        html.cora-admin.cora-readonly body { padding-top: 44px; }
        @media (max-width: 1024px) {
            html.cora-admin.cora-readonly body { padding-top: 64px; }
        }
        @media (max-width: 620px) {
            html.cora-admin.cora-readonly body { padding-top: 78px; }
        }
        html.cora-admin.cora-readonly .cora-sidebar {
            inset-block-start: 56px;
            height: calc(100vh - 72px);
        }

        html.cora-admin.cora-fernly .cora-readonly-card {
            display: flex;
            align-items: flex-start;
            gap: 14px;
            padding: 18px 20px;
            border: 1px solid var(--color-warning-border);
            border-radius: 20px;
            background: var(--color-warning-bg);
            color: var(--color-warning-ink);
        }
        html.cora-admin.cora-fernly .cora-readonly-card-icon {
            display: grid;
            place-items: center;
            width: 38px;
            height: 38px;
            flex: none;
            border-radius: 12px;
            background: rgba(176, 109, 10, 0.14);
            color: var(--color-warning-ink);
        }
        html.cora-admin.cora-fernly .cora-readonly-card h2 {
            font-size: 14px;
            font-weight: 800;
            letter-spacing: -0.01em;
            margin-bottom: 4px;
        }
        html.cora-admin.cora-fernly .cora-readonly-card p {
            font-size: 11.5px;
            font-weight: 600;
            line-height: 1.55;
            margin: 0 0 6px;
        }
        html.cora-admin.cora-fernly .cora-readonly-card p:last-child { margin-bottom: 0; }
        html.cora-admin.cora-fernly .cora-readonly-card a {
            color: inherit;
            font-weight: 800;
            text-decoration: underline;
        }

        /* ---------- company cards on the platform overview ----------
           Each company gets its own photograph and its own tint, so a wall of
           identical cards becomes a list you can scan by picture. The scrim is
           what makes white text on an arbitrary photograph safe: the name sits
           at 0.86-0.94 alpha of --fy-950, measured at 12:1 and better. */
        html.cora-admin.cora-fernly .fy-co {
            position: relative;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            border: 1px solid var(--fy-border);
            border-radius: 20px;
            background: var(--fy-card);
            box-shadow: var(--fy-shadow);
            transition: box-shadow .18s ease, transform .18s ease;
        }
        html.cora-admin.cora-fernly .fy-co:hover {
            box-shadow: 0 2px 4px rgb(19 26 21 / 0.05), 0 16px 36px -18px rgb(19 26 21 / 0.24);
        }
        html.cora-admin.cora-fernly .fy-co-cover {
            position: relative;
            flex: none;
            height: 124px;
            background: var(--fy-950);
            isolation: isolate;
        }
        html.cora-admin.cora-fernly .fy-co-cover img {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            object-fit: cover;
            filter: saturate(0.66) contrast(1.05) brightness(0.98);
        }
        html.cora-admin.cora-fernly .fy-co-cover::after {
            content: '';
            position: absolute;
            inset: 0;
            background:
                linear-gradient(180deg,
                    rgba(13, 53, 33, 0.42) 0%,
                    rgba(13, 53, 33, 0.86) 58%,
                    rgba(13, 53, 33, 0.95) 100%);
        }
        html.cora-admin.cora-fernly .fy-co-head {
            position: relative;
            z-index: 1;
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
            height: 100%;
            padding: 12px 16px 12px;
            gap: 2px;
        }
        html.cora-admin.cora-fernly .fy-co-eyebrow {
            font-size: 9px;
            font-weight: 700;
            letter-spacing: .14em;
            text-transform: uppercase;
            color: #A9D8BD;
        }
        html.cora-admin.cora-fernly .fy-co-name {
            font-size: 15px;
            font-weight: 700;
            line-height: 1.2;
            color: #F3FAF5;
            letter-spacing: -0.01em;
        }
        html.cora-admin.cora-fernly .fy-co-chip {
            position: absolute;
            z-index: 2;
            top: 10px;
            right: 10px;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 9px;
            font-weight: 700;
            letter-spacing: .06em;
            text-transform: uppercase;
            background: rgba(13, 53, 33, 0.88);
            border: 1px solid rgba(241, 248, 243, 0.34);
            color: #F3FAF5;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        html.cora-admin.cora-fernly .fy-co-chip::before {
            content: '';
            width: 5px;
            height: 5px;
            border-radius: 50%;
            background: currentColor;
            opacity: .75;
        }
        html.cora-admin.cora-fernly .fy-co-chip.is-working {
            border-color: rgba(169, 216, 189, 0.62);
            color: #C8E9D6;
        }
        html.cora-admin.cora-fernly .fy-co-chip.is-paused {
            background: #A83232;
            border-color: transparent;
            color: #FFFFFF;
        }
        html.cora-admin.cora-fernly .fy-co-body { padding: 14px 16px 16px; }
        html.cora-admin.cora-fernly .fy-co-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(310px, 1fr));
            gap: 24px;
            align-items: stretch;
        }
        /* the last tile invites a new company instead of leaving a gap */
        html.cora-admin.cora-fernly .fy-co-add {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 10px;
            height: 100%;
            min-height: 208px;
            padding: 24px;
            border: 1.5px dashed var(--color-field-border);
            border-radius: 20px;
            background: transparent;
            color: var(--fy-ink-muted);
            text-align: center;
            transition: border-color .18s ease, color .18s ease, background .18s ease;
        }
        html.cora-admin.cora-fernly .fy-co-add:hover {
            border-color: var(--fy-a);
            color: var(--fy-a);
            background: rgba(29, 115, 71, 0.04);
        }
        html.cora-admin.cora-fernly .fy-co-add-mark {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            border: 1px solid currentColor;
            opacity: .85;
        }
        html.cora-admin.cora-fernly .fy-co-add .cora-icon { width: 18px; height: 18px; }
        html.cora-admin.cora-fernly .fy-co-add strong { font-size: 12px; font-weight: 700; letter-spacing: -0.01em; }
        html.cora-admin.cora-fernly .fy-co-add span { font-size: 11px; font-weight: 500; max-width: 210px; line-height: 1.45; }

        /* Per-company tint: a second wash over the photograph only, never over
           the text, so contrast never depends on which tint a card picked up. */
        html.cora-admin.cora-fernly .fy-tint-forest .fy-co-cover img { filter: saturate(0.66) contrast(1.05) hue-rotate(-6deg); }
        html.cora-admin.cora-fernly .fy-tint-olive  .fy-co-cover::after {
            background:
                linear-gradient(180deg, rgba(46, 66, 33, 0.34) 0%, rgba(24, 44, 24, 0.80) 58%, rgba(13, 53, 33, 0.94) 100%),
                linear-gradient(0deg, rgba(120, 146, 62, 0.10), rgba(120, 146, 62, 0.10));
        }
        html.cora-admin.cora-fernly .fy-tint-amber  .fy-co-cover::after {
            background:
                linear-gradient(180deg, rgba(82, 54, 16, 0.36) 0%, rgba(62, 44, 20, 0.80) 58%, rgba(13, 53, 33, 0.94) 100%),
                linear-gradient(0deg, rgba(176, 109, 10, 0.10), rgba(176, 109, 10, 0.10));
        }
        html.cora-admin.cora-fernly .fy-tint-clay   .fy-co-cover::after {
            background:
                linear-gradient(180deg, rgba(74, 42, 30, 0.36) 0%, rgba(58, 40, 30, 0.80) 58%, rgba(13, 53, 33, 0.94) 100%),
                linear-gradient(0deg, rgba(150, 88, 62, 0.10), rgba(150, 88, 62, 0.10));
        }
        html.cora-admin.cora-fernly .fy-tint-slate  .fy-co-cover::after {
            background:
                linear-gradient(180deg, rgba(28, 48, 60, 0.38) 0%, rgba(24, 42, 44, 0.82) 58%, rgba(13, 53, 33, 0.94) 100%),
                linear-gradient(0deg, rgba(74, 118, 132, 0.10), rgba(74, 118, 132, 0.10));
        }
        html.cora-admin.cora-fernly .fy-tint-plum   .fy-co-cover::after {
            background:
                linear-gradient(180deg, rgba(56, 34, 56, 0.36) 0%, rgba(44, 34, 46, 0.82) 58%, rgba(13, 53, 33, 0.94) 100%),
                linear-gradient(0deg, rgba(126, 74, 118, 0.10), rgba(126, 74, 118, 0.10));
        }
        html.cora-admin.cora-fernly .fy-tint-moss   .fy-co-cover::after {
            background:
                linear-gradient(180deg, rgba(32, 52, 40, 0.34) 0%, rgba(22, 44, 32, 0.80) 58%, rgba(13, 53, 33, 0.94) 100%),
                linear-gradient(0deg, rgba(96, 132, 96, 0.10), rgba(96, 132, 96, 0.10));
        }

        /* ---------- soft lift on the legacy illustration hooks ---------- */
        html.cora-admin.cora-fernly .cora-hero-illustration {
            mix-blend-mode: normal;
            filter: saturate(0.9);
        }

        /* ---------- the rest of the shell ---------- */
        html.cora-admin.cora-fernly .cora-topbar,
        html.cora-admin.cora-fernly .cora-modal-card,
        html.cora-admin.cora-fernly .cora-select-menu {
            background: var(--fy-card);
            border: 1px solid var(--fy-border);
            box-shadow: var(--fy-shadow-lift);
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            color: var(--fy-ink);
        }
        html.cora-admin.cora-fernly input,
        html.cora-admin.cora-fernly select,
        html.cora-admin.cora-fernly textarea {
            background-color: #FFFFFF;
            border-color: var(--color-field-border);
            color: var(--fy-ink);
        }
        html.cora-admin.cora-fernly input:focus,
        html.cora-admin.cora-fernly select:focus,
        html.cora-admin.cora-fernly textarea:focus {
            border-color: var(--fy-700);
            box-shadow: 0 0 0 3px rgba(29, 115, 71, 0.22);
        }

        /* ---------- accent fills now carry LIGHT ink ----------
           The old palette used a bright green with dark ink on it. #1D7347 is
           dark enough that the same ink would be 2.0:1, so every accent
           surface flips to #F2F8F4 (5.43:1). */
        html.cora-admin.cora-fernly .orange-gradient,
        html.cora-admin.cora-fernly .cora-btn-primary,
        html.cora-admin.cora-fernly .bg-sky-100.text-sky-700,
        html.cora-admin.cora-fernly .cora-sidebar .cora-sidebar-logo,
        html.cora-admin.cora-fernly .cora-sidebar .cora-side-link.is-active,
        html.cora-admin.cora-fernly .cora-sidebar .cora-sidebar-avatar {
            color: #F2F8F4 !important;
        }
        /* the rail's destructive control was accent-on-rail (1.9:1) */
        html.cora-admin.cora-fernly .cora-sidebar .cora-sidebar-logout {
            color: rgba(255, 255, 255, 0.86);
        }
        html.cora-admin.cora-fernly .cora-sidebar .cora-sidebar-logout:hover {
            color: #F2C48F;
            background-color: rgba(255, 255, 255, 0.14);
        }
        /* tone the remaining legacy tints into the Fernly ramp */
        html.cora-admin.cora-fernly .bg-amber-100.text-amber-700 {
            background-color: rgba(29, 115, 71, 0.12) !important;
            color: #165736 !important;
        }
        html.cora-admin.cora-fernly .bg-emerald-100 { background-color: rgba(29, 115, 71, 0.14) !important; }
        html.cora-admin.cora-fernly .bg-emerald-50  { background-color: rgba(29, 115, 71, 0.08) !important; }
        html.cora-admin.cora-fernly .text-emerald-700,
        html.cora-admin.cora-fernly .text-emerald-600 { color: #165736 !important; }
        html.cora-admin.cora-fernly .bg-amber-400 { background-color: #7DAA8D !important; }
        html.cora-admin.cora-fernly .bg-orange-500 { background-color: #B06D0A !important; }

        /* ---------- translucent legacy tints (the last warm peach) ----------
           Rows and banners still ask for Tailwind's red/amber at 40–60% —
           Tailwind resolves those itself, so they bypassed the token remap and
           kept the old peach cast. Point them back at the Fernly status ramp. */
        html.cora-admin.cora-fernly .bg-red-50,
        html.cora-admin.cora-fernly .bg-red-50\/30,
        html.cora-admin.cora-fernly .bg-red-50\/40,
        html.cora-admin.cora-fernly .bg-red-50\/50,
        html.cora-admin.cora-fernly .bg-red-50\/60 { background-color: rgba(194, 59, 59, 0.07) !important; }
        html.cora-admin.cora-fernly .bg-orange-50\/40,
        html.cora-admin.cora-fernly .bg-orange-50\/50,
        html.cora-admin.cora-fernly .bg-orange-50\/60 { background-color: rgba(176, 109, 10, 0.08) !important; }
        html.cora-admin.cora-fernly .bg-amber-50,
        html.cora-admin.cora-fernly .bg-amber-50\/50,
        html.cora-admin.cora-fernly .bg-amber-50\/60 { background-color: var(--fy-amber-bg) !important; }
        html.cora-admin.cora-fernly .border-orange-200\/60,
        html.cora-admin.cora-fernly .border-orange-200\/50 { border-color: var(--fy-border) !important; }

        /* ---------- account slide-over ----------
           Details open beside the list instead of navigating away. The panel is
           a flat card like the rest of the app, sliding in from the right. */
        html.cora-drawer-open,
        html.cora-drawer-open body { overflow: hidden; }

        html.cora-admin.cora-fernly .cora-drawer { position: fixed; inset: 0; z-index: 95; }
        html.cora-admin.cora-fernly .cora-drawer[hidden] { display: none; }

        html.cora-admin.cora-fernly .cora-drawer-scrim {
            position: absolute;
            inset: 0;
            background: rgba(13, 53, 33, 0.34);
            opacity: 0;
            transition: opacity 0.22s ease;
        }
        html.cora-admin.cora-fernly .cora-drawer.is-open .cora-drawer-scrim { opacity: 1; }

        html.cora-admin.cora-fernly .cora-drawer-panel {
            position: absolute;
            top: 0;
            right: 0;
            height: 100%;
            width: min(430px, 100%);
            display: flex;
            flex-direction: column;
            background: var(--fy-card);
            border-left: 1px solid var(--fy-border);
            box-shadow: -28px 0 64px -34px rgba(19, 26, 21, 0.45);
            transform: translateX(100%);
            transition: transform 0.24s cubic-bezier(0.32, 0.72, 0, 1);
            outline: none;
        }
        html.cora-admin.cora-fernly .cora-drawer.is-open .cora-drawer-panel { transform: translateX(0); }

        html.cora-admin.cora-fernly .cora-drawer-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            padding: 20px;
            border-bottom: 1px solid var(--fy-border);
        }
        html.cora-admin.cora-fernly .cora-drawer-eyebrow {
            margin: 0 0 4px;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--fy-ink-muted);
        }
        html.cora-admin.cora-fernly .cora-drawer-title {
            margin: 0;
            font-size: 18px;
            font-weight: 800;
            letter-spacing: -0.02em;
            color: var(--fy-ink);
        }
        html.cora-admin.cora-fernly .cora-drawer-sub {
            margin: 3px 0 0;
            font-size: 11px;
            font-weight: 600;
            color: var(--fy-ink-muted);
        }
        html.cora-admin.cora-fernly .cora-drawer-close {
            flex: none;
            display: grid;
            place-items: center;
            width: 32px;
            height: 32px;
            border: 1px solid var(--fy-border);
            border-radius: 999px;
            background: var(--color-muted-fill);
            color: var(--fy-ink-muted);
            cursor: pointer;
        }
        html.cora-admin.cora-fernly .cora-drawer-close:hover { background: var(--fy-card); color: var(--fy-ink); }
        html.cora-admin.cora-fernly .cora-drawer-close svg { width: 14px; height: 14px; }

        html.cora-admin.cora-fernly .cora-drawer-body {
            flex: 1;
            overflow-y: auto;
            padding: 18px 20px;
            display: grid;
            gap: 16px;
            align-content: start;
        }

        html.cora-admin.cora-fernly .cora-drawer-stats {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }
        html.cora-admin.cora-fernly .cora-drawer-stat {
            padding: 12px;
            border-radius: 14px;
            background: var(--color-muted-fill);
            border: 1px solid var(--fy-border);
        }
        html.cora-admin.cora-fernly .cora-drawer-stat-label {
            display: block;
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 0.07em;
            text-transform: uppercase;
            color: var(--fy-ink-muted);
        }
        html.cora-admin.cora-fernly .cora-drawer-stat-value {
            margin-top: 3px;
            font-size: 15px;
            font-weight: 800;
            color: var(--fy-ink);
        }
        html.cora-admin.cora-fernly .cora-drawer-stat-hint {
            display: block;
            margin-top: 2px;
            font-size: 10px;
            font-weight: 600;
            color: var(--fy-ink-muted);
        }

        html.cora-admin.cora-fernly .cora-drawer-section-title {
            margin: 0 0 6px;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--fy-ink-muted);
        }
        html.cora-admin.cora-fernly .cora-drawer-list { margin: 0; padding: 0; list-style: none; }
        html.cora-admin.cora-fernly .cora-drawer-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 9px 0;
            border-bottom: 1px solid var(--fy-border);
        }
        html.cora-admin.cora-fernly .cora-drawer-row:last-child { border-bottom: 0; }
        html.cora-admin.cora-fernly .cora-drawer-row-main { display: grid; gap: 1px; min-width: 0; }
        html.cora-admin.cora-fernly .cora-drawer-row-title {
            font-size: 12px;
            font-weight: 700;
            color: var(--fy-ink);
        }
        html.cora-admin.cora-fernly .cora-drawer-row-sub {
            font-size: 10px;
            font-weight: 600;
            color: var(--fy-ink-muted);
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        html.cora-admin.cora-fernly .cora-drawer-tag {
            flex: none;
            display: inline-flex;
            align-items: center;
            padding: 2px 9px;
            border-radius: 999px;
            font-size: 9px;
            font-weight: 700;
            text-transform: capitalize;
        }
        html.cora-admin.cora-fernly .cora-drawer-stat .cora-drawer-tag { margin-top: 7px; }

        html.cora-admin.cora-fernly .cora-drawer-empty {
            margin: 0;
            font-size: 11px;
            font-weight: 600;
            color: var(--fy-ink-muted);
        }

        html.cora-admin.cora-fernly .cora-drawer-foot {
            display: flex;
            justify-content: flex-end;
            gap: 8px;
            padding: 14px 20px;
            border-top: 1px solid var(--fy-border);
            background: var(--fy-card);
        }
        html.cora-admin.cora-fernly .cora-drawer-link,
        html.cora-admin.cora-fernly .cora-drawer-primary {
            display: inline-flex;
            align-items: center;
            padding: 9px 16px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
            text-decoration: none;
        }
        html.cora-admin.cora-fernly .cora-drawer-link {
            color: var(--fy-ink);
            background: var(--color-muted-fill);
            border: 1px solid var(--fy-border);
        }
        html.cora-admin.cora-fernly .cora-drawer-link:hover { background: #FFFFFF; }
        html.cora-admin.cora-fernly .cora-drawer-primary {
            color: #F2F8F4;
            background: linear-gradient(180deg, var(--fy-700), var(--fy-950));
        }
        @media (max-width: 520px) {
            html.cora-admin.cora-fernly .cora-drawer-panel { width: 100%; }
        }

        /* ---------- the rail must stay dark ----------
           It also carries .glass-card, and the flat card rule above would paint
           it white — turning the white nav labels invisible. Re-state the rail
           surface after that rule so it wins on order. */
        html.cora-admin.cora-fernly .cora-sidebar {
            background: var(--fy-950);
            border-color: var(--fy-950);
            box-shadow: 0 18px 40px rgba(13, 53, 33, 0.26);
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            color: #F1F8F3;
        }
        html.cora-admin.cora-fernly .cora-sidebar .cora-sidebar-name,
        html.cora-admin.cora-fernly .cora-sidebar .cora-sidebar-username { color: #F1F8F3; }
        html.cora-admin.cora-fernly .cora-sidebar .cora-sidebar-meta,
        html.cora-admin.cora-fernly .cora-sidebar .cora-sidebar-userrole { color: rgba(241, 248, 243, 0.76); }
        html.cora-admin.cora-fernly .cora-sidebar .cora-side-group { color: rgba(241, 248, 243, 0.64); }
        html.cora-admin.cora-fernly .cora-sidebar .cora-side-link { color: rgba(241, 248, 243, 0.88); }
        html.cora-admin.cora-fernly .cora-sidebar .cora-side-link .cora-side-icon {
            width: 16px;
            height: 16px;
            flex: none;
            opacity: 0.72;
        }
        html.cora-admin.cora-fernly .cora-sidebar .cora-side-link:hover {
            background-color: rgba(241, 248, 243, 0.10);
            color: #F1F8F3;
        }
CSS;
}

/** Kept for callers written against the dashboard-only name. */
function coraFernlyDashboardCss(): string
{
    return coraFernlyAppCss();
}

function renderCoraTheme(string $extraCss = ''): void
{
    if (coraGlassyTheme()) {
        renderGlassyAdminTheme($extraCss);
        return;
    }

    ?>
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background-color: var(--color-bg);
            color: var(--color-text);
        }
        .orange-gradient {
            background: linear-gradient(135deg, var(--color-primary) 0%, var(--color-primary) 50%, var(--color-primary) 100%);
        }
        .orange-dominant-gradient {
            background: linear-gradient(135deg, var(--color-primary) 0%, var(--color-primary) 70%, var(--color-secondary) 100%);
        }
        .glass-card {
            background: rgba(253, 253, 252, 0.78);
            backdrop-filter: blur(28px);
            -webkit-backdrop-filter: blur(28px);
            border: 1px solid var(--color-border);
            box-shadow: 0 20px 50px var(--color-shadow-strong);
        }
        .glass-pill {
            background: rgba(253, 253, 252, 0.85);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border: 1px solid var(--color-border);
            box-shadow: inset 2px 2px 4px 0 rgba(255, 255, 255, 1);
        }
        .stripe-bg {
            background: repeating-linear-gradient(
                -45deg,
                var(--color-primary),
                var(--color-primary) 6px,
                var(--color-secondary) 6px,
                var(--color-secondary) 12px
            );
        }
        .card-shadow {
            box-shadow: 0 25px 60px rgba(0, 0, 0, 0.12), 0 10px 25px rgba(0, 0, 0, 0.08);
        }
        @keyframes float1 {
            0%, 100% { transform: translate(0, 0) scale(1) rotate(0deg); }
            50% { transform: translate(25px, -30px) scale(1.06) rotate(12deg); }
        }
        @keyframes float2 {
            0%, 100% { transform: translate(0, 0) scale(1) rotate(0deg); }
            50% { transform: translate(-30px, 25px) scale(0.94) rotate(-12deg); }
        }
        .animate-float-1 { animation: float1 8s ease-in-out infinite; }
        .animate-float-2 { animation: float2 11s ease-in-out infinite; }
        <?= coraSidebarCss() ?>
        <?= $extraCss ?>
        /* Public pages (sign-in etc.) share the same teal token palette,
           without the fixed backdrop these pages draw themselves. */
        <?= coraCanopyTokensCss() . coraCanopyPaletteCss('html') ?>
    </style>
    <?php
    renderCoraClientScripts();
}

/**
 * Glassy skin used by every signed-in account. Scoped to html.cora-admin so it
 * can never leak into the public login/setup screens, and emitted after the
 * Tailwind CDN tag.
 */
function renderGlassyAdminTheme(string $extraCss = ''): void
{
    ?>
    <style>
        @font-face {
            font-family: 'Manrope CA';
            src: url('assets/glassy/assets/manrope-latin-wght-normal.woff2') format('woff2');
            font-weight: 200 800;
            font-style: normal;
            font-display: swap;
        }

        html.cora-admin { background: var(--color-bg); }
        html.cora-admin body {
            font-family: 'Manrope CA', 'Manrope', 'Inter', system-ui, -apple-system, sans-serif;
            background: transparent;
            color: var(--color-text);
            -webkit-font-smoothing: antialiased;
            font-variant-numeric: tabular-nums;
        }

        /* Warm studio scene behind every admin page (works even on pages that
           never call renderCoraBackground()). */
        html.cora-admin body::before {
            content: '';
            position: fixed;
            inset: 0;
            z-index: -1;
            pointer-events: none;
            background: var(--color-bg) url('assets/glassy/scene.jpg') center 58% / cover no-repeat;
            filter: sepia(0.2) saturate(0.8) brightness(0.9);
        }
        html.cora-admin body::after {
            content: '';
            position: fixed;
            inset: 0;
            z-index: -1;
            pointer-events: none;
            background:
                linear-gradient(116deg, rgba(13, 53, 33, 0.06), transparent 44%, rgba(29, 115, 71, 0.10) 76%, transparent 100%),
                linear-gradient(0deg, rgba(13, 53, 33, 0.10), transparent 60%);
        }

        html.cora-admin h1,
        html.cora-admin h2,
        html.cora-admin h3 { letter-spacing: -0.02em; }

        /* ---- surfaces (matches the React panel glass) ---- */
        html.cora-admin .glass-card {
            background: var(--color-glass);
            border: 1px solid var(--color-glass-border);
            box-shadow: inset 0 1px 0 var(--color-glass-highlight), 0 18px 44px var(--color-shadow-strong);
            backdrop-filter: blur(26px) saturate(1.06);
            -webkit-backdrop-filter: blur(26px) saturate(1.06);
            color: var(--color-text);
        }
        html.cora-admin .glass-card.rounded-3xl { border-radius: 28px; }
        html.cora-admin .glass-pill {
            background: rgba(255, 250, 245, 0.44);
            border: 1px solid rgba(255, 255, 255, 0.55);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.14), 0 8px 20px rgba(19, 26, 21, 0.08);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            color: var(--color-text);
        }
        html.cora-admin .orange-gradient {
            background: linear-gradient(135deg, var(--color-link) 0%, var(--color-secondary) 60%, var(--color-secondary) 100%);
            color: var(--color-surface);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.2), 0 10px 24px rgba(29, 115, 71, 0.24);
        }
        html.cora-admin .orange-dominant-gradient {
            background: linear-gradient(110deg, var(--color-link) 0%, var(--color-link) 60%, var(--color-secondary) 100%);
            color: var(--color-surface);
        }
        html.cora-admin .stripe-bg {
            background: repeating-linear-gradient(-45deg, var(--color-link), var(--color-link) 6px, var(--color-secondary), var(--color-secondary) 12px);
        }
        html.cora-admin .card-shadow {
            box-shadow: 0 22px 52px rgba(19, 26, 21, 0.20);
        }

        /* ---- ink + warm text (replaces the cool slate ramp) ---- */
        html.cora-admin .text-slate-950,
        html.cora-admin .text-slate-900 { color: var(--color-text) !important; }
        html.cora-admin .text-slate-800 { color: var(--color-text) !important; }
        html.cora-admin .text-slate-700 { color: var(--color-text) !important; }
        html.cora-admin .text-slate-600 { color: var(--color-text-muted) !important; }
        html.cora-admin .text-slate-500 { color: var(--color-text-muted) !important; }
        html.cora-admin .text-slate-400 { color: var(--color-text-muted) !important; }
        html.cora-admin .text-orange-600,
        html.cora-admin .text-orange-700 { color: var(--color-link) !important; }
        html.cora-admin .text-orange-500 { color: var(--color-secondary) !important; }
        html.cora-admin .text-sky-600,
        html.cora-admin .text-sky-700 { color: var(--color-secondary) !important; }
        html.cora-admin .text-sky-500 { color: var(--color-secondary) !important; }

        /* ---- neutral fills become warm cream instead of white ---- */
        html.cora-admin .bg-white,
        html.cora-admin .bg-white\/90,
        html.cora-admin .bg-white\/85,
        html.cora-admin .bg-white\/80,
        html.cora-admin .bg-white\/70,
        html.cora-admin .bg-white\/60,
        html.cora-admin .bg-white\/50,
        html.cora-admin .bg-white\/40,
        html.cora-admin .bg-slate-50,
        html.cora-admin .bg-slate-100 { background-color: var(--color-muted-fill) !important; }
        html.cora-admin .bg-white\/95,
        html.cora-admin .bg-slate-50\/80,
        html.cora-admin .bg-slate-100\/80 { background-color: var(--color-muted-fill-strong) !important; }
        html.cora-admin .bg-orange-50,
        html.cora-admin .bg-orange-100 { background-color: var(--color-warning-tint) !important; }
        html.cora-admin .bg-sky-50,
        html.cora-admin .bg-sky-100 { background-color: var(--color-tint) !important; }
        html.cora-admin .hover\:bg-white:hover,
        html.cora-admin .hover\:bg-white\/80:hover,
        html.cora-admin .hover\:bg-slate-50:hover,
        html.cora-admin .hover\:bg-orange-50:hover { background-color: rgba(255, 255, 255, 0.6) !important; }

        /* ---- warm hairlines ---- */
        html.cora-admin .border-orange-100,
        html.cora-admin .border-orange-200,
        html.cora-admin .border-slate-100,
        html.cora-admin .border-slate-200,
        html.cora-admin .border-gray-100,
        html.cora-admin .border-gray-200,
        html.cora-admin .border-white\/20,
        html.cora-admin .border-white\/30 { border-color: rgba(255, 255, 255, 0.44) !important; }
        html.cora-admin .divide-slate-100 > :not([hidden]) ~ :not([hidden]),
        html.cora-admin .divide-slate-200 > :not([hidden]) ~ :not([hidden]) { border-color: rgba(255, 255, 255, 0.36) !important; }

        /* ---- form fields ---- */
        html.cora-admin input,
        html.cora-admin select,
        html.cora-admin textarea {
            color: var(--color-text);
            border-color: rgba(255, 255, 255, 0.5);
        }
        html.cora-admin input::placeholder,
        html.cora-admin textarea::placeholder { color: var(--color-text-muted); }
        html.cora-admin select option { background: var(--color-surface); color: var(--color-text); }
        html.cora-admin input[type="date"]::-webkit-calendar-picker-indicator { opacity: 0.55; }

        /* ---- tables ---- */
        html.cora-admin thead tr { background-color: rgba(255, 255, 255, 0.26); }
        html.cora-admin th { color: var(--color-text-muted); }
        html.cora-admin tbody tr { border-color: rgba(255, 255, 255, 0.34); }
        html.cora-admin tbody tr:hover { background-color: rgba(255, 255, 255, 0.2); }
        html.cora-admin table { border-color: rgba(255, 255, 255, 0.34); }

        /* ---- overlays / modals ---- */
        html.cora-admin .bg-black\/40,
        html.cora-admin .bg-black\/50,
        html.cora-admin .bg-slate-900\/50 { background-color: rgba(13, 53, 33, 0.58) !important; }

        /* ---- nav bar ---- */
        html.cora-admin .cora-topbar {
            background: var(--color-glass-strong);
            border: 1px solid var(--color-glass-border);
            border-radius: 26px;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.14), 0 18px 44px rgba(19, 26, 21, 0.20);
            backdrop-filter: blur(28px) saturate(1.08);
            -webkit-backdrop-filter: blur(28px) saturate(1.08);
        }
        html.cora-admin .cora-topbar .font-bold.text-lg { color: var(--color-text); letter-spacing: -0.01em; }

        /* ---- scrolling ---- */
        html.cora-admin ::-webkit-scrollbar { width: 10px; height: 10px; }
        html.cora-admin ::-webkit-scrollbar-thumb { background: var(--color-border); border-radius: 99px; }
        html.cora-admin ::-webkit-scrollbar-track { background: rgba(19, 26, 21, 0.08); }

        /* Platform design: every signed-in page uses the teal surface. */
        <?= coraPlatformPaletteCss() ?>

        <?= coraSidebarCss() ?>

        <?= $extraCss ?>

        /* Fernly is the app's design language: emitted last so it wins over
           both the legacy utilities and any per-page CSS. */
        <?= coraFernlyAppCss() ?>
    </style>
    <script>
        document.documentElement.classList.add('cora-admin');
        document.documentElement.classList.add('cora-teal');
        document.documentElement.classList.add('cora-fernly');
        <?php if (coraSuperAdminSurface()): ?>document.documentElement.classList.add('cora-super');<?php endif; ?>
    </script>
    <?php
    renderCoraClientScripts();
}

/**
 * Page backdrop.
 *  - admins: the warm studio photo used by the glassy workspace
 *  - everyone else: the floating orange/sky rings
 */
function renderCoraBackground(): void
{
    if (coraGlassyTheme()) {
        // The scene is painted by body::before / body::after in the theme CSS.
        return;
    }
    ?>
    <div class="fixed inset-0 z-[-2] h-screen w-screen bg-gradient-to-br from-orange-50/70 via-white to-sky-50/30 pointer-events-none overflow-hidden">
        <div class="absolute -top-20 -left-20 w-96 h-96 rounded-full border-[35px] border-orange-500/15 pointer-events-none animate-float-1"></div>
        <div class="absolute top-1/3 -right-24 w-[450px] h-[450px] rounded-full border-[40px] border-orange-400/12 pointer-events-none animate-float-2"></div>
        <div class="absolute -bottom-32 left-1/4 w-80 h-80 rounded-full border-[30px] border-sky-400/10 pointer-events-none animate-float-1"></div>
    </div>
    <?php
}
