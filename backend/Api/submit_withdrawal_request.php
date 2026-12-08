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
$userId = intval($_POST['user_id'] ?? $data['user_id'] ?? 0);
$rawAmount = $_POST['amount'] ?? $data['amount'] ?? 0;
$requestedMethod = strtolower(trim((string)($_POST['payment_method'] ?? $data['payment_method'] ?? '')));

$user = lc_verify_active_user($con, $userId);
if (!$user) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
    exit;
}

if (!is_numeric($rawAmount)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid withdrawal amount']);
    exit;
}

$amount = round((float)$rawAmount, 2);
if ($amount < LC_MIN_WITHDRAWAL) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Minimum withdrawal amount is ₹' . LC_MIN_WITHDRAWAL . ' (' . LC_MIN_WITHDRAWAL . ' LC Coins).'
    ]);
    exit;
}

mysqli_begin_transaction($con);
try {
    lc_ensure_wallet_row($con, $userId);

    // 1. Lock wallet row to prevent concurrent double-withdrawal exploits
    $stmtW = $con->prepare("SELECT balance, pending_withdrawal FROM tbl_lc_wallets WHERE user_id = ? FOR UPDATE");
    $stmtW->bind_param("i", $userId);
    $stmtW->execute();
    $wRow = $stmtW->get_result()->fetch_assoc();
    $stmtW->close();

    $availBalance = round((float)$wRow['balance'], 4);
    if ($availBalance < LC_MIN_WITHDRAWAL) {
        throw new Exception('Your available balance must be at least ₹' . LC_MIN_WITHDRAWAL . ' to withdraw.');
    }
    if ($amount > $availBalance) {
        throw new Exception('Withdrawal amount exceeds your available balance (₹' . number_format($availBalance, 2) . ').');
    }

    // 2. Fetch saved withdrawal account settings
    $stmtAcc = $con->prepare("SELECT * FROM tbl_withdrawal_accounts WHERE user_id = ? LIMIT 1");
    $stmtAcc->bind_param("i", $userId);
    $stmtAcc->execute();
    $acc = $stmtAcc->get_result()->fetch_assoc();
    $stmtAcc->close();

    if (!$acc) {
        throw new Exception('Please configure your Withdrawal Account Settings before submitting a withdrawal request.');
    }

    $method = ($requestedMethod === 'bank' || $requestedMethod === 'upi')
        ? $requestedMethod
        : ($acc['preferred_method'] ?? 'upi');

    $holder = trim((string)($acc['account_holder_name'] ?? ''));
    $accNum = trim((string)($acc['bank_account_number'] ?? ''));
    $ifsc   = trim((string)($acc['ifsc_code'] ?? ''));
    $upi    = trim((string)($acc['upi_id'] ?? ''));

    if ($method === 'bank') {
        if ($holder === '' || $accNum === '' || $ifsc === '') {
            throw new Exception('Incomplete Bank Transfer details. Please update Withdrawal Account Settings.');
        }
    } else {
        if ($upi === '') {
            throw new Exception('UPI ID is missing. Please add your UPI ID in Withdrawal Account Settings.');
        }
    }

    // 3. Reserve / deduct requested amount from available balance immediately
    $newBalance = round($availBalance - $amount, 4);
    $newPending = round((float)$wRow['pending_withdrawal'] + $amount, 4);

    $stmtUpdW = $con->prepare("UPDATE tbl_lc_wallets SET balance = ?, pending_withdrawal = ? WHERE user_id = ?");
    $stmtUpdW->bind_param("ddi", $newBalance, $newPending, $userId);
    if (!$stmtUpdW->execute()) {
        throw new Exception('Failed to lock wallet balance');
    }
    $stmtUpdW->close();

    // 4. Create withdrawal request with snapshot of payout details
    $holderNull = $holder !== '' ? $holder : null;
    $accNull    = $accNum !== '' ? $accNum : null;
    $ifscNull   = $ifsc !== '' ? $ifsc : null;
    $upiNull    = $upi !== '' ? $upi : null;

    $stmtReq = $con->prepare("
        INSERT INTO tbl_withdrawal_requests
            (user_id, amount, payment_method, account_holder_name, bank_account_number, ifsc_code, upi_id, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending')
    ");
    $stmtReq->bind_param("idsssss", $userId, $amount, $method, $holderNull, $accNull, $ifscNull, $upiNull);
    if (!$stmtReq->execute()) {
        throw new Exception('Failed to create withdrawal request');
    }
    $reqId = $stmtReq->insert_id;
    $stmtReq->close();

    $reqCode = 'WD-' . date('Y') . '-' . str_pad((string)$reqId, 4, '0', STR_PAD_LEFT);
    $stmtCode = $con->prepare("UPDATE tbl_withdrawal_requests SET request_code = ? WHERE id = ?");
    $stmtCode->bind_param("si", $reqCode, $reqId);
    $stmtCode->execute();
    $stmtCode->close();

    // 5. Log transaction
    $methodLabel = ($method === 'bank') ? 'Bank Transfer' : 'UPI';
    $desc = "Withdrawal request {$reqCode} ({$methodLabel})";
    $refType = 'withdrawal_request';
    $txnType = 'debit';
    $stmtTxn = $con->prepare("
        INSERT INTO tbl_lc_transactions
            (user_id, type, amount, balance_after, reference_type, reference_id, description)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtTxn->bind_param("isddsis", $userId, $txnType, $amount, $newBalance, $refType, $reqId, $desc);
    if (!$stmtTxn->execute()) {
        throw new Exception('Failed to record transaction');
    }
    $stmtTxn->close();

    mysqli_commit($con);

    echo json_encode([
        'status' => 'success',
        'message' => "Withdrawal request {$reqCode} submitted successfully!",
        'request_code' => $reqCode,
        'amount' => number_format($amount, 2, '.', ''),
        'new_balance' => round($newBalance, 2),
        'pending_withdrawal' => round($newPending, 2),
    ]);
} catch (Throwable $e) {
    mysqli_rollback($con);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage()
    ]);
}
