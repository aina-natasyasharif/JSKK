<?php

require_once __DIR__ . '/db.php';

ini_set('session.use_strict_mode', '1');

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS'])
        && $_SERVER['HTTPS'] !== 'off'
]);

session_start();

function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

function go($page = 'dashboard') {
    header('Location: index.php?page=' . $page);
    exit;
}

function query($sql, $params = []) {
    global $pdo;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt;
}

function csrf() {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}

function token() {
    echo '<input type="hidden" name="csrf" value="'
        . e(csrf()) . '">';
}

function checkCsrf() {
    if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }
}

function uploadFile($field) {

    $file = $_FILES[$field] ?? null;

    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Please select a valid file.');
    }

    if ($file['size'] > 2 * 1024 * 1024) {
        throw new Exception('Maximum file size is 2MB.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))
        ->file($file['tmp_name']);

    $allowed = [
        'application/pdf',
        'image/jpeg',
        'image/png'
    ];

    if (!in_array($mime, $allowed, true)) {
        throw new Exception('Only PDF, JPG and PNG are allowed.');
    }

    return [
        file_get_contents($file['tmp_name']),
        $mime
    ];
}

function validDate($date) {
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

$page = $_GET['page'] ?? 'dashboard';
$error = '';

$user = null;

if (!empty($_SESSION['user_id'])) {

    $user = query(
        "SELECT id, name, username, role
         FROM users
         WHERE id = ? AND active = 1",
        [$_SESSION['user_id']]
    )->fetch();

    if (!$user) {
        unset($_SESSION['user_id']);
    }
}

$isAdmin = $user && $user['role'] === 'Admin';

/* LOGIN AND SYSTEM ACTIONS */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    checkCsrf();

    $action = $_POST['action'] ?? '';

    try {

        if ($action === 'login') {

            $account = query(
                "SELECT * FROM users
                 WHERE username = ? AND active = 1",
                [trim($_POST['username'])]
            )->fetch();

            if (!$account || !password_verify(
                $_POST['password'],
                $account['password']
            )) {
                throw new Exception('Invalid username or password.');
            }

            session_regenerate_id(true);

            unset($_SESSION['user_id']);

            if ($account['role'] === 'Admin') {

                if (!$config['development_mode']) {
                    throw new Exception(
                        'Production email OTP is not configured.'
                    );
                }

                $otp = (string)random_int(100000, 999999);

                query(
                    "INSERT INTO email_otps
                    (user_id, otp_hash, expires_at, attempts)
                    VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE), 0)
                    ON DUPLICATE KEY UPDATE
                    otp_hash = VALUES(otp_hash),
                    expires_at = VALUES(expires_at),
                    attempts = 0",
                    [
                        $account['id'],
                        password_hash($otp, PASSWORD_DEFAULT)
                    ]
                );

                $_SESSION['pending_user'] = $account['id'];
                $_SESSION['demo_otp'] = $otp;

                go('otp');

            } else {

                unset(
                    $_SESSION['pending_user'],
                    $_SESSION['demo_otp']
                );

                $_SESSION['user_id'] = $account['id'];

                go();
            }
        }

        elseif ($action === 'verify_otp') {

            $pending = $_SESSION['pending_user'] ?? 0;

            $pdo->beginTransaction();

            $record = query(
                "SELECT o.* FROM email_otps o
                 JOIN users u ON u.id = o.user_id
                 WHERE o.user_id = ?
                 AND o.expires_at > NOW()
                 AND o.attempts < 5
                 AND u.active = 1
                 AND u.role = 'Admin'
                 FOR UPDATE",
                [$pending]
            )->fetch();

            if (!$record || !password_verify(
                $_POST['otp'],
                $record['otp_hash']
            )) {

                query(
                    "UPDATE email_otps
                     SET attempts = attempts + 1
                     WHERE user_id = ?",
                    [$pending]
                );

                $pdo->commit();

                throw new Exception('Invalid or expired OTP.');
            }

            query(
                "DELETE FROM email_otps WHERE user_id = ?",
                [$pending]
            );

            $pdo->commit();

            session_regenerate_id(true);

            $_SESSION['user_id'] = $pending;

            unset(
                $_SESSION['pending_user'],
                $_SESSION['demo_otp']
            );

            go();
        }

        elseif ($action === 'logout') {

            $_SESSION = [];
            session_destroy();

            go('login');
        }

        elseif (!$user) {
            throw new Exception('Please login first.');
        }

        /* ADMIN: ADD USER */

        elseif ($action === 'add_user' && $isAdmin) {

            $roles = [
                'Admin',
                'Youth and Sports Assistant',
                'Administrative Assistant'
            ];

            if (!in_array($_POST['role'], $roles, true)) {
                throw new Exception('Invalid user role.');
            }

            if (strlen($_POST['password']) < 12) {
                throw new Exception(
                    'Password must contain at least 12 characters.'
                );
            }

            if (!filter_var($_POST['email'], FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Invalid email.');
            }

            query(
                "INSERT INTO users
                (name, username, email, password, role)
                VALUES (?, ?, ?, ?, ?)",
                [
                    trim($_POST['name']),
                    trim($_POST['username']),
                    trim($_POST['email']),
                    password_hash(
                        $_POST['password'],
                        PASSWORD_DEFAULT
                    ),
                    $_POST['role']
                ]
            );

            go('users');
        }

        /* ADMIN: UPDATE USER */

        elseif ($action === 'update_user' && $isAdmin) {

            $id = (int)$_POST['id'];

            if ($id === (int)$user['id']) {
                throw new Exception(
                    'You cannot modify your own account here.'
                );
            }

            $roles = [
                'Admin',
                'Youth and Sports Assistant',
                'Administrative Assistant'
            ];

            if (!in_array($_POST['role'], $roles, true)) {
                throw new Exception('Invalid role.');
            }

            if (!filter_var($_POST['email'], FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Invalid email.');
            }

            query(
                "UPDATE users
                 SET name = ?, email = ?, role = ?, active = ?
                 WHERE id = ?",
                [
                    trim($_POST['name']),
                    trim($_POST['email']),
                    $_POST['role'],
                    isset($_POST['active']) ? 1 : 0,
                    $id
                ]
            );

            go('users');
        }

        /* ADMIN: MANAGE COURTS */

        elseif ($action === 'save_court' && $isAdmin) {

            $name = trim($_POST['name']);
            $rate = $_POST['rate'];
            $id = (int)($_POST['id'] ?? 0);

            if ($name === '' || !is_numeric($rate)
                || $rate < 0) {
                throw new Exception('Invalid facility information.');
            }

            if ($id) {

                query(
                    "UPDATE courts
                     SET name = ?, rate = ?, active = ?
                     WHERE id = ?",
                    [
                        $name,
                        $rate,
                        isset($_POST['active']) ? 1 : 0,
                        $id
                    ]
                );

            } else {

                query(
                    "INSERT INTO courts (name, rate)
                     VALUES (?, ?)",
                    [$name, $rate]
                );
            }

            go('courts');
        }

        /* STAFF: NEW APPLICATION */

        elseif ($action === 'new_application' && !$isAdmin) {

            $name = trim($_POST['applicant_name']);
            $purpose = trim($_POST['purpose']);

            if ($name === '' || $purpose === '') {
                throw new Exception('Complete the required fields.');
            }

            $receipt = uploadFile('receipt');

            $document = null;

            if (isset($_FILES['document'])
                && $_FILES['document']['error']
                    !== UPLOAD_ERR_NO_FILE) {

                $document = uploadFile('document');
            }

            if (!is_numeric($_POST['amount'])
                || $_POST['amount'] < 0
                || !validDate($_POST['payment_date'])) {

                throw new Exception('Invalid payment information.');
            }

            $pdo->beginTransaction();

            query(
                "INSERT INTO applicants
                (name, organization, phone)
                VALUES (?, ?, ?)",
                [
                    $name,
                    trim($_POST['organization']),
                    trim($_POST['phone'])
                ]
            );

            $applicantId = $pdo->lastInsertId();

            query(
                "INSERT INTO booking_applications
                (applicant_id, recorded_by, purpose)
                VALUES (?, ?, ?)",
                [$applicantId, $user['id'], $purpose]
            );

            $applicationId = $pdo->lastInsertId();

            $courts = $_POST['court_id'] ?? [];

            if (!$courts || count($courts) > 20) {
                throw new Exception('Select 1 to 20 facilities.');
            }

            foreach ($courts as $i => $courtId) {

                $date = $_POST['booking_date'][$i] ?? '';
                $start = $_POST['start_time'][$i] ?? '';
                $end = $_POST['end_time'][$i] ?? '';

                if (!validDate($date)
                    || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start)
                    || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end)
                    || $start >= $end) {

                    throw new Exception('Invalid booking date or time.');
                }

                $court = query(
                    "SELECT * FROM courts
                     WHERE id = ? AND active = 1",
                    [$courtId]
                )->fetch();

                if (!$court) {
                    throw new Exception('Facility is unavailable.');
                }

                $hours = (
                    strtotime($date . ' ' . $end)
                    - strtotime($date . ' ' . $start)
                ) / 3600;

                $fee = round($hours * $court['rate'], 2);

                query(
                    "INSERT INTO booking_details
                    (application_id, court_id, booking_date,
                    start_time, end_time, fee)
                    VALUES (?, ?, ?, ?, ?, ?)",
                    [
                        $applicationId,
                        $courtId,
                        $date,
                        $start,
                        $end,
                        $fee
                    ]
                );
            }

            query(
                "INSERT INTO payment_receipts
                (application_id, receipt_number,
                payment_date, amount, file_data, mime)
                VALUES (?, ?, ?, ?, ?, ?)",
                [
                    $applicationId,
                    trim($_POST['receipt_number']),
                    $_POST['payment_date'],
                    $_POST['amount'],
                    $receipt[0],
                    $receipt[1]
                ]
            );

            if ($document) {

                query(
                    "INSERT INTO supporting_documents
                    (application_id, file_data, mime)
                    VALUES (?, ?, ?)",
                    [
                        $applicationId,
                        $document[0],
                        $document[1]
                    ]
                );
            }

            $pdo->commit();

            $_SESSION['message'] =
                'Application submitted successfully.';

            go('applications');
        }

        /* ADMIN: APPROVE APPLICATION */

        elseif ($action === 'approve' && $isAdmin) {

            if (empty($_POST['verified'])) {
                throw new Exception(
                    'Confirm that the application and receipt are verified.'
                );
            }

            $id = (int)$_POST['id'];

            $pdo->beginTransaction();

            $result = query(
                "UPDATE booking_applications
                 SET status = 'Approved'
                 WHERE id = ?
                 AND status = 'In Progress'
                 AND EXISTS (
                     SELECT 1 FROM payment_receipts
                     WHERE application_id = booking_applications.id
                 )",
                [$id]
            );

            if ($result->rowCount() !== 1) {
                throw new Exception('Application cannot be approved.');
            }

            query(
                "INSERT INTO approval_records
                (application_id, approved_by)
                VALUES (?, ?)",
                [$id, $user['id']]
            );

            $pdo->commit();

            $_SESSION['message'] =
                'Application approved successfully.';

            go('applications');
        }

        else {
            throw new Exception('Access denied or invalid action.');
        }

    } catch (Throwable $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error = $ex instanceof PDOException
            ? 'Database operation failed. Check the data entered.'
            : $ex->getMessage();
    }
}

