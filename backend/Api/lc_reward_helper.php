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
        ];

        foreach ($queries as $sql) {
            if (!mysqli_query($con, $sql)) {
                error_log('[LC Reward Schema Error] ' . mysqli_error($con));
                return false;
            }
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
