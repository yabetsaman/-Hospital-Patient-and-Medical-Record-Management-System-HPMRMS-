<?php
$user = current_user();

$rawRole = $user['role'] ?? 'staff';
$roleNorm = function_exists('normalize_role_code')
    ? normalize_role_code((string) $rawRole)
    : strtoupper((string) $rawRole);

$current = basename($_SERVER['SCRIPT_NAME'] ?? '');

$displayName = $user['full_name']
    ?? $user['name']
    ?? $user['username']
    ?? 'User';

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

$roleLabel = ucfirst(strtolower(str_replace('_', ' ', $roleNorm)));
$initial = strtoupper(substr((string) $displayName, 0, 1));
$logoutToken = csrf_token();

$groups = [];

$groups[] = [
    'title' => 'Workspace',
    'items' => [
        ['Dashboard', 'index.php', 'layout-dashboard'],
    ],
];

if ($roleNorm === 'ADMIN') {
    $groups[] = [
        'title' => 'Management',
        'items' => [
            ['Patients', 'manage-patients.php', 'users'],
            ['Merge Patients', 'merge-patients.php', 'git-merge'],
            ['Doctors', 'manage-doctors.php', 'stethoscope'],
            ['Appointments', 'manage-appointments.php', 'calendar-days'],
            ['Treatments', 'manage-treatments.php', 'clipboard-list'],
            ['Prescriptions', 'manage-prescriptions.php', 'file-text'],
            ['Medications', 'manage-medications.php', 'pill'],
            ['Departments', 'manage-departments.php', 'building-2'],
            ['Rooms & Admissions', 'manage-rooms.php', 'bed-double'],
            ['Documents', 'documents.php', 'folder-open'],
            ['Imaging Orders', 'imaging-orders.php', 'scan'],
            ['Users', 'manage-users.php', 'user-cog'],
        ],
    ];

    $groups[] = [
        'title' => 'Administration',
        'items' => [
            ['Audit Logs', 'audit-logs.php', 'shield-check'],
            ['Reports', 'reports.php', 'chart-no-axes-combined'],
            ['Backup & Recovery', 'backup.php', 'database-backup'],
        ],
    ];
} elseif ($roleNorm === 'DOCTOR') {
    $groups[] = [
        'title' => 'Clinical Workspace',
        'items' => [
            ['Appointments', 'manage-appointments.php', 'calendar-days'],
            ['Treatments', 'manage-treatments.php', 'clipboard-list'],
            ['Prescriptions', 'manage-prescriptions.php', 'file-text'],
            ['Nursing Vitals', 'nursing-vitals.php', 'heart-pulse'],
            ['Lab Orders', 'lab-orders.php', 'test-tube'],
            ['Imaging Orders', 'imaging-orders.php', 'scan'],
            ['Documents', 'documents.php', 'folder-open'],
            ['Patients', 'manage-patients.php', 'users'],
        ],
    ];
} elseif ($roleNorm === 'NURSE') {
    $groups[] = [
        'title' => 'Nursing Workspace',
        'items' => [
            ['Nursing Vitals', 'nursing-vitals.php', 'heart-pulse'],
            ['Patients', 'manage-patients.php', 'users'],
            ['Appointments', 'manage-appointments.php', 'calendar-days'],
            ['Rooms & Admissions', 'manage-rooms.php', 'bed-double'],
            ['Documents', 'documents.php', 'folder-open'],
        ],
    ];
} elseif ($roleNorm === 'LAB') {
    $groups[] = [
        'title' => 'Laboratory Workspace',
        'items' => [
            ['Lab Orders', 'lab-orders.php', 'test-tube'],
            ['Imaging Orders', 'imaging-orders.php', 'scan'],
            ['Documents', 'documents.php', 'folder-open'],
            ['Patients', 'manage-patients.php', 'users'],
        ],
    ];
} elseif ($roleNorm === 'MRO') {
    $groups[] = [
        'title' => 'Medical Records',
        'items' => [
            ['Patients', 'manage-patients.php', 'users'],
            ['Merge Patients', 'merge-patients.php', 'git-merge'],
            ['Lab Orders', 'lab-orders.php', 'test-tube'],
            ['Imaging Orders', 'imaging-orders.php', 'scan'],
            ['Documents', 'documents.php', 'folder-open'],
            ['Audit Logs', 'audit-logs.php', 'shield-check'],
            ['Reports', 'reports.php', 'chart-no-axes-combined'],
        ],
    ];
} else {
    $groups[] = [
        'title' => 'Reception Workspace',
        'items' => [
            ['Appointments', 'manage-appointments.php', 'calendar-days'],
            ['Patients', 'manage-patients.php', 'users'],
            ['Rooms & Admissions', 'manage-rooms.php', 'bed-double'],
        ],
    ];
}