/* PAGE ACCESS */

if (!$user && $page !== 'otp') {
    $page = 'login';
}

if ($page === 'otp' && empty($_SESSION['pending_user'])) {
    go('login');
}

$adminPages = ['users', 'courts', 'reports', 'analytics'];

if (in_array($page, $adminPages, true) && !$isAdmin) {
    http_response_code(403);
    exit('Access denied.');
}

if ($page === 'new_application' && (!$user || $isAdmin)) {
    http_response_code(403);
    exit('Access denied.');
}

/* SECURE DOCUMENT DOWNLOAD */

if ($page === 'download' && $user) {

    $type = $_GET['type'] ?? '';

    $tables = [
        'receipt' => 'payment_receipts',
        'document' => 'supporting_documents'
    ];

    if (!isset($tables[$type])) {
        exit('Invalid document.');
    }

    $table = $tables[$type];

    $sql = "SELECT f.file_data, f.mime
            FROM $table f
            JOIN booking_applications a
            ON a.id = f.application_id
            WHERE f.id = ?";

    $params = [(int)($_GET['id'] ?? 0)];

    if (!$isAdmin) {
        $sql .= " AND a.recorded_by = ?";
        $params[] = $user['id'];
    }

    $file = query($sql, $params)->fetch();

    if (!$file) {
        http_response_code(404);
        exit('File not found.');
    }

    $extensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png'
    ];

    $ext = $extensions[$file['mime']] ?? 'bin';

    header('Content-Type: ' . $file['mime']);
    header('X-Content-Type-Options: nosniff');
    header(
        'Content-Disposition: attachment; filename="'
        . $type . '.' . $ext . '"'
    );

    echo $file['file_data'];
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>JSKK Facility System</title>

    <link rel="stylesheet" href="style.css">

