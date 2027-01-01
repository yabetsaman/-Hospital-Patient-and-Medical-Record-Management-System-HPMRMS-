<?php

$user = current_user();

$rawRole = $user['role'] ?? 'staff';
$roleNorm = function_exists('normalize_role_code')
    ? normalize_role_code((string) $rawRole)
    : strtoupper(trim((string) $rawRole));

$current = basename($_SERVER['SCRIPT_NAME'] ?? '');

// Map secondary/detail views to their parent navigation item
$activeMap = [
    'treatment-history.php' => 'manage-treatments.php',
];
$effectiveCurrent = $activeMap[$current] ?? $current;

$displayName = $user['full_name']
    ?? $user['name']
    ?? $user['username']
    ?? 'User';

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

$roleDisplayMap = [
    'ADMIN' => 'Admin',
    'DOCTOR' => 'Doctor',
    'NURSE' => 'Nurse',
    'LAB' => 'Lab',
    'LAB_TECH' => 'Lab',
    'MRO' => 'MRO',
    'RECEPTIONIST' => 'Receptionist',
];
$roleLabel = $roleDisplayMap[$roleNorm]
    ?? ($roleNorm !== '' ? ucwords(str_replace('_', ' ', strtolower($roleNorm))) : 'Receptionist');

$initial = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr(trim((string) $displayName), 0, 1, 'UTF-8'), 'UTF-8')
    : strtoupper(substr(trim((string) $displayName), 0, 1));

