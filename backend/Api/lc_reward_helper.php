<?php
/**
 * Shared Helper & Additive Schema Bootstrap for LC Coin Rewards & Withdrawals
 */

if (!defined('LC_REWARD_PER_REEL')) {
    define('LC_REWARD_PER_REEL', 0.01);
}
if (!defined('LC_MIN_WITHDRAWAL')) {
    define('LC_MIN_WITHDRAWAL', 100.00);
}
if (!defined('LC_MIN_WATCH_RATIO')) {
    define('LC_MIN_WATCH_RATIO', 0.50);
}
if (!defined('LC_MIN_MONETIZATION_FOLLOWERS')) {
    define('LC_MIN_MONETIZATION_FOLLOWERS', 2000);
}
if (!defined('LC_CREATOR_REWARD_PER_VIEW')) {
    define('LC_CREATOR_REWARD_PER_VIEW', 0.01);
}

if (!function_exists('ensure_lc_reward_tables')) {
    function ensure_lc_reward_tables(mysqli $con): bool {
        $queries = [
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

            "CREATE TABLE IF NOT EXISTS `tbl_reel_watch_logs` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NOT NULL,
                `post_id` INT NOT NULL,
                `watch_date` DATE NOT NULL,
                `reel_duration_ms` INT NOT NULL DEFAULT 0,
                `watched_ms` INT NOT NULL DEFAULT 0,
                `coins_earned` DECIMAL(10,4) NOT NULL DEFAULT 0.0100,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_user_reel` (`user_id`, `post_id`),
                KEY `idx_user_date` (`user_id`, `watch_date`),
                KEY `idx_watch_date` (`watch_date`)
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

            "CREATE TABLE IF NOT EXISTS `tbl_withdrawal_requests` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `request_code` VARCHAR(32) NULL,
                `user_id` INT NOT NULL,
                `amount` DECIMAL(12,4) NOT NULL,
                `payment_method` ENUM('bank','upi') NOT NULL,
                `account_holder_name` VARCHAR(150) NULL,
                `bank_account_number` VARCHAR(60) NULL,
                `ifsc_code` VARCHAR(20) NULL,
                `upi_id` VARCHAR(120) NULL,
                `status` ENUM('Pending','Approved','Paid','Rejected') NOT NULL DEFAULT 'Pending',
                `transaction_ref` VARCHAR(120) NULL,
                `admin_remarks` TEXT NULL,
                `processed_by` INT NULL,
                `processed_at` DATETIME NULL,
                `paid_at` DATETIME NULL,
                `deleted_at` DATETIME NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_withdraw_code` (`request_code`),
                KEY `idx_user_status` (`user_id`, `status`),
                KEY `idx_status` (`status`),
                KEY `idx_deleted_at` (`deleted_at`)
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

        foreach ($queries as $sql) {
            if (!mysqli_query($con, $sql)) {
                error_log('[LC Reward Schema Error] ' . mysqli_error($con));
                return false;
            }
        }
        $chkCol = @mysqli_query($con, "SHOW COLUMNS FROM tbl_creator_monetization LIKE 'manual_eligible'");
        if ($chkCol && mysqli_num_rows($chkCol) === 0) {
            @mysqli_query($con, "ALTER TABLE `tbl_creator_monetization` ADD COLUMN `manual_eligible` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_enabled`");
        }
        return true;
    }
}

if (!function_exists('lc_get_json_input')) {
    function lc_get_json_input(): array {
        $raw = file_get_contents('php://input');
        if ($raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }
}

if (!function_exists('lc_verify_active_user')) {
    function lc_verify_active_user(mysqli $con, int $userId): ?array {
        if ($userId <= 0) return null;
        $stmt = $con->prepare("SELECT id, name, mobile, email, status FROM tbl_members WHERE id = ? LIMIT 1");
        if (!$stmt) return null;
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();

        if (!$row || ($row['status'] ?? '') === 'Blocked') {
            return null;
        }
        return $row;
    }
}

if (!function_exists('lc_ensure_wallet_row')) {
    function lc_ensure_wallet_row(mysqli $con, int $userId): array {
        $stmtIns = $con->prepare("INSERT IGNORE INTO tbl_lc_wallets (user_id) VALUES (?)");
        if ($stmtIns) {
            $stmtIns->bind_param("i", $userId);
            $stmtIns->execute();
            $stmtIns->close();
        }

        $stmtSel = $con->prepare("SELECT * FROM tbl_lc_wallets WHERE user_id = ? LIMIT 1");
        $stmtSel->bind_param("i", $userId);
        $stmtSel->execute();
        $res = $stmtSel->get_result();
        $wallet = $res ? $res->fetch_assoc() : null;
        $stmtSel->close();

        return $wallet ?: [
            'user_id' => $userId,
            'balance' => '0.0000',
            'pending_withdrawal' => '0.0000',
            'total_earned' => '0.0000',
            'total_withdrawn' => '0.0000',
            'total_reels_watched' => 0,
        ];
    }
}

if (!function_exists('lc_get_today_watch_count')) {
    function lc_get_today_watch_count(mysqli $con, int $userId): int {
        $today = date('Y-m-d');
        $stmt = $con->prepare("SELECT COUNT(*) AS cnt FROM tbl_reel_watch_logs WHERE user_id = ? AND watch_date = ?");
        if (!$stmt) return 0;
        $stmt->bind_param("is", $userId, $today);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        return intval($row['cnt'] ?? 0);
    }
}

if (!function_exists('lc_get_followers_count')) {
    function lc_get_followers_count(mysqli $con, int $userId): int {
        $stmt = $con->prepare("SELECT COUNT(*) AS cnt FROM tbl_followers WHERE following_id = ?");
        if (!$stmt) return 0;
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        return intval($row['cnt'] ?? 0);
    }
}

if (!function_exists('lc_is_payout_account_ready')) {
    function lc_is_payout_account_ready(?array $acc): bool {
        if (!$acc) return false;
        $hasUpi = trim((string)($acc['upi_id'] ?? '')) !== '';
        $hasBank = trim((string)($acc['account_holder_name'] ?? '')) !== ''
            && trim((string)($acc['bank_account_number'] ?? '')) !== ''
            && trim((string)($acc['ifsc_code'] ?? '')) !== '';
        return $hasUpi || $hasBank;
    }
}

if (!function_exists('lc_record_creator_reel_views')) {
    /**
     * Records unique reel view counts in tbl_reel_stats and credits 0.01 LC Coin per view
     * to creators who have Monetization enabled (excluding self-views).
     * Expects an active DB transaction to be in progress.
     */
    function lc_record_creator_reel_views(mysqli $con, int $viewerId, array $postCreators): void {
        if (empty($postCreators)) return;

        // Filter out invalid/self-views
        $validPairs = [];
        $creatorIdsMap = [];
        foreach ($postCreators as $pid => $cid) {
            $pidInt = intval($pid);
            $cidInt = intval($cid);
            if ($pidInt <= 0 || $cidInt <= 0 || $cidInt === $viewerId) continue;
            $validPairs[$pidInt] = $cidInt;
            $creatorIdsMap[$cidInt] = true;
        }
        if (empty($validPairs)) return;

        $creatorIds = array_keys($creatorIdsMap);
        $placeholders = implode(',', array_fill(0, count($creatorIds), '?'));
        $types = str_repeat('i', count($creatorIds));

        $monetizedCreators = [];
        $stmtMon = $con->prepare("SELECT user_id FROM tbl_creator_monetization WHERE user_id IN ($placeholders) AND is_enabled = 1");
        if ($stmtMon) {
            $stmtMon->bind_param($types, ...$creatorIds);
            $stmtMon->execute();
            $resMon = $stmtMon->get_result();
            while ($mRow = $resMon->fetch_assoc()) {
                $monetizedCreators[intval($mRow['user_id'])] = true;
            }
            $stmtMon->close();
        }

        $perView = LC_CREATOR_REWARD_PER_VIEW;
        $creatorViewTotals = [];

        $stmtStat = $con->prepare("
            INSERT INTO tbl_reel_stats (post_id, creator_id, total_views, monetized_views, coins_earned)
            VALUES (?, ?, 1, ?, ?)
            ON DUPLICATE KEY UPDATE
                total_views = total_views + 1,
                monetized_views = monetized_views + VALUES(monetized_views),
                coins_earned = coins_earned + VALUES(coins_earned)
        ");

        foreach ($validPairs as $pid => $cid) {
            $isMon = isset($monetizedCreators[$cid]);
            $monInc = $isMon ? 1 : 0;
            $coinInc = $isMon ? $perView : 0.0;

            if ($stmtStat) {
                $stmtStat->bind_param("iiid", $pid, $cid, $monInc, $coinInc);
                $stmtStat->execute();
            }

            if ($isMon) {
                if (!isset($creatorViewTotals[$cid])) {
                    $creatorViewTotals[$cid] = 0;
                }
                $creatorViewTotals[$cid]++;
            }
        }
        if ($stmtStat) {
            $stmtStat->close();
        }

        if (empty($creatorViewTotals)) return;

        // Sort ascending to prevent lock-order deadlocks
        ksort($creatorViewTotals);

        $stmtEnsureW = $con->prepare("INSERT IGNORE INTO tbl_lc_wallets (user_id) VALUES (?)");
        $stmtLockW   = $con->prepare("SELECT balance, total_earned FROM tbl_lc_wallets WHERE user_id = ? FOR UPDATE");
        $stmtUpdW    = $con->prepare("UPDATE tbl_lc_wallets SET balance = ?, total_earned = ? WHERE user_id = ?");
        $stmtUpdMon  = $con->prepare("UPDATE tbl_creator_monetization SET total_monetized_views = total_monetized_views + ?, reel_views_earned = reel_views_earned + ? WHERE user_id = ?");
        $stmtTxn     = $con->prepare("
            INSERT INTO tbl_lc_transactions
                (user_id, type, amount, balance_after, reference_type, reference_id, description)
            VALUES (?, 'credit', ?, ?, 'reel_view_earning', ?, ?)
        ");

        foreach ($creatorViewTotals as $cid => $viewCnt) {
            $earned = round($viewCnt * $perView, 4);
            if ($earned <= 0) continue;

            if ($stmtEnsureW) {
                $stmtEnsureW->bind_param("i", $cid);
                $stmtEnsureW->execute();
            }
            $stmtLockW->bind_param("i", $cid);
            $stmtLockW->execute();
            $wRow = $stmtLockW->get_result()->fetch_assoc();
            if (!$wRow) continue;

            $newBal = round((float)$wRow['balance'] + $earned, 4);
            $newEarned = round((float)$wRow['total_earned'] + $earned, 4);

            $stmtUpdW->bind_param("ddi", $newBal, $newEarned, $cid);
            $stmtUpdW->execute();

            if ($stmtUpdMon) {
                $stmtUpdMon->bind_param("idi", $viewCnt, $earned, $cid);
                $stmtUpdMon->execute();
            }

            $desc = $viewCnt === 1
                ? "1 reel view earning (+0.01 LC/view)"
                : "{$viewCnt} reel views earning (+0.01 LC/view)";
            $stmtTxn->bind_param("iddis", $cid, $earned, $newBal, $viewCnt, $desc);
            $stmtTxn->execute();
        }

        if ($stmtEnsureW) $stmtEnsureW->close();
        if ($stmtLockW) $stmtLockW->close();
        if ($stmtUpdW) $stmtUpdW->close();
        if ($stmtUpdMon) $stmtUpdMon->close();
        if ($stmtTxn) $stmtTxn->close();
    }
}
