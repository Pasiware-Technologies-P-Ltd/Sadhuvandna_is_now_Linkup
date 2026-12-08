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
$userId  = intval($_POST['user_id'] ?? $data['user_id'] ?? 0);
$enabledRaw = $_POST['enabled'] ?? $data['enabled'] ?? null;
$enable = ($enabledRaw === true || $enabledRaw === 1 || $enabledRaw === '1' || $enabledRaw === 'true') ? 1 : 0;

$user = lc_verify_active_user($con, $userId);
if (!$user) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
    exit;
}

$followersCount = lc_get_followers_count($con, $userId);
$minFollowers   = LC_MIN_MONETIZATION_FOLLOWERS;

$manualEligible = false;
$stmtChk = $con->prepare("SELECT manual_eligible FROM tbl_creator_monetization WHERE user_id = ? LIMIT 1");
if ($stmtChk) {
    $stmtChk->bind_param("i", $userId);
    $stmtChk->execute();
    $rowChk = $stmtChk->get_result()->fetch_assoc();
    $manualEligible = ($rowChk && intval($rowChk['manual_eligible'] ?? 0) === 1);
    $stmtChk->close();
}

$isEligible = ($followersCount >= $minFollowers) || $manualEligible;

if ($enable === 1 && !$isEligible) {
    echo json_encode([
        'status' => 'error',
        'message' => "Minimum {$minFollowers} followers required to monetize your profile (Current: {$followersCount})",
        'followers_count' => $followersCount,
        'min_followers' => $minFollowers,
        'manual_eligible' => false,
        'eligible' => false,
    ]);
    exit;
}

if ($enable === 1) {
    $stmt = $con->prepare("
        INSERT INTO tbl_creator_monetization (user_id, is_enabled, followers_snapshot, enabled_at)
        VALUES (?, 1, ?, NOW())
        ON DUPLICATE KEY UPDATE
            is_enabled = 1,
            followers_snapshot = VALUES(followers_snapshot),
            enabled_at = COALESCE(enabled_at, NOW()),
            disabled_at = NULL
    ");
    $stmt->bind_param("ii", $userId, $followersCount);
} else {
    $stmt = $con->prepare("
        INSERT INTO tbl_creator_monetization (user_id, is_enabled, followers_snapshot, disabled_at)
        VALUES (?, 0, ?, NOW())
        ON DUPLICATE KEY UPDATE
            is_enabled = 0,
            followers_snapshot = VALUES(followers_snapshot),
            disabled_at = NOW()
    ");
    $stmt->bind_param("ii", $userId, $followersCount);
}

if (!$stmt || !$stmt->execute()) {
    echo json_encode(['status' => 'error', 'message' => 'Failed to update monetization status']);
    exit;
}
$stmt->close();

// Also check payout account setup completeness
$stmtAcc = $con->prepare("SELECT * FROM tbl_withdrawal_accounts WHERE user_id = ? LIMIT 1");
$stmtAcc->bind_param("i", $userId);
$stmtAcc->execute();
$accRow = $stmtAcc->get_result()->fetch_assoc();
$stmtAcc->close();

echo json_encode([
    'status' => 'success',
    'is_enabled' => ($enable === 1),
    'followers_count' => $followersCount,
    'min_followers' => $minFollowers,
    'manual_eligible' => $manualEligible,
    'eligible' => $isEligible,
    'account_setup_complete' => lc_is_payout_account_ready($accRow),
    'message' => $enable === 1
        ? 'Profile monetization activated! Complete your UPI/Bank account setup below.'
        : 'Profile monetization paused.',
]);
