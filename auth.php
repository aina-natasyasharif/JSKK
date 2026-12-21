<?php

require_once __DIR__ . '/db.php';

define('BASE_URL', $config['base_url']);

ini_set('session.use_strict_mode', '1');

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS'])
        && $_SERVER['HTTPS'] !== 'off'
]);

session_start();

// Escape HTML

function e($value) {

    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// Redirect page

function redirect($page) {

    header('Location: ' . BASE_URL . $page);

    exit;
}

// Generate CSRF token

function csrf() {

    if (empty($_SESSION['csrf'])) {

        $_SESSION['csrf'] =
            bin2hex(random_bytes(32));

    }

    return $_SESSION['csrf'];
}

// Validate CSRF token

function checkCsrf() {

    if (!hash_equals(
        csrf(),
        $_POST['csrf'] ?? ''
    )) {

        http_response_code(403);

        exit('Invalid request.');

    }
}

// Get current user

function currentUser() {

    global $pdo;

    if (empty($_SESSION['user_id'])) {

        return null;

    }

    $stmt = $pdo->prepare(
        "SELECT
            user_id,
            full_name,
            username,
            email,
            role,
            account_status
         FROM users
         WHERE user_id = ?
         AND account_status = 'Active'"
    );

    $stmt->execute([
        $_SESSION['user_id']
    ]);

    $user = $stmt->fetch();

    if (!$user) {

        return null;

    }

    // Admin must complete OTP verification

    if (
        $user['role'] === 'Admin'
        && empty($_SESSION['otp_verified'])
    ) {

        return null;

    }

    return $user;
}

// Require login

function requireLogin() {

    $user = currentUser();

    if (!$user) {

        unset(
            $_SESSION['user_id'],
            $_SESSION['otp_verified']
        );

        redirect('login.php');

    }

    return $user;
}

// Admin permission

function requireAdmin() {

    $user = requireLogin();

    if ($user['role'] !== 'Admin') {

        http_response_code(403);

        exit('Access denied.');

    }

    return $user;
}

// Staff permission

function requireStaff() {

    $user = requireLogin();

    if (!in_array($user['role'], [
        'Youth and Sports Assistant',
        'Administrative Assistant'
    ], true)) {

        http_response_code(403);

        exit('Access denied.');

    }

    return $user;
}

// Redirect based on role

function redirectDashboard() {

    $user = requireLogin();

    if ($user['role'] === 'Admin') {

        redirect('admin/dashboard.php');

    } else {

        redirect('staff/dashboard.php');

    }
}