</head>

<body class="<?= $user ? 'authenticated' : 'guest' ?>">

<header>

    <?php if ($user): ?>

        <button type="button"
                class="menu-toggle"
                aria-controls="navigation"
                aria-expanded="false">
            &#9776;
        </button>

    <?php endif; ?>

    <div class="brand">
        JSKK
        <small>Facility Application and Analytics System</small>
    </div>

</header>

<?php if ($user): ?>

<nav id="navigation">

    <div class="profile">
        <strong><?= e($user['name']) ?></strong>
        <small><?= e($user['role']) ?></small>
    </div>

    <a href="?page=dashboard">Dashboard</a>

    <?php if ($isAdmin): ?>

        <a href="?page=users">Manage Users</a>
        <a href="?page=courts">Manage Facilities</a>
        <a href="?page=applications">Manage Applications</a>
        <a href="?page=analytics">Analytics</a>
        <a href="?page=reports">Monthly Reports</a>

    <?php else: ?>

        <a href="?page=new_application">New Application</a>
        <a href="?page=applications">Booking Records</a>

    <?php endif; ?>

    <a href="?page=calendar">Booking Calendar</a>

    <form method="POST">
        <?php token(); ?>
        <input type="hidden" name="action" value="logout">
        <button type="submit">Logout</button>
    </form>

