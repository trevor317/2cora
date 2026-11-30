<?php
/**
 * Shared side navigation.
 *
 * Visibility is driven by currentRole() (read from the session, which is filled
 * from the database at login) — never by a caller-supplied argument alone.
 *
 * renderCoraHeader() is kept as the entry point so existing pages keep working;
 * it now renders a fixed left rail instead of a top bar.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/presence.php';
require_once __DIR__ . '/page_views.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/company_covers.php';
require_once __DIR__ . '/subscription.php';

function renderCoraHeader(string $activeRole = '', string $userName = '', string $activeOrgName = ''): void
{
    renderCoraSidebar($activeRole, $userName, $activeOrgName);
}

function renderCoraSidebar(string $activeRole = '', string $userName = '', string $activeOrgName = ''): void
{
    // Every screen renders this rail, so this is the one place that sees each
    // page a company opens. Append-only to the audit log; never throws.
    coraTrackPageView();

    $role     = currentRole();
    $role     = $role !== '' ? $role : $activeRole;
    $userName = $userName !== '' ? $userName : (string)($_SESSION['full_name'] ?? 'Staff Member');
    $orgName  = $activeOrgName !== '' ? $activeOrgName : (string)($_SESSION['organization_name'] ?? '');
    $currentPage = basename($_SERVER['PHP_SELF'] ?? '');

    $isAdmin  = in_array($role, ADMIN_ROLES, true);
    $isSuper  = $role === ROLE_SUPER_ADMIN;
    // Super admins only get company pages after opening a company; otherwise
    // the rail is the platform scope (portfolio + companies).
    $inCompany = !$isSuper || !empty($_SESSION['cora_company_view']);

    $roleLabel = ucwords(str_replace('_', ' ', $role));
    $orgLine   = $isSuper
        ? ($inCompany && $orgName !== '' ? $orgName : $roleLabel)
        : ($orgName !== '' ? $orgName : $roleLabel);
    $initial   = strtoupper(substr(trim($userName), 0, 1));
    $initial   = $initial !== '' ? $initial : 'C';

    $link = function (string $href, string $label, string $icon, array $pages, ?string $scopeKey = null) use ($currentPage): string {
        $active = in_array($currentPage, $pages, true);
        if ($active && $scopeKey !== null) {
            // Payments has two scopes: the active company and the whole platform.
            $active = (($_GET['scope'] ?? 'company') === $scopeKey);
        }
        $class  = 'cora-side-link' . ($active ? ' is-active orange-gradient' : '');
        return sprintf(
            '<a href="%s" class="%s">%s<span>%s</span></a>',
            htmlspecialchars($href),
            $class,
            coraIcon($icon, 'cora-icon cora-side-icon'),
            htmlspecialchars($label)
        );
    };

    if ($inCompany) {
        $groups = [
            [
                'label' => 'Workspace',
                'links' => [
                    $link('dashboard.php', 'Dashboard', 'grid', ['dashboard.php', 'index.php']),
                    $link('customers.php', 'Customers', 'team', ['customers.php', 'customer_add.php', 'customer_view.php']),
                    $link('accounts.php', 'Accounts', 'invoice', ['accounts.php', 'account_add.php', 'account_view.php']),
                    $link('ranked_accounts.php', 'Ranked Accounts', 'ranking-star', ['ranked_accounts.php']),
                    $link('payments.php', 'Payments', 'banknote', ['payments.php', 'record_payment.php', 'payment_receipt.php'], $isSuper ? 'company' : null),
                    $link('promises.php', 'Promises', 'calendar-check', ['promises.php']),
                    $link('my_tasks.php', 'My Tasks', 'list-check', ['my_tasks.php']),
                ],
            ],
        ];
    } else {
        // Platform scope: no company accounts, promises or ranked lists here.
        $groups = [
            [
                'label' => 'Platform',
                'links' => [
                    $link('dashboard.php', 'Overview', 'grid', ['dashboard.php', 'index.php']),
                    $link('payments.php?scope=all', 'Payments', 'banknote', ['payments.php'], 'all'),
                    $link('organizations.php', 'Companies', 'building', ['organizations.php']),
                    $link('activity_log.php', 'System log', 'clipboard-list', ['activity_log.php']),
                ],
            ],
        ];
    }

    if ($isAdmin && $inCompany) {
        $groups[] = [
            'label' => 'Admin',
            'links' => [
                $link('import.php', 'Import', 'file-import', ['import.php', 'import_mapping.php', 'import_preview.php', 'import_progress.php']),
                $link('team.php', 'Team', 'user-clock', ['team.php']),
                $link('tasks.php', 'Task Board', 'diagram-project', ['tasks.php']),
                $link('officers.php', 'Staff', 'user-tie', ['officers.php']),
                $link('risk_settings.php', 'Risk Settings', 'sliders', ['risk_settings.php']),
                $link('activity_log.php', 'Activity', 'clock-history', ['activity_log.php']),
            ],
        ];
    }

    if ($isSuper && $inCompany) {
        $groups[] = [
            'label' => 'Platform',
            'links' => [
                $link('dashboard.php?scope=companies', 'All companies', 'arrow-left', ['__none__']),
                $link('payments.php?scope=all', 'All payments', 'banknote', ['payments.php'], 'all'),
                $link('organizations.php', 'Companies', 'building', ['organizations.php']),
                $link('activity_log.php', 'System log', 'clipboard-list', ['activity_log.php']),
            ],
        ];
    }

    // The deck is for showing the system to people, so every signed-in role gets it.
    $groups[] = [
        'label' => 'Present',
        'links' => [
            $link('presentation.php', 'Presentation', 'presentation', ['presentation.php']),
        ],
    ];
    ?>
    <?php renderSubscriptionBanner(); ?>

    <script>document.documentElement.classList.add('cora-has-sidebar');</script>

    <button type="button" id="coraSidebarToggle" class="cora-sidebar-toggle glass-pill" aria-label="Open navigation"
            aria-controls="coraSidebar" aria-expanded="false">
        <?= coraIcon('menu', 'cora-icon') ?>
    </button>
    <div id="coraSidebarScrim" class="cora-sidebar-scrim"></div>

    <aside id="coraSidebar" class="cora-sidebar glass-card" aria-label="Main navigation">
        <?php
        // The company's own cover from the platform overview, so the rail says
        // which company you are in at a glance. Confined to the brand block —
        // it stops above the first nav group and fades into the rail.
        $brandCover = $inCompany ? coraCompanyCoverForOrg((string)($_SESSION['organization_id'] ?? '')) : null;
        ?>
        <div class="cora-sidebar-brand<?= $brandCover ? ' has-cover' : '' ?>">
            <?php if ($brandCover): ?>
                <img class="cora-sidebar-cover" src="assets/companies/<?= htmlspecialchars($brandCover['file']) ?>"
                     alt="" aria-hidden="true" decoding="async"
                     style="object-position: <?= htmlspecialchars($brandCover['rail_focus'] ?? $brandCover['focus']) ?>">
            <?php endif; ?>
            <div class="cora-sidebar-logo orange-gradient">
                <?= coraIcon('shield-check', 'cora-icon') ?>
            </div>
            <div class="min-w-0">
                <span class="cora-sidebar-name">CORA</span>
                <span class="cora-sidebar-meta" title="<?= htmlspecialchars($orgLine) ?>"><?= htmlspecialchars($orgLine) ?></span>
            </div>
        </div>

        <nav class="cora-sidebar-nav">
            <?php foreach ($groups as $group): ?>
                <span class="cora-side-group"><?= htmlspecialchars($group['label']) ?></span>
                <?php foreach ($group['links'] as $linkHtml): ?>
                    <?= $linkHtml ?>
                <?php endforeach; ?>
            <?php endforeach; ?>

            <?php if (!$inCompany): ?>
                <p style="margin:6px 14px 0;font-size:10.5px;line-height:1.55;font-weight:600;color:rgba(255,255,255,0.66);">
                    Open a company from the overview to see its accounts, ranked list, payments and promises.
                </p>
            <?php endif; ?>
        </nav>

        <?php renderPresenceBadge(); ?>

        <div class="cora-sidebar-foot">
            <a href="profile.php" class="cora-sidebar-user" title="My account">
                <span class="cora-sidebar-avatar orange-gradient"><?= htmlspecialchars($initial) ?></span>
                <span class="min-w-0">
                    <span class="cora-sidebar-username"><?= htmlspecialchars($userName) ?></span>
                    <span class="cora-sidebar-userrole"><?= htmlspecialchars($isSuper ? 'Super admin' : $roleLabel) ?></span>
                </span>
            </a>
            <a href="logout.php" class="cora-sidebar-logout" title="Sign out" aria-label="Sign out">
                <?= coraIcon('power', 'cora-icon') ?>
            </a>
        </div>
    </aside>

    <script>
    (function () {
        var root = document.documentElement;
        var btn = document.getElementById('coraSidebarToggle');
        var scrim = document.getElementById('coraSidebarScrim');
        function setOpen(open) {
            root.classList.toggle('cora-sidebar-open', open);
            if (btn) { btn.setAttribute('aria-expanded', open ? 'true' : 'false'); }
        }
        if (btn) {
            btn.addEventListener('click', function () {
                setOpen(!root.classList.contains('cora-sidebar-open'));
            });
        }
        if (scrim) {
            scrim.addEventListener('click', function () { setOpen(false); });
        }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { setOpen(false); }
        });
    })();
    </script>
    <?php
}
