<?php
ob_start();
ini_set('display_errors', '0');

require 'auth.php';
require 'mydb.php';

function out($ok, $msg, $extra = []) {
    while (ob_get_level() > 0) ob_end_clean(); // drop any stray output
    header('Content-Type: application/json');
    echo json_encode(array_merge(['ok' => $ok, 'message' => $msg], $extra));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(false, 'Invalid request.');
if (($_SESSION['role'] ?? '') !== 'admin') out(false, 'Not authorized.');

$action  = $_POST['action'] ?? '';
$orderId = intval($_POST['order_id'] ?? 0);
if ($orderId <= 0) out(false, 'Invalid order id.');

/* ---------- STEP 1: verify password of the logged-in user ---------- */
if ($action === 'verify') {
    // Simple brute-force protection: 5 wrong tries => 5 minute lock
    $_SESSION['del_fail']  = $_SESSION['del_fail']  ?? 0;
    $_SESSION['del_lock']  = $_SESSION['del_lock']  ?? 0;
    if (time() < $_SESSION['del_lock']) {
        out(false, 'Too many wrong attempts. Try again in a few minutes.');
    }

    $password = $_POST['password'] ?? '';
    if ($password === '') out(false, 'Password is required.');

    $stmt = mysqli_prepare($conn, "SELECT password FROM users WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $_SESSION['user_id']);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if (!$row || !password_verify($password, $row['password'])) {
        $_SESSION['del_fail']++;
        if ($_SESSION['del_fail'] >= 5) {
            $_SESSION['del_lock'] = time() + 300;
            $_SESSION['del_fail'] = 0;
        }
        out(false, 'Incorrect password.');
    }

    $_SESSION['del_fail'] = 0;
    // One-time token, bound to this order, valid for 5 minutes
    $token = bin2hex(random_bytes(32));
    $_SESSION['del_token'] = [
        'token'    => $token,
        'order_id' => $orderId,
        'expires'  => time() + 300,
    ];
    out(true, 'Password verified.', ['token' => $token]);
}

/* ---------- STEP 4: actually delete (after 2 confirmations in UI) ---------- */
if ($action === 'delete') {
    $token = $_POST['token'] ?? '';
    $t     = $_SESSION['del_token'] ?? null;
    unset($_SESSION['del_token']); // single use

    if (!$t || !hash_equals($t['token'], $token) || $t['order_id'] !== $orderId || time() > $t['expires']) {
        out(false, 'Verification expired. Please start again.');
    }

    mysqli_begin_transaction($conn);
    try {
        $s1 = mysqli_prepare($conn, "DELETE FROM bill_items WHERE order_id = ?");
        mysqli_stmt_bind_param($s1, "i", $orderId);
        mysqli_stmt_execute($s1);
        mysqli_stmt_close($s1);

        $s2 = mysqli_prepare($conn, "DELETE FROM orders WHERE order_id = ?");
        mysqli_stmt_bind_param($s2, "i", $orderId);
        mysqli_stmt_execute($s2);
        $affected = mysqli_stmt_affected_rows($s2);
        mysqli_stmt_close($s2);

        if ($affected < 1) throw new Exception('Order not found.');
        mysqli_commit($conn);
        error_log("Order #$orderId deleted by user_id " . $_SESSION['user_id']);
        out(true, "Order #$orderId deleted.");
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        out(false, 'Delete failed: ' . $e->getMessage());
    }
}

out(false, 'Unknown action.');