</nav>

<?php endif; ?>

<main>

<?php if ($error): ?>
    <div class="alert error"><?= e($error) ?></div>
<?php endif; ?>

<?php if (!empty($_SESSION['message'])): ?>

    <div class="alert success">
        <?= e($_SESSION['message']) ?>
    </div>

    <?php unset($_SESSION['message']); ?>

<?php endif; ?>


<!-- LOGIN PAGE -->

<?php if ($page === 'login'): ?>

<div class="login-card">

    <h1>Welcome Back</h1>

    <p>Login to your JSKK account.</p>

    <form method="POST">

        <?php token(); ?>

        <input type="hidden" name="action" value="login">

        <label>Username</label>

        <input type="text"
               name="username"
               placeholder="Enter username"
               required>

        <label>Password</label>

        <input type="password"
               name="password"
               placeholder="Enter password"
               required>

        <button type="submit">Login</button>

    </form>

</div>


<!-- OTP PAGE -->

<?php elseif ($page === 'otp'): ?>

<div class="login-card">

    <h1>OTP Verification</h1>

    <?php if ($config['development_mode']): ?>

        <div class="alert success">

            Testing OTP:
            <strong>
                <?= e($_SESSION['demo_otp'] ?? '') ?>
            </strong>

        </div>

    <?php endif; ?>

    <form method="POST">

        <?php token(); ?>

        <input type="hidden"
               name="action"
               value="verify_otp">

        <label>Enter OTP</label>

        <input type="text"
               name="otp"
               maxlength="6"
               inputmode="numeric"
               pattern="[0-9]{6}"
               required>

        <button type="submit">Verify OTP</button>

    </form>

    <a href="?page=login">Back to Login</a>

</div>


<!-- DASHBOARD -->

<?php elseif ($page === 'dashboard'): ?>

<?php

$sql = "SELECT COUNT(*) AS total,
        COALESCE(SUM(status = 'Approved'), 0) AS approved,
        COALESCE(SUM(status = 'In Progress'), 0) AS pending
        FROM booking_applications";

$params = [];

if (!$isAdmin) {
    $sql .= " WHERE recorded_by = ?";
    $params[] = $user['id'];
}

$stats = query($sql, $params)->fetch();

$totalCourts = query(
    "SELECT COUNT(*) FROM courts WHERE active = 1"
)->fetchColumn();

?>

<h1>Dashboard</h1>

<p>Welcome, <?= e($user['name']) ?>.</p>

<div class="cards">

    <section class="stat">
        <p>Total Applications</p>
        <h2><?= e($stats['total']) ?></h2>
    </section>

    <section class="stat">
        <p>Approved</p>
        <h2><?= e($stats['approved']) ?></h2>
    </section>

    <section class="stat">
        <p>In Progress</p>
        <h2><?= e($stats['pending']) ?></h2>
    </section>

    <section class="stat">
        <p>Active Facilities</p>
        <h2><?= e($totalCourts) ?></h2>
    </section>

