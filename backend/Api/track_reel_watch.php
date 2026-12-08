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
$userId     = intval($_POST['user_id'] ?? $data['user_id'] ?? 0);
$postId     = intval($_POST['post_id'] ?? $data['post_id'] ?? 0);
$durationMs = intval($_POST['duration_ms'] ?? $data['duration_ms'] ?? 0);
$watchedMs  = intval($_POST['watched_ms'] ?? $data['watched_ms'] ?? 0);

$user = lc_verify_active_user($con, $userId);
if (!$user) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
    exit;
}

if ($postId <= 0 || $durationMs < 1000 || $durationMs > 3600000) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid reel or duration payload']);
    exit;
}

// Verify post exists, is not suspended, and is actually a video reel
$stmtPost = $con->prepare("SELECT id, user_id, media, is_suspended FROM tbl_posts WHERE id = ? LIMIT 1");
if (!$stmtPost) {
    echo json_encode(['status' => 'error', 'message' => 'Server query error']);
    exit;
}
$stmtPost->bind_param("i", $postId);
$stmtPost->execute();
$resPost = $stmtPost->get_result();
$postRow = $resPost ? $resPost->fetch_assoc() : null;
$stmtPost->close();

if (!$postRow || intval($postRow['is_suspended'] ?? 0) === 1) {
    echo json_encode(['status' => 'error', 'message' => 'Reel not found or unavailable']);
    exit;
}

$mediaLower = strtolower((string)($postRow['media'] ?? ''));
$isVideoPost = (
    strpos($mediaLower, '.mp4') !== false ||
    strpos($mediaLower, '.mov') !== false ||
    strpos($mediaLower, '.m4v') !== false ||
    strpos($mediaLower, '.3gp') !== false ||
    strpos($mediaLower, '.mkv') !== false ||
    strpos($mediaLower, '.webm') !== false
);

if (!$isVideoPost) {
    echo json_encode(['status' => 'error', 'message' => 'Post is not a video reel']);
    exit;
}

// Enforce >= 50% watch duration securely on backend
$requiredMs = (int) ceil($durationMs * LC_MIN_WATCH_RATIO);
if ($watchedMs < $requiredMs) {
    echo json_encode([
        'status' => 'ignored',
        'newly_rewarded' => false,
        'message' => 'Minimum 50% watch duration not reached yet',
        'required_ms' => $requiredMs,
        'watched_ms' => $watchedMs
    ]);
    exit;
}

// Cap reported watched_ms to a sane upper bound for clean audit logs
$safeWatchedMs = min($watchedMs, $durationMs * 2);
$today = date('Y-m-d');
$reward = LC_REWARD_PER_REEL;

mysqli_begin_transaction($con);
try {
    // 1. Insert unique watch record (DB unique constraint guarantees 1 reward per reel per user)
    $stmtLog = $con->prepare("
        INSERT IGNORE INTO tbl_reel_watch_logs
            (user_id, post_id, watch_date, reel_duration_ms, watched_ms, coins_earned)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    if (!$stmtLog) {
        throw new Exception('Prepare log failed');
    }
    $stmtLog->bind_param("iisiid", $userId, $postId, $today, $durationMs, $safeWatchedMs, $reward);
    if (!$stmtLog->execute()) {
        throw new Exception('Insert log failed');
    }
    $insertedRows = $stmtLog->affected_rows;
    $stmtLog->close();

    // Ensure wallet exists and lock row
    lc_ensure_wallet_row($con, $userId);
    $stmtW = $con->prepare("SELECT balance, total_earned, total_reels_watched FROM tbl_lc_wallets WHERE user_id = ? FOR UPDATE");
    $stmtW->bind_param("i", $userId);
    $stmtW->execute();
    $wRow = $stmtW->get_result()->fetch_assoc();
    $stmtW->close();

    $newlyRewarded = ($insertedRows === 1);

    if ($newlyRewarded) {
        $newBalance = round((float)$wRow['balance'] + $reward, 4);
        $newEarned  = round((float)$wRow['total_earned'] + $reward, 4);
        $newCount   = intval($wRow['total_reels_watched']) + 1;

        $stmtUpd = $con->prepare("
            UPDATE tbl_lc_wallets
            SET balance = ?, total_earned = ?, total_reels_watched = ?
            WHERE user_id = ?
        ");
        $stmtUpd->bind_param("ddii", $newBalance, $newEarned, $newCount, $userId);
        if (!$stmtUpd->execute()) {
            throw new Exception('Wallet update failed');
        }
        $stmtUpd->close();

        $desc = "Reel #$postId watched (50%+ verified)";
        $refType = 'reel_reward';
        $txnType = 'credit';
        $stmtTxn = $con->prepare("
            INSERT INTO tbl_lc_transactions
                (user_id, type, amount, balance_after, reference_type, reference_id, description)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtTxn->bind_param("isddsis", $userId, $txnType, $reward, $newBalance, $refType, $postId, $desc);
        if (!$stmtTxn->execute()) {
            throw new Exception('Transaction log failed');
        }
        $stmtTxn->close();

        // Record creator reel view & 0.01 LC earning if creator is monetized
        lc_record_creator_reel_views($con, $userId, [$postId => intval($postRow['user_id'] ?? 0)]);
    } else {
        $newBalance = round((float)$wRow['balance'], 4);
        $newEarned  = round((float)$wRow['total_earned'], 4);
        $newCount   = intval($wRow['total_reels_watched']);
    }

    mysqli_commit($con);

    $todayCount = lc_get_today_watch_count($con, $userId);

    echo json_encode([
        'status' => 'success',
        'newly_rewarded' => $newlyRewarded,
        'coins_earned' => $newlyRewarded ? $reward : 0,
        'balance' => round($newBalance, 2),
        'balance_exact' => number_format($newBalance, 4, '.', ''),
        'total_earned' => number_format($newEarned, 4, '.', ''),
        'total_reels_watched' => $newCount,
        'today_reels_watched' => $todayCount,
    ]);
} catch (Throwable $e) {
    mysqli_rollback($con);
    error_log('[track_reel_watch Error] ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'Failed to record reel watch reward']);
}
