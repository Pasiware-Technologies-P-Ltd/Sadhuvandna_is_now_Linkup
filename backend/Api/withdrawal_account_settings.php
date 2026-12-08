<?php
include 'headers.php';
require_once 'connection.php';
require_once 'lc_reward_helper.php';

if (!$con) {
    echo json_encode(['status' => 'error', 'message' => 'Database connection failed']);
    exit;
}

ensure_lc_reward_tables($con);

$data = lc_get_json_input();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!lc_verify_active_user($con, $userId)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
        exit;
    }

    $stmt = $con->prepare("SELECT * FROM tbl_withdrawal_accounts WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $acc = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    echo json_encode([
        'status' => 'success',
        'account' => $acc ?: [
            'user_id' => $userId,
            'preferred_method' => 'upi',
            'account_holder_name' => '',
            'bank_account_number' => '',
            'ifsc_code' => '',
            'upi_id' => '',
        ]
    ]);
    exit;
}

if ($method === 'POST') {
    $userId   = intval($_POST['user_id'] ?? $data['user_id'] ?? 0);
    $pref     = strtolower(trim((string)($_POST['preferred_method'] ?? $data['preferred_method'] ?? 'upi')));
    $holder   = trim((string)($_POST['account_holder_name'] ?? $data['account_holder_name'] ?? ''));
    $accNum   = preg_replace('/\s+/', '', trim((string)($_POST['bank_account_number'] ?? $data['bank_account_number'] ?? '')));
    $ifsc     = strtoupper(trim((string)($_POST['ifsc_code'] ?? $data['ifsc_code'] ?? '')));
    $upi      = trim((string)($_POST['upi_id'] ?? $data['upi_id'] ?? ''));

    if (!lc_verify_active_user($con, $userId)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
        exit;
    }

    if (!in_array($pref, ['bank', 'upi'], true)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid preferred withdrawal method']);
        exit;
    }

    // Validate selected preferred method strictly
    if ($pref === 'bank') {
        if ($holder === '' || strlen($holder) < 2) {
            echo json_encode(['status' => 'error', 'message' => 'Account holder name is required for Bank Transfer']);
            exit;
        }
        if ($accNum === '' || !preg_match('/^[0-9]{6,25}$/', $accNum)) {
            echo json_encode(['status' => 'error', 'message' => 'Please enter a valid bank account number (6-25 digits)']);
            exit;
        }
        if ($ifsc === '' || !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) {
            echo json_encode(['status' => 'error', 'message' => 'Please enter a valid 11-character IFSC code (e.g. SBIN0001234)']);
            exit;
        }
    } else {
        if ($upi === '' || !preg_match('/^[a-zA-Z0-9.\-_]{2,100}@[a-zA-Z]{2,50}$/', $upi)) {
            echo json_encode(['status' => 'error', 'message' => 'Please enter a valid UPI ID (e.g. name@upi)']);
            exit;
        }
        // Also validate optional bank fields if user partially entered them
        if ($accNum !== '' && !preg_match('/^[0-9]{6,25}$/', $accNum)) {
            echo json_encode(['status' => 'error', 'message' => 'Bank account number must be 6-25 digits']);
            exit;
        }
        if ($ifsc !== '' && !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid IFSC code format']);
            exit;
        }
    }

    $stmt = $con->prepare("
        INSERT INTO tbl_withdrawal_accounts (user_id, preferred_method, account_holder_name, bank_account_number, ifsc_code, upi_id)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            preferred_method = VALUES(preferred_method),
            account_holder_name = VALUES(account_holder_name),
            bank_account_number = VALUES(bank_account_number),
            ifsc_code = VALUES(ifsc_code),
            upi_id = VALUES(upi_id)
    ");
    if (!$stmt) {
        echo json_encode(['status' => 'error', 'message' => 'Database error']);
        exit;
    }

    $holderNull = $holder !== '' ? $holder : null;
    $accNull    = $accNum !== '' ? $accNum : null;
    $ifscNull   = $ifsc !== '' ? $ifsc : null;
    $upiNull    = $upi !== '' ? $upi : null;

    $stmt->bind_param("isssss", $userId, $pref, $holderNull, $accNull, $ifscNull, $upiNull);
    if ($stmt->execute()) {
        $stmt->close();
        echo json_encode([
            'status' => 'success',
            'message' => 'Withdrawal account settings saved successfully',
            'account' => [
                'user_id' => $userId,
                'preferred_method' => $pref,
                'account_holder_name' => $holderNull,
                'bank_account_number' => $accNull,
                'ifsc_code' => $ifscNull,
                'upi_id' => $upiNull,
            ]
        ]);
    } else {
        $stmt->close();
        echo json_encode(['status' => 'error', 'message' => 'Failed to save withdrawal settings']);
    }
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unsupported request method']);