</div>

<section>

    <h2>Quick Actions</h2>

    <?php if ($isAdmin): ?>

        <a class="btn" href="?page=applications">
            Review Applications
        </a>

        <a class="btn" href="?page=reports">
            Monthly Reports
        </a>

    <?php else: ?>

        <a class="btn" href="?page=new_application">
            New Application
        </a>

        <a class="btn" href="?page=applications">
            Track Status
        </a>

    <?php endif; ?>

    <a class="btn" href="?page=calendar">
        View Calendar
    </a>

</section>


<!-- MANAGE USERS -->

<?php elseif ($page === 'users'): ?>

<h1>Manage User Accounts</h1>

<section>

    <h2>Add New User</h2>

    <form method="POST">

        <?php token(); ?>

        <input type="hidden"
               name="action"
               value="add_user">

        <div class="form-grid">

            <label>Full Name
                <input name="name" required>
            </label>

            <label>Username
                <input name="username" required>
            </label>

            <label>Email
                <input type="email" name="email" required>
            </label>

            <label>Password
                <input type="password"
                       name="password"
                       minlength="12"
                       required>
            </label>

            <label>Role

                <select name="role">
                    <option>Admin</option>
                    <option>Youth and Sports Assistant</option>
                    <option>Administrative Assistant</option>
                </select>

            </label>

        </div>

        <button>Add User</button>

    </form>

</section>

<?php

$accounts = query(
    "SELECT id, name, username, email, role, active
     FROM users ORDER BY id"
)->fetchAll();

?>

<?php foreach ($accounts as $account): ?>

<section>

    <h3><?= e($account['username']) ?></h3>

    <?php if ($account['id'] == $user['id']): ?>

        <p><?= e($account['name']) ?> — Current account</p>

    <?php else: ?>

        <form method="POST">

            <?php token(); ?>

            <input type="hidden"
                   name="action"
                   value="update_user">

            <input type="hidden"
                   name="id"
                   value="<?= e($account['id']) ?>">

            <div class="form-grid">

                <label>Name
                    <input name="name"
                           value="<?= e($account['name']) ?>"
                           required>
                </label>

                <label>Email
                    <input type="email"
                           name="email"
                           value="<?= e($account['email']) ?>"
                           required>
                </label>

                <label>Role

                    <select name="role">

                        <?php foreach ([
                            'Admin',
                            'Youth and Sports Assistant',
                            'Administrative Assistant'
                        ] as $role): ?>

                            <option <?= $role === $account['role']
                                ? 'selected' : '' ?>>
                                <?= e($role) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </label>

            </div>

            <label class="check">

                <input type="checkbox"
                       name="active"
                       <?= $account['active'] ? 'checked' : '' ?>>

                Active Account

            </label>

            <button>Update User</button>

        </form>

    <?php endif; ?>

</section>

<?php endforeach; ?>


<!-- MANAGE FACILITIES -->

<?php elseif ($page === 'courts'): ?>

<h1>Manage Facilities</h1>

<section>

    <h2>Add Facility</h2>

    <form method="POST">

        <?php token(); ?>

        <input type="hidden"
               name="action"
               value="save_court">

        <label>Facility Name
            <input name="name" required>
        </label>

        <label>Rate Per Hour (RM)
            <input type="number"
                   name="rate"
                   min="0"
                   step="0.01"
                   required>
        </label>

        <button>Add Facility</button>

    </form>

</section>

<?php

$courts = query(
    "SELECT * FROM courts ORDER BY name"
)->fetchAll();

?>

<?php foreach ($courts as $court): ?>

<section>

    <form method="POST">

        <?php token(); ?>

        <input type="hidden"
               name="action"
               value="save_court">

        <input type="hidden"
               name="id"
               value="<?= e($court['id']) ?>">

        <label>Facility Name

            <input name="name"
                   value="<?= e($court['name']) ?>"
                   required>

        </label>

        <label>Rate Per Hour (RM)

            <input type="number"
                   name="rate"
                   min="0"
                   step="0.01"
                   value="<?= e($court['rate']) ?>"
                   required>

        </label>

        <label class="check">

            <input type="checkbox"
                   name="active"
                   <?= $court['active'] ? 'checked' : '' ?>>

            Available for Booking

        </label>

        <button>Update Facility</button>

    </form>

</section>

<?php endforeach; ?>


<!-- NEW APPLICATION -->

<?php elseif ($page === 'new_application'): ?>

