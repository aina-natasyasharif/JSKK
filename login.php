<?php

require_once __DIR__ . '/auth.php';

$error = '';

if (currentUser()) {
    redirectDashboard();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    checkCsrf();

    $identity = trim($_POST['identity'] ?? '');
    $password = $_POST['password'] ?? '';

    // Find account automatically
    $stmt = $pdo->prepare(
        "SELECT * FROM users
         WHERE active = 1
         AND (
             (email = ? AND role = 'Admin')
             OR
             (username = ? AND role IN (
                 'Youth and Sports Assistant',
                 'Administrative Assistant'
             ))
         )"
    );

    $stmt->execute([$identity, $identity]);

    $user = $stmt->fetch();

    // Verify password
    if ($user && password_verify(
        $password,
        $user['password']
    )) {

        session_regenerate_id(true);

        unset(
            $_SESSION['user_id'],
            $_SESSION['pending_user'],
            $_SESSION['demo_otp']
        );

        // Automatically detect Admin role
        if ($user['role'] === 'Admin') {

            if (!$config['development_mode']) {

                $error = 'Email service is not configured.';

            } else {

                // Generate six-digit OTP
                $otp = (string) random_int(100000, 999999);

                $otpHash = password_hash(
                    $otp,
                    PASSWORD_DEFAULT
                );

                // Save OTP into database
                $stmt = $pdo->prepare(
                    "INSERT INTO email_otps
                    (user_id, otp_hash, expires_at, attempts)
                    VALUES (
                        ?, ?,
                        DATE_ADD(NOW(), INTERVAL 5 MINUTE),
                        0
                    )
                    ON DUPLICATE KEY UPDATE
                    otp_hash = VALUES(otp_hash),
                    expires_at = VALUES(expires_at),
                    attempts = 0"
                );

                $stmt->execute([
                    $user['id'],
                    $otpHash
                ]);

                // Admin has not completed login yet
                $_SESSION['pending_user'] = $user['id'];

                // OTP for local testing only
                $_SESSION['demo_otp'] = $otp;

                header('Location: verify_otp.php');
                exit;
            }

        }

        // Automatically detect staff role
        elseif (
            $user['role'] === 'Youth and Sports Assistant'
            ||
            $user['role'] === 'Administrative Assistant'
        ) {

            $_SESSION['user_id'] = $user['id'];

            redirectDashboard();

        } else {

            $error = 'Invalid user role.';
        }

    } else {

        $error = 'Invalid email, username or password.';
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>JSKK Login</title>

    <link rel="stylesheet" href="style.css">

</head>

<body class="guest">

<header>

    <div class="brand">

        JSKK

        <small>
            Facility Application and Analytics System
        </small>

    </div>

</header>

<main>

    <div class="login-card">

        <h1>Welcome Back</h1>

        <p>Please sign in to your account.</p>

        <?php if ($error): ?>

            <div class="alert error">
                <?= e($error) ?>
            </div>

        <?php endif; ?>

        <form method="POST" action="login.php">

            <input type="hidden"
                   name="csrf"
                   value="<?= e(csrf()) ?>">

            <label for="identity">
                Email or Username
            </label>

            <input type="text"
                   id="identity"
                   name="identity"
                   placeholder="Enter email or username"
                   autocomplete="username"
                   required>

            <label for="password">
                Password
            </label>

            <input type="password"
                   id="password"
                   name="password"
                   placeholder="Enter your password"
                   autocomplete="current-password"
                   required>

            <label class="check">

                <input type="checkbox"
                       onclick="showPassword()">

                Show Password

            </label>

            <button type="submit">
                Login
            </button>

        </form>

        <p style="text-align:center;
                  font-size:12px;
                  color:#64748b;">

            Authorized JSKK Personnel Only

        </p>

    </div>

</main>

<script>

function showPassword() {

    const password =
        document.getElementById("password");

    if (password.type === "password") {

        password.type = "text";

    } else {

        password.type = "password";
    }
}

</script>

</body>

</html>