$initial = $initial !== '' ? $initial : 'U';
$logoutToken = function_exists('csrf_token') ? (string) csrf_token() : '';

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
} elseif ($roleNorm === 'LAB' || $roleNorm === 'LAB_TECH') {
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
        --hpm-sidebar-width: 270px;
        --hpm-sidebar-bg: #081a30;
        --hpm-sidebar-deep: #061426;
        --hpm-sidebar-text: #edf4fc;
        --hpm-sidebar-muted: #8da3bb;
        --hpm-sidebar-accent: #18b9a7;
        --hpm-sidebar-border: rgba(255, 255, 255, .075);

        /* Shared UI tokens for all dashboard pages */
        --hpm-bg: #f3f6f9;
        --hpm-surface: #ffffff;
        --hpm-surface-subtle: #f8fafc;
        --hpm-text: #0f172a;
        --hpm-text-muted: #52637a;
        --hpm-border: #dce4ec;
        --hpm-primary: #0f766e;
        --hpm-primary-hover: #115e59;
        --hpm-radius-sm: 8px;
        --hpm-radius-md: 12px;
        --hpm-radius-lg: 16px;
        --hpm-shadow-sm: 0 1px 3px rgba(15, 23, 42, .05);
        --hpm-font: 'DM Sans', 'Inter', 'Noto Sans Ethiopic', system-ui, -apple-system, sans-serif;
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
        height: 100dvh;
        display: flex;
        flex-direction: column;
        overflow: hidden;
        color: var(--hpm-sidebar-text);
        background: radial-gradient(ellipse at 5% 0%, rgba(24, 185, 167, .16), transparent 38%),
            linear-gradient(180deg, #0a2039 0%, var(--hpm-sidebar-bg) 60%, var(--hpm-sidebar-deep) 100%);
        border-right: 1px solid var(--hpm-sidebar-border);
        font-family: var(--hpm-font);
        transition: transform .28s cubic-bezier(.2, .8, .2, 1);
    }

    /* Brand */
    .hpm-brand {
        min-height: 86px;
        display: flex;
        align-items: center;
        gap: 13px;
        padding: 17px 20px;
        border-bottom: 1px solid var(--hpm-sidebar-border);
    }

    .hpm-brand-mark {
        width: 46px;
        height: 46px;
        display: grid;
        place-items: center;
        flex-shrink: 0;
        color: #fff;
        background: linear-gradient(145deg, #25d8c2 0%, #0d9488 55%, #077977 100%);
        border: 1px solid rgba(255, 255, 255, .22);
        border-radius: 14px;
        box-shadow: 0 8px 24px rgba(19, 184, 166, .32);
    }

    .hpm-brand-mark svg,
    .hpm-brand-mark i {
        width: 24px;
        height: 24px;
        stroke: currentColor;
        stroke-width: 2.2;
        fill: none;
        stroke-linecap: round;
        stroke-linejoin: round;
    }

    .hpm-brand-name {
        color: #fff;
        font-size: 16px;
        font-weight: 800;
        letter-spacing: -.4px;
    }

    .hpm-brand-subtitle {
        margin-top: 4px;
        color: #8fa9c2;
        font-size: 9px;
        font-weight: 700;
        letter-spacing: 1.45px;
        text-transform: uppercase;
    }

    /* Navigation */
    .hpm-sidebar-nav {
        flex: 1;
        min-height: 0;
        overflow-y: auto;
        padding: 20px 13px 24px;
        scrollbar-width: thin;
        scrollbar-color: #29445f transparent;
    }

    .hpm-sidebar-nav::-webkit-scrollbar {
        width: 4px;
    }

    .hpm-sidebar-nav::-webkit-scrollbar-thumb {
        background: #29445f;
        border-radius: 10px;
    }

    .hpm-nav-group {
        margin-bottom: 24px;
    }

    .hpm-nav-heading {
        display: flex;
        align-items: center;
        gap: 9px;
        padding: 0 12px;
        margin: 0 0 10px;
        color: #7089a5;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: 1.55px;
        text-transform: uppercase;
    }

    .hpm-nav-heading::after {
        content: "";
        height: 1px;
        flex: 1;
        background: rgba(255, 255, 255, .07);
    }

    .hpm-nav-link {
        position: relative;
        display: flex;
        align-items: center;
        gap: 12px;
        min-height: 44px;
        padding: 10px 12px;
        margin: 3px 0;
        color: #a9bacd;
        background: transparent;
        border: 1px solid transparent;
        border-radius: 11px;
        font-size: 12.5px;
        font-weight: 600;
        text-decoration: none;
        transition: color .2s ease,
            background .2s ease,
            border-color .2s ease,
            transform .2s ease;
    }

    .hpm-nav-link i {
        width: 18px;
        height: 18px;
        flex-shrink: 0;
        color: #8fa7bf;
        stroke-width: 1.8;
        transition: color .2s ease, transform .2s ease;
    }

    .hpm-nav-link:hover {
        color: #fff;
        background: rgba(255, 255, 255, .065);
        border-color: rgba(255, 255, 255, .045);
        transform: translateX(2px);
    }

    .hpm-nav-link:hover i {
        color: #4cddcb;
    }

    .hpm-nav-link.active {
        color: #fff;
        background: linear-gradient(100deg, rgba(19, 184, 166, .23), rgba(19, 184, 166, .075));
        border-color: rgba(19, 184, 166, .22);
        box-shadow: inset 0 0 18px rgba(19, 184, 166, .035);
    }

    .hpm-nav-link.active i {
        color: #41ddca;
    }

    .hpm-nav-link.active::before {
        content: "";
        position: absolute;
        left: -14px;
        top: 9px;
        bottom: 9px;
        width: 3px;
        border-radius: 0 5px 5px 0;
        background: #27d5c0;
        box-shadow: 0 0 12px rgba(39, 213, 192, .4);
    }

    .hpm-nav-link:focus-visible,
    .hpm-logout:focus-visible,
    .hpm-menu-toggle:focus-visible,
    .hpm-mobile-close:focus-visible {
        outline: 2px solid #42dfcd;
        outline-offset: 3px;
    }

    /* Sidebar footer */
    .hpm-sidebar-bottom {
        flex-shrink: 0;
        padding: 14px;
        border-top: 1px solid var(--hpm-sidebar-border);
        background: rgba(0, 0, 0, .15);
    }

    .hpm-user-card {
        display: flex;
        align-items: center;
        gap: 11px;
        min-width: 0;
        padding: 12px 10px;
        margin-bottom: 11px;
        background: rgba(255, 255, 255, .045);
        border: 1px solid rgba(255, 255, 255, .075);
        border-radius: 12px;
    }

    .hpm-user-avatar {
        width: 40px;
        height: 40px;
        display: grid;
        place-items: center;
        flex-shrink: 0;
        color: #063d3a;
        background: linear-gradient(145deg, #a0f2e7, #50cdbd);
        border: 2px solid rgba(255, 255, 255, .15);
        border-radius: 12px;
        font-size: 15px;
        font-weight: 800;
    }

    .hpm-user-info {
        flex: 1;
        min-width: 0;
    }

    .hpm-user-name {
        overflow: hidden;
        color: #fff;
        font-size: 12.5px;
        font-weight: 700;
        text-overflow: ellipsis;
        white-space: nowrap;
        line-height: 1.25;
    }

    .hpm-user-role {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        margin-top: 5px;
        color: #cbd5e1;
        font-size: 10.5px;
        font-weight: 750;
        letter-spacing: .7px;
        text-transform: uppercase;
        line-height: 1.2;
        white-space: nowrap;
    }

    .hpm-user-role::before {
        content: "";
        width: 6px;
        height: 6px;
        flex-shrink: 0;
        background: #32d3a7;
        border-radius: 50%;
        box-shadow: 0 0 7px rgba(50, 211, 167, .45);
    }

    .hpm-logout {
        width: 100%;
        min-height: 40px;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        padding: 10px;
        color: #ffa4ac;
        background: rgba(239, 68, 68, .075);
        border: 1px solid rgba(239, 68, 68, .16);
        border-radius: 10px;
        font-family: inherit;
        font-size: 12px;
        font-weight: 700;
        cursor: pointer;
        transition: background .2s ease, color .2s ease, border-color .2s ease;
    }

    .hpm-logout:hover {
        color: #fff;
        background: #c63e4c;
        border-color: #d34a57;
    }

    .hpm-logout i {
        width: 16px;
        height: 16px;
    }

    /* Mobile controls */
    .hpm-mobile-bar,
    .hpm-mobile-overlay,
    .hpm-mobile-close {
        display: none;
    }

    @media (min-width: 769px) {
        .dashboard-content {
            margin-left: var(--hpm-sidebar-width) !important;
        }

        .hpm-sidebar-mobile-header {
            display: none;
        }
    }

    @media (max-width: 768px) {
        .hpm-sidebar {
            width: 285px;
            max-width: 86vw;
            transform: translateX(-105%);
            box-shadow: 22px 0 60px rgba(0, 0, 0, .3);
        }

        .hpm-sidebar.is-open {
            transform: translateX(0);
        }

        .hpm-mobile-bar {
            position: fixed;
            inset: 0 0 auto;
            z-index: 900;
            height: 65px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 16px;
            background: rgba(255, 255, 255, .94);
            border-bottom: 1px solid #e8edf3;
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
        }

        .hpm-mobile-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #102b46;
            font-size: 14px;
            font-weight: 800;
            letter-spacing: -.3px;
        }

        .hpm-mobile-brand-mark {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            color: #fff;
            background: linear-gradient(145deg, #20c8b4, #078d89);
            border-radius: 11px;
        }

        .hpm-mobile-brand-mark svg,
        .hpm-mobile-brand-mark i {
            width: 20px;
            height: 20px;
            stroke: currentColor;
            stroke-width: 2.2;
            fill: none;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .hpm-menu-toggle,
        .hpm-mobile-close {
            width: 40px;
            height: 40px;
            display: grid;
            place-items: center;
            color: #17334e;
            background: #f2f6fa;
            border: 1px solid #e5ebf1;
            border-radius: 11px;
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
            background: rgba(4, 17, 31, .58);
            backdrop-filter: blur(3px);
            -webkit-backdrop-filter: blur(3px);
        }

        .hpm-mobile-overlay.is-visible {
            display: block;
        }

        .hpm-sidebar-mobile-header {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            min-height: 49px;
            padding: 9px 13px 0;
        }

        .hpm-mobile-close {
            color: #d5e2ee;
            background: rgba(255, 255, 255, .08);
            border-color: rgba(255, 255, 255, .1);
        }

        .dashboard-content {
            margin-left: 0 !important;
            padding-top: 86px !important;
        }
    }

    @media print {
        .hpm-mobile-bar,
        .hpm-mobile-overlay,
        .hpm-sidebar {
            display: none !important;
        }

        .dashboard-content {
            margin-left: 0 !important;
            padding-top: 0 !important;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .hpm-sidebar,
        .hpm-nav-link,
        .hpm-nav-link i,
        .hpm-logout {
            transition: none !important;
        }
    }
</style>

<!-- Mobile navigation bar -->
<div class="hpm-mobile-bar">
    <button class="hpm-menu-toggle" type="button" id="hpmMenuOpen" aria-label="Open navigation"
        aria-controls="hpmSidebar" aria-expanded="false">
        <i data-lucide="menu"></i>
    </button>

    <div class="hpm-mobile-brand">
        <span class="hpm-mobile-brand-mark" aria-hidden="true">
            <svg viewBox="0 0 24 24">
                <path d="M19.5 12.572l-7.5 7.428l-7.5 -7.428a5 5 0 1 1 7.5 -6.566a5 5 0 1 1 7.5 6.572" />
                <path d="M3 12h4l2 -3l4 6l2 -3h6" />
            </svg>
        </span>
        <span>HPMRMS</span>
    </div>

    <span aria-hidden="true" style="width:40px"></span>
</div>

<div class="hpm-mobile-overlay" id="hpmOverlay" aria-hidden="true"></div>

<!-- Main sidebar -->
<aside class="hpm-sidebar" id="hpmSidebar" aria-label="Application sidebar">
    <div class="hpm-sidebar-mobile-header">
        <button type="button" class="hpm-mobile-close" id="hpmMenuClose" aria-label="Close navigation">
            <i data-lucide="x"></i>
        </button>
    </div>

    <!-- Brand -->
    <div class="hpm-brand">
        <div class="hpm-brand-mark" aria-hidden="true">
            <svg viewBox="0 0 24 24">
                <path d="M19.5 12.572l-7.5 7.428l-7.5 -7.428a5 5 0 1 1 7.5 -6.566a5 5 0 1 1 7.5 6.572" />
                <path d="M3 12h4l2 -3l4 6l2 -3h6" />
            </svg>
        </div>

        <div>
            <div class="hpm-brand-name">HPMRMS</div>
            <div class="hpm-brand-subtitle">Hospital Management</div>
        </div>
    </div>

    <!-- Navigation links -->
    <nav class="hpm-sidebar-nav" aria-label="Main navigation">
        <?php foreach ($groups as $group): ?>
            <section class="hpm-nav-group">
                <div class="hpm-nav-heading">
            <?= $escape($group['title']) ?>
                </div>

            <?php foreach ($group['items'] as $item): ?>
                <?php
                [$label, $href, $icon] = $item;
                $isActive = $effectiveCurrent === $href;
                ?>

                <a href="<?= $escape($href) ?>" class="hpm-nav-link<?= $isActive ? ' active' : '' ?>"
                <?= $isActive ? 'aria-current="page"' : '' ?>>
                    <i data-lucide="<?= $escape($icon) ?>"></i>
                    <span><?= $escape($label) ?></span>
                </a>
            <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    </nav>

    <!-- User account -->
    <div class="hpm-sidebar-bottom">
        <div class="hpm-user-card">
            <div class="hpm-user-avatar">
                <?= $escape($initial) ?>
            </div>

            <div class="hpm-user-info">
                <div class="hpm-user-name">
                    <?= $escape($displayName) ?>
                </div>

                <div class="hpm-user-role">
                    <?= $escape($roleLabel) ?>
                </div>
            </div>
        </div>

        <form method="POST" action="../auth/logout.php" onsubmit="return confirm('Are you sure you want to log out?');">
            <input type="hidden" name="csrf_token" value="<?= $escape($logoutToken) ?>">

            <button type="submit" class="hpm-logout">
                <i data-lucide="log-out"></i>
                <span>Sign out</span>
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

        if (!sidebar || !overlay || !openButton || !closeButton) {
            return;
        }

        function openMenu() {
            sidebar.classList.add('is-open');
            overlay.classList.add('is-visible');

            openButton.setAttribute('aria-expanded', 'true');
            overlay.setAttribute('aria-hidden', 'false');

            document.body.style.overflow = 'hidden';
            closeButton.focus();
        }

        function closeMenu(restoreFocus = false) {
            sidebar.classList.remove('is-open');
            overlay.classList.remove('is-visible');

            openButton.setAttribute('aria-expanded', 'false');
            overlay.setAttribute('aria-hidden', 'true');

            document.body.style.overflow = '';

            if (restoreFocus && window.innerWidth <= 768) {
                openButton.focus();
            }
        }

        openButton.addEventListener('click', openMenu);
        closeButton.addEventListener('click', function () { closeMenu(true); });
        overlay.addEventListener('click', function () { closeMenu(true); });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && sidebar.classList.contains('is-open')) {
                closeMenu(true);
            }
        });

        sidebar.querySelectorAll('.hpm-nav-link').forEach(function (link) {
            link.addEventListener('click', function () {
                if (window.innerWidth <= 768) {
                    closeMenu(false);
                }
            });
        });

        window.addEventListener('resize', function () {
            if (window.innerWidth > 768) {
                closeMenu(false);
            }
        });

        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
        }
    })();
</script>