<?php

$courts = query(
    "SELECT * FROM courts
     WHERE active = 1 ORDER BY name"
)->fetchAll();

?>

<h1>New Facility Application</h1>

<form method="POST" enctype="multipart/form-data">

    <?php token(); ?>

    <input type="hidden"
           name="action"
           value="new_application">

    <section>

        <h2>Applicant Information</h2>

        <div class="form-grid">

            <label>Applicant Name
                <input name="applicant_name" required>
            </label>

            <label>Organization
                <input name="organization">
            </label>

            <label>Phone Number
                <input type="tel" name="phone">
            </label>

        </div>

        <label>Booking Purpose

            <textarea name="purpose" required></textarea>

        </label>

    </section>

    <section>

        <h2>Facility Booking Details</h2>

        <div id="slots">

            <div class="slot">

                <label>Facility

                    <select name="court_id[]" required>

                        <option value="">Select Facility</option>

                        <?php foreach ($courts as $court): ?>

                            <option
                                value="<?= e($court['id']) ?>"
                                data-rate="<?= e($court['rate']) ?>">

                                <?= e($court['name']) ?>
                                — RM<?= e($court['rate']) ?>/hour

                            </option>

                        <?php endforeach; ?>

                    </select>

                </label>

                <label>Date

                    <input type="date"
                           name="booking_date[]"
                           required>

                </label>

                <label>Start Time

                    <input type="time"
                           name="start_time[]"
                           required>

                </label>

                <label>End Time

                    <input type="time"
                           name="end_time[]"
                           required>

                </label>

            </div>

        </div>

        <button type="button" onclick="addSlot()">
            + Add Another Facility
        </button>

        <h3>
            Estimated Booking Fee:
            RM <span id="totalFee">0.00</span>
        </h3>

    </section>

    <section>

        <h2>Payment Information</h2>

        <div class="form-grid">

            <label>Receipt Number

                <input name="receipt_number" required>

            </label>

            <label>Payment Date

                <input type="date"
                       name="payment_date"
                       required>

            </label>

            <label>Payment Amount (RM)

                <input type="number"
                       name="amount"
                       min="0"
                       step="0.01"
                       required>

            </label>

        </div>

        <label>Upload Payment Receipt

            <input type="file"
                   name="receipt"
                   accept=".pdf,.jpg,.jpeg,.png"
                   required>

        </label>

        <label>Supporting Document (Optional)

            <input type="file"
                   name="document"
                   accept=".pdf,.jpg,.jpeg,.png">

        </label>

        <small>PDF, JPG or PNG. Maximum 2MB per file.</small>

    </section>

    <button type="submit">Submit Application</button>

</form>


<!-- BOOKING RECORDS AND APPROVAL -->

<?php elseif ($page === 'applications'): ?>

<h1>Booking Applications</h1>

<?php

$sql = "SELECT ba.*, a.name AS applicant_name,
        a.organization, a.phone,
        u.name AS staff_name
        FROM booking_applications ba
        JOIN applicants a ON a.id = ba.applicant_id
        JOIN users u ON u.id = ba.recorded_by
        WHERE 1 = 1";

$params = [];

if (!$isAdmin) {

    $sql .= " AND ba.recorded_by = ?";
    $params[] = $user['id'];
}

$search = trim($_GET['search'] ?? '');

if ($search !== '') {

    $sql .= " AND a.name LIKE ?";
    $params[] = '%' . $search . '%';
}

$status = $_GET['status'] ?? '';

if (in_array($status, ['Approved', 'In Progress'], true)) {

    $sql .= " AND ba.status = ?";
    $params[] = $status;
}

$sql .= " ORDER BY ba.id DESC";

$applications = query($sql, $params)->fetchAll();

?>

<section>

    <form method="GET">

        <input type="hidden"
               name="page"
               value="applications">

        <div class="form-grid">

            <input name="search"
                   placeholder="Search applicant"
                   value="<?= e($search) ?>">

            <select name="status">

                <option value="">All Status</option>

                <option <?= $status === 'In Progress'
                    ? 'selected' : '' ?>>
                    In Progress
                </option>

                <option <?= $status === 'Approved'
                    ? 'selected' : '' ?>>
                    Approved
                </option>

            </select>

        </div>

        <button>Search</button>

    </form>

</section>

<?php if (!$applications): ?>

    <section>No applications found.</section>

<?php endif; ?>