$groups[] = [
    'title' => 'Account',
    'items' => [
        ['Change Password', 'change-password.php', 'key-round'],
    ],
];
?>

<style>
:root {
    --hpm-sidebar-width: 256px;
    --hpm-sidebar-bg: #081b32;
    --hpm-sidebar-muted: #91a5bc;
    --hpm-sidebar-text: #e7eef7;
    --hpm-sidebar-accent: #19bba8;
}

.hpm-sidebar,
.hpm-sidebar * {
    box-sizing: border-box;
}

.hpm-sidebar {
    position: fixed;
    inset: 0 auto 0 0;
    z-index: 1000;
    width: var(--hpm-sidebar-width);
    height: 100vh;
    display: flex;
    flex-direction: column;
    color: var(--hpm-sidebar-text);
    background:
        radial-gradient(ellipse at 0% 0%, rgba(19,184,166,.12), transparent 38%),
        var(--hpm-sidebar-bg);
    border-right: 1px solid rgba(255,255,255,.07);
    font-family: 'DM Sans', sans-serif;
    transition: transform .28s ease;
}

.hpm-brand {
    min-height: 82px;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 18px 20px;
    border-bottom: 1px solid rgba(255,255,255,.08);
}

.hpm-brand-mark {
    width: 42px;
    height: 42px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
    color: white;
    background: linear-gradient(145deg,#19c6b2,#078c89);
    border-radius: 13px;
    box-shadow: 0 7px 20px rgba(19,184,166,.2);
}

.hpm-brand-mark i {
    width: 23px;
    height: 23px;
}

.hpm-brand-name {
    color: #fff;
    font-size: 15px;
    font-weight: 800;
    letter-spacing: -.4px;
}

.hpm-brand-subtitle {
    margin-top: 4px;
    color: #8da4bc;
    font-size: 9px;
    letter-spacing: 1.3px;
    text-transform: uppercase;
}

.hpm-sidebar-nav {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    padding: 17px 12px 22px;
    scrollbar-width: thin;
    scrollbar-color: #29435e transparent;
}

.hpm-sidebar-nav::-webkit-scrollbar {
    width: 4px;
}

.hpm-sidebar-nav::-webkit-scrollbar-thumb {
    background: #29435e;
    border-radius: 10px;
}

.hpm-nav-group {
    margin-bottom: 21px;
}

.hpm-nav-heading {
    padding: 0 11px;
    margin: 0 0 9px;
    color: #7189a3;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}

.hpm-nav-link {
    position: relative;
    display: flex;
    align-items: center;
    gap: 12px;
    min-height: 42px;
    padding: 10px 12px;
    margin: 3px 0;
    color: #a9b9ca;
    border: 1px solid transparent;
    border-radius: 10px;
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
    transition: background .2s ease, color .2s ease, border-color .2s ease;
}

.hpm-nav-link i {
    width: 17px;
    height: 17px;
    flex-shrink: 0;
    stroke-width: 1.8;
}

.hpm-nav-link:hover {
    color: white;
    background: rgba(255,255,255,.07);
}

.hpm-nav-link.active {
    color: #fff;
    background: linear-gradient(100deg,rgba(19,184,166,.22),rgba(19,184,166,.08));
    border-color: rgba(19,184,166,.2);
}

.hpm-nav-link.active i {
    color: #39d9c6;
}

.hpm-nav-link.active::before {
    content: "";
    position: absolute;
    left: -13px;
    top: 9px;
    bottom: 9px;
    width: 3px;
    border-radius: 0 4px 4px 0;
    background: #23cbb6;
}

.hpm-sidebar-bottom {
    padding: 13px;
    border-top: 1px solid rgba(255,255,255,.08);
    background: rgba(0,0,0,.10);
}

.hpm-user-card {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 11px 9px;
    margin-bottom: 9px;
    border: 1px solid rgba(255,255,255,.07);
    border-radius: 11px;
    background: rgba(255,255,255,.045);
}

.hpm-user-avatar {
    width: 37px;
    height: 37px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
    color: #073a3c;
    background: #73e2d4;
    border-radius: 11px;
    font-size: 14px;
    font-weight: 800;
}

.hpm-user-info {
    min-width: 0;
    flex: 1;
}

.hpm-user-name {
    overflow: hidden;
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.hpm-user-role {
    margin-top: 4px;
    color: #8fa6bd;
    font-size: 9px;
    text-transform: uppercase;
    letter-spacing: .8px;
}

.hpm-logout {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    padding: 10px;
    color: #ff9da5;
    background: rgba(239,68,68,.09);
    border: 1px solid rgba(239,68,68,.15);
    border-radius: 9px;
    font-family: inherit;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
    transition: .2s ease;
}

.hpm-logout:hover {
    color: #fff;
    background: #c83d4b;
}

.hpm-logout i {
    width: 15px;
    height: 15px;
}

.hpm-mobile-bar,
.hpm-mobile-overlay,
.hpm-mobile-close {
    display: none;
}

@media (max-width: 768px) {
    .hpm-sidebar {
        top: 0;
        bottom: 0;
        left: 0;
        width: 280px;
        max-width: 85vw;
        transform: translateX(-105%);
        box-shadow: 20px 0 55px rgba(0,0,0,.2);
    }

    .hpm-sidebar.is-open {
        transform: translateX(0);
    }

    .hpm-mobile-bar {
        position: fixed;
        z-index: 900;
        top: 0;
        left: 0;
        right: 0;
        height: 64px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 0 16px;
        background: rgba(255,255,255,.94);
        border-bottom: 1px solid #e8edf3;
        backdrop-filter: blur(14px);
    }

    .hpm-mobile-brand {
        display: flex;
        align-items: center;
        gap: 9px;
        color: #102b46;
        font-size: 13px;
        font-weight: 800;
    }

    .hpm-mobile-brand-mark {
        width: 34px;
        height: 34px;
        display: grid;
        place-items: center;
        color: white;
        background: #0b9f94;
        border-radius: 10px;
    }

    .hpm-mobile-brand-mark i {
        width: 19px;
        height: 19px;
    }

    .hpm-menu-toggle,
    .hpm-mobile-close {
        width: 39px;
        height: 39px;
        display: grid;
        place-items: center;
        color: #18334d;
        background: #f2f6fa;
        border: 1px solid #e5ebf1;
        border-radius: 10px;
        cursor: pointer;
    }

    .hpm-menu-toggle i,
    .hpm-mobile-close i {
        width: 19px;
        height: 19px;
    }

    .hpm-mobile-overlay {
        position: fixed;
        inset: 0;
        z-index: 950;
        background: rgba(4,17,31,.53);
        backdrop-filter: blur(2px);
    }

    .hpm-mobile-overlay.is-visible {
        display: block;
    }

    .hpm-mobile-close {
        margin-left: auto;
        color: #d5e2ee;
        background: rgba(255,255,255,.08);
        border-color: rgba(255,255,255,.1);
    }

    .hpm-sidebar {
        padding-top: 0;
    }

    .hpm-sidebar-mobile-header {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        padding: 11px 13px 0;
    }

    .dashboard-content {
        margin-left: 0 !important;
        padding-top: 86px !important;
    }
}

@media (min-width: 769px) {
    .dashboard-content {
        margin-left: var(--hpm-sidebar-width) !important;
    }

    .hpm-sidebar-mobile-header {
        display: none;
    }
}

@media (prefers-reduced-motion: reduce) {
    .hpm-sidebar,
    .hpm-nav-link,
    .hpm-logout {
        transition: none !important;
    }
}
</style>

<div class="hpm-mobile-bar">
    <button class="hpm-menu-toggle" type="button"
        id="hpmMenuOpen" aria-label="Open navigation" aria-expanded="false">
        <i data-lucide="menu"></i>
    </button>

    <div class="hpm-mobile-brand">
        <span class="hpm-mobile-brand-mark">
            <i data-lucide="heart-pulse"></i>
        </span>
        HPMRMS
    </div>

    <span style="width:39px"></span>
</div>

<div class="hpm-mobile-overlay" id="hpmOverlay"></div>

<aside class="hpm-sidebar" id="hpmSidebar">
    <div class="hpm-sidebar-mobile-header">
        <button type="button" class="hpm-mobile-close"
            id="hpmMenuClose" aria-label="Close navigation">
            <i data-lucide="x"></i>
        </button>
    </div>

    <div class="hpm-brand">
        <div class="hpm-brand-mark">
            <i data-lucide="heart-pulse"></i>
        </div>
        <div>
            <div class="hpm-brand-name">HPMRMS</div>
            <div class="hpm-brand-subtitle">Hospital Management</div>
        </div>
    </div>

    <nav class="hpm-sidebar-nav" aria-label="Main navigation">
        <?php foreach ($groups as $group): ?>
                <section class="hpm-nav-group">
                    <div class="hpm-nav-heading">
                        <?= $escape($group['title']) ?>
                    </div>

                    <?php foreach ($group['items'] as $item): ?>
                            <?php
                            [$label, $href, $icon] = $item;
                            $isActive = $current === $href;
                            ?>
                            <a
                                href="<?= $escape($href) ?>"
                                class="hpm-nav-link<?= $isActive ? ' active' : '' ?>"
                                <?= $isActive ? 'aria-current="page"' : '' ?>
                            >
                                <i data-lucide="<?= $escape($icon) ?>"></i>
                                <span><?= $escape($label) ?></span>
                            </a>
                    <?php endforeach; ?>
                </section>
        <?php endforeach; ?>
    </nav>

    <div class="hpm-sidebar-bottom">
        <div class="hpm-user-card">
            <div class="hpm-user-avatar"><?= $escape($initial) ?></div>
            <div class="hpm-user-info">
                <div class="hpm-user-name"><?= $escape($displayName) ?></div>
                <div class="hpm-user-role"><?= $escape($roleLabel) ?></div>
            </div>
        </div>

        <form method="POST" action="../auth/logout.php"
            onsubmit="return confirm('Are you sure you want to log out?');">
            <input type="hidden" name="csrf_token"
                value="<?= $escape($logoutToken) ?>">
            <button type="submit" class="hpm-logout">
                <i data-lucide="log-out"></i>
                Sign out
            </button>
        </form>
    </div>
</aside>

<script>
(function () {
    'use strict';

    const sidebar = document.getElementById('hpmSidebar');
    const overlay = document.getElementById('hpmOverlay');
    const openButton = document.getElementById('hpmMenuOpen');
    const closeButton = document.getElementById('hpmMenuClose');

    if (!sidebar || !overlay || !openButton || !closeButton) return;

    function openMenu() {
        sidebar.classList.add('is-open');
        overlay.classList.add('is-visible');
        openButton.setAttribute('aria-expanded', 'true');
        document.body.style.overflow = 'hidden';
        closeButton.focus();
    }

    function closeMenu() {
        sidebar.classList.remove('is-open');
        overlay.classList.remove('is-visible');
        openButton.setAttribute('aria-expanded', 'false');
        document.body.style.overflow = '';
    }

    openButton.addEventListener('click', openMenu);
    closeButton.addEventListener('click', closeMenu);
    overlay.addEventListener('click', closeMenu);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeMenu();
    });

    sidebar.querySelectorAll('.hpm-nav-link').forEach(function (link) {
        link.addEventListener('click', function () {
            if (window.innerWidth <= 768) closeMenu();
        });
    });
})();
</script>
