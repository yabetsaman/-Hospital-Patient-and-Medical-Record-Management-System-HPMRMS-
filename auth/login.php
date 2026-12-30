<?php
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

if (isset($_SESSION['user']) && $_SESSION['user'] !== null) {
    redirect('../dashboard/index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_die();

    $identifier = trim($_POST['identifier'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        flash_add('error', 'Please provide username/email and password.');
        redirect('/HPMRMS/auth/login.php?error=missing');
        exit;
    }

    $pdo = db();
    $user = find_user_by_username_or_email($identifier);

    if ($user && isset($user['is_active']) && (int) $user['is_active'] === 0) {
        audit_log($pdo, 'LOGIN_INACTIVE', 'users', (string) $user['id'], null, ['identifier' => $identifier]);
        flash_add('error', 'Account is deactivated. Contact System Administrator.');
        redirect('/HPMRMS/auth/login.php?error=inactive');
        exit;
    }

    if ($user && !empty($user['locked_until']) && strtotime((string) $user['locked_until']) > time()) {
        audit_log($pdo, 'LOGIN_LOCKED', 'users', (string) $user['id'], null, ['locked_until' => $user['locked_until']]);
        flash_add('error', 'Account temporarily locked due to failed login attempts (15 minutes).');
        redirect('/HPMRMS/auth/login.php?error=locked');
        exit;
    }

    if (!$user || !password_verify($password, (string) $user['password_hash'])) {
        if ($user) {
            $attempts = (int) ($user['failed_attempts'] ?? 0) + 1;
            $lockExpr = $attempts >= 5 ? 'DATE_ADD(NOW(), INTERVAL 15 MINUTE)' : 'NULL';
            $nextAttempts = $attempts >= 5 ? 0 : $attempts;

            $stmt = $pdo->prepare("UPDATE users SET failed_attempts = :att, locked_until = {$lockExpr} WHERE id = :id");
            $stmt->execute([
                ':att' => $nextAttempts,
                ':id' => (int) $user['id']
            ]);

            audit_log($pdo, 'LOGIN_FAILED', 'users', (string) $user['id'], null, ['attempts' => $attempts]);
        }

        flash_add('error', 'Invalid credentials.');
        redirect('/HPMRMS/auth/login.php?error=invalid');
        exit;
    }

    $resetStmt = $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = :id');
    $resetStmt->execute([':id' => (int) $user['id']]);

    session_regenerate_id(true);

    $roleCode = normalize_role_code(
        (string) ($user['role_code'] ?? $user['role'] ?? 'RECEPTIONIST')
    );

    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'email' => $user['email'],
        'role' => $user['role'],
        'role_code' => $roleCode,
        'linked_doctor_id' => $user['linked_doctor_id'] !== null
            ? (int) $user['linked_doctor_id']
            : null,
    ];

    $_SESSION['last_activity'] = time();

    audit_log($pdo, 'LOGIN', 'users', (string) $user['id'], null, ['role_code' => $roleCode]);

    unset($_SESSION['csrf_token']);

    redirect('../dashboard/index.php');
    exit;
}

include_once __DIR__ . '/../config.php';
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f766e">
    <meta name="description" content="Bule Hora University Hospital Patient and Medical Record Management System.">

    <title>HPMRMS | Bule Hora University</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <style>
        :root {
            --navy: #102c50;
            --ink: #172b43;
            --muted: #64748b;

            --primary: #0f766e;
            --primary-dark: #115e59;
            --primary-light: #ccfbf1;
            --primary-soft: #f0fdfa;
            --primary-highlight: #5eead4;

            --page-bg: #f8fafc;
            --surface: #ffffff;
        }

        /* COLOR THEMES */

        body[data-theme="green"] {
            --primary: #15803d;
            --primary-dark: #166534;
            --primary-light: #dcfce7;
            --primary-soft: #f0fdf4;
            --primary-highlight: #86efac;
        }

        body[data-theme="blue"] {
            --primary: #2563eb;
            --primary-dark: #1e40af;
            --primary-light: #dbeafe;
            --primary-soft: #eff6ff;
            --primary-highlight: #93c5fd;
        }

        body[data-theme="purple"] {
            --primary: #7c3aed;
            --primary-dark: #5b21b6;
            --primary-light: #ede9fe;
            --primary-soft: #f5f3ff;
            --primary-highlight: #c4b5fd;
        }

        body[data-theme="teal"] {
            --primary: #0f766e;
            --primary-dark: #115e59;
            --primary-light: #ccfbf1;
            --primary-soft: #f0fdfa;
            --primary-highlight: #5eead4;
        }

        body[data-theme="maroon"] {
            --primary: #9f1239;
            --primary-dark: #881337;
            --primary-light: #ffe4e6;
            --primary-soft: #fff1f2;
            --primary-highlight: #fda4af;
        }

        body[data-theme="dark"] {
            --primary: #334155;
            --primary-dark: #1e293b;
            --primary-light: #e2e8f0;
            --primary-soft: #f1f5f9;
            --primary-highlight: #cbd5e1;
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
            scroll-padding-top: 85px;
        }

        body {
            margin: 0;
            font-family: 'DM Sans', sans-serif;
            color: var(--ink);
            background: var(--page-bg);
            overflow-x: hidden;
        }

        a {
            text-decoration: none;
        }

        button,
        input {
            font: inherit;
        }

        button,
        a {
            -webkit-tap-highlight-color: transparent;
        }

        img {
            max-width: 100%;
        }

        /* NAVIGATION */

        .navbar {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            z-index: 50;
            padding: 17px 5%;
            border-bottom: 1px solid rgba(255, 255, 255, .14);
        }

        .nav-inner {
            max-width: 1450px;
            margin: auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 18px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            color: white;
            flex-shrink: 0;
        }

        .brand img {
            width: 46px;
            height: 46px;
            object-fit: contain;
            background: white;
            border-radius: 50%;
            padding: 4px;
        }

        .brand strong {
            display: block;
            font-size: 14px;
            letter-spacing: .05em;
        }

        .brand small {
            display: block;
            font-size: 9px;
            color: #cbd5e1;
            margin-top: 3px;
        }

        .nav-links {
            display: flex;
            align-items: center;
            gap: 23px;
        }

        .nav-links a {
            font-size: 11px;
            font-weight: 600;
            color: #e2e8f0;
            transition: .2s;
        }

        .nav-links a:hover {
            color: var(--primary-highlight);
        }

        .nav-login {
            padding: 10px 17px;
            border: 1px solid rgba(255, 255, 255, .45);
            border-radius: 9px;
        }

        .menu-toggle {
            display: none;
            background: rgba(255, 255, 255, .12);
            color: white;
            border: 1px solid rgba(255, 255, 255, .2);
            border-radius: 9px;
            padding: 8px 12px;
            cursor: pointer;
        }

        /* THEME PICKER */

        .theme-control {
            display: flex;
            align-items: center;
            gap: 9px;
            padding: 7px 10px;
            border: 1px solid rgba(255, 255, 255, .2);
            border-radius: 30px;
            background: rgba(255, 255, 255, .09);
            flex-shrink: 0;
        }

        .theme-control>span {
            color: white;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .08em;
        }

        .theme-options {
            display: flex;
            align-items: center;
            gap: 7px;
        }

        .theme-option {
            width: 20px;
            height: 20px;
            padding: 0;
            border: 2px solid rgba(255, 255, 255, .5);
            border-radius: 50%;
            cursor: pointer;
            transition: transform .2s;
        }

        .theme-option:hover {
            transform: scale(1.18);
        }

        .theme-option[aria-pressed="true"] {
            border: 3px solid white;
            outline: 2px solid var(--primary-highlight);
            outline-offset: 2px;
        }

        /* HERO */

        .hero {
            min-height: 780px;
            position: relative;
            display: flex;
            align-items: center;
            background:
                linear-gradient(105deg,
                    rgba(7, 25, 49, .94) 0%,
                    rgba(10, 44, 69, .83) 48%,
                    rgba(10, 60, 73, .66) 100%),
                url('/HPMRMS/assets/images/bhu-campus.png') center/cover no-repeat;
        }

        .hero::after {
            content: "";
            position: absolute;
            inset: auto 0 0;
            height: 160px;
            background: linear-gradient(transparent, var(--page-bg));
            pointer-events: none;
        }

        .hero-inner {
            position: relative;
            z-index: 2;
            width: 100%;
            max-width: 1450px;
            margin: auto;
            padding: 125px 5% 110px;
            display: grid;
            grid-template-columns: 1.1fr .75fr;
            align-items: center;
            gap: 60px;
        }

        .hero-copy {
            color: white;
            animation: slideUp .8s ease both;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 9px 15px;
            border: 1px solid rgba(255, 255, 255, .25);
            border-radius: 30px;
            background: rgba(255, 255, 255, .10);
            backdrop-filter: blur(12px);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .14em;
        }

        .live-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--primary-highlight);
            box-shadow: 0 0 0 5px rgba(94, 234, 212, .15);
        }

        .hero-title {
            margin: 26px 0 18px;
            font-size: clamp(38px, 5.1vw, 68px);
            line-height: 1.08;
            font-weight: 800;
            letter-spacing: -.045em;
        }

        .hero-title span {
            color: var(--primary-highlight);
        }

        .hero-description {
            max-width: 640px;
            color: #dbeafe;
            line-height: 1.9;
            font-size: 14px;
        }

        .hero-buttons {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 30px;
        }

        .hero-button {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            padding: 13px 21px;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 700;
            transition: .25s;
        }

        .hero-button.primary {
            color: white;
            background: var(--primary);
        }

        .hero-button.secondary {
            color: white;
            border: 1px solid rgba(255, 255, 255, .4);
            background: rgba(255, 255, 255, .08);
        }

        .hero-button:hover {
            transform: translateY(-3px);
        }

        .hero-facts {
            display: flex;
            flex-wrap: wrap;
            gap: 25px;
            margin-top: 42px;
        }

        .hero-facts div {
            border-left: 2px solid var(--primary-highlight);
            padding-left: 12px;
        }

        .hero-facts strong {
            display: block;
            font-size: 12px;
            color: white;
        }

        .hero-facts small {
            font-size: 10px;
            color: #cbd5e1;
        }

        /* LOGIN CARD */

        .login-card {
            width: 100%;
            max-width: 460px;
            justify-self: end;
            padding: 36px;
            background: rgba(255, 255, 255, .97);
            border: 1px solid rgba(255, 255, 255, .65);
            border-radius: 22px;
            box-shadow: 0 30px 90px rgba(0, 0, 0, .25);
            animation: floatIn .9s ease both;
            scroll-margin-top: 90px;
        }

        .login-logo {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 28px;
        }

        .login-logo img {
            width: 48px;
            height: 48px;
            object-fit: contain;
        }

        .login-logo strong {
            display: block;
            font-size: 13px;
        }

        .login-logo small {
            color: #64748b;
            font-size: 10px;
        }

        .login-kicker {
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .12em;
            color: var(--primary);
            margin-bottom: 12px;
        }

        .login-card h2 {
            font-size: 29px;
            line-height: 1.2;
            font-weight: 800;
            color: #102c50;
            margin: 0;
        }

        .login-intro {
            color: #64748b;
            font-size: 12px;
            line-height: 1.8;
            margin: 11px 0 25px;
        }

        .form-group {
            margin-bottom: 19px;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 9px;
            color: #334155;
        }

        .input-wrap {
            position: relative;
        }

        .input-wrap input {
            width: 100%;
            height: 50px;
            border: 1px solid #dbe3ed;
            background: #f8fafc;
            border-radius: 10px;
            padding: 0 44px 0 15px;
            font-size: 12px;
            color: #1e293b;
            transition: .2s;
        }

        .input-wrap input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 4px var(--primary-light);
            background: white;
        }

        .input-icon {
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            pointer-events: none;
        }

        .password-toggle {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            color: #64748b;
            cursor: pointer;
            padding: 7px;
        }

        .password-toggle:hover {
            color: var(--primary);
        }

        .submit-button {
            width: 100%;
            min-height: 51px;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 10px;
            border: none;
            border-radius: 10px;
            color: white;
            background: linear-gradient(110deg, var(--primary), var(--primary-dark));
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: .25s;
        }

        .submit-button:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(15, 118, 110, .23);
        }

        .secure-note {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-top: 20px;
            padding: 13px;
            border-radius: 10px;
            background: var(--primary-soft);
            color: var(--primary-dark);
            font-size: 10px;
            line-height: 1.7;
        }

        .signup-note {
            text-align: center;
            color: #64748b;
            font-size: 11px;
            margin-top: 22px;
        }

        .signup-note a {
            color: var(--primary);
            font-weight: 800;
        }

        /* GENERAL SECTIONS */

        .section {
            padding: 90px 5%;
        }

        .section-container {
            max-width: 1250px;
            margin: auto;
        }

        .section-heading {
            text-align: center;
            max-width: 750px;
            margin: 0 auto 48px;
        }

        .section-label {
            font-size: 10px;
            color: var(--primary);
            font-weight: 800;
            letter-spacing: .2em;
            text-transform: uppercase;
        }

        .section-heading h2 {
            font-size: clamp(27px, 3.5vw, 40px);
            color: #102c50;
            font-weight: 800;
            margin: 13px 0;
            letter-spacing: -.035em;
        }

        .section-heading p {
            font-size: 13px;
            color: #64748b;
            line-height: 1.9;
        }

        /* ABOUT */

        .about-section {
            background: var(--page-bg);
        }

        .about-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 55px;
            align-items: center;
        }

        .about-image {
            min-height: 410px;
            border-radius: 20px;
            overflow: hidden;
            position: relative;
            background:
                linear-gradient(0deg, rgba(7, 25, 49, .35), transparent),
                url('/HPMRMS/assets/images/bhu-campus.png') center/cover;
            box-shadow: 0 20px 45px rgba(15, 23, 42, .12);
        }

        .image-caption {
            position: absolute;
            left: 20px;
            bottom: 20px;
            right: 20px;
            background: rgba(8, 34, 55, .83);
            color: white;
            padding: 17px;
            border-radius: 12px;
            backdrop-filter: blur(10px);
            font-size: 12px;
        }

        .about-content h2 {
            font-size: 34px;
            font-weight: 800;
            line-height: 1.2;
            color: #102c50;
            margin: 12px 0 18px;
        }

        .about-content p {
            color: #64748b;
            font-size: 13px;
            line-height: 2;
            margin-bottom: 15px;
        }

        .about-points {
            display: grid;
            gap: 13px;
            margin-top: 23px;
        }

        .about-point {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            font-size: 12px;
            font-weight: 600;
            color: #334155;
        }

        .check {
            width: 23px;
            height: 23px;
            flex-shrink: 0;
            border-radius: 7px;
            background: var(--primary-light);
            color: var(--primary);
            display: grid;
            place-items: center;
        }

        /* PURPOSE / MISSION / VISION */

        .identity-section {
            background: white;
        }

        .identity-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 22px;
        }

        .identity-card {
            padding: 30px;
            border: 1px solid #e5eaf0;
            border-radius: 17px;
            background: white;
            transition: transform .3s, box-shadow .3s;
        }

        .identity-card:hover {
            transform: translateY(-7px);
            box-shadow: 0 18px 35px rgba(15, 23, 42, .08);
        }

        .identity-icon {
            width: 49px;
            height: 49px;
            border-radius: 13px;
            display: grid;
            place-items: center;
            background: var(--primary-light);
            color: var(--primary);
            font-size: 22px;
        }

        .identity-card h3 {
            color: #102c50;
            font-size: 17px;
            font-weight: 800;
            margin: 20px 0 10px;
        }

        .identity-card p {
            color: #64748b;
            font-size: 12px;
            line-height: 1.9;
        }

        /* MOVING MODULE CARDS */

        .modules-section {
            background: var(--primary-soft);
            overflow: hidden;
        }

        .module-viewport {
            width: 100%;
            overflow: hidden;
            padding: 10px 0 24px;
        }

        .module-track {
            display: flex;
            width: max-content;
            gap: 20px;
            animation: moduleScroll 38s linear infinite;
        }

        .module-viewport:hover .module-track,
        .module-viewport:focus-within .module-track {
            animation-play-state: paused;
        }

        .module-card {
            width: 270px;
            min-height: 230px;
            padding: 26px;
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 17px;
            box-shadow: 0 8px 20px rgba(15, 23, 42, .045);
            transition: transform .3s, box-shadow .3s;
        }

        .module-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 18px 35px rgba(15, 23, 42, .1);
        }

        .module-icon {
            width: 51px;
            height: 51px;
            display: grid;
            place-items: center;
            background: var(--primary-light);
            color: var(--primary);
            border-radius: 14px;
            font-size: 23px;
        }

        .module-card h3 {
            color: #102c50;
            font-size: 15px;
            font-weight: 800;
            margin: 19px 0 10px;
        }

        .module-card p {
            color: #64748b;
            font-size: 11px;
            line-height: 1.9;
        }

        .module-hint {
            color: #64748b;
            text-align: center;
            font-size: 10px;
            margin-top: 10px;
            padding: 0 15px;
        }

        @keyframes moduleScroll {
            from {
                transform: translateX(0);
            }

            to {
                transform: translateX(-50%);
            }
        }

        /* USER ROLES */

        .roles-section {
            background: white;
        }

        .roles-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
        }

        .role-card {
            border: 1px solid #e5eaf0;
            border-radius: 13px;
            padding: 22px;
            display: flex;
            gap: 14px;
            transition: .25s;
        }

        .role-card:hover {
            border-color: var(--primary-highlight);
            background: var(--primary-soft);
        }

        .role-number {
            width: 34px;
            height: 34px;
            flex-shrink: 0;
            display: grid;
            place-items: center;
            border-radius: 10px;
            background: var(--primary-light);
            color: var(--primary);
            font-weight: 800;
            font-size: 12px;
        }

        .role-card h3 {
            font-size: 13px;
            font-weight: 800;
            color: #102c50;
        }

        .role-card p {
            font-size: 10px;
            color: #64748b;
            line-height: 1.8;
            margin-top: 6px;
        }

        /* PRIVACY */

        .privacy-section {
            background: #102c50;
            color: white;
        }

        .privacy-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 50px;
            align-items: center;
        }

        .privacy-section h2 {
            font-size: clamp(27px, 3.5vw, 39px);
            font-weight: 800;
            line-height: 1.2;
            margin: 14px 0;
        }

        .privacy-section p {
            font-size: 12px;
            line-height: 2;
            color: #cbd5e1;
        }

        .privacy-list {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }

        .privacy-item {
            padding: 19px;
            border: 1px solid rgba(255, 255, 255, .16);
            background: rgba(255, 255, 255, .07);
            border-radius: 13px;
        }

        .privacy-item strong {
            display: block;
            color: var(--primary-highlight);
            font-size: 12px;
            margin-bottom: 8px;
        }

        .privacy-item span {
            font-size: 10px;
            color: #dbeafe;
            line-height: 1.8;
        }

        /* CTA */

        .cta-section {
            padding: 70px 5%;
            background: var(--primary-soft);
            text-align: center;
        }

        .cta-section h2 {
            font-size: clamp(24px, 3.5vw, 35px);
            color: #102c50;
            font-weight: 800;
        }

        .cta-section p {
            font-size: 12px;
            color: #64748b;
            margin: 13px 0 23px;
        }

        /* FOOTER */

        .footer {
            background: #091d35;
            color: #cbd5e1;
            padding: 36px 5%;
        }

        .footer-inner {
            max-width: 1250px;
            margin: auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }

        .footer-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .footer-brand img {
            width: 43px;
            height: 43px;
            object-fit: contain;
            background: white;
            border-radius: 50%;
            padding: 3px;
        }

        .footer p {
            font-size: 10px;
            line-height: 1.8;
        }

        /* SCROLL REVEAL */

        .reveal {
            opacity: 0;
            transform: translateY(30px);
            transition: opacity .7s ease, transform .7s ease;
        }

        .reveal.visible {
            opacity: 1;
            transform: translateY(0);
        }

        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(25px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes floatIn {
            from {
                opacity: 0;
                transform: translateY(30px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* BACK TO TOP */

        .top-button {
            position: fixed;
            right: 22px;
            bottom: 22px;
            width: 43px;
            height: 43px;
            display: grid;
            place-items: center;
            border: none;
            border-radius: 12px;
            color: white;
            background: var(--primary);
            box-shadow: 0 8px 22px rgba(15, 118, 110, .25);
            cursor: pointer;
            opacity: 0;
            visibility: hidden;
            transform: translateY(10px);
            transition: .25s;
            z-index: 100;
        }

        .top-button.show {
            opacity: 1;
            visibility: visible;
            transform: translateY(0);
        }

        /* KEYBOARD ACCESSIBILITY */

        a:focus-visible,
        button:focus-visible,
        input:focus-visible {
            outline: 3px solid var(--primary-highlight);
            outline-offset: 3px;
        }

        /* TABLET */

        @media (max-width: 1050px) {
            .hero-inner {
                grid-template-columns: 1fr .9fr;
                gap: 28px;
            }

            .hero-title {
                font-size: clamp(36px, 4.5vw, 55px);
            }

            .login-card {
                padding: 27px;
            }

            .nav-links {
                gap: 12px;
            }

            .about-grid {
                gap: 30px;
            }
        }

        @media (max-width: 900px) {
            .nav-inner {
                flex-wrap: wrap;
            }

            .theme-control {
                margin-left: auto;
            }

            .nav-links {
                gap: 12px;
            }

            .hero-inner {
                grid-template-columns: 1fr;
                max-width: 760px;
                gap: 38px;
            }

            .hero-copy {
                text-align: center;
                margin: auto;
            }

            .hero-description {
                margin-inline: auto;
            }

            .hero-buttons,
            .hero-facts {
                justify-content: center;
            }

            .login-card {
                justify-self: center;
                max-width: 550px;
            }

            .about-grid,
            .privacy-grid {
                grid-template-columns: 1fr;
            }

            .about-image {
                min-height: 340px;
            }

            .identity-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .roles-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        /* MOBILE NAVIGATION AND LAYOUT */

        @media (max-width: 800px) {
            .navbar {
                padding: 13px 5%;
            }

            .menu-toggle {
                display: block;
            }

            .nav-links {
                display: none;
                position: absolute;
                top: 75px;
                left: 5%;
                right: 5%;
                padding: 20px;
                flex-direction: column;
                align-items: stretch;
                gap: 15px;
                border-radius: 14px;
                background: #102c50;
                box-shadow: 0 15px 30px rgba(0, 0, 0, .2);
            }

            .nav-links.open {
                display: flex;
            }

            .nav-links a {
                padding: 8px;
            }

            .hero {
                min-height: auto;
            }

            .hero-inner {
                padding-top: 125px;
                padding-bottom: 90px;
            }
        }

        @media (max-width: 600px) {
            .navbar {
                padding: 12px 4%;
            }

            .nav-inner {
                gap: 9px;
            }

            .brand {
                gap: 7px;
            }

            .brand img {
                width: 36px;
                height: 36px;
            }

            .brand strong {
                font-size: 10px;
            }

            .brand small {
                font-size: 8px;
            }

            .theme-control {
                padding: 6px 8px;
                gap: 5px;
            }

            .theme-control>span {
                display: none;
            }

            .theme-options {
                gap: 6px;
            }

            .theme-option {
                width: 17px;
                height: 17px;
            }

            .menu-toggle {
                padding: 7px 10px;
            }

            .hero-inner {
                padding: 120px 5% 75px;
            }

            .hero-title {
                font-size: clamp(34px, 9vw, 43px);
            }

            .hero-description {
                font-size: 13px;
            }

            .hero-facts {
                gap: 15px;
            }

            .login-card {
                padding: 24px 19px;
                border-radius: 17px;
            }

            .login-card h2 {
                font-size: 26px;
            }

            .section {
                padding: 60px 5%;
            }

            .identity-grid,
            .roles-grid {
                grid-template-columns: 1fr;
            }

            .privacy-list {
                grid-template-columns: 1fr 1fr;
            }

            .about-image {
                min-height: 260px;
            }

            .about-content h2 {
                font-size: 28px;
            }

            .module-card {
                width: 245px;
            }

            .footer-inner {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        @media (max-width: 380px) {
            .brand strong {
                font-size: 9px;
            }

            .brand small {
                font-size: 7px;
            }

            .theme-options {
                gap: 4px;
            }

            .theme-option {
                width: 15px;
                height: 15px;
            }

            .hero-title {
                font-size: 33px;
            }

            .login-card {
                padding: 20px 15px;
            }

            .privacy-list {
                grid-template-columns: 1fr;
            }

            .hero-facts {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        /* REDUCED MOTION */

        @media (prefers-reduced-motion: reduce) {

            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                animation-duration: .01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: .01ms !important;
            }

            .reveal {
                opacity: 1;
                transform: none;
            }

            .module-track {
                animation: none !important;
            }
        }
    </style>
</head>

<body data-theme="teal">

    <!-- NAVIGATION -->

    <header class="navbar">
        <div class="nav-inner">

            <a href="#home" class="brand">
                <img src="/HPMRMS/assets/images/bhu-logo.jpg" alt="Bule Hora University logo">
                <span>
                    <strong>BULE HORA UNIVERSITY</strong>
                    <small>HOSPITAL MANAGEMENT SYSTEM</small>
                </span>
            </a>

            <!-- COLOR THEME CHANGER -->

            <div class="theme-control" aria-label="Choose color theme">
                <span>THEME</span>

                <div class="theme-options">
                    <button type="button" class="theme-option" style="background:#15803d" data-theme-choice="green"
                        aria-label="Green theme" title="Green" aria-pressed="false"></button>

                    <button type="button" class="theme-option" style="background:#2563eb" data-theme-choice="blue"
                        aria-label="Blue theme" title="Blue" aria-pressed="false"></button>

                    <button type="button" class="theme-option" style="background:#7c3aed" data-theme-choice="purple"
                        aria-label="Purple theme" title="Purple" aria-pressed="false"></button>

                    <button type="button" class="theme-option" style="background:#0f766e" data-theme-choice="teal"
                        aria-label="Teal theme" title="Teal" aria-pressed="true"></button>

                    <button type="button" class="theme-option" style="background:#9f1239" data-theme-choice="maroon"
                        aria-label="Maroon theme" title="Maroon" aria-pressed="false"></button>

                    <button type="button" class="theme-option" style="background:#334155" data-theme-choice="dark"
                        aria-label="Dark navy theme" title="Dark Navy" aria-pressed="false"></button>
                </div>
            </div>

            <button class="menu-toggle" id="menuToggle" aria-label="Open navigation" aria-expanded="false"
                aria-controls="navLinks">
                ☰
            </button>

            <nav class="nav-links" id="navLinks">
                <a href="#home">Home</a>
                <a href="#about">About System</a>
                <a href="#mission">Mission & Vision</a>
                <a href="#modules">Modules</a>
                <a href="#roles">User Roles</a>
                <a href="#login" class="nav-login">Sign In</a>
            </nav>

        </div>
    </header>

    <main>

        <!-- HERO -->

        <section class="hero" id="home">
            <div class="hero-inner">

                <div class="hero-copy">

                    <div class="eyebrow">
                        <span class="live-dot"></span>
                        BULE HORA UNIVERSITY • ETHIOPIA
                    </div>

                    <h1 class="hero-title">
                        Better Records.<br>
                        Better <span>Healthcare.</span><br>
                        Better Future.
                    </h1>

                    <p class="hero-description">
                        Welcome to the Hospital Patient and Medical Record
                        Management System (HPMRMS), an information management
                        platform designed to support organized hospital
                        operations, patient information management and
                        coordinated healthcare workflows.
                    </p>

                    <div class="hero-buttons">
                        <a href="#login" class="hero-button primary">
                            Access System →
                        </a>

                        <a href="#about" class="hero-button secondary">
                            Discover HPMRMS
                        </a>
                    </div>

                    <div class="hero-facts">
                        <div>
                            <strong>Patient-centered</strong>
                            <small>Information management</small>
                        </div>

                        <div>
                            <strong>Role-based</strong>
                            <small>System access</small>
                        </div>

                        <div>
                            <strong>Centralized</strong>
                            <small>Hospital records</small>
                        </div>
                    </div>

                </div>

                <!-- LOGIN CARD -->

                <div class="login-card" id="login">

                    <div class="login-logo">
                        <img src="/HPMRMS/assets/images/bhu-logo.jpg" alt="Bule Hora University">

                        <div>
                            <strong>BULE HORA UNIVERSITY</strong>
                            <small>HPMRMS Secure Access Portal</small>
                        </div>
                    </div>

                    <p class="login-kicker">AUTHORIZED PERSONNEL</p>

                    <h2>Welcome Back</h2>

                    <p class="login-intro">
                        Sign in using your registered username or email
                        and password to access your authorized workspace.
                    </p>

                    <?php render_flash(); ?>

                    <form method="post" action="/HPMRMS/auth/login.php">

                        <div class="form-group">
                            <label for="identifier">Username or Email</label>

                            <div class="input-wrap">
                                <input type="text" id="identifier" name="identifier"
                                    placeholder="Enter username or email" autocomplete="username" required autofocus>

                                <span class="input-icon" aria-hidden="true">✉</span>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="password">Password</label>

                            <div class="input-wrap">
                                <input type="password" id="password" name="password" placeholder="Enter your password"
                                    autocomplete="current-password" required>

                                <button type="button" class="password-toggle" id="togglePassword"
                                    aria-label="Show password" aria-pressed="false">
                                    <span id="eyeIcon" aria-hidden="true">◉</span>
                                </button>
                            </div>
                        </div>

                        <input type="hidden" name="csrf_token"
                            value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">

                        <button type="submit" class="submit-button">
                            Sign In to HPMRMS
                            <span aria-hidden="true">→</span>
                        </button>

                    </form>

                    <div class="secure-note">
                        <span aria-hidden="true">🛡</span>
                        <span>
                            <strong>Security and Confidentiality</strong><br>
                            Access to hospital information is restricted
                            according to authorized roles and permissions.
                            Protect your login credentials.
                        </span>
                    </div>

                    <p class="signup-note">
                        New user?
                        <a href="signup.php">Create an account</a>
                    </p>

                </div>

            </div>
        </section>

        <!-- ABOUT SYSTEM -->

        <section class="section about-section" id="about">
            <div class="section-container about-grid">

                <div class="about-image reveal">
                    <div class="image-caption">
                        <strong>Bule Hora University</strong><br>
                        <span>Technology, education and healthcare information management.</span>
                    </div>
                </div>

                <div class="about-content reveal">
                    <span class="section-label">About the System</span>

                    <h2>Advancing Hospital Information Management</h2>

                    <p>
                        A hospital manages a wide range of information every day.
                        Patient registration, appointments, clinical documentation,
                        prescriptions, laboratory investigations and administrative
                        activities all require accurate and organized records.
                    </p>

                    <p>
                        The Hospital Patient and Medical Record Management System
                        (HPMRMS) is designed to bring these information-management
                        activities together through a centralized digital platform.
                        It supports authorized hospital personnel in recording,
                        retrieving and managing relevant information throughout
                        hospital workflows.
                    </p>

                    <p>
                        By organizing information and providing role-based access,
                        the system aims to reduce fragmented record handling,
                        support coordination among departments and improve the
                        availability of authorized information.
                    </p>

                    <div class="about-points">
                        <div class="about-point">
                            <span class="check">✓</span>
                            Centralized patient registration and demographic records
                        </div>

                        <div class="about-point">
                            <span class="check">✓</span>
                            Organized appointments and visit management
                        </div>

                        <div class="about-point">
                            <span class="check">✓</span>
                            Structured medical records and treatment information
                        </div>

                        <div class="about-point">
                            <span class="check">✓</span>
                            Laboratory, prescription and reporting workflows
                        </div>
                    </div>
                </div>

            </div>
        </section>

        <!-- PURPOSE / MISSION / VISION -->

        <section class="section identity-section" id="mission">
            <div class="section-container">

                <div class="section-heading reveal">
                    <span class="section-label">Our Direction</span>
                    <h2>Purpose, Mission & Vision</h2>
                    <p>
                        The principles that guide the design and intended
                        contribution of the HPMRMS project.
                    </p>
                </div>

                <div class="identity-grid">

                    <article class="identity-card reveal">
                        <div class="identity-icon">◎</div>
                        <h3>Our Purpose</h3>
                        <p>
                            To provide a centralized information management
                            platform that supports patient registration,
                            appointment coordination, medical record
                            organization, laboratory information and
                            hospital administrative workflows.
                        </p>
                    </article>

                    <article class="identity-card reveal">
                        <div class="identity-icon">✦</div>
                        <h3>Our Mission</h3>
                        <p>
                            To support healthcare personnel through
                            organized, accessible and reliable hospital
                            information management while promoting
                            confidentiality, accuracy and responsible
                            handling of patient records.
                        </p>
                    </article>

                    <article class="identity-card reveal">
                        <div class="identity-icon">⌖</div>
                        <h3>Our Vision</h3>
                        <p>
                            To contribute to a modern, efficient and
                            information-driven hospital environment where
                            authorized personnel can coordinate workflows
                            using structured and dependable information.
                        </p>
                    </article>

                </div>
            </div>
        </section>

        <!-- SYSTEM MODULES -->

        <section class="section modules-section" id="modules">

            <div class="section-container">
                <div class="section-heading reveal">
                    <span class="section-label">System Functionality</span>
                    <h2>Integrated Hospital Management Modules</h2>
                    <p>
                        Six major functional areas designed to organize
                        hospital information and support daily administrative
                        and healthcare-related workflows.
                    </p>
                </div>
            </div>

            <div class="module-viewport" aria-label="Hospital management system modules">

                <div class="module-track">

                    <?php
                    $modules = [
                        [
                            'icon' => '♙',
                            'title' => 'Patient Management',
                            'description' => 'Patient registration, demographic information, identification, searching and patient record management.'
                        ],
                        [
                            'icon' => '▦',
                            'title' => 'Appointment & Visit',
                            'description' => 'Appointment scheduling, visit coordination, check-in and management of patient visits.'
                        ],
                        [
                            'icon' => '▤',
                            'title' => 'Medical Records',
                            'description' => 'Organized medical history, treatments, prescriptions and authorized clinical documentation.'
                        ],
                        [
                            'icon' => '⚕',
                            'title' => 'Laboratory & Diagnostic',
                            'description' => 'Management of laboratory requests, diagnostic information, result entry and verification workflows.'
                        ],
                        [
                            'icon' => '♙',
                            'title' => 'User & Access Management',
                            'description' => 'User accounts, role-based permissions, authentication and accountability.'
                        ],
                        [
                            'icon' => '▥',
                            'title' => 'Reports & Dashboard',
                            'description' => 'Organized summaries, operational reports and management information.'
                        ],
                    ];
                    ?>

                    <?php foreach (array_merge($modules, $modules) as $module): ?>
                        <article class="module-card">
                            <div class="module-icon" aria-hidden="true">
                                <?= htmlspecialchars($module['icon'], ENT_QUOTES, 'UTF-8') ?>
                            </div>

                            <h3>
                                <?= htmlspecialchars($module['title'], ENT_QUOTES, 'UTF-8') ?>
                            </h3>

                            <p>
                                <?= htmlspecialchars($module['description'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </article>
                    <?php endforeach; ?>

                </div>
            </div>

            <p class="module-hint">
                Move your pointer over the cards to pause the animation.
                The animation also respects your device motion preferences.
            </p>

        </section>

        <!-- USER ROLES -->

        <section class="section roles-section" id="roles">
            <div class="section-container">

                <div class="section-heading reveal">
                    <span class="section-label">Access Control</span>
                    <h2>Designed for Different Hospital Roles</h2>
                    <p>
                        Each user class has defined responsibilities and
                        permissions. Access to information is governed
                        by the user's authorized role.
                    </p>
                </div>

                <div class="roles-grid">

                    <article class="role-card reveal">
                        <span class="role-number">01</span>
                        <div>
                            <h3>System Administrator</h3>
                            <p>
                                Manages user accounts, access permissions,
                                system configuration and administrative
                                accountability.
                            </p>
                        </div>
                    </article>

                    <article class="role-card reveal">
                        <span class="role-number">02</span>
                        <div>
                            <h3>Receptionist / Registrar</h3>
                            <p>
                                Handles patient registration, demographic
                                information, appointments and check-in activities.
                            </p>
                        </div>
                    </article>

                    <article class="role-card reveal">
                        <span class="role-number">03</span>
                        <div>
                            <h3>Doctor</h3>
                            <p>
                                Manages authorized clinical documentation,
                                treatment information and prescriptions
                                within assigned responsibilities.
                            </p>
                        </div>
                    </article>

                    <article class="role-card reveal">
                        <span class="role-number">04</span>
                        <div>
                            <h3>Nurse</h3>
                            <p>
                                Records authorized nursing information,
                                patient observations, vital signs
                                and nursing notes.
                            </p>
                        </div>
                    </article>

                    <article class="role-card reveal">
                        <span class="role-number">05</span>
                        <div>
                            <h3>Laboratory Personnel</h3>
                            <p>
                                Handles laboratory requests, diagnostic
                                result entry and applicable result
                                verification responsibilities.
                            </p>
                        </div>
                    </article>

                    <article class="role-card reveal">
                        <span class="role-number">06</span>
                        <div>
                            <h3>Medical Records Officer</h3>
                            <p>
                                Supports medical record retrieval,
                                organization, maintenance and archiving
                                without making clinical decisions.
                            </p>
                        </div>
                    </article>

                </div>
            </div>
        </section>

        <!-- PRIVACY AND SECURITY -->

        <section class="section privacy-section">
            <div class="section-container privacy-grid">

                <div class="reveal">
                    <span class="section-label" style="color:var(--primary-highlight);">
                        Healthcare Information Responsibility
                    </span>

                    <h2>
                        Every Patient Record Deserves
                        Responsible Care.
                    </h2>

                    <p>
                        Healthcare information is sensitive and must be
                        handled responsibly. HPMRMS is designed around
                        controlled access, organized information handling
                        and accountability.
                    </p>

                    <p>
                        The system supports information management.
                        It does not replace professional medical judgment,
                        direct patient care or decisions made by qualified
                        healthcare professionals.
                    </p>
                </div>

                <div class="privacy-list reveal">

                    <div class="privacy-item">
                        <strong>Confidentiality</strong>
                        <span>Patient information should only be accessed by authorized personnel.</span>
                    </div>

                    <div class="privacy-item">
                        <strong>Accuracy</strong>
                        <span>Structured and accurate information supports reliable record management.</span>
                    </div>

                    <div class="privacy-item">
                        <strong>Accountability</strong>
                        <span>Responsible user activities and appropriate audit records.</span>
                    </div>

                    <div class="privacy-item">
                        <strong>Access Control</strong>
                        <span>Role-based permissions help restrict access to relevant information.</span>
                    </div>

                </div>
            </div>
        </section>

        <!-- CALL TO ACTION -->

        <section class="cta-section">
            <div class="section-container reveal">
                <span class="section-label">HPMRMS Secure Portal</span>

                <h2>Organized Information. Coordinated Healthcare.</h2>

                <p>
                    Authorized hospital personnel can sign in to access
                    their designated system workspace.
                </p>

                <a href="#login" class="hero-button primary">
                    Access Your Account →
                </a>
            </div>
        </section>

    </main>

    <!-- FOOTER -->

    <footer class="footer">
        <div class="footer-inner">

            <div class="footer-brand">
                <img src="/HPMRMS/assets/images/bhu-logo.jpg" alt="Bule Hora University logo">

                <div>
                    <strong style="font-size:12px;color:white;">
                        BULE HORA UNIVERSITY
                    </strong>

                    <p>
                        Hospital Patient and Medical Record
                        Management System
                    </p>
                </div>
            </div>

            <p>
                An academic software engineering project.<br>
                © <?= date('Y') ?> HPMRMS. All rights reserved.
            </p>

        </div>
    </footer>

    <!-- BACK TO TOP -->

    <button class="top-button" id="topButton" aria-label="Back to top">
        ↑
    </button>

    <!-- JAVASCRIPT -->

    <script>
        'use strict';

        // COLOR THEME CHANGER

        const themeButtons = document.querySelectorAll('[data-theme-choice]');

        const allowedThemes = [
            'green',
            'blue',
            'purple',
            'teal',
            'maroon',
            'dark'
        ];

        const themeColors = {
            green: '#15803d',
            blue: '#2563eb',
            purple: '#7c3aed',
            teal: '#0f766e',
            maroon: '#9f1239',
            dark: '#334155'
        };

        function applyTheme(theme) {

            if (!allowedThemes.includes(theme)) {
                theme = 'teal';
            }

            document.body.dataset.theme = theme;

            themeButtons.forEach(button => {
                const selected = button.dataset.themeChoice === theme;
                button.setAttribute('aria-pressed', String(selected));
            });

            const themeMeta = document.querySelector('meta[name="theme-color"]');

            if (themeMeta) {
                themeMeta.setAttribute('content', themeColors[theme]);
            }

            try {
                localStorage.setItem('hpmrms-theme', theme);
            } catch (error) {
                // Theme still works for the current page.
            }
        }

        // Restore saved theme

        let savedTheme = 'teal';

        try {
            savedTheme = localStorage.getItem('hpmrms-theme') || 'teal';
        } catch (error) {
            savedTheme = 'teal';
        }

        applyTheme(savedTheme);

        // Select another theme

        themeButtons.forEach(button => {
            button.addEventListener('click', function () {
                applyTheme(this.dataset.themeChoice);
            });
        });


        // PASSWORD VISIBILITY

        const passwordInput = document.getElementById('password');
        const togglePassword = document.getElementById('togglePassword');
        const eyeIcon = document.getElementById('eyeIcon');

        togglePassword.addEventListener('click', function () {

            const hidden = passwordInput.type === 'password';

            passwordInput.type = hidden ? 'text' : 'password';

            togglePassword.setAttribute(
                'aria-label',
                hidden ? 'Hide password' : 'Show password'
            );

            togglePassword.setAttribute(
                'aria-pressed',
                String(hidden)
            );

            eyeIcon.textContent = hidden ? '◎' : '◉';
        });


        // MOBILE NAVIGATION

        const menuToggle = document.getElementById('menuToggle');
        const navLinks = document.getElementById('navLinks');

        menuToggle.addEventListener('click', function () {

            const open = navLinks.classList.toggle('open');

            menuToggle.setAttribute('aria-expanded', String(open));

            menuToggle.setAttribute(
                'aria-label',
                open ? 'Close navigation' : 'Open navigation'
            );

            menuToggle.textContent = open ? '✕' : '☰';
        });

        navLinks.querySelectorAll('a').forEach(link => {

            link.addEventListener('click', function () {

                navLinks.classList.remove('open');

                menuToggle.setAttribute('aria-expanded', 'false');
                menuToggle.setAttribute('aria-label', 'Open navigation');

                menuToggle.textContent = '☰';
            });
        });


        // CLOSE MOBILE MENU WITH ESCAPE

        document.addEventListener('keydown', function (event) {

            if (event.key === 'Escape') {

                navLinks.classList.remove('open');

                menuToggle.setAttribute('aria-expanded', 'false');
                menuToggle.setAttribute('aria-label', 'Open navigation');

                menuToggle.textContent = '☰';
            }
        });


        // SCROLL REVEAL

        const revealElements = document.querySelectorAll('.reveal');

        const reduceMotion = window.matchMedia(
            '(prefers-reduced-motion: reduce)'
        ).matches;

        if (!reduceMotion && 'IntersectionObserver' in window) {

            const observer = new IntersectionObserver((entries, observer) => {

                entries.forEach(entry => {

                    if (entry.isIntersecting) {

                        entry.target.classList.add('visible');
                        observer.unobserve(entry.target);

                    }
                });

            }, {
                threshold: 0.12
            });

            revealElements.forEach(element => {
                observer.observe(element);
            });

        } else {

            revealElements.forEach(element => {
                element.classList.add('visible');
            });
        }


        // BACK TO TOP

        const topButton = document.getElementById('topButton');

        window.addEventListener('scroll', function () {

            if (window.scrollY > 450) {
                topButton.classList.add('show');
            } else {
                topButton.classList.remove('show');
            }

        }, { passive: true });

        topButton.addEventListener('click', function () {

            window.scrollTo({
                top: 0,
                behavior: reduceMotion ? 'auto' : 'smooth'
            });
        });


        // PAUSE MOVING MODULES WHEN TAB IS HIDDEN

        document.addEventListener('visibilitychange', function () {

            const track = document.querySelector('.module-track');

            if (!track) return;

            track.style.animationPlayState =
                document.hidden ? 'paused' : '';
        });

    </script>

</body>

</html>