<?php foreach ($applications as $app): ?>

<?php

$details = query(
    "SELECT bd.*, c.name AS court_name
     FROM booking_details bd
     JOIN courts c ON c.id = bd.court_id
     WHERE bd.application_id = ?",
    [$app['id']]
)->fetchAll();

$receipts = query(
    "SELECT id, receipt_number, payment_date, amount
     FROM payment_receipts WHERE application_id = ?",
    [$app['id']]
)->fetchAll();

$documents = query(
    "SELECT id FROM supporting_documents
     WHERE application_id = ?",
    [$app['id']]
)->fetchAll();

?>

<section>

    <div class="record-heading">

        <h2>Application #<?= e($app['id']) ?></h2>

        <span class="status <?= $app['status'] === 'Approved'
            ? 'approved' : 'pending' ?>">

            <?= e($app['status']) ?>

        </span>

    </div>

    <p><strong>Applicant:</strong>
        <?= e($app['applicant_name']) ?></p>

    <p><strong>Organization:</strong>
        <?= e($app['organization']) ?></p>

    <p><strong>Phone:</strong>
        <?= e($app['phone']) ?></p>

    <p><strong>Purpose:</strong>
        <?= e($app['purpose']) ?></p>

    <p><strong>Recorded By:</strong>
        <?= e($app['staff_name']) ?></p>

    <div class="table-responsive">

        <table>

            <thead>

                <tr>
                    <th>Facility</th>
                    <th>Date</th>
                    <th>Time</th>
                    <th>Fee (RM)</th>
                </tr>

            </thead>

            <tbody>

                <?php foreach ($details as $detail): ?>

                    <tr>

                        <td><?= e($detail['court_name']) ?></td>

                        <td><?= e($detail['booking_date']) ?></td>

                        <td>
                            <?= e($detail['start_time']) ?>
                            -
                            <?= e($detail['end_time']) ?>
                        </td>

                        <td>
                            <?= number_format($detail['fee'], 2) ?>
                        </td>

                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>

    </div>

    <h3>Payment Receipts</h3>

    <?php foreach ($receipts as $receipt): ?>

        <p>

            Receipt: <?= e($receipt['receipt_number']) ?>

            | RM <?= number_format($receipt['amount'], 2) ?>

            | <a href="?page=download&type=receipt&id=<?= e($receipt['id']) ?>">
                Download Receipt
            </a>

        </p>

    <?php endforeach; ?>

    <?php foreach ($documents as $document): ?>

        <p>

            <a href="?page=download&type=document&id=<?= e($document['id']) ?>">
                Download Supporting Document
            </a>

        </p>

    <?php endforeach; ?>

    <?php if ($isAdmin && $app['status'] === 'In Progress'): ?>

        <form method="POST">

            <?php token(); ?>

            <input type="hidden"
                   name="action"
                   value="approve">

            <input type="hidden"
                   name="id"
                   value="<?= e($app['id']) ?>">

            <label class="check">

                <input type="checkbox"
                       name="verified"
                       required>

                I have verified the application and payment receipt.

            </label>

            <button>Approve Application</button>

        </form>

    <?php endif; ?>

</section>

<?php endforeach; ?>


<!-- BOOKING CALENDAR -->

<?php elseif ($page === 'calendar'): ?>

<h1>Facility Booking Calendar</h1>

<?php

$month = $_GET['month'] ?? date('Y-m');

if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = date('Y-m');
}

$first = new DateTime($month . '-01');
$next = (clone $first)->modify('+1 month');

$bookings = query(
    "SELECT * FROM analytics
     WHERE booking_date >= ?
     AND booking_date < ?
     AND status = 'Approved'
     ORDER BY start_time",
    [
        $first->format('Y-m-d'),
        $next->format('Y-m-d')
    ]
)->fetchAll();

$days = [];

foreach ($bookings as $booking) {
    $days[$booking['booking_date']][] = $booking;
}

?>

