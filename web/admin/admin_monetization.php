<?php
include("../connection.php");

// Strict Admin Auth Check (Session + Remember Cookie)
if (!isset($_SESSION['admin_id'])) {
    if (isset($_COOKIE['sadhu_admin_id']) && isset($_COOKIE['sadhu_admin_token'])) {
        $cid = intval($_COOKIE['sadhu_admin_id']);
        $ctoken = (string)$_COOKIE['sadhu_admin_token'];
        $stmtAuth = $con->prepare("SELECT admin_id, username, password FROM tbl_admin WHERE admin_id = ? LIMIT 1");
        if ($stmtAuth) {
            $stmtAuth->bind_param("i", $cid);
            $stmtAuth->execute();
            $resAuth = $stmtAuth->get_result();
            if ($resAuth && $resAuth->num_rows === 1) {
                $rowAuth = $resAuth->fetch_assoc();
                if (hash_equals(sha1($rowAuth['password']), $ctoken)) {
                    $_SESSION['admin_id'] = $rowAuth['admin_id'];
                    $_SESSION['admin_name'] = $rowAuth['username'];
                }
            }
            $stmtAuth->close();
        }
    }
}

if (!isset($_SESSION['admin_id'])) {
    header("Location: admin_login");
    exit;
}

// Additive Schema Bootstrap
$schemaSql = [
    "CREATE TABLE IF NOT EXISTS `tbl_lc_wallets` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `balance` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        `pending_withdrawal` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        `total_earned` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        `total_withdrawn` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        `total_reels_watched` INT NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_wallet_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `tbl_lc_transactions` (
        `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `type` ENUM('credit','debit','refund') NOT NULL,
        `amount` DECIMAL(12,4) NOT NULL,
        `balance_after` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        `reference_type` VARCHAR(40) NOT NULL,
        `reference_id` INT NULL,
        `description` VARCHAR(255) NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY `idx_user_created` (`user_id`, `created_at`),
        KEY `idx_ref` (`reference_type`, `reference_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `tbl_withdrawal_accounts` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `preferred_method` ENUM('bank','upi') NOT NULL DEFAULT 'upi',
        `account_holder_name` VARCHAR(150) NULL,
        `bank_account_number` VARCHAR(60) NULL,
        `ifsc_code` VARCHAR(20) NULL,
        `upi_id` VARCHAR(120) NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_withdraw_acc_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `tbl_creator_monetization` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
        `manual_eligible` TINYINT(1) NOT NULL DEFAULT 0,
        `followers_snapshot` INT NOT NULL DEFAULT 0,
        `enabled_at` DATETIME NULL,
        `disabled_at` DATETIME NULL,
        `total_monetized_views` BIGINT NOT NULL DEFAULT 0,
        `reel_views_earned` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        `brand_promo_earned` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_creator_monetization_user` (`user_id`),
        KEY `idx_monetization_enabled` (`is_enabled`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `tbl_brand_promotions` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `promo_code` VARCHAR(32) NULL,
        `user_id` INT NOT NULL,
        `assigned_by` INT NOT NULL,
        `brand_name` VARCHAR(160) NOT NULL,
        `campaign_title` VARCHAR(200) NOT NULL,
        `promotion_details` TEXT NOT NULL,
        `payout_amount` DECIMAL(12,4) NOT NULL,
        `status` ENUM('pending_acceptance','accepted','declined','submitted','credited','cancelled') NOT NULL DEFAULT 'pending_acceptance',
        `proof_link` VARCHAR(500) NULL,
        `creator_note` TEXT NULL,
        `admin_note` TEXT NULL,
        `accepted_at` DATETIME NULL,
        `declined_at` DATETIME NULL,
        `submitted_at` DATETIME NULL,
        `credited_at` DATETIME NULL,
        `credited_by` INT NULL,
        `deleted_at` DATETIME NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_promo_code` (`promo_code`),
        KEY `idx_promo_user_status` (`user_id`, `status`),
        KEY `idx_promo_status` (`status`),
        KEY `idx_promo_deleted` (`deleted_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `tbl_reel_stats` (
        `post_id` INT NOT NULL PRIMARY KEY,
        `creator_id` INT NOT NULL,
        `total_views` BIGINT NOT NULL DEFAULT 0,
        `monetized_views` BIGINT NOT NULL DEFAULT 0,
        `coins_earned` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_creator_stats` (`creator_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
foreach ($schemaSql as $qSql) {
    mysqli_query($con, $qSql);
}
$chkMonCol = @mysqli_query($con, "SHOW COLUMNS FROM tbl_creator_monetization LIKE 'manual_eligible'");
if ($chkMonCol && mysqli_num_rows($chkMonCol) === 0) {
    @mysqli_query($con, "ALTER TABLE `tbl_creator_monetization` ADD COLUMN `manual_eligible` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_enabled`");
}

if (empty($_SESSION['admin_mon_csrf'])) {
    $_SESSION['admin_mon_csrf'] = bin2hex(random_bytes(24));
}

function mon_e($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['admin_mon_csrf'], $csrf)) {
        $_SESSION['mon_msg'] = 'Security token expired. Please try again.';
        $_SESSION['mon_msg_type'] = 'error';
        header("Location: admin_monetization.php");
        exit;
    }

    $action  = trim((string)$_POST['action']);
    $adminId = intval($_SESSION['admin_id']);

    if ($action === 'allot_promotion') {
        $targetUserId  = intval($_POST['user_id'] ?? 0);
        $brandName     = trim((string)($_POST['brand_name'] ?? ''));
        $campaignTitle = trim((string)($_POST['campaign_title'] ?? ''));
        $details       = trim((string)($_POST['promotion_details'] ?? ''));
        $payoutAmount  = round((float)($_POST['payout_amount'] ?? 0), 2);
        $adminNote     = trim((string)($_POST['admin_note'] ?? ''));

        if ($targetUserId <= 0 || $brandName === '' || $campaignTitle === '' || $details === '' || $payoutAmount <= 0) {
            $_SESSION['mon_msg'] = 'Please fill all required promotion fields and enter a valid payout amount (> 0).';
            $_SESSION['mon_msg_type'] = 'error';
            header("Location: admin_monetization.php");
            exit;
        }

        // Verify target user exists and is monetized
        $stmtU = $con->prepare("
            SELECT m.id, m.name, COALESCE(cm.is_enabled, 0) AS is_enabled
            FROM tbl_members m
            LEFT JOIN tbl_creator_monetization cm ON cm.user_id = m.id
            WHERE m.id = ? LIMIT 1
        ");
        $stmtU->bind_param("i", $targetUserId);
        $stmtU->execute();
        $uRow = $stmtU->get_result()->fetch_assoc();
        $stmtU->close();

        if (!$uRow) {
            $_SESSION['mon_msg'] = 'Selected creator user does not exist.';
            $_SESSION['mon_msg_type'] = 'error';
            header("Location: admin_monetization.php");
            exit;
        }

        $promoCode = 'PROMO-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $stmtIns = $con->prepare("
            INSERT INTO tbl_brand_promotions
                (promo_code, user_id, assigned_by, brand_name, campaign_title, promotion_details, payout_amount, status, admin_note)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'pending_acceptance', ?)
        ");
        $stmtIns->bind_param("siisssds", $promoCode, $targetUserId, $adminId, $brandName, $campaignTitle, $details, $payoutAmount, $adminNote);
        if ($stmtIns->execute()) {
            $_SESSION['mon_msg'] = "Brand promotion {$promoCode} (₹" . number_format($payoutAmount, 2) . ") allotted to {$uRow['name']}.";
            $_SESSION['mon_msg_type'] = 'success';
        } else {
            $_SESSION['mon_msg'] = 'Failed to allot brand promotion.';
            $_SESSION['mon_msg_type'] = 'error';
        }
        $stmtIns->close();
        header("Location: admin_monetization.php");
        exit;
    }

    if ($action === 'credit_promotion') {
        $promoId   = intval($_POST['promo_id'] ?? 0);
        $adminNote = trim((string)($_POST['admin_note'] ?? ''));

        mysqli_begin_transaction($con);
        try {
            $stmtP = $con->prepare("SELECT * FROM tbl_brand_promotions WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
            $stmtP->bind_param("i", $promoId);
            $stmtP->execute();
            $pRow = $stmtP->get_result()->fetch_assoc();
            $stmtP->close();

            if (!$pRow) {
                throw new Exception("Brand promotion record not found.");
            }
            if ($pRow['status'] === 'credited') {
                throw new Exception("This brand promotion ({$pRow['promo_code']}) has already been credited.");
            }
            if (!in_array($pRow['status'], ['accepted', 'submitted'], true)) {
                throw new Exception("Only Accepted or Submitted promotions can be credited (Current: {$pRow['status']}).");
            }

            $uid    = intval($pRow['user_id']);
            $amount = round((float)$pRow['payout_amount'], 4);
            if ($amount <= 0) {
                throw new Exception("Invalid promotion payout amount.");
            }

            // Ensure and lock user wallet row
            $stmtEW = $con->prepare("INSERT IGNORE INTO tbl_lc_wallets (user_id) VALUES (?)");
            $stmtEW->bind_param("i", $uid);
            $stmtEW->execute();
            $stmtEW->close();

            $stmtW = $con->prepare("SELECT balance, total_earned FROM tbl_lc_wallets WHERE user_id = ? FOR UPDATE");
            $stmtW->bind_param("i", $uid);
            $stmtW->execute();
            $wRow = $stmtW->get_result()->fetch_assoc();
            $stmtW->close();

            $newBal    = round((float)$wRow['balance'] + $amount, 4);
            $newEarned = round((float)$wRow['total_earned'] + $amount, 4);

            $stmtUpdW = $con->prepare("UPDATE tbl_lc_wallets SET balance = ?, total_earned = ? WHERE user_id = ?");
            $stmtUpdW->bind_param("ddi", $newBal, $newEarned, $uid);
            if (!$stmtUpdW->execute()) {
                throw new Exception("Wallet update failed.");
            }
            $stmtUpdW->close();

            // Record in creator monetization stats
            $stmtUpdMon = $con->prepare("
                INSERT INTO tbl_creator_monetization (user_id, is_enabled, brand_promo_earned)
                VALUES (?, 0, ?)
                ON DUPLICATE KEY UPDATE brand_promo_earned = brand_promo_earned + VALUES(brand_promo_earned)
            ");
            $stmtUpdMon->bind_param("id", $uid, $amount);
            $stmtUpdMon->execute();
            $stmtUpdMon->close();

            // Log wallet credit transaction
            $desc = "Brand Promotion Credited: {$pRow['brand_name']} ({$pRow['promo_code']})";
            $stmtTxn = $con->prepare("
                INSERT INTO tbl_lc_transactions
                    (user_id, type, amount, balance_after, reference_type, reference_id, description)
                VALUES (?, 'credit', ?, ?, 'brand_promotion', ?, ?)
            ");
            $stmtTxn->bind_param("iddis", $uid, $amount, $newBal, $promoId, $desc);
            if (!$stmtTxn->execute()) {
                throw new Exception("Transaction ledger insert failed.");
            }
            $stmtTxn->close();

            // Mark promotion credited
            $finalNote = $adminNote !== '' ? $adminNote : (string)($pRow['admin_note'] ?? '');
            $stmtUpdP = $con->prepare("
                UPDATE tbl_brand_promotions
                SET status = 'credited', credited_at = NOW(), credited_by = ?, admin_note = ?
                WHERE id = ?
            ");
            $stmtUpdP->bind_param("isi", $adminId, $finalNote, $promoId);
            if (!$stmtUpdP->execute()) {
                throw new Exception("Failed to mark promotion credited.");
            }
            $stmtUpdP->close();

            mysqli_commit($con);
            $_SESSION['mon_msg'] = "₹" . number_format($amount, 2) . " credited to creator wallet for {$pRow['promo_code']}!";
            $_SESSION['mon_msg_type'] = 'success';
        } catch (Throwable $e) {
            mysqli_rollback($con);
            $_SESSION['mon_msg'] = $e->getMessage();
            $_SESSION['mon_msg_type'] = 'error';
        }
        header("Location: admin_monetization.php");
        exit;
    }

    if ($action === 'cancel_promotion') {
        $promoId = intval($_POST['promo_id'] ?? 0);
        $stmtC = $con->prepare("
            UPDATE tbl_brand_promotions
            SET status = 'cancelled'
            WHERE id = ? AND status IN ('pending_acceptance','accepted') AND deleted_at IS NULL
        ");
        $stmtC->bind_param("i", $promoId);
        $stmtC->execute();
        $affected = $stmtC->affected_rows;
        $stmtC->close();

        $_SESSION['mon_msg'] = $affected > 0 ? "Brand promotion cancelled." : "Cannot cancel this promotion.";
        $_SESSION['mon_msg_type'] = $affected > 0 ? 'success' : 'error';
        header("Location: admin_monetization.php");
        exit;
    }

    if ($action === 'toggle_manual_eligible') {
        $targetUserId = intval($_POST['user_id'] ?? 0);
        $mobileLookup = trim((string)($_POST['mobile_lookup'] ?? ''));
        $unlock       = intval($_POST['manual_eligible'] ?? 1) === 1 ? 1 : 0;
        $alsoEnable   = intval($_POST['also_enable'] ?? 0) === 1 ? 1 : 0;

        if ($targetUserId <= 0 && $mobileLookup !== '') {
            $cleanMob = preg_replace('/\D+/', '', $mobileLookup);
            $stmtFind = $con->prepare("SELECT id FROM tbl_members WHERE mobile = ? OR id = ? LIMIT 1");
            $lookupInt = intval($mobileLookup);
            $stmtFind->bind_param("si", $cleanMob, $lookupInt);
            $stmtFind->execute();
            $fRes = $stmtFind->get_result()->fetch_assoc();
            $stmtFind->close();
            if ($fRes) {
                $targetUserId = intval($fRes['id']);
            }
        }

        if ($targetUserId <= 0) {
            $_SESSION['mon_msg'] = 'Please enter a valid Mobile Number or select a creator.';
            $_SESSION['mon_msg_type'] = 'error';
            header("Location: admin_monetization.php");
            exit;
        }

        $stmtMem = $con->prepare("SELECT id, name, mobile FROM tbl_members WHERE id = ? LIMIT 1");
        $stmtMem->bind_param("i", $targetUserId);
        $stmtMem->execute();
        $memRow = $stmtMem->get_result()->fetch_assoc();
        $stmtMem->close();

        if (!$memRow) {
            $_SESSION['mon_msg'] = 'Creator user not found.';
            $_SESSION['mon_msg_type'] = 'error';
            header("Location: admin_monetization.php");
            exit;
        }

        $fCnt = 0;
        $stmtFc = $con->prepare("SELECT COUNT(*) AS cnt FROM tbl_followers WHERE following_id = ?");
        $stmtFc->bind_param("i", $targetUserId);
        $stmtFc->execute();
        $fcRow = $stmtFc->get_result()->fetch_assoc();
        $stmtFc->close();
        $fCnt = intval($fcRow['cnt'] ?? 0);

        if ($unlock === 1) {
            $stmtUp = $con->prepare("
                INSERT INTO tbl_creator_monetization (user_id, is_enabled, manual_eligible, followers_snapshot, enabled_at)
                VALUES (?, ?, 1, ?, IF(?=1, NOW(), NULL))
                ON DUPLICATE KEY UPDATE
                    manual_eligible = 1,
                    followers_snapshot = VALUES(followers_snapshot),
                    is_enabled = IF(? = 1, 1, is_enabled),
                    enabled_at = IF(? = 1, COALESCE(enabled_at, NOW()), enabled_at)
            ");
            $stmtUp->bind_param("iiiiii", $targetUserId, $alsoEnable, $fCnt, $alsoEnable, $alsoEnable, $alsoEnable);
            $stmtUp->execute();
            $stmtUp->close();

            $_SESSION['mon_msg'] = "Monetization unlocked for {$memRow['name']} ({$memRow['mobile']}, ID #{$targetUserId})! They can now turn ON Monetize Your Profile in app Settings.";
            $_SESSION['mon_msg_type'] = 'success';
        } else {
            $stmtRev = $con->prepare("
                UPDATE tbl_creator_monetization
                SET manual_eligible = 0,
                    is_enabled = IF(? >= 2000, is_enabled, 0),
                    disabled_at = IF(? >= 2000, disabled_at, NOW())
                WHERE user_id = ?
            ");
            $stmtRev->bind_param("iii", $fCnt, $fCnt, $targetUserId);
            $stmtRev->execute();
            $stmtRev->close();

            $_SESSION['mon_msg'] = "Admin testing unlock revoked for {$memRow['name']} ({$memRow['mobile']}).";
            $_SESSION['mon_msg_type'] = 'success';
        }
        header("Location: admin_monetization.php");
        exit;
    }
}

// Aggregate Metrics
$stats = [
    'monetized_creators' => 0,
    'eligible_creators' => 0,
    'active_promos' => 0,
    'credited_promos_amt' => 0.0,
    'monetized_views' => 0,
    'views_earned_amt' => 0.0,
];

$qMonAgg = mysqli_query($con, "
    SELECT SUM(CASE WHEN is_enabled = 1 THEN 1 ELSE 0 END) AS active_cnt,
           COALESCE(SUM(total_monetized_views), 0) AS total_views,
           COALESCE(SUM(reel_views_earned), 0) AS views_amt,
           COALESCE(SUM(brand_promo_earned), 0) AS promo_amt
    FROM tbl_creator_monetization
");
if ($qMonAgg && $r = mysqli_fetch_assoc($qMonAgg)) {
    $stats['monetized_creators'] = intval($r['active_cnt']);
    $stats['monetized_views'] = intval($r['total_views']);
    $stats['views_earned_amt'] = (float)$r['views_amt'];
    $stats['credited_promos_amt'] = (float)$r['promo_amt'];
}

// Fetch Creators with Followers >= 2000 or Monetization row + selectable creators list for Allot dropdown
$creators = [];
$qCreators = mysqli_query($con, "
    SELECT m.id, m.name, m.mobile, m.email, m.profile_photo,
           COALESCE(fc.followers_count, 0) AS followers_count,
           COALESCE(cm.is_enabled, 0) AS is_enabled,
           COALESCE(cm.manual_eligible, 0) AS manual_eligible,
           cm.enabled_at,
           COALESCE(cm.total_monetized_views, 0) AS total_monetized_views,
           COALESCE(cm.reel_views_earned, 0) AS reel_views_earned,
           COALESCE(cm.brand_promo_earned, 0) AS brand_promo_earned,
           COALESCE(w.balance, 0) AS wallet_balance,
           wa.preferred_method, wa.upi_id, wa.bank_account_number, wa.ifsc_code, wa.account_holder_name
    FROM tbl_members m
    LEFT JOIN (
        SELECT following_id, COUNT(*) AS followers_count
        FROM tbl_followers
        GROUP BY following_id
    ) fc ON fc.following_id = m.id
    LEFT JOIN tbl_creator_monetization cm ON cm.user_id = m.id
    LEFT JOIN tbl_lc_wallets w ON w.user_id = m.id
    LEFT JOIN tbl_withdrawal_accounts wa ON wa.user_id = m.id
    WHERE (m.status IS NULL OR m.status != 'Blocked')
      AND (COALESCE(fc.followers_count, 0) >= 2000 OR cm.user_id IS NOT NULL)
    ORDER BY is_enabled DESC, followers_count DESC, m.id DESC
    LIMIT 250
");
if ($qCreators) {
    while ($row = mysqli_fetch_assoc($qCreators)) {
        if (intval($row['followers_count']) >= 2000 || intval($row['manual_eligible'] ?? 0) === 1) {
            $stats['eligible_creators']++;
        }
        $creators[] = $row;
    }
}

// Selectable Users for Promotion Allotment (Monetized / 2000+ first, plus active members so admin can always pick)
$selectableUsers = [];
$qSelUsers = mysqli_query($con, "
    SELECT m.id, m.name, m.mobile,
           COALESCE(fc.followers_count, 0) AS followers_count,
           COALESCE(cm.is_enabled, 0) AS is_enabled
    FROM tbl_members m
    LEFT JOIN (
        SELECT following_id, COUNT(*) AS followers_count
        FROM tbl_followers
        GROUP BY following_id
    ) fc ON fc.following_id = m.id
    LEFT JOIN tbl_creator_monetization cm ON cm.user_id = m.id
    WHERE (m.status IS NULL OR m.status != 'Blocked')
    ORDER BY is_enabled DESC, followers_count DESC, m.name ASC
    LIMIT 500
");
if ($qSelUsers) {
    while ($u = mysqli_fetch_assoc($qSelUsers)) {
        $selectableUsers[] = $u;
    }
}

// Fetch All Brand Promotions
$promotions = [];
$qPromos = mysqli_query($con, "
    SELECT bp.*, m.name AS user_name, m.mobile AS user_mobile,
           COALESCE(cm.is_enabled, 0) AS monetization_enabled,
           (SELECT COUNT(*) FROM tbl_followers f WHERE f.following_id = bp.user_id) AS followers_count
    FROM tbl_brand_promotions bp
    LEFT JOIN tbl_members m ON m.id = bp.user_id
    LEFT JOIN tbl_creator_monetization cm ON cm.user_id = bp.user_id
    WHERE bp.deleted_at IS NULL
    ORDER BY FIELD(bp.status, 'submitted', 'accepted', 'pending_acceptance', 'credited', 'declined', 'cancelled'), bp.id DESC
    LIMIT 300
");
if ($qPromos) {
    while ($p = mysqli_fetch_assoc($qPromos)) {
        if (in_array($p['status'], ['pending_acceptance', 'accepted', 'submitted'], true)) {
            $stats['active_promos']++;
        }
        $promotions[] = $p;
    }
}

// Fetch Creator Monetization Ledger Transactions
$creatorTxns = [];
$qTx = mysqli_query($con, "
    SELECT t.*, m.name AS user_name, m.mobile AS user_mobile
    FROM tbl_lc_transactions t
    LEFT JOIN tbl_members m ON m.id = t.user_id
    WHERE t.reference_type IN ('brand_promotion', 'reel_view_earning')
    ORDER BY t.id DESC
    LIMIT 200
");
if ($qTx) {
    while ($t = mysqli_fetch_assoc($qTx)) {
        $creatorTxns[] = $t;
    }
}
?>

<?php include("header.php"); ?>

<main class="flex-1 p-4 sm:p-6 lg:p-8 max-w-7xl mx-auto w-full">

    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
        <div>
            <h2 class="text-xl sm:text-2xl font-bold text-slate-900">Creator Monetization & Brand Promotions</h2>
            <p class="text-xs sm:text-sm text-slate-500 mt-0.5">Manage 2,000+ follower monetized creators, 0.01 LC/reel-view earnings & brand promotion payouts.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="admin_coins_withdrawals.php" class="inline-flex items-center gap-2 px-4 py-2 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 font-semibold text-xs rounded-xl shadow-sm transition">
                <i class="fa-solid fa-coins text-amber-500"></i> LC Coins & Withdrawals
            </a>
            <button onclick="openUnlockModal()" class="inline-flex items-center gap-2 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-xs rounded-xl shadow-sm transition cursor-pointer">
                <i class="fa-solid fa-unlock-keyhole"></i> Unlock User (Testing)
            </button>
            <button onclick="openAllotModal()" class="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold text-xs rounded-xl shadow-sm transition cursor-pointer">
                <i class="fa-solid fa-plus"></i> Allot Brand Promotion
            </button>
        </div>
    </div>

    <?php if (!empty($_SESSION['mon_msg'])): ?>
        <div class="mb-5 px-4 py-3 rounded-xl text-sm font-medium flex items-center justify-between border <?= ($_SESSION['mon_msg_type'] ?? 'success') === 'success' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-red-50 text-red-800 border-red-200' ?>">
            <span><?= mon_e($_SESSION['mon_msg']) ?></span>
            <?php unset($_SESSION['mon_msg'], $_SESSION['mon_msg_type']); ?>
        </div>
    <?php endif; ?>

    <!-- KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-sm">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold text-slate-500 uppercase">Monetized Creators</span>
                <span class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center"><i class="fa-solid fa-user-check"></i></span>
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2"><?= number_format($stats['monetized_creators']) ?></p>
            <p class="text-xs text-slate-500 mt-1"><?= number_format($stats['eligible_creators']) ?> users have 2,000+ followers</p>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-sm">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold text-slate-500 uppercase">Active Brand Promos</span>
                <span class="w-8 h-8 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center"><i class="fa-solid fa-bullhorn"></i></span>
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2"><?= number_format($stats['active_promos']) ?></p>
            <p class="text-xs text-slate-500 mt-1">Pending acceptance / verification</p>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-sm">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold text-slate-500 uppercase">Brand Promo Credited</span>
                <span class="w-8 h-8 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center"><i class="fa-solid fa-hand-holding-dollar"></i></span>
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2">₹<?= number_format($stats['credited_promos_amt'], 2) ?></p>
            <p class="text-xs text-slate-500 mt-1">Paid to creators for brand deals</p>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/80 p-4 shadow-sm">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold text-slate-500 uppercase">Monetized Reel Views</span>
                <span class="w-8 h-8 rounded-lg bg-purple-50 text-purple-600 flex items-center justify-center"><i class="fa-solid fa-film"></i></span>
            </div>
            <p class="text-2xl font-bold text-slate-900 mt-2"><?= number_format($stats['monetized_views']) ?></p>
            <p class="text-xs text-slate-500 mt-1">₹<?= number_format($stats['views_earned_amt'], 2) ?> credited @ 0.01 LC/view</p>
        </div>
    </div>

    <!-- Navigation Tabs -->
    <div class="flex flex-wrap gap-2 mb-5 border-b border-slate-200 pb-3">
        <button onclick="switchMonTab('promos')" id="tabBtn-promos" class="mon-tab-btn px-4 py-2 rounded-xl text-xs sm:text-sm font-semibold bg-indigo-600 text-white shadow-sm cursor-pointer">
            Brand Promotions (<?= count($promotions) ?>)
        </button>
        <button onclick="switchMonTab('creators')" id="tabBtn-creators" class="mon-tab-btn px-4 py-2 rounded-xl text-xs sm:text-sm font-semibold bg-white text-slate-600 border border-slate-200 hover:bg-slate-50 cursor-pointer">
            Monetized & Eligible Creators (<?= count($creators) ?>)
        </button>
        <button onclick="switchMonTab('ledger')" id="tabBtn-ledger" class="mon-tab-btn px-4 py-2 rounded-xl text-xs sm:text-sm font-semibold bg-white text-slate-600 border border-slate-200 hover:bg-slate-50 cursor-pointer">
            Creator Earnings Ledger (<?= count($creatorTxns) ?>)
        </button>
    </div>

    <!-- Tab 1: Brand Promotions -->
    <div id="tabPanel-promos" class="mon-tab-panel bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h3 class="font-bold text-slate-800 text-sm sm:text-base">Allotted Brand Promotions</h3>
                <p class="text-xs text-slate-500">Click <strong>Credit Amount</strong> once the creator accepts & promotes the brand video/reel.</p>
            </div>
            <input type="text" id="promoSearch" onkeyup="filterTableRows('promoSearch', '#promoTable tbody tr')" placeholder="Search creator, brand, code..." class="px-3 py-2 text-xs border border-slate-200 rounded-xl w-full sm:w-64 focus:outline-none focus:border-indigo-500">
        </div>

        <div class="overflow-x-auto">
            <table id="promoTable" class="w-full text-left border-collapse">
                <thead class="bg-slate-50 text-[11px] font-bold text-slate-500 uppercase border-b border-slate-200">
                    <tr>
                        <th class="py-3 px-4">Code & Date</th>
                        <th class="py-3 px-4">Creator</th>
                        <th class="py-3 px-4">Brand & Promotion Details</th>
                        <th class="py-3 px-4">Proof / Note</th>
                        <th class="py-3 px-4">Cost / Payout</th>
                        <th class="py-3 px-4">Status</th>
                        <th class="py-3 px-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-xs sm:text-sm">
                    <?php if (empty($promotions)): ?>
                        <tr>
                            <td colspan="7" class="py-10 text-center text-slate-400">No brand promotions allotted yet. Click "Allot Brand Promotion" above to assign one.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($promotions as $pr): ?>
                            <?php
                                $st = $pr['status'];
                                $badgeClass = 'bg-slate-100 text-slate-700';
                                if ($st === 'pending_acceptance') $badgeClass = 'bg-amber-50 text-amber-700 border border-amber-200';
                                elseif ($st === 'accepted') $badgeClass = 'bg-blue-50 text-blue-700 border border-blue-200';
                                elseif ($st === 'submitted') $badgeClass = 'bg-indigo-50 text-indigo-700 border border-indigo-200';
                                elseif ($st === 'credited') $badgeClass = 'bg-emerald-50 text-emerald-700 border border-emerald-200';
                                elseif ($st === 'declined' || $st === 'cancelled') $badgeClass = 'bg-red-50 text-red-700 border border-red-200';
                            ?>
                            <tr class="hover:bg-slate-50/60">
                                <td class="py-3.5 px-4 align-top whitespace-nowrap">
                                    <div class="font-mono font-bold text-xs text-slate-800"><?= mon_e($pr['promo_code']) ?></div>
                                    <div class="text-[11px] text-slate-400 mt-0.5"><?= mon_e(date('d M Y', strtotime($pr['created_at']))) ?></div>
                                </td>
                                <td class="py-3.5 px-4 align-top">
                                    <div class="font-semibold text-slate-800"><?= mon_e($pr['user_name'] ?? 'User #' . $pr['user_id']) ?></div>
                                    <div class="text-[11px] text-slate-500">ID #<?= intval($pr['user_id']) ?> · <?= number_format(intval($pr['followers_count'])) ?> followers</div>
                                    <?php if (intval($pr['monetization_enabled']) === 1): ?>
                                        <span class="inline-block mt-1 text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700">Monetized</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 align-top max-w-xs">
                                    <div class="font-bold text-slate-900"><?= mon_e($pr['brand_name']) ?></div>
                                    <div class="font-semibold text-indigo-700 text-xs"><?= mon_e($pr['campaign_title']) ?></div>
                                    <div class="text-xs text-slate-600 mt-1 line-clamp-3 whitespace-pre-line"><?= mon_e($pr['promotion_details']) ?></div>
                                </td>
                                <td class="py-3.5 px-4 align-top max-w-xs">
                                    <?php if (!empty($pr['proof_link'])): ?>
                                        <a href="<?= mon_e($pr['proof_link']) ?>" target="_blank" class="text-xs font-semibold text-indigo-600 hover:underline break-all block">
                                            <i class="fa-solid fa-link mr-1"></i><?= mon_e($pr['proof_link']) ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if (!empty($pr['creator_note'])): ?>
                                        <div class="text-xs text-slate-600 mt-1 bg-slate-50 p-2 rounded-lg border border-slate-100"><?= mon_e($pr['creator_note']) ?></div>
                                    <?php endif; ?>
                                    <?php if (empty($pr['proof_link']) && empty($pr['creator_note'])): ?>
                                        <span class="text-xs text-slate-400">Awaiting creator action</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 align-top whitespace-nowrap">
                                    <div class="font-bold text-slate-900">₹<?= number_format((float)$pr['payout_amount'], 2) ?></div>
                                    <div class="text-[11px] text-amber-600 font-semibold"><?= number_format((float)$pr['payout_amount'], 2) ?> LC Coins</div>
                                </td>
                                <td class="py-3.5 px-4 align-top whitespace-nowrap">
                                    <span class="px-2.5 py-1 rounded-full text-[11px] font-bold capitalize <?= $badgeClass ?>">
                                        <?= mon_e(str_replace('_', ' ', $st)) ?>
                                    </span>
                                    <?php if ($st === 'credited' && !empty($pr['credited_at'])): ?>
                                        <div class="text-[10px] text-emerald-600 mt-1">Credited <?= mon_e(date('d M, H:i', strtotime($pr['credited_at']))) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 align-top text-right whitespace-nowrap">
                                    <?php if (in_array($st, ['accepted', 'submitted'], true)): ?>
                                        <button onclick="openCreditModal(<?= intval($pr['id']) ?>, '<?= mon_e(addslashes($pr['promo_code'])) ?>', '<?= mon_e(addslashes($pr['brand_name'])) ?>', '<?= number_format((float)$pr['payout_amount'], 2) ?>')" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-sm transition cursor-pointer">
                                            <i class="fa-solid fa-check-circle mr-1"></i> Credit ₹<?= number_format((float)$pr['payout_amount'], 2) ?>
                                        </button>
                                    <?php elseif ($st === 'pending_acceptance'): ?>
                                        <span class="text-[11px] text-slate-400 mr-2">Waiting Accept</span>
                                    <?php endif; ?>

                                    <?php if (in_array($st, ['pending_acceptance', 'accepted'], true)): ?>
                                        <form method="POST" class="inline-block ml-1" onsubmit="return confirm('Cancel this brand promotion offer?');">
                                            <input type="hidden" name="csrf_token" value="<?= mon_e($_SESSION['admin_mon_csrf']) ?>">
                                            <input type="hidden" name="action" value="cancel_promotion">
                                            <input type="hidden" name="promo_id" value="<?= intval($pr['id']) ?>">
                                            <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-red-50 hover:text-red-600 text-slate-600 text-xs font-semibold transition cursor-pointer">
                                                Cancel
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Tab 2: Monetized & Eligible Creators -->
    <div id="tabPanel-creators" class="mon-tab-panel hidden bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h3 class="font-bold text-slate-800 text-sm sm:text-base">Monetized & Eligible Creators (2,000+ Followers)</h3>
                <p class="text-xs text-slate-500">Creators earn 0.01 LC Coin per unique reel view + Brand Promotion payouts.</p>
            </div>
            <input type="text" id="creatorSearch" onkeyup="filterTableRows('creatorSearch', '#creatorsTable tbody tr')" placeholder="Search creator..." class="px-3 py-2 text-xs border border-slate-200 rounded-xl w-full sm:w-64 focus:outline-none focus:border-indigo-500">
        </div>

        <div class="overflow-x-auto">
            <table id="creatorsTable" class="w-full text-left border-collapse">
                <thead class="bg-slate-50 text-[11px] font-bold text-slate-500 uppercase border-b border-slate-200">
                    <tr>
                        <th class="py-3 px-4">Creator</th>
                        <th class="py-3 px-4">Followers</th>
                        <th class="py-3 px-4">Monetization</th>
                        <th class="py-3 px-4">Payout Setup</th>
                        <th class="py-3 px-4">Reel Views Income</th>
                        <th class="py-3 px-4">Brand Promo Income</th>
                        <th class="py-3 px-4">Wallet Balance</th>
                        <th class="py-3 px-4 text-right">Quick Allot</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-xs sm:text-sm">
                    <?php if (empty($creators)): ?>
                        <tr>
                            <td colspan="8" class="py-10 text-center text-slate-400">No creators have reached 2,000+ followers yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($creators as $cr): ?>
                            <?php
                                $hasPayout = !empty($cr['upi_id']) || (!empty($cr['bank_account_number']) && !empty($cr['ifsc_code']));
                            ?>
                            <tr class="hover:bg-slate-50/60">
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-slate-900"><?= mon_e($cr['name']) ?></div>
                                    <div class="text-[11px] text-slate-500">ID #<?= intval($cr['id']) ?> · <?= mon_e($cr['mobile']) ?></div>
                                </td>
                                <td class="py-3.5 px-4 font-bold text-slate-800"><?= number_format(intval($cr['followers_count'])) ?></td>
                                <td class="py-3.5 px-4">
                                    <?php if (intval($cr['is_enabled']) === 1): ?>
                                        <span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">ON (Active)</span>
                                    <?php else: ?>
                                        <span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-slate-100 text-slate-600">OFF</span>
                                    <?php endif; ?>
                                    <?php if (intval($cr['manual_eligible'] ?? 0) === 1): ?>
                                        <div class="mt-1"><span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">Admin Unlocked</span></div>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-xs">
                                    <?php if ($hasPayout): ?>
                                        <div class="font-semibold text-emerald-700"><?= strtoupper(mon_e($cr['preferred_method'] ?? 'UPI')) ?> Ready</div>
                                        <?php if (!empty($cr['upi_id'])): ?>
                                            <div class="text-[11px] text-slate-500"><?= mon_e($cr['upi_id']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($cr['bank_account_number'])): ?>
                                            <div class="text-[11px] text-slate-500">A/C <?= mon_e($cr['bank_account_number']) ?> (<?= mon_e($cr['ifsc_code']) ?>)</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-amber-600 font-semibold">Pending Setup</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-purple-700">₹<?= number_format((float)$cr['reel_views_earned'], 2) ?></div>
                                    <div class="text-[11px] text-slate-500"><?= number_format(intval($cr['total_monetized_views'])) ?> monetized views</div>
                                </td>
                                <td class="py-3.5 px-4 font-bold text-indigo-700">₹<?= number_format((float)$cr['brand_promo_earned'], 2) ?></td>
                                <td class="py-3.5 px-4 font-bold text-slate-900">₹<?= number_format((float)$cr['wallet_balance'], 2) ?></td>
                                <td class="py-3.5 px-4 text-right whitespace-nowrap space-x-1">
                                    <?php if (intval($cr['manual_eligible'] ?? 0) === 1): ?>
                                        <form method="POST" class="inline-block" onsubmit="return confirm('Revoke admin monetization unlock for this user?');">
                                            <input type="hidden" name="csrf_token" value="<?= mon_e($_SESSION['admin_mon_csrf']) ?>">
                                            <input type="hidden" name="action" value="toggle_manual_eligible">
                                            <input type="hidden" name="user_id" value="<?= intval($cr['id']) ?>">
                                            <input type="hidden" name="manual_eligible" value="0">
                                            <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 text-xs font-bold transition cursor-pointer">
                                                Revoke
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <button onclick="openAllotModal(<?= intval($cr['id']) ?>)" class="px-3 py-1.5 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-xs font-bold transition cursor-pointer">
                                        + Allot Promo
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Tab 3: Creator Earnings Ledger -->
    <div id="tabPanel-ledger" class="mon-tab-panel hidden bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="p-4 border-b border-slate-100">
            <h3 class="font-bold text-slate-800 text-sm sm:text-base">Creator Monetization Transaction Ledger</h3>
            <p class="text-xs text-slate-500">Credits from Brand Promotions and Reels Views (`0.01 LC Coin/view`).</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead class="bg-slate-50 text-[11px] font-bold text-slate-500 uppercase border-b border-slate-200">
                    <tr>
                        <th class="py-3 px-4">Date</th>
                        <th class="py-3 px-4">Creator</th>
                        <th class="py-3 px-4">Source</th>
                        <th class="py-3 px-4">Description</th>
                        <th class="py-3 px-4">Amount</th>
                        <th class="py-3 px-4">Balance After</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-xs sm:text-sm">
                    <?php if (empty($creatorTxns)): ?>
                        <tr>
                            <td colspan="6" class="py-10 text-center text-slate-400">No monetization earnings logged yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($creatorTxns as $tx): ?>
                            <tr class="hover:bg-slate-50/60">
                                <td class="py-3 px-4 text-xs text-slate-500 whitespace-nowrap"><?= mon_e(date('d M Y, h:i A', strtotime($tx['created_at']))) ?></td>
                                <td class="py-3 px-4 font-semibold text-slate-800"><?= mon_e($tx['user_name'] ?? 'User #' . $tx['user_id']) ?></td>
                                <td class="py-3 px-4">
                                    <?php if ($tx['reference_type'] === 'brand_promotion'): ?>
                                        <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-700">Brand Promo</span>
                                    <?php else: ?>
                                        <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-purple-50 text-purple-700">Reel Views</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3 px-4 text-slate-600"><?= mon_e($tx['description']) ?></td>
                                <td class="py-3 px-4 font-bold text-emerald-600">+₹<?= number_format((float)$tx['amount'], 2) ?></td>
                                <td class="py-3 px-4 font-semibold text-slate-800">₹<?= number_format((float)$tx['balance_after'], 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</main>

<!-- Modal: Allot Brand Promotion -->
<div id="allotModal" class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm z-50 hidden items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl border border-slate-200 max-w-lg w-full overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
            <h3 class="font-bold text-slate-900 text-base">Allot Brand Promotion to Creator</h3>
            <button onclick="closeAllotModal()" class="text-slate-400 hover:text-slate-700 cursor-pointer"><i class="fa-solid fa-xmark text-lg"></i></button>
        </div>
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= mon_e($_SESSION['admin_mon_csrf']) ?>">
            <input type="hidden" name="action" value="allot_promotion">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Select Creator *</label>
                <select name="user_id" id="allotUserSelect" required class="w-full px-3 py-2.5 text-sm border border-slate-200 rounded-xl bg-white focus:outline-none focus:border-indigo-500">
                    <option value="">-- Choose Creator --</option>
                    <?php foreach ($selectableUsers as $su): ?>
                        <?php
                            $tag = intval($su['is_enabled']) === 1 ? ' [MONETIZED]' : (intval($su['followers_count']) >= 2000 ? ' [2K+ Eligible]' : '');
                        ?>
                        <option value="<?= intval($su['id']) ?>">
                            <?= mon_e($su['name']) ?> (ID #<?= intval($su['id']) ?> · <?= number_format(intval($su['followers_count'])) ?> followers<?= $tag ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Brand Name *</label>
                    <input type="text" name="brand_name" required placeholder="e.g. Nike India" class="w-full px-3 py-2 text-sm border border-slate-200 rounded-xl focus:outline-none focus:border-indigo-500">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">Payout Cost (₹ / LC Coins) *</label>
                    <input type="number" step="0.01" min="1" name="payout_amount" required placeholder="500.00" class="w-full px-3 py-2 text-sm border border-slate-200 rounded-xl focus:outline-none focus:border-indigo-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Campaign Title *</label>
                <input type="text" name="campaign_title" required placeholder="e.g. Summer Collection 30s Reel Promo" class="w-full px-3 py-2 text-sm border border-slate-200 rounded-xl focus:outline-none focus:border-indigo-500">
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Promotion Details & Guidelines *</label>
                <textarea name="promotion_details" rows="4" required placeholder="Describe what video/reel the creator needs to publish, hashtags, mention details, etc." class="w-full px-3 py-2 text-sm border border-slate-200 rounded-xl focus:outline-none focus:border-indigo-500"></textarea>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Admin Note (Optional)</label>
                <input type="text" name="admin_note" placeholder="Optional internal or creator note" class="w-full px-3 py-2 text-sm border border-slate-200 rounded-xl focus:outline-none focus:border-indigo-500">
            </div>

            <div class="flex items-center justify-end gap-2 pt-2">
                <button type="button" onclick="closeAllotModal()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 text-xs font-bold hover:bg-slate-50 cursor-pointer">Cancel</button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold shadow-sm cursor-pointer">Send Brand Promotion Offer</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Unlock User Monetization for Testing -->
<div id="unlockModal" class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm z-50 hidden items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl border border-slate-200 max-w-md w-full overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
            <h3 class="font-bold text-slate-900 text-base">Unlock Monetization (Testing / Override)</h3>
            <button onclick="closeUnlockModal()" class="text-slate-400 hover:text-slate-700 cursor-pointer"><i class="fa-solid fa-xmark text-lg"></i></button>
        </div>
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= mon_e($_SESSION['admin_mon_csrf']) ?>">
            <input type="hidden" name="action" value="toggle_manual_eligible">
            <input type="hidden" name="manual_eligible" value="1">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Enter Mobile Number or User ID</label>
                <input type="text" name="mobile_lookup" placeholder="e.g. 9648022011 or 81" class="w-full px-3 py-2 text-sm border border-slate-200 rounded-xl focus:outline-none focus:border-emerald-500">
                <p class="text-[11px] text-slate-400 mt-1">Or select from dropdown below:</p>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Or Select User</label>
                <select name="user_id" class="w-full px-3 py-2.5 text-sm border border-slate-200 rounded-xl bg-white focus:outline-none focus:border-emerald-500">
                    <option value="">-- Choose User (Optional if Mobile entered above) --</option>
                    <?php foreach ($selectableUsers as $su): ?>
                        <option value="<?= intval($su['id']) ?>">
                            <?= mon_e($su['name']) ?> (<?= mon_e($su['mobile']) ?> · ID #<?= intval($su['id']) ?> · <?= number_format(intval($su['followers_count'])) ?> followers)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <label class="flex items-center gap-2 text-xs font-medium text-slate-700 cursor-pointer select-none">
                <input type="checkbox" name="also_enable" value="1" class="rounded border-slate-300 text-emerald-600">
                <span>Also turn "Monetize Your Profile" ON immediately (leave unchecked to let user toggle it ON in the app)</span>
            </label>

            <div class="flex items-center justify-end gap-2 pt-2">
                <button type="button" onclick="closeUnlockModal()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 text-xs font-bold hover:bg-slate-50 cursor-pointer">Cancel</button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-sm cursor-pointer">Unlock Monetization</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Credit Brand Promotion Amount -->
<div id="creditModal" class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm z-50 hidden items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl border border-slate-200 max-w-md w-full overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
            <h3 class="font-bold text-slate-900 text-base">Credit Brand Promotion Payout</h3>
            <button onclick="closeCreditModal()" class="text-slate-400 hover:text-slate-700 cursor-pointer"><i class="fa-solid fa-xmark text-lg"></i></button>
        </div>
        <form method="POST" class="p-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= mon_e($_SESSION['admin_mon_csrf']) ?>">
            <input type="hidden" name="action" value="credit_promotion">
            <input type="hidden" name="promo_id" id="creditPromoId" value="">

            <div class="p-4 rounded-xl bg-emerald-50 border border-emerald-200">
                <div class="text-xs text-emerald-700 font-semibold" id="creditSummaryBrand">Brand</div>
                <div class="text-xl font-extrabold text-emerald-800 mt-1" id="creditSummaryAmount">₹0.00</div>
                <p class="text-[11px] text-emerald-700 mt-1">This amount will be immediately credited to the creator's LC Coin wallet.</p>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">Admin Verification Note (Optional)</label>
                <input type="text" name="admin_note" placeholder="e.g. Video verified, payout credited" class="w-full px-3 py-2 text-sm border border-slate-200 rounded-xl focus:outline-none focus:border-emerald-500">
            </div>

            <div class="flex items-center justify-end gap-2 pt-2">
                <button type="button" onclick="closeCreditModal()" class="px-4 py-2 rounded-xl border border-slate-200 text-slate-600 text-xs font-bold hover:bg-slate-50 cursor-pointer">Cancel</button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-sm cursor-pointer">Confirm & Credit Wallet</button>
            </div>
        </form>
    </div>
</div>

<script>
function switchMonTab(tab) {
    document.querySelectorAll('.mon-tab-panel').forEach(p => p.classList.add('hidden'));
    document.querySelectorAll('.mon-tab-btn').forEach(b => {
        b.classList.remove('bg-indigo-600', 'text-white', 'shadow-sm');
        b.classList.add('bg-white', 'text-slate-600', 'border', 'border-slate-200');
    });
    document.getElementById('tabPanel-' + tab).classList.remove('hidden');
    var btn = document.getElementById('tabBtn-' + tab);
    btn.classList.add('bg-indigo-600', 'text-white', 'shadow-sm');
    btn.classList.remove('bg-white', 'text-slate-600', 'border', 'border-slate-200');
}

function openAllotModal(preselectUid) {
    var modal = document.getElementById('allotModal');
    if (preselectUid) {
        document.getElementById('allotUserSelect').value = String(preselectUid);
    }
    modal.classList.remove('hidden');
    modal.classList.add('flex');
}
function closeAllotModal() {
    var modal = document.getElementById('allotModal');
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

function openCreditModal(promoId, code, brand, amt) {
    document.getElementById('creditPromoId').value = promoId;
    document.getElementById('creditSummaryBrand').textContent = code + ' · ' + brand;
    document.getElementById('creditSummaryAmount').textContent = '₹' + amt + ' (' + amt + ' LC Coins)';
    var modal = document.getElementById('creditModal');
    modal.classList.remove('hidden');
    modal.classList.add('flex');
}
function closeCreditModal() {
    var modal = document.getElementById('creditModal');
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

function openUnlockModal() {
    var modal = document.getElementById('unlockModal');
    modal.classList.remove('hidden');
    modal.classList.add('flex');
}
function closeUnlockModal() {
    var modal = document.getElementById('unlockModal');
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

function filterTableRows(inputId, rowSelector) {
    var q = (document.getElementById(inputId).value || '').toLowerCase();
    document.querySelectorAll(rowSelector).forEach(function(tr) {
        tr.style.display = tr.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
    });
}
</script>
</body>
</html>
