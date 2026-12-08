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
$selectedDate = trim((string)($_GET['date'] ?? $_POST['date'] ?? date('Y-m-d')));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

$user = lc_verify_active_user($con, $userId);
if (!$user) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
    exit;
}

$wallet = lc_ensure_wallet_row($con, $userId);
$todayCount = lc_get_today_watch_count($con, $userId);

// 1. Daily summary (most recent 90 days where user watched reels)
$dailySummary = [];
$stmtDaily = $con->prepare("
    SELECT watch_date, COUNT(*) AS reels_count, ROUND(SUM(coins_earned), 4) AS coins_earned
    FROM tbl_reel_watch_logs
    WHERE user_id = ?
    GROUP BY watch_date
    ORDER BY watch_date DESC
    LIMIT 90
");
if ($stmtDaily) {
    $stmtDaily->bind_param("i", $userId);
    $stmtDaily->execute();
    $resDaily = $stmtDaily->get_result();
    while ($row = $resDaily->fetch_assoc()) {
        $dailySummary[] = [
            'watch_date' => $row['watch_date'],
            'reels_count' => intval($row['reels_count']),
            'coins_earned' => number_format((float)$row['coins_earned'], 2, '.', ''),
        ];
    }
    $stmtDaily->close();
}

// 2. Reels watched on the selected date
$watchedReels = [];
$selectedCount = 0;
$selectedCoins = 0.0;

$stmtList = $con->prepare("
    SELECT l.id, l.post_id, l.watch_date, l.reel_duration_ms, l.watched_ms, l.coins_earned, l.created_at,
           p.status AS description, p.media, m.name AS creator_name, m.profile_photo AS creator_photo
    FROM tbl_reel_watch_logs l
    LEFT JOIN tbl_posts p ON l.post_id = p.id
    LEFT JOIN tbl_members m ON p.user_id = m.id
    WHERE l.user_id = ? AND l.watch_date = ?
    ORDER BY l.id DESC
    LIMIT 200
");
if ($stmtList) {
    $stmtList->bind_param("is", $userId, $selectedDate);
    $stmtList->execute();
    $resList = $stmtList->get_result();
    while ($r = $resList->fetch_assoc()) {
        $mediaArr = [];
        if (!empty($r['media'])) {
            $decoded = json_decode($r['media'], true);
            $mediaArr = is_array($decoded) ? $decoded : explode(',', $r['media']);
        }
        $selectedCount++;
        $selectedCoins += (float)$r['coins_earned'];

        $watchedReels[] = [
            'id' => intval($r['id']),
            'post_id' => intval($r['post_id']),
            'watch_date' => $r['watch_date'],
            'description' => $r['description'] ?: 'Reel #' . $r['post_id'],
            'creator_name' => $r['creator_name'] ?: 'Creator',
            'creator_photo' => $r['creator_photo'] ?: null,
            'media' => $mediaArr,
            'reel_duration_ms' => intval($r['reel_duration_ms']),
            'watched_ms' => intval($r['watched_ms']),
            'coins_earned' => number_format((float)$r['coins_earned'], 2, '.', ''),
            'watched_at' => date('h:i A', strtotime($r['created_at'])),
        ];
    }
    $stmtList->close();
}

echo json_encode([
    'status' => 'success',
    'total_reels_watched' => intval($wallet['total_reels_watched']),
    'today_reels_watched' => $todayCount,
    'balance' => number_format((float)$wallet['balance'], 2, '.', ''),
    'total_earned' => number_format((float)$wallet['total_earned'], 2, '.', ''),
    'selected_date' => $selectedDate,
    'selected_date_count' => $selectedCount,
    'selected_date_coins' => number_format($selectedCoins, 2, '.', ''),
    'daily_summary' => $dailySummary,
    'watched_reels' => $watchedReels,
]);
