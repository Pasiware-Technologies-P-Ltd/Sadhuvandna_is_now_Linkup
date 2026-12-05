<?php
/**
 * Schema bootstrap for Ramkatha Guest Registration
 * Additive-only migration for tbl_ramkatha_registrations.
 */

if (!function_exists('ensure_ramkatha_table')) {
    function ensure_ramkatha_table(mysqli $con): bool {
        $sql = "
            CREATE TABLE IF NOT EXISTS `tbl_ramkatha_registrations` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `registration_code` VARCHAR(32) NULL,
                `full_name` VARCHAR(150) NOT NULL,
                `mobile` VARCHAR(25) NOT NULL,
                `email` VARCHAR(150) NULL,
                `village_city` VARCHAR(150) NOT NULL,
                `tehsil` VARCHAR(150) NOT NULL,
                `district` VARCHAR(150) NOT NULL,
                `total_members` INT NOT NULL DEFAULT 1,
                `arrival_date` VARCHAR(100) NOT NULL,
                `arrival_other` VARCHAR(150) NULL,
                `departure_date` VARCHAR(100) NOT NULL,
                `departure_other` VARCHAR(150) NULL,
                `need_stay` ENUM('Yes', 'No') NOT NULL DEFAULT 'No',
                `stay_persons` INT NOT NULL DEFAULT 0,
                `need_food` ENUM('Yes', 'No') NOT NULL DEFAULT 'No',
                `food_persons` INT NOT NULL DEFAULT 0,
                `has_elderly_or_children` ENUM('Yes', 'No') NOT NULL DEFAULT 'No',
                `willing_to_donate` ENUM('Yes', 'No') NOT NULL DEFAULT 'No',
                `donation_details` VARCHAR(255) NULL,
                `special_notes` TEXT NULL,
                `preferred_language` VARCHAR(10) NOT NULL DEFAULT 'hi',
                `status` ENUM('Pending', 'Confirmed', 'Rejected') NOT NULL DEFAULT 'Pending',
                `room_number` VARCHAR(120) NULL,
                `admin_remarks` TEXT NULL,
                `mail_sent` TINYINT(1) NOT NULL DEFAULT 0,
                `mail_sent_at` DATETIME NULL,
                `deleted_at` DATETIME NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_registration_code` (`registration_code`),
                KEY `idx_status` (`status`),
                KEY `idx_mobile` (`mobile`),
                KEY `idx_deleted_at` (`deleted_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ";

        $ok = (bool) mysqli_query($con, $sql);
        if ($ok) {
            // Additive migration for existing tables
            $chk1 = mysqli_query($con, "SHOW COLUMNS FROM `tbl_ramkatha_registrations` LIKE 'willing_to_donate'");
            if ($chk1 && mysqli_num_rows($chk1) === 0) {
                mysqli_query($con, "ALTER TABLE `tbl_ramkatha_registrations` ADD COLUMN `willing_to_donate` ENUM('Yes', 'No') NOT NULL DEFAULT 'No' AFTER `has_elderly_or_children`");
            }
            $chk2 = mysqli_query($con, "SHOW COLUMNS FROM `tbl_ramkatha_registrations` LIKE 'donation_details'");
            if ($chk2 && mysqli_num_rows($chk2) === 0) {
                mysqli_query($con, "ALTER TABLE `tbl_ramkatha_registrations` ADD COLUMN `donation_details` VARCHAR(255) NULL AFTER `willing_to_donate`");
            }
        }
        return $ok;
    }
}
