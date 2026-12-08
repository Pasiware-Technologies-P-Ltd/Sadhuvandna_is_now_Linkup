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
$userId = intval($_GET['user_id'] ?? $_POST['user_id'] ?? $data['user_id'] ?? 0);

$user = lc_verify_active_user($con, $userId);
if (!$user) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
    exit;
}

$followersCount = lc_get_followers_count($con, $userId);
$minFollowers   = LC_MIN_MONETIZATION_FOLLOWERS;

// Fetch or initialize creator monetization row
$stmtMon = $con->prepare("SELECT * FROM tbl_creator_monetization WHERE user_id = ? LIMIT 1");
$stmtMon->bind_param("i", $userId);
$stmtMon->execute();
$monRow = $stmtMon->get_result()->fetch_assoc();
$stmtMon->close();

$isEnabled      = $monRow ? (intval($monRow['is_enabled']) === 1) : false;
$manualEligible = $monRow ? (intval($monRow['manual_eligible'] ?? 0) === 1) : false;
$eligible       = ($followersCount >= $minFollowers) || $manualEligible;

// Ensure payout account state is known
$stmtAcc = $con->prepare("SELECT * FROM tbl_withdrawal_accounts WHERE user_id = ? LIMIT 1");
$stmtAcc->bind_param("i", $userId);
$stmtAcc->execute();
$accRow = $stmtAcc->get_result()->fetch_assoc();
$stmtAcc->close();

$accountSetupComplete = lc_is_payout_account_ready($accRow);
$wallet = lc_ensure_wallet_row($con, $userId);

// Fetch allotted brand promotions
$promotions = [];
$stmtPromo = $con->prepare("
    SELECT id, promo_code, brand_name, campaign_title, promotion_details,
           payout_amount, status, proof_link, creator_note, admin_note,
           accepted_at, declined_at, submitted_at, credited_at, created_at
    FROM tbl_brand_promotions
    WHERE user_id = ? AND deleted_at IS NULL
    ORDER BY created_at DESC
    LIMIT 60
");
if ($stmtPromo) {
    $stmtPromo->bind_param("i", $userId);
    $stmtPromo->execute();
    $resPromo = $stmtPromo->get_result();
    while ($p = $resPromo->fetch_assoc()) {
        $p['id'] = intval($p['id']);
        $p['payout_amount'] = round((float)$p['payout_amount'], 2);
        $promotions[] = $p;
    }
    $stmtPromo->close();
}

// Fetch creator's reels & view earnings breakdown
$reelsList = [];
$totalAllReelViews = 0;
$stmtReels = $con->prepare("
    SELECT p.id AS post_id, p.status AS caption, p.media, p.created_at,
           COALESCE(rs.total_views, 0) AS total_views,
           COALESCE(rs.monetized_views, 0) AS monetized_views,
           COALESCE(rs.coins_earned, 0) AS coins_earned
    FROM tbl_posts p
    LEFT JOIN tbl_reel_stats rs ON rs.post_id = p.id
    WHERE p.user_id = ?
      AND (p.is_suspended IS NULL OR p.is_suspended = 0)
      AND (
          LOWER(p.media) LIKE '%.mp4%' OR
          LOWER(p.media) LIKE '%.mov%' OR
          LOWER(p.media) LIKE '%.m4v%' OR
          LOWER(p.media) LIKE '%.3gp%' OR
          LOWER(p.media) LIKE '%.mkv%' OR
          LOWER(p.media) LIKE '%.webm%'
      )
    ORDER BY p.created_at DESC
    LIMIT 40
");
if ($stmtReels) {
    $stmtReels->bind_param("i", $userId);
    $stmtReels->execute();
    $resReels = $stmtReels->get_result();
    while ($r = $resReels->fetch_assoc()) {
        $tv = intval($r['total_views']);
        $mv = intval($r['monetized_views']);
        $totalAllReelViews += $tv;
        $reelsList[] = [
            'post_id' => intval($r['post_id']),
            'caption' => (string)($r['caption'] ?? ''),
            'media' => (string)($r['media'] ?? ''),
            'created_at' => $r['created_at'],
            'total_views' => $tv,
            'monetized_views' => $mv,
            'coins_earned' => round((float)$r['coins_earned'], 4),
        ];
    }
    $stmtReels->close();
}

echo json_encode([
    'status' => 'success',
    'followers_count' => $followersCount,
    'min_followers' => $minFollowers,
    'manual_eligible' => $manualEligible,
    'eligible' => $eligible,
    'rate_per_view' => LC_CREATOR_REWARD_PER_VIEW,
    'monetization' => [
        'is_enabled' => $isEnabled,
        'enabled_at' => $monRow['enabled_at'] ?? null,
        'total_monetized_views' => intval($monRow['total_monetized_views'] ?? 0),
        'total_all_reel_views' => $totalAllReelViews,
        'reel_views_earned' => round((float)($monRow['reel_views_earned'] ?? 0), 4),
        'brand_promo_earned' => round((float)($monRow['brand_promo_earned'] ?? 0), 4),
    ],
    'account_setup_complete' => $accountSetupComplete,
    'payout_account' => $accRow ?: [
        'user_id' => $userId,
        'preferred_method' => 'upi',
        'account_holder_name' => '',
        'bank_account_number' => '',
        'ifsc_code' => '',
        'upi_id' => '',
    ],
    'wallet' => [
        'balance' => round((float)$wallet['balance'], 2),
        'balance_exact' => number_format((float)$wallet['balance'], 4, '.', ''),
        'total_earned' => round((float)$wallet['total_earned'], 2),
        'total_withdrawn' => round((float)$wallet['total_withdrawn'], 2),
        'min_withdrawal' => LC_MIN_WITHDRAWAL,
    ],
    'promotions' => $promotions,
    'reels' => $reelsList,
]);
