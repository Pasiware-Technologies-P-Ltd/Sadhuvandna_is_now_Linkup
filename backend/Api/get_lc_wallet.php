<?php
include 'headers.php';
require_once 'connection.php';
require_once 'lc_reward_helper.php';

if (!$con) {
    echo json_encode(['status' => 'error', 'message' => 'Database connection failed']);
    exit;
}

ensure_lc_reward_tables($con);

$userId = intval($_GET['user_id'] ?? $_POST['user_id'] ?? 0);
$user = lc_verify_active_user($con, $userId);
if (!$user) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
    exit;
}

$wallet = lc_ensure_wallet_row($con, $userId);
$todayCount = lc_get_today_watch_count($con, $userId);

$balance = (float)$wallet['balance'];
$pending = (float)$wallet['pending_withdrawal'];
$earned  = (float)$wallet['total_earned'];
$withdrawn = (float)$wallet['total_withdrawn'];

// Fetch saved withdrawal account settings
$savedAccount = null;
$stmtAcc = $con->prepare("SELECT * FROM tbl_withdrawal_accounts WHERE user_id = ? LIMIT 1");
if ($stmtAcc) {
    $stmtAcc->bind_param("i", $userId);
    $stmtAcc->execute();
    $resAcc = $stmtAcc->get_result();
    if ($resAcc && $resAcc->num_rows > 0) {
        $savedAccount = $resAcc->fetch_assoc();
    }
    $stmtAcc->close();
}

// Fetch recent transactions
$transactions = [];
$stmtTxn = $con->prepare("
    SELECT id, type, amount, balance_after, reference_type, reference_id, description, created_at
    FROM tbl_lc_transactions
    WHERE user_id = ?
    ORDER BY id DESC
    LIMIT 60
");
if ($stmtTxn) {
    $stmtTxn->bind_param("i", $userId);
    $stmtTxn->execute();
    $resTxn = $stmtTxn->get_result();
    while ($t = $resTxn->fetch_assoc()) {
        $transactions[] = [
            'id' => intval($t['id']),
            'type' => $t['type'],
            'amount' => number_format((float)$t['amount'], 2, '.', ''),
            'amount_exact' => number_format((float)$t['amount'], 4, '.', ''),
            'balance_after' => number_format((float)$t['balance_after'], 2, '.', ''),
            'reference_type' => $t['reference_type'],
            'description' => $t['description'],
            'created_at' => $t['created_at'],
            'date_formatted' => date('d M Y, h:i A', strtotime($t['created_at'])),
        ];
    }
    $stmtTxn->close();
}

// Fetch withdrawal requests
$withdrawals = [];
$stmtWd = $con->prepare("
    SELECT id, request_code, amount, payment_method, account_holder_name, bank_account_number,
           ifsc_code, upi_id, status, transaction_ref, admin_remarks, created_at, paid_at
    FROM tbl_withdrawal_requests
    WHERE user_id = ? AND deleted_at IS NULL
    ORDER BY id DESC
    LIMIT 50
");
if ($stmtWd) {
    $stmtWd->bind_param("i", $userId);
    $stmtWd->execute();
    $resWd = $stmtWd->get_result();
    while ($w = $resWd->fetch_assoc()) {
        $withdrawals[] = [
            'id' => intval($w['id']),
            'request_code' => $w['request_code'],
            'amount' => number_format((float)$w['amount'], 2, '.', ''),
            'payment_method' => $w['payment_method'],
            'account_holder_name' => $w['account_holder_name'],
            'bank_account_number' => $w['bank_account_number'],
            'ifsc_code' => $w['ifsc_code'],
            'upi_id' => $w['upi_id'],
            'status' => $w['status'],
            'transaction_ref' => $w['transaction_ref'],
            'admin_remarks' => $w['admin_remarks'],
            'created_at' => $w['created_at'],
            'date_formatted' => date('d M Y, h:i A', strtotime($w['created_at'])),
            'paid_at' => $w['paid_at'],
        ];
    }
    $stmtWd->close();
}

echo json_encode([
    'status' => 'success',
    'wallet' => [
        'balance' => round($balance, 2),
        'balance_exact' => number_format($balance, 4, '.', ''),
        'pending_withdrawal' => round($pending, 2),
        'total_earned' => round($earned, 2),
        'total_earned_exact' => number_format($earned, 4, '.', ''),
        'total_withdrawn' => round($withdrawn, 2),
        'total_reels_watched' => intval($wallet['total_reels_watched']),
        'today_reels_watched' => $todayCount,
        'min_withdrawal' => LC_MIN_WITHDRAWAL,
        'reward_per_reel' => LC_REWARD_PER_REEL,
        'can_withdraw' => ($balance >= LC_MIN_WITHDRAWAL),
    ],
    'saved_account' => $savedAccount,
    'transactions' => $transactions,
    'withdrawals' => $withdrawals,
]);