<section>

    <form method="GET">

        <input type="hidden" name="page" value="calendar">

        <input type="month"
               name="month"
               value="<?= e($month) ?>">

        <button>View Calendar</button>

    </form>

    <h2><?= e($first->format('F Y')) ?></h2>

    <div class="calendar-scroll">

        <div class="calendar">

            <?php foreach ([
                'Mon', 'Tue', 'Wed', 'Thu',
                'Fri', 'Sat', 'Sun'
            ] as $day): ?>

                <strong><?= e($day) ?></strong>

            <?php endforeach; ?>

            <?php for ($i = 1; $i < $first->format('N'); $i++): ?>

                <div class="calendar-empty"></div>

            <?php endfor; ?>

            <?php for ($day = 1; $day <= $first->format('t'); $day++): ?>

                <?php

                $date = $month . '-'
                    . str_pad($day, 2, '0', STR_PAD_LEFT);

                ?>

                <div class="calendar-day">

                    <strong><?= $day ?></strong>

                    <?php foreach ($days[$date] ?? [] as $booking): ?>

                        <div class="calendar-event">

                            <?= e($booking['court']) ?>

                            <br>

                            <?= e(substr($booking['start_time'], 0, 5)) ?>
                            -
                            <?= e(substr($booking['end_time'], 0, 5)) ?>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endfor; ?>

        </div>

    </div>

</section>


<!-- MONTHLY REPORT -->

<?php elseif ($page === 'reports'): ?>

<h1>Monthly Reports</h1>

<?php

$month = $_GET['month'] ?? date('Y-m');

if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = date('Y-m');
}

[$year, $number] = explode('-', $month);

$report = query(
    "SELECT * FROM monthly_reports
     WHERE report_year = ? AND report_month = ?",
    [$year, $number]
)->fetch();

?>

<section>

    <form method="GET">

        <input type="hidden" name="page" value="reports">

        <label>Select Month

            <input type="month"
                   name="month"
                   value="<?= e($month) ?>">

        </label>

        <button>Generate Report</button>

    </form>

</section>

<section>

    <h2>JSKK Monthly Facility Booking Report</h2>

    <p>Month: <?= e($month) ?></p>

    <div class="cards">

        <div class="stat">

            <p>Total Approved Applications</p>

            <h2><?= e($report['total_applications'] ?? 0) ?></h2>

        </div>

        <div class="stat">

            <p>Total Facility Bookings</p>

            <h2><?= e($report['total_bookings'] ?? 0) ?></h2>

        </div>

        <div class="stat">

            <p>Total Booking Fees</p>

            <h2>
                RM <?= number_format(
                    $report['total_booking_fees'] ?? 0, 2
                ) ?>
            </h2>

        </div>

    </div>

    <p>Based on approved bookings and facility usage dates.</p>

    <button onclick="window.print()">Print Report</button>

</section>


<!-- ANALYTICS -->

<?php elseif ($page === 'analytics'): ?>

<h1>Facility Booking Analytics</h1>

<?php

$analytics = query(
    "SELECT court,
     COUNT(*) AS total,
     SUM(fee) AS total_fee
     FROM analytics
     WHERE status = 'Approved'
     GROUP BY court
     ORDER BY total DESC"
)->fetchAll();

$maximum = max(1, ...array_map(
    function ($row) {
        return (int)$row['total'];
    },
    $analytics
));

?>

<section>

    <h2>Facility Usage Overview</h2>

    <?php if (!$analytics): ?>

        <p>No approved booking data available.</p>

    <?php endif; ?>

    <?php foreach ($analytics as $item): ?>

        <p>
            <?= e($item['court']) ?>
            — <?= e($item['total']) ?> bookings
        </p>

        <div class="bar-track">

            <div class="bar-fill"
                 style="width:<?= (int)(
                     $item['total'] / $maximum * 100
                 ) ?>%">

            </div>

        </div>

        <small>
            Total Fees: RM <?= number_format($item['total_fee'], 2) ?>
        </small>

    <?php endforeach; ?>

</section>

<section>

    <h2>Power BI Dashboard</h2>

    <?php if (
        !empty($config['powerbi_url'])
        && parse_url($config['powerbi_url'], PHP_URL_SCHEME) === 'https'
        && parse_url($config['powerbi_url'], PHP_URL_HOST) === 'app.powerbi.com'
    ): ?>

        <iframe
            title="Power BI Dashboard"
            src="<?= e($config['powerbi_url']) ?>"
            allowfullscreen>
        </iframe>

    <?php else: ?>

        <p>Power BI integration is not configured yet.</p>

        <p>
            Connect Power BI Desktop to the MySQL
            analytics and monthly_reports views.
        </p>

    <?php endif; ?>

</section>

<?php else: ?>

    <h1>Page Not Found</h1>

    <a href="?page=dashboard">Back to Dashboard</a>

<?php endif; ?>

</main>

<script src="app.js"></script>

</body>
</html>