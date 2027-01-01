<?php
declare(strict_types=1);

http_response_code(403);

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

require_once __DIR__ . '/../config.php';

$pageTitle = 'Registration Restricted | HPMRMS';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#0f172a">

    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>

    <style>
        :root {
            color-scheme: light;
            --bg: #f1f5f9;
            --surface: #ffffff;
            --text: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --soft: #eff6ff;
            --shadow: 0 25px 70px rgba(15, 23, 42, .10);
        }

        body.dark {
            color-scheme: dark;
            --bg: #080f1e;
            --surface: #111c30;
            --text: #f1f5f9;
            --muted: #a1aec1;
            --border: #26354b;
            --primary: #3b82f6;
            --primary-hover: #60a5fa;
            --soft: #172b49;
            --shadow: 0 25px 70px rgba(0, 0, 0, .30);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            min-height: 100vh;
            padding: 28px 18px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            font-family: Inter, "Segoe UI", Arial, sans-serif;
            background: radial-gradient(ellipse at 10% 10%, rgba(37, 99, 235, .12), transparent 35%),
                radial-gradient(ellipse at 90% 90%, rgba(20, 184, 166, .10), transparent 35%),
                var(--bg);
            color: var(--text);
            transition: background .25s, color .25s;
        }

        .page {
            width: 100%;
            max-width: 920px;
            animation: appear .55s ease both;
        }

        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 22px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .brand-icon {
            width: 46px;
            height: 46px;
            display: grid;
            place-items: center;
            color: white;
            border-radius: 14px;
            background: linear-gradient(135deg, #2563eb, #0f766e);
            box-shadow: 0 8px 20px rgba(37, 99, 235, .22);
        }

        .brand-name {
            font-size: 15px;
            font-weight: 800;
            letter-spacing: -.3px;
        }

        .brand-subtitle {
            margin-top: 3px;
            font-size: 11px;
            color: var(--muted);
        }

        .theme-toggle {
            width: 42px;
            height: 42px;
            display: grid;
            place-items: center;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--surface);
            color: var(--text);
            cursor: pointer;
            transition: .2s ease;
        }

        .theme-toggle:hover {
            transform: translateY(-2px);
            border-color: var(--primary);
        }

        .theme-toggle:active {
            transform: translateY(0) scale(0.96);
        }

        .card {
            overflow: hidden;
            border: 1px solid var(--border);
            border-radius: 24px;
            background: var(--surface);
            box-shadow: var(--shadow);
            transition: transform .25s cubic-bezier(.22, 1, .36, 1),
                box-shadow .25s cubic-bezier(.22, 1, .36, 1),
                border-color .25s ease;
        }

        .card:hover,
        .card:focus-within {
            transform: translate3d(0, -4px, 0);
            box-shadow: 0 30px 80px rgba(15, 23, 42, .14);
        }

        .card-content {
            display: grid;
            grid-template-columns: .85fr 1.15fr;
            min-height: 440px;
        }

        .visual-panel {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 45px 30px;
            text-align: center;
            color: white;
            background: radial-gradient(circle at 50% 30%, rgba(255, 255, 255, .16), transparent 40%),
                linear-gradient(145deg, #0f2748, #123c61 60%, #0f766e);
        }

        .shield {
            width: 142px;
            height: 142px;
            display: grid;
            place-items: center;
            margin-bottom: 27px;
            border: 1px solid rgba(255, 255, 255, .24);
            border-radius: 38px;
            background: rgba(255, 255, 255, .10);
            box-shadow: 0 20px 50px rgba(0, 0, 0, .15);
            backdrop-filter: blur(10px);
            transition: transform .25s ease;
        }

        .card:hover .shield {
            transform: scale(1.04);
        }

        .visual-panel h2 {
            font-size: 20px;
            font-weight: 750;
            margin-bottom: 10px;
        }

        .visual-panel p {
            max-width: 250px;
            color: rgba(255, 255, 255, .76);
            font-size: 13px;
            line-height: 1.8;
        }

        .content-panel {
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: 52px 48px;
        }

        .status {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            width: fit-content;
            padding: 8px 12px;
            margin-bottom: 22px;
            border: 1px solid #fecaca;
            border-radius: 50px;
            background: #fef2f2;
            color: #b91c1c;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .7px;
        }

        .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #dc2626;
        }

        h1 {
            margin-bottom: 15px;
            font-size: clamp(27px, 4vw, 35px);
            line-height: 1.2;
            letter-spacing: -1.2px;
        }

        .description {
            margin-bottom: 25px;
            color: var(--muted);
            font-size: 14px;
            line-height: 1.9;
        }

        .notice {
            display: flex;
            gap: 13px;
            padding: 17px;
            margin-bottom: 28px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: var(--soft);
        }

        .notice-icon {
            flex-shrink: 0;
            color: var(--primary);
        }

        .notice h3 {
            margin-bottom: 5px;
            font-size: 13px;
            font-weight: 800;
        }

        .notice p {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.7;
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 11px;
        }

        .btn {
            min-height: 46px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 0 19px;
            border: 1px solid transparent;
            border-radius: 11px;
            font-size: 13px;
            font-weight: 750;
            text-decoration: none;
            transition: .2s ease;
        }

        .btn:active {
            transform: scale(0.98);
        }

        .btn-primary {
            color: white;
            background: var(--primary);
            box-shadow: 0 6px 15px rgba(37, 99, 235, .18);
        }

        .btn-primary:hover {
            background: var(--primary-hover);
            transform: translateY(-2px);
        }

        .btn-secondary {
            color: var(--text);
            border-color: var(--border);
            background: var(--surface);
        }

        .btn-secondary:hover {
            background: var(--soft);
            transform: translateY(-1px);
        }

        .btn:focus-visible,
        .theme-toggle:focus-visible {
            outline: 3px solid #60a5fa;
            outline-offset: 3px;
        }

        footer {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-top: 20px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.7;
        }

        @keyframes appear {
            from {
                opacity: 0;
                transform: translateY(15px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (max-width: 700px) {
            body {
                padding: 20px 14px;
            }

            .card-content {
                grid-template-columns: 1fr;
            }

            .visual-panel {
                padding: 30px 20px;
            }

            .shield {
                width: 95px;
                height: 95px;
                margin-bottom: 17px;
                border-radius: 27px;
            }

            .shield svg {
                width: 48px;
                height: 48px;
            }

            .visual-panel h2 {
                font-size: 17px;
            }

            .content-panel {
                padding: 32px 25px;
            }

            footer {
                flex-direction: column;
                text-align: center;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation-duration: .01ms !important;
                transition-duration: .01ms !important;
                scroll-behavior: auto !important;
            }

            .card:hover,
            .card:focus-within,
            .card:hover .shield,
            .btn:hover,
            .btn:active,
            .theme-toggle:hover,
            .theme-toggle:active {
                transform: none !important;
            }
        }
    </style>
</head>

<body>

    <div class="page">

        <header class="topbar">
            <div class="brand">
                <div class="brand-icon" aria-hidden="true">
                    <svg width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M12 3v18M3 12h18" />
                        <rect x="3" y="3" width="18" height="18" rx="5" />
                    </svg>
                </div>

                <div>
                    <div class="brand-name">HPMRMS</div>
                    <div class="brand-subtitle">Hospital Management System</div>
                </div>
            </div>

            <button class="theme-toggle" type="button" id="themeToggle" aria-label="Switch to dark mode"
                aria-pressed="false" title="Toggle theme">
                <svg id="themeIcon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                    stroke-width="2" aria-hidden="true">
                    <path
                        d="M20.985 12.486a9 9 0 1 1-9.473-9.472c.405-.022.617.46.402.803a6.5 6.5 0 0 0 8.268 8.268c.344-.215.825-.003.803.401z" />
                </svg>
            </button>
        </header>

        <main class="card">
            <div class="card-content">

                <section class="visual-panel">
                    <div class="shield">
                        <svg width="75" height="75" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="1.35"
                            stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z" />
                            <rect x="9" y="10" width="6" height="7" rx="1" />
                            <path d="M10 10V8a2 2 0 0 1 4 0v2" />
                        </svg>
                    </div>

                    <h2>Secure Access Control</h2>
                    <p>
                        Protecting hospital information through
                        authorized user access and controlled registration.
                    </p>
                </section>

                <section class="content-panel">

                    <div class="status">
                        <span class="status-dot" aria-hidden="true"></span>
                        ACCESS RESTRICTED &middot; 403
                    </div>

                    <h1>Registration<br>is Disabled</h1>

                    <p class="description">
                        Public account registration is not available.
                        For security and accountability, all user accounts
                        must be created by an authorized system administrator.
                    </p>

                    <div class="notice">
                        <div class="notice-icon">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="2" aria-hidden="true">
                                <circle cx="12" cy="12" r="10" />
                                <path d="M12 16v-4m0-4h.01" />
                            </svg>
                        </div>

                        <div>
                            <h3>Need an account?</h3>
                            <p>
                                Contact your hospital system administrator
                                to request an authorized account.
                            </p>
                        </div>
                    </div>

                    <div class="actions">
                        <a href="login.php" class="btn btn-primary">
                            Go to Login
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="2" aria-hidden="true">
                                <path d="M5 12h14m-7-7 7 7-7 7" />
                            </svg>
                        </a>

                        <a href="../index.php" class="btn btn-secondary">
                            Back to Home
                        </a>
                    </div>

                </section>
            </div>
        </main>

        <footer>
            <span>&copy; <?= date('Y') ?> HPMRMS. All rights reserved.</span>
            <span>Authorized Access Only &middot; Secure Hospital System</span>
        </footer>

    </div>

    <script>
        const themeToggle = document.getElementById('themeToggle');
        const themeIcon = document.getElementById('themeIcon');

        function setTheme(theme) {
            const isDark = theme === 'dark';
            document.body.classList.toggle('dark', isDark);

            if (themeToggle) {
                themeToggle.setAttribute('aria-pressed', String(isDark));
                themeToggle.setAttribute(
                    'aria-label',
                    isDark ? 'Switch to light mode' : 'Switch to dark mode'
                );
            }

            if (themeIcon) {
                themeIcon.innerHTML = isDark
                    ? '<circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/>'
                    : '<path d="M20.985 12.486a9 9 0 1 1-9.473-9.472c.405-.022.617.46.402.803a6.5 6.5 0 0 0 8.268 8.268c.344-.215.825-.003.803.401z"/>';
            }
        }

        let savedTheme = 'light';

        try {
            savedTheme = localStorage.getItem('hpmrms-theme') || 'light';
        } catch (error) {
            savedTheme = 'light';
        }

        setTheme(savedTheme);

        if (themeToggle) {
            themeToggle.addEventListener('click', function () {
                const newTheme = document.body.classList.contains('dark')
                    ? 'light'
                    : 'dark';

                setTheme(newTheme);

                try {
                    localStorage.setItem('hpmrms-theme', newTheme);
                } catch (error) {
                    // Theme still works for the current page.
                }
            });
        }
    </script>

</body>

</html>