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
$watches = $data['watches'] ?? [];

if (!is_array($watches) && isset($_POST['watches'])) {
    $decoded = json_decode((string)$_POST['watches'], true);
    if (is_array($decoded)) $watches = $decoded;
}

$user = lc_verify_active_user($con, $userId);
if (!$user) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
    exit;
}

if (!is_array($watches) || count($watches) === 0) {
    $wallet = lc_ensure_wallet_row($con, $userId);
    echo json_encode([
        'status' => 'success',
        'newly_rewarded_count' => 0,
        'coins_earned' => 0,
        'balance' => round((float)$wallet['balance'], 2),
        'total_earned' => round((float)$wallet['total_earned'], 2),
        'total_reels_watched' => intval($wallet['total_reels_watched']),
        'today_reels_watched' => lc_get_today_watch_count($con, $userId),
    ]);
    exit;
}

// Cap batch size to 100 items per request
$watches = array_slice($watches, 0, 100);

// Deduplicate by post_id cleanly before querying DB
$normalized = [];
foreach ($watches as $item) {
    if (!is_array($item)) continue;
    $pid = intval($item['post_id'] ?? 0);
    $dur = intval($item['duration_ms'] ?? 0);
    $wat = intval($item['watched_ms'] ?? 0);
    $wDate = trim((string)($item['watch_date'] ?? date('Y-m-d')));

    if ($pid <= 0 || $dur < 1000 || $dur > 3600000) continue;
    if ($wat < (int)ceil($dur * LC_MIN_WATCH_RATIO)) continue;

    // Accept watch_date only if valid YYYY-MM-DD within [today - 14 days, today]
    $today = date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $wDate) || $wDate > $today || $wDate < date('Y-m-d', strtotime('-14 days'))) {
        $wDate = $today;
    }

    if (!isset($normalized[$pid])) {
        $normalized[$pid] = [
            'post_id' => $pid,
            'duration_ms' => $dur,
            'watched_ms' => min($wat, $dur * 2),
            'watch_date' => $wDate,
        ];
    }
}

if (empty($normalized)) {
    $wallet = lc_ensure_wallet_row($con, $userId);
    echo json_encode([
        'status' => 'success',
        'newly_rewarded_count' => 0,
        'coins_earned' => 0,
        'balance' => round((float)$wallet['balance'], 2),
        'total_earned' => round((float)$wallet['total_earned'], 2),
        'total_reels_watched' => intval($wallet['total_reels_watched']),
        'today_reels_watched' => lc_get_today_watch_count($con, $userId),
    ]);
    exit;
}

// Single bulk query to validate all post_ids exist and are active video reels
$postIds = array_keys($normalized);
$placeholders = implode(',', array_fill(0, count($postIds), '?'));
$types = str_repeat('i', count($postIds));
$validPosts = [];

$stmtPosts = $con->prepare("SELECT id, user_id, media, is_suspended FROM tbl_posts WHERE id IN ($placeholders)");
if ($stmtPosts) {
    $stmtPosts->bind_param($types, ...$postIds);
    $stmtPosts->execute();
    $resPosts = $stmtPosts->get_result();
    while ($p = $resPosts->fetch_assoc()) {
        if (intval($p['is_suspended'] ?? 0) === 1) continue;
        $mediaLower = strtolower((string)($p['media'] ?? ''));
        $isVid = (
            strpos($mediaLower, '.mp4') !== false ||
            strpos($mediaLower, '.mov') !== false ||
            strpos($mediaLower, '.m4v') !== false ||
            strpos($mediaLower, '.3gp') !== false ||
            strpos($mediaLower, '.mkv') !== false ||
            strpos($mediaLower, '.webm') !== false
        );
        if ($isVid) {
            $validPosts[intval($p['id'])] = intval($p['user_id'] ?? 0);
        }
    }
    $stmtPosts->close();
}

$rewardPerReel = LC_REWARD_PER_REEL;
$creditedCount = 0;

mysqli_begin_transaction($con);
try {
    lc_ensure_wallet_row($con, $userId);
    $stmtW = $con->prepare("SELECT balance, total_earned, total_reels_watched FROM tbl_lc_wallets WHERE user_id = ? FOR UPDATE");
    $stmtW->bind_param("i", $userId);
    $stmtW->execute();
    $wRow = $stmtW->get_result()->fetch_assoc();
    $stmtW->close();

    $stmtLog = $con->prepare("
        INSERT IGNORE INTO tbl_reel_watch_logs
            (user_id, post_id, watch_date, reel_duration_ms, watched_ms, coins_earned)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    if (!$stmtLog) {
        throw new Exception('Prepare batch log failed');
    }

    $newlyWatchedPostToCreator = [];
    foreach ($normalized as $pid => $item) {
        if (!isset($validPosts[$pid])) continue;
        $stmtLog->bind_param(
            "iisiid",
            $userId,
            $pid,
            $item['watch_date'],
            $item['duration_ms'],
            $item['watched_ms'],
            $rewardPerReel
        );
        if ($stmtLog->execute() && $stmtLog->affected_rows === 1) {
            $creditedCount++;
            $newlyWatchedPostToCreator[$pid] = $validPosts[$pid];
        }
    }
    $stmtLog->close();

    $totalCoinsAdded = round($creditedCount * $rewardPerReel, 4);
    $newBalance = round((float)$wRow['balance'] + $totalCoinsAdded, 4);
    $newEarned  = round((float)$wRow['total_earned'] + $totalCoinsAdded, 4);
    $newCount   = intval($wRow['total_reels_watched']) + $creditedCount;

    if ($creditedCount > 0) {
        $stmtUpd = $con->prepare("
            UPDATE tbl_lc_wallets
            SET balance = ?, total_earned = ?, total_reels_watched = ?
            WHERE user_id = ?
        ");
        $stmtUpd->bind_param("ddii", $newBalance, $newEarned, $newCount, $userId);
        if (!$stmtUpd->execute()) {
            throw new Exception('Wallet batch update failed');
        }
        $stmtUpd->close();

        $desc = $creditedCount === 1
            ? "1 reel watched (50%+ verified)"
            : "{$creditedCount} reels watched (50%+ verified)";
        $refType = 'reel_reward';
        $txnType = 'credit';
        $refId = $creditedCount;

        $stmtTxn = $con->prepare("
            INSERT INTO tbl_lc_transactions
                (user_id, type, amount, balance_after, reference_type, reference_id, description)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtTxn->bind_param("isddsis", $userId, $txnType, $totalCoinsAdded, $newBalance, $refType, $refId, $desc);
        if (!$stmtTxn->execute()) {
            throw new Exception('Batch transaction log failed');
        }
        $stmtTxn->close();

        // Record unique reel views & credit 0.01 LC/view to monetized creators
        lc_record_creator_reel_views($con, $userId, $newlyWatchedPostToCreator);
    }

    mysqli_commit($con);

    echo json_encode([
        'status' => 'success',
        'newly_rewarded_count' => $creditedCount,
        'coins_earned' => $totalCoinsAdded,
        'balance' => round($newBalance, 2),
        'balance_exact' => number_format($newBalance, 4, '.', ''),
        'total_earned' => round($newEarned, 2),
        'total_reels_watched' => $newCount,
        'today_reels_watched' => lc_get_today_watch_count($con, $userId),
    ]);
} catch (Throwable $e) {
    mysqli_rollback($con);
    error_log('[track_reel_watch_batch Error] ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'Failed to process reel watch batch']);
}
