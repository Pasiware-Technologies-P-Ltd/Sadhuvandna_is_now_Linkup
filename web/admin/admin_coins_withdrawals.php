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

// Ensure reward tables exist cleanly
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
];
foreach ($schemaSql as $qSql) {
    mysqli_query($con, $qSql);
}

if (empty($_SESSION['admin_lc_csrf'])) {
    $_SESSION['admin_lc_csrf'] = bin2hex(random_bytes(24));
}

function lc_e($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Handle POST Actions: Approve, Paid, Reject
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'process_withdrawal') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['admin_lc_csrf'], $csrf)) {
        $_SESSION['lc_msg'] = 'Security token expired. Please try again.';
        $_SESSION['lc_msg_type'] = 'error';
        header("Location: admin_coins_withdrawals");
        exit;
    }

    $reqId      = intval($_POST['request_id'] ?? 0);
    $decision   = trim((string)($_POST['decision'] ?? ''));
    $txnRef     = trim((string)($_POST['transaction_ref'] ?? ''));
    $remarks    = trim((string)($_POST['admin_remarks'] ?? ''));
    $adminId    = intval($_SESSION['admin_id']);

    if (!in_array($decision, ['Approved', 'Paid', 'Rejected'], true)) {
        $_SESSION['lc_msg'] = 'Invalid withdrawal action.';
        $_SESSION['lc_msg_type'] = 'error';
        header("Location: admin_coins_withdrawals");
        exit;
    }

    mysqli_begin_transaction($con);
    try {
        $stmtReq = $con->prepare("SELECT * FROM tbl_withdrawal_requests WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $stmtReq->bind_param("i", $reqId);
        $stmtReq->execute();
        $reqRow = $stmtReq->get_result()->fetch_assoc();
        $stmtReq->close();

        if (!$reqRow) {
            throw new Exception("Withdrawal request not found.");
        }

        $currentStatus = $reqRow['status'];
        if ($currentStatus === 'Paid' || $currentStatus === 'Rejected') {
            throw new Exception("This withdrawal request is already finalized ({$currentStatus}).");
        }

        $userId = intval($reqRow['user_id']);
        $amount = round((float)$reqRow['amount'], 4);
        $reqCode = $reqRow['request_code'] ?: ('WD #' . $reqId);

        $stmtW = $con->prepare("SELECT balance, pending_withdrawal, total_withdrawn FROM tbl_lc_wallets WHERE user_id = ? FOR UPDATE");
        $stmtW->bind_param("i", $userId);
        $stmtW->execute();
        $wRow = $stmtW->get_result()->fetch_assoc();
        $stmtW->close();

        if (!$wRow) {
            throw new Exception("User LC wallet not found.");
        }

        $txnRefNull  = $txnRef !== '' ? $txnRef : null;
        $remarksNull = $remarks !== '' ? $remarks : null;

        if ($decision === 'Approved') {
            if ($currentStatus !== 'Pending') {
                throw new Exception("Only Pending requests can be Approved.");
            }
            $stmtUpd = $con->prepare("
                UPDATE tbl_withdrawal_requests
                SET status = 'Approved', admin_remarks = ?, processed_by = ?, processed_at = NOW()
                WHERE id = ?
            ");
            $stmtUpd->bind_param("sii", $remarksNull, $adminId, $reqId);
            $stmtUpd->execute();
            $stmtUpd->close();
            $_SESSION['lc_msg'] = "Withdrawal {$reqCode} Approved. Ready to payout & mark Paid.";
        } elseif ($decision === 'Paid') {
            // Move reserved amount from pending_withdrawal into total_withdrawn
            $newPending   = max(0, round((float)$wRow['pending_withdrawal'] - $amount, 4));
            $newWithdrawn = round((float)$wRow['total_withdrawn'] + $amount, 4);

            $stmtWUpd = $con->prepare("UPDATE tbl_lc_wallets SET pending_withdrawal = ?, total_withdrawn = ? WHERE user_id = ?");
            $stmtWUpd->bind_param("ddi", $newPending, $newWithdrawn, $userId);
            $stmtWUpd->execute();
            $stmtWUpd->close();

            $stmtUpd = $con->prepare("
                UPDATE tbl_withdrawal_requests
                SET status = 'Paid', transaction_ref = ?, admin_remarks = ?, processed_by = ?,
                    processed_at = COALESCE(processed_at, NOW()), paid_at = NOW()
                WHERE id = ?
            ");
            $stmtUpd->bind_param("ssii", $txnRefNull, $remarksNull, $adminId, $reqId);
            $stmtUpd->execute();
            $stmtUpd->close();
            $_SESSION['lc_msg'] = "Withdrawal {$reqCode} marked as PAID!";
        } elseif ($decision === 'Rejected') {
            // Refund reserved amount from pending_withdrawal back to available balance
            $newBalance = round((float)$wRow['balance'] + $amount, 4);
            $newPending = max(0, round((float)$wRow['pending_withdrawal'] - $amount, 4));

            $stmtWUpd = $con->prepare("UPDATE tbl_lc_wallets SET balance = ?, pending_withdrawal = ? WHERE user_id = ?");
            $stmtWUpd->bind_param("ddi", $newBalance, $newPending, $userId);
            $stmtWUpd->execute();
            $stmtWUpd->close();

            $stmtUpd = $con->prepare("
                UPDATE tbl_withdrawal_requests
                SET status = 'Rejected', admin_remarks = ?, processed_by = ?, processed_at = NOW()
                WHERE id = ?
            ");
            $stmtUpd->bind_param("sii", $remarksNull, $adminId, $reqId);
            $stmtUpd->execute();
            $stmtUpd->close();

            // Log refund credit transaction
            $desc = "Withdrawal {$reqCode} rejected - balance refunded";
            $refType = 'withdrawal_refund';
            $txnType = 'refund';
            $stmtTxn = $con->prepare("
                INSERT INTO tbl_lc_transactions
                    (user_id, type, amount, balance_after, reference_type, reference_id, description)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtTxn->bind_param("isddsis", $userId, $txnType, $amount, $newBalance, $refType, $reqId, $desc);
            $stmtTxn->execute();
            $stmtTxn->close();

            $_SESSION['lc_msg'] = "Withdrawal {$reqCode} Rejected & ₹" . number_format($amount, 2) . " refunded to user's wallet.";
        }

        mysqli_commit($con);
        $_SESSION['lc_msg_type'] = 'success';
    } catch (Throwable $e) {
        mysqli_rollback($con);
        $_SESSION['lc_msg'] = "Error: " . $e->getMessage();
        $_SESSION['lc_msg_type'] = 'error';
    }

    header("Location: admin_coins_withdrawals");
    exit;
}

// Fetch Dashboard Aggregate Metrics
$aggStats = [
    'total_wallets' => 0,
    'total_reels_watched' => 0,
    'total_coins_earned' => 0,
    'total_available_balance' => 0,
    'pending_withdrawal_amt' => 0,
    'paid_withdrawal_amt' => 0,
    'pending_req_count' => 0,
    'approved_req_count' => 0,
];

$qAgg = mysqli_query($con, "
    SELECT COUNT(*) AS cnt,
           COALESCE(SUM(total_reels_watched), 0) AS reels,
           COALESCE(SUM(total_earned), 0) AS earned,
           COALESCE(SUM(balance), 0) AS bal,
           COALESCE(SUM(pending_withdrawal), 0) AS pend,
           COALESCE(SUM(total_withdrawn), 0) AS paid
    FROM tbl_lc_wallets
");
if ($qAgg && $r = mysqli_fetch_assoc($qAgg)) {
    $aggStats['total_wallets'] = intval($r['cnt']);
    $aggStats['total_reels_watched'] = intval($r['reels']);
    $aggStats['total_coins_earned'] = (float)$r['earned'];
    $aggStats['total_available_balance'] = (float)$r['bal'];
    $aggStats['pending_withdrawal_amt'] = (float)$r['pend'];
    $aggStats['paid_withdrawal_amt'] = (float)$r['paid'];
}

// Fetch All Withdrawal Requests joined with Member + current Payout Account
$withdrawals = [];
$qWd = mysqli_query($con, "
    SELECT wr.*, m.name AS user_name, m.mobile AS user_mobile, m.email AS user_email, m.profile_photo,
           w.balance AS current_wallet_balance, w.total_reels_watched,
           wa.preferred_method AS current_pref_method, wa.account_holder_name AS cur_holder,
           wa.bank_account_number AS cur_acc, wa.ifsc_code AS cur_ifsc, wa.upi_id AS cur_upi
    FROM tbl_withdrawal_requests wr
    LEFT JOIN tbl_members m ON wr.user_id = m.id
    LEFT JOIN tbl_lc_wallets w ON wr.user_id = w.user_id
    LEFT JOIN tbl_withdrawal_accounts wa ON wr.user_id = wa.user_id
    WHERE wr.deleted_at IS NULL
    ORDER BY FIELD(wr.status, 'Pending', 'Approved', 'Paid', 'Rejected'), wr.id DESC
");
if ($qWd) {
    while ($row = mysqli_fetch_assoc($qWd)) {
        $withdrawals[] = $row;
        if ($row['status'] === 'Pending') $aggStats['pending_req_count']++;
        if ($row['status'] === 'Approved') $aggStats['approved_req_count']++;
    }
}

// Fetch User Wallets & Reels Stats + Registered Payout Details
$userWallets = [];
$qUsers = mysqli_query($con, "
    SELECT w.*, m.name, m.mobile, m.email, m.profile_photo,
           wa.preferred_method, wa.account_holder_name, wa.bank_account_number, wa.ifsc_code, wa.upi_id
    FROM tbl_lc_wallets w
    LEFT JOIN tbl_members m ON w.user_id = m.id
    LEFT JOIN tbl_withdrawal_accounts wa ON w.user_id = wa.user_id
    ORDER BY w.total_earned DESC, w.total_reels_watched DESC
    LIMIT 300
");
if ($qUsers) {
    while ($row = mysqli_fetch_assoc($qUsers)) {
        $userWallets[] = $row;
    }
}

// Fetch Daily Reels Watching Stats
$dailyStats = [];
$qDaily = mysqli_query($con, "
    SELECT watch_date,
           COUNT(*) AS reels_watched,
           COUNT(DISTINCT user_id) AS unique_users,
           ROUND(SUM(coins_earned), 4) AS coins_distributed
    FROM tbl_reel_watch_logs
    GROUP BY watch_date
    ORDER BY watch_date DESC
    LIMIT 90
");
if ($qDaily) {
    while ($row = mysqli_fetch_assoc($qDaily)) {
        $dailyStats[] = $row;
    }
}

// Fetch Recent Coin & Withdrawal Transactions
$transactions = [];
$qTxn = mysqli_query($con, "
    SELECT t.*, m.name AS user_name, m.mobile AS user_mobile
    FROM tbl_lc_transactions t
    LEFT JOIN tbl_members m ON t.user_id = m.id
    ORDER BY t.id DESC
    LIMIT 200
");
if ($qTxn) {
    while ($row = mysqli_fetch_assoc($qTxn)) {
        $transactions[] = $row;
    }
}
?>

<?php include("header.php"); ?>

<main class="w-full px-4 sm:px-6 lg:px-8 py-6 space-y-6">

  <!-- Header Banner -->
  <div class="rounded-2xl p-6 text-white relative overflow-hidden shadow-md" style="background: linear-gradient(135deg, #0F172A 0%, #1E293B 55%, #334155 100%);">
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
      <div>
        <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-amber-500/20 border border-amber-400/30 text-amber-300 text-[11px] font-bold uppercase tracking-wider mb-2">
          <i class="fa-solid fa-coins"></i> LC Coin Rewards & Withdrawals
        </div>
        <h2 class="text-xl sm:text-2xl font-extrabold tracking-tight">Reels Watching Rewards & Payout Management</h2>
        <p class="text-xs sm:text-sm text-slate-300 mt-1">1 Reel (≥50% watched) = 0.01 LC Coin • 100 Reels = ₹1 • Min Withdrawal: ₹100</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <span class="px-3.5 py-2 rounded-xl bg-amber-500/15 border border-amber-400/30 text-xs font-bold text-amber-200">
          Pending Requests: <b class="text-white"><?= $aggStats['pending_req_count'] ?></b>
        </span>
        <span class="px-3.5 py-2 rounded-xl bg-blue-500/15 border border-blue-400/30 text-xs font-bold text-blue-200">
          Approved (Unpaid): <b class="text-white"><?= $aggStats['approved_req_count'] ?></b>
        </span>
        <a href="admin_monetization.php" class="px-3.5 py-2 rounded-xl bg-indigo-500/30 hover:bg-indigo-500/50 border border-indigo-400/40 text-xs font-bold text-white transition">
          <i class="fa-solid fa-sack-dollar mr-1"></i> Creator Monetization & Brand Promos
        </a>
      </div>
    </div>
  </div>

  <!-- KPI Cards -->
  <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
    <div class="premium-card p-4 border border-slate-200/80">
      <div class="text-[11px] font-bold text-slate-400 uppercase">Total Reels Watched</div>
      <div class="text-2xl font-extrabold text-blue-600 mt-1"><?= number_format($aggStats['total_reels_watched']) ?></div>
      <div class="text-[11px] text-slate-500 mt-0.5"><?= $aggStats['total_wallets'] ?> earning users</div>
    </div>
    <div class="premium-card p-4 border border-slate-200/80">
      <div class="text-[11px] font-bold text-slate-400 uppercase">Total Coins Earned</div>
      <div class="text-2xl font-extrabold text-amber-600 mt-1"><?= number_format($aggStats['total_coins_earned'], 2) ?> LC</div>
      <div class="text-[11px] text-slate-500 mt-0.5">₹<?= number_format($aggStats['total_coins_earned'], 2) ?> value</div>
    </div>
    <div class="premium-card p-4 border border-slate-200/80">
      <div class="text-[11px] font-bold text-slate-400 uppercase">User Balances</div>
      <div class="text-2xl font-extrabold text-slate-900 mt-1">₹<?= number_format($aggStats['total_available_balance'], 2) ?></div>
      <div class="text-[11px] text-slate-500 mt-0.5">Available across wallets</div>
    </div>
    <div class="premium-card p-4 border border-slate-200/80">
      <div class="text-[11px] font-bold text-slate-400 uppercase">Pending Payouts</div>
      <div class="text-2xl font-extrabold text-orange-600 mt-1">₹<?= number_format($aggStats['pending_withdrawal_amt'], 2) ?></div>
      <div class="text-[11px] text-slate-500 mt-0.5">Reserved in requests</div>
    </div>
    <div class="premium-card p-4 border border-slate-200/80 col-span-2 sm:col-span-1">
      <div class="text-[11px] font-bold text-slate-400 uppercase">Total Paid Out</div>
      <div class="text-2xl font-extrabold text-emerald-600 mt-1">₹<?= number_format($aggStats['paid_withdrawal_amt'], 2) ?></div>
      <div class="text-[11px] text-slate-500 mt-0.5">Completed payouts</div>
    </div>
  </div>

  <!-- Flash Toast -->
  <?php if (isset($_SESSION['lc_msg'])): ?>
    <?php $isErr = ($_SESSION['lc_msg_type'] ?? '') === 'error'; ?>
    <div class="p-4 rounded-xl flex items-center justify-between border <?= $isErr ? 'bg-rose-50 border-rose-200 text-rose-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800' ?>">
      <div class="flex items-center gap-3">
        <i class="fa-solid <?= $isErr ? 'fa-triangle-exclamation' : 'fa-circle-check' ?> text-base"></i>
        <span class="text-xs font-semibold"><?= lc_e($_SESSION['lc_msg']); unset($_SESSION['lc_msg'], $_SESSION['lc_msg_type']); ?></span>
      </div>
      <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-600"><i class="fa-solid fa-xmark"></i></button>
    </div>
  <?php endif; ?>

  <!-- Section Navigation Tabs -->
  <div class="premium-card overflow-hidden">
    <div class="px-5 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3 bg-white">
      <div class="flex gap-2 overflow-x-auto">
        <button onclick="switchMainTab('withdrawals')" id="mtab-withdrawals" class="main-tab-btn px-4 py-2 rounded-xl text-xs font-bold bg-blue-600 text-white shadow-sm cursor-pointer">
          <i class="fa-solid fa-money-bill-transfer mr-1.5"></i>Withdrawals (<?= count($withdrawals) ?>)
        </button>
        <button onclick="switchMainTab('users')" id="mtab-users" class="main-tab-btn px-4 py-2 rounded-xl text-xs font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer">
          <i class="fa-solid fa-users mr-1.5"></i>Users & Balances (<?= count($userWallets) ?>)
        </button>
        <button onclick="switchMainTab('daily')" id="mtab-daily" class="main-tab-btn px-4 py-2 rounded-xl text-xs font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer">
          <i class="fa-solid fa-calendar-days mr-1.5"></i>Daily Watch Stats (<?= count($dailyStats) ?>)
        </button>
        <button onclick="switchMainTab('txns')" id="mtab-txns" class="main-tab-btn px-4 py-2 rounded-xl text-xs font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer">
          <i class="fa-solid fa-receipt mr-1.5"></i>Transaction History (<?= count($transactions) ?>)
        </button>
      </div>

      <div class="subheader-search">
        <i class="fa-solid fa-search subheader-search-icon"></i>
        <input type="search" id="globalSearchInput" placeholder="Search user, mobile, req ID, UPI, A/C...">
      </div>
    </div>

    <!-- TAB 1: WITHDRAWAL REQUESTS -->
    <div id="panel-withdrawals" class="main-panel">
      <div class="px-5 py-2.5 border-b border-slate-100 flex gap-2 overflow-x-auto bg-slate-50/50">
        <button onclick="filterWithdrawals('all')" id="wsub-all" class="wd-sub-btn px-3 py-1 rounded-lg text-xs font-bold bg-slate-800 text-white cursor-pointer">All</button>
        <button onclick="filterWithdrawals('Pending')" id="wsub-Pending" class="wd-sub-btn px-3 py-1 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-700 cursor-pointer">Pending (<?= $aggStats['pending_req_count'] ?>)</button>
        <button onclick="filterWithdrawals('Approved')" id="wsub-Approved" class="wd-sub-btn px-3 py-1 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-700 cursor-pointer">Approved (<?= $aggStats['approved_req_count'] ?>)</button>
        <button onclick="filterWithdrawals('Paid')" id="wsub-Paid" class="wd-sub-btn px-3 py-1 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-700 cursor-pointer">Paid</button>
        <button onclick="filterWithdrawals('Rejected')" id="wsub-Rejected" class="wd-sub-btn px-3 py-1 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-700 cursor-pointer">Rejected</button>
      </div>

      <?php if (empty($withdrawals)): ?>
        <div class="py-14 text-center text-slate-400 text-sm font-medium">No withdrawal requests submitted yet.</div>
      <?php else: ?>
        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse">
            <thead class="bg-slate-50">
              <tr>
                <th class="premium-th px-4 py-3">Request ID & Date</th>
                <th class="premium-th px-4 py-3">User & Wallet</th>
                <th class="premium-th px-4 py-3">Amount</th>
                <th class="premium-th px-4 py-3">Payout Method & Bank / UPI Details</th>
                <th class="premium-th px-4 py-3">Status</th>
                <th class="premium-th px-4 py-3 text-center">Action</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 bg-white">
              <?php foreach ($withdrawals as $w): ?>
                <?php
                  $wJson = htmlspecialchars(json_encode($w, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                  $st = $w['status'];
                  $stBadge = $st === 'Paid'
                      ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                      : ($st === 'Approved' ? 'bg-blue-50 text-blue-700 border-blue-200'
                      : ($st === 'Rejected' ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-amber-50 text-amber-700 border-amber-200'));
                ?>
                <tr class="hover:bg-slate-50/70 transition searchable-row wd-row" data-status="<?= lc_e($st) ?>">
                  <td class="px-4 py-3.5 text-xs">
                    <div class="font-extrabold text-slate-900"><?= lc_e($w['request_code'] ?: ('WD #' . $w['id'])) ?></div>
                    <div class="text-slate-500 mt-0.5"><?= date('d M Y, h:i A', strtotime($w['created_at'])) ?></div>
                  </td>
                  <td class="px-4 py-3.5 text-xs">
                    <div class="font-bold text-slate-900 text-sm"><?= lc_e($w['user_name'] ?: 'User #' . $w['user_id']) ?></div>
                    <div class="text-slate-500"><?= lc_e($w['user_mobile']) ?></div>
                    <div class="text-blue-600 font-semibold mt-0.5">
                      Bal: ₹<?= number_format((float)$w['current_wallet_balance'], 2) ?> • <?= intval($w['total_reels_watched']) ?> reels
                    </div>
                  </td>
                  <td class="px-4 py-3.5">
                    <div class="text-base font-extrabold text-slate-900">₹<?= number_format((float)$w['amount'], 2) ?></div>
                    <div class="text-[11px] font-semibold text-amber-700"><?= number_format((float)$w['amount'], 2) ?> LC</div>
                  </td>
                  <td class="px-4 py-3.5 text-xs">
                    <span class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-700 font-bold uppercase text-[10px]">
                      <?= $w['payment_method'] === 'bank' ? 'Bank Transfer' : 'UPI' ?>
                    </span>
                    <?php if ($w['payment_method'] === 'bank'): ?>
                      <div class="mt-1 font-semibold text-slate-800"><?= lc_e($w['account_holder_name']) ?></div>
                      <div class="text-slate-600">A/C: <b><?= lc_e($w['bank_account_number']) ?></b> • IFSC: <b><?= lc_e($w['ifsc_code']) ?></b></div>
                    <?php else: ?>
                      <div class="mt-1 font-bold text-slate-800">UPI: <?= lc_e($w['upi_id']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($w['transaction_ref'])): ?>
                      <div class="text-emerald-700 font-bold mt-0.5">Ref: <?= lc_e($w['transaction_ref']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td class="px-4 py-3.5 text-xs">
                    <span class="px-2.5 py-1 rounded-full border font-bold <?= $stBadge ?>"><?= lc_e($st) ?></span>
                    <?php if (!empty($w['admin_remarks'])): ?>
                      <div class="text-[11px] text-slate-500 mt-1 max-w-[180px] truncate" title="<?= lc_e($w['admin_remarks']) ?>">
                        <?= lc_e($w['admin_remarks']) ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td class="px-4 py-3.5 text-center">
                    <?php if ($st === 'Pending' || $st === 'Approved'): ?>
                      <button onclick='openProcessModal(<?= $wJson ?>)' class="px-3 py-1.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold cursor-pointer transition">
                        Manage
                      </button>
                    <?php else: ?>
                      <span class="text-xs text-slate-400 font-semibold">Closed</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <!-- TAB 2: USER WALLETS & REELS -->
    <div id="panel-users" class="main-panel hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
          <thead class="bg-slate-50">
            <tr>
              <th class="premium-th px-4 py-3">User</th>
              <th class="premium-th px-4 py-3">Total Reels Watched</th>
              <th class="premium-th px-4 py-3">Total Coins Earned</th>
              <th class="premium-th px-4 py-3">Available Balance</th>
              <th class="premium-th px-4 py-3">Pending / Withdrawn</th>
              <th class="premium-th px-4 py-3">Registered Payout Details</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white">
            <?php foreach ($userWallets as $u): ?>
              <tr class="hover:bg-slate-50/70 transition searchable-row">
                <td class="px-4 py-3 text-xs">
                  <div class="font-bold text-slate-900 text-sm"><?= lc_e($u['name'] ?: 'User #' . $u['user_id']) ?></div>
                  <div class="text-slate-500"><?= lc_e($u['mobile']) ?> • <?= lc_e($u['email']) ?></div>
                </td>
                <td class="px-4 py-3 text-sm font-extrabold text-blue-600"><?= number_format(intval($u['total_reels_watched'])) ?></td>
                <td class="px-4 py-3 text-sm font-extrabold text-amber-700"><?= number_format((float)$u['total_earned'], 2) ?> LC</td>
                <td class="px-4 py-3 text-sm font-extrabold text-slate-900">₹<?= number_format((float)$u['balance'], 2) ?></td>
                <td class="px-4 py-3 text-xs">
                  <div class="text-orange-600 font-bold">Pending: ₹<?= number_format((float)$u['pending_withdrawal'], 2) ?></div>
                  <div class="text-emerald-600 font-bold">Paid: ₹<?= number_format((float)$u['total_withdrawn'], 2) ?></div>
                </td>
                <td class="px-4 py-3 text-xs">
                  <?php if (!empty($u['preferred_method'])): ?>
                    <span class="px-2 py-0.5 rounded bg-slate-100 font-bold uppercase text-[10px]"><?= lc_e($u['preferred_method']) ?></span>
                    <?php if (!empty($u['upi_id'])): ?>
                      <div class="text-slate-700 mt-0.5">UPI: <b><?= lc_e($u['upi_id']) ?></b></div>
                    <?php endif; ?>
                    <?php if (!empty($u['bank_account_number'])): ?>
                      <div class="text-slate-600">Bank: <?= lc_e($u['account_holder_name']) ?> • <?= lc_e($u['bank_account_number']) ?> (<?= lc_e($u['ifsc_code']) ?>)</div>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="text-slate-400 italic">Not configured</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- TAB 3: DAILY WATCH STATS -->
    <div id="panel-daily" class="main-panel hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
          <thead class="bg-slate-50">
            <tr>
              <th class="premium-th px-4 py-3">Date</th>
              <th class="premium-th px-4 py-3">Total Reels Watched</th>
              <th class="premium-th px-4 py-3">Active Watching Users</th>
              <th class="premium-th px-4 py-3">LC Coins Distributed</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white">
            <?php foreach ($dailyStats as $d): ?>
              <tr class="hover:bg-slate-50/70 transition searchable-row">
                <td class="px-4 py-3 text-sm font-bold text-slate-900"><?= date('d M Y (D)', strtotime($d['watch_date'])) ?></td>
                <td class="px-4 py-3 text-sm font-extrabold text-blue-600"><?= number_format(intval($d['reels_watched'])) ?> reels</td>
                <td class="px-4 py-3 text-sm font-bold text-slate-700"><?= number_format(intval($d['unique_users'])) ?> users</td>
                <td class="px-4 py-3 text-sm font-extrabold text-amber-700">+<?= number_format((float)$d['coins_distributed'], 2) ?> LC (₹<?= number_format((float)$d['coins_distributed'], 2) ?>)</td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- TAB 4: COIN & WITHDRAWAL TRANSACTION HISTORY -->
    <div id="panel-txns" class="main-panel hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
          <thead class="bg-slate-50">
            <tr>
              <th class="premium-th px-4 py-3">ID & Time</th>
              <th class="premium-th px-4 py-3">User</th>
              <th class="premium-th px-4 py-3">Type</th>
              <th class="premium-th px-4 py-3">Amount</th>
              <th class="premium-th px-4 py-3">Balance After</th>
              <th class="premium-th px-4 py-3">Description</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white">
            <?php foreach ($transactions as $t): ?>
              <tr class="hover:bg-slate-50/70 transition searchable-row">
                <td class="px-4 py-3 text-xs text-slate-500">
                  <div class="font-bold text-slate-800">#<?= intval($t['id']) ?></div>
                  <div><?= date('d M Y, h:i A', strtotime($t['created_at'])) ?></div>
                </td>
                <td class="px-4 py-3 text-xs">
                  <div class="font-bold text-slate-900"><?= lc_e($t['user_name'] ?: 'User #' . $t['user_id']) ?></div>
                  <div class="text-slate-500"><?= lc_e($t['user_mobile']) ?></div>
                </td>
                <td class="px-4 py-3 text-xs">
                  <?php
                    $tCls = $t['type'] === 'debit' ? 'bg-rose-50 text-rose-700' : ($t['type'] === 'refund' ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700');
                  ?>
                  <span class="px-2 py-0.5 rounded-full font-bold uppercase text-[10px] <?= $tCls ?>"><?= lc_e($t['type']) ?></span>
                </td>
                <td class="px-4 py-3 text-sm font-extrabold <?= $t['type'] === 'debit' ? 'text-rose-600' : 'text-emerald-600' ?>">
                  <?= $t['type'] === 'debit' ? '-' : '+' ?><?= number_format((float)$t['amount'], 2) ?> LC
                </td>
                <td class="px-4 py-3 text-xs font-bold text-slate-700"><?= number_format((float)$t['balance_after'], 2) ?> LC</td>
                <td class="px-4 py-3 text-xs text-slate-600"><?= lc_e($t['description']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</main>

<!-- Process Withdrawal Modal -->
<div id="processModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-sm p-4 overflow-y-auto">
  <div class="bg-white rounded-3xl w-full max-w-lg shadow-2xl border border-slate-200 overflow-hidden my-auto">
    <div class="px-6 py-4 bg-slate-900 text-white flex items-center justify-between">
      <div>
        <div class="text-[11px] font-bold text-amber-300 uppercase" id="pmCode">WD-2026-0001</div>
        <h3 class="text-lg font-extrabold" id="pmUser">User Name</h3>
      </div>
      <button type="button" onclick="closeProcessModal()" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-white cursor-pointer">
        <i class="fa-solid fa-xmark"></i>
      </button>
    </div>

    <form method="POST" action="" class="p-6 space-y-4">
      <input type="hidden" name="csrf_token" value="<?= lc_e($_SESSION['admin_lc_csrf']) ?>">
      <input type="hidden" name="action" value="process_withdrawal">
      <input type="hidden" name="request_id" id="pmReqId">

      <div id="pmDetails" class="bg-slate-50 border border-slate-200 rounded-2xl p-4 text-xs space-y-1.5"></div>

      <div>
        <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-2">Action</label>
        <div class="grid grid-cols-3 gap-2">
          <label id="optApproveLabel" class="flex items-center justify-center gap-1.5 p-2.5 rounded-xl border border-slate-200 cursor-pointer has-[:checked]:bg-blue-50 has-[:checked]:border-blue-500 has-[:checked]:text-blue-800 text-xs font-bold">
            <input type="radio" name="decision" value="Approved" class="accent-blue-600"> Approve
          </label>
          <label class="flex items-center justify-center gap-1.5 p-2.5 rounded-xl border border-slate-200 cursor-pointer has-[:checked]:bg-emerald-50 has-[:checked]:border-emerald-500 has-[:checked]:text-emerald-800 text-xs font-bold">
            <input type="radio" name="decision" value="Paid" class="accent-emerald-600" checked> Mark Paid
          </label>
          <label class="flex items-center justify-center gap-1.5 p-2.5 rounded-xl border border-slate-200 cursor-pointer has-[:checked]:bg-rose-50 has-[:checked]:border-rose-500 has-[:checked]:text-rose-800 text-xs font-bold">
            <input type="radio" name="decision" value="Rejected" class="accent-rose-600"> Reject
          </label>
        </div>
      </div>

      <div>
        <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">UTR / Transaction Reference ID (for Paid)</label>
        <input type="text" name="transaction_ref" id="pmTxnRef" placeholder="e.g., UTR1234567890"
               class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-sm font-semibold focus:outline-none focus:border-blue-500">
      </div>

      <div>
        <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">Admin Remarks (Optional)</label>
        <textarea name="admin_remarks" id="pmRemarks" rows="2" placeholder="Payment completed / rejection reason..."
                  class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-sm focus:outline-none focus:border-blue-500"></textarea>
      </div>

      <div class="flex justify-end gap-2 pt-2">
        <button type="button" onclick="closeProcessModal()" class="px-4 py-2.5 rounded-xl border border-slate-200 text-xs font-bold text-slate-600 cursor-pointer">Cancel</button>
        <button type="submit" class="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-extrabold cursor-pointer">Confirm Action</button>
      </div>
    </form>
  </div>
</div>

<script>
let activeWdFilter = 'all';

function switchMainTab(tab) {
  document.querySelectorAll('.main-panel').forEach(p => p.classList.add('hidden'));
  document.getElementById('panel-' + tab)?.classList.remove('hidden');

  document.querySelectorAll('.main-tab-btn').forEach(btn => {
    btn.className = 'main-tab-btn px-4 py-2 rounded-xl text-xs font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 cursor-pointer';
  });
  const activeBtn = document.getElementById('mtab-' + tab);
  if (activeBtn) {
    activeBtn.className = 'main-tab-btn px-4 py-2 rounded-xl text-xs font-bold bg-blue-600 text-white shadow-sm cursor-pointer';
  }
}

function filterWithdrawals(status) {
  activeWdFilter = status;
  document.querySelectorAll('.wd-sub-btn').forEach(b => {
    b.className = 'wd-sub-btn px-3 py-1 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-700 cursor-pointer';
  });
  const act = document.getElementById('wsub-' + status);
  if (act) {
    act.className = 'wd-sub-btn px-3 py-1 rounded-lg text-xs font-bold bg-slate-800 text-white cursor-pointer';
  }
  applyGlobalSearch();
}

function applyGlobalSearch() {
  const q = (document.getElementById('globalSearchInput').value || '').toLowerCase().trim();
  document.querySelectorAll('.searchable-row').forEach(row => {
    const matchText = q === '' || row.innerText.toLowerCase().includes(q);
    let matchStatus = true;
    if (row.classList.contains('wd-row') && activeWdFilter !== 'all') {
      matchStatus = row.dataset.status === activeWdFilter;
    }
    row.style.display = (matchText && matchStatus) ? '' : 'none';
  });
}

document.getElementById('globalSearchInput')?.addEventListener('input', applyGlobalSearch);

function openProcessModal(w) {
  document.getElementById('pmReqId').value = w.id;
  document.getElementById('pmCode').textContent = w.request_code || ('WD #' + w.id);
  document.getElementById('pmUser').textContent = (w.user_name || ('User #' + w.user_id)) + ' • ₹' + Number(w.amount).toFixed(2);
  document.getElementById('pmTxnRef').value = w.transaction_ref || '';
  document.getElementById('pmRemarks').value = w.admin_remarks || '';

  const approveLabel = document.getElementById('optApproveLabel');
  if (approveLabel) {
    approveLabel.style.display = (w.status === 'Pending') ? 'flex' : 'none';
  }
  const defaultRadio = document.querySelector(`input[name="decision"][value="${w.status === 'Pending' ? 'Approved' : 'Paid'}"]`);
  if (defaultRadio) defaultRadio.checked = true;

  const bankHtml = w.payment_method === 'bank'
    ? `<div><b>Method:</b> Bank Transfer</div>
       <div><b>Holder:</b> ${esc(w.account_holder_name)}</div>
       <div><b>A/C Number:</b> ${esc(w.bank_account_number)}</div>
       <div><b>IFSC:</b> ${esc(w.ifsc_code)}</div>`
    : `<div><b>Method:</b> UPI</div>
       <div><b>UPI ID:</b> ${esc(w.upi_id)}</div>`;

  document.getElementById('pmDetails').innerHTML = `
    <div class="text-sm font-extrabold text-slate-900 mb-1">Payout Amount: ₹${Number(w.amount).toFixed(2)}</div>
    ${bankHtml}
    <div class="pt-1 text-slate-500">Current Wallet Bal: ₹${Number(w.current_wallet_balance || 0).toFixed(2)} • Reels Watched: ${w.total_reels_watched || 0}</div>
  `;

  const modal = document.getElementById('processModal');
  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function closeProcessModal() {
  const modal = document.getElementById('processModal');
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}

function esc(s) {
  return String(s || '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
}
</script>

</body>
</html>
