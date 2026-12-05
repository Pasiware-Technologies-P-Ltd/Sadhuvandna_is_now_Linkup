<?php
include("../connection.php");
require_once("../ramkatha_schema.php");
require_once("../ramkatha_mailer.php");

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

ensure_ramkatha_table($con);

if (empty($_SESSION['admin_rk_csrf'])) {
    $_SESSION['admin_rk_csrf'] = bin2hex(random_bytes(24));
}

// Helper for CSV formula neutralization
function rk_csv_safe($val): string {
    $str = (string)$val;
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

// 1. Handle CSV Export before outputting HTML
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="ramkatha_guest_registrations_' . date('Y-m-d_His') . '.csv"');
    echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel Hindi/Gujarati support

    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Reg Code', 'Full Name', 'Mobile', 'Email', 'Village/City', 'Tehsil', 'District',
        'Total Members', 'Arrival Date', 'Arrival Details', 'Departure Date', 'Departure Details',
        'Need Stay', 'Stay Persons', 'Need Food', 'Food Persons', 'Elderly/Children Special Needs',
        'Willing to Donate (Anudan)', 'Donation Details',
        'Special Notes', 'Language', 'Status', 'Room No / Hall', 'Admin Remarks', 'Mail Sent', 'Submitted At'
    ]);

    $expRes = mysqli_query($con, "SELECT * FROM tbl_ramkatha_registrations WHERE deleted_at IS NULL ORDER BY id DESC");
    if ($expRes) {
        while ($r = mysqli_fetch_assoc($expRes)) {
            fputcsv($out, [
                rk_csv_safe($r['registration_code']),
                rk_csv_safe($r['full_name']),
                rk_csv_safe($r['mobile']),
                rk_csv_safe($r['email'] ?? ''),
                rk_csv_safe($r['village_city']),
                rk_csv_safe($r['tehsil']),
                rk_csv_safe($r['district']),
                intval($r['total_members']),
                rk_csv_safe($r['arrival_date']),
                rk_csv_safe($r['arrival_other'] ?? ''),
                rk_csv_safe($r['departure_date']),
                rk_csv_safe($r['departure_other'] ?? ''),
                rk_csv_safe($r['need_stay']),
                intval($r['stay_persons']),
                rk_csv_safe($r['need_food']),
                intval($r['food_persons']),
                rk_csv_safe($r['has_elderly_or_children']),
                rk_csv_safe($r['willing_to_donate'] ?? 'No'),
                rk_csv_safe($r['donation_details'] ?? ''),
                rk_csv_safe($r['special_notes'] ?? ''),
                rk_csv_safe($r['preferred_language']),
                rk_csv_safe($r['status']),
                rk_csv_safe($r['room_number'] ?? ''),
                rk_csv_safe($r['admin_remarks'] ?? ''),
                $r['mail_sent'] ? 'Yes' : 'No',
                rk_csv_safe($r['created_at']),
            ]);
        }
    }
    fclose($out);
    exit;
}

// 2. Handle POST Actions (Respond / Update Status + Room + Email, or Soft Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['admin_rk_csrf'], $csrf)) {
        $_SESSION['rk_msg'] = 'Security token expired. Please try again.';
        $_SESSION['rk_msg_type'] = 'error';
        header("Location: admin_ramkatha_registrations");
        exit;
    }

    // Soft Delete Action
    if (isset($_POST['action']) && $_POST['action'] === 'delete' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        $stmtDel = $con->prepare("UPDATE tbl_ramkatha_registrations SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL");
        if ($stmtDel) {
            $stmtDel->bind_param("i", $id);
            $stmtDel->execute();
            $stmtDel->close();
            $_SESSION['rk_msg'] = "Registration #$id moved to archive.";
            $_SESSION['rk_msg_type'] = 'success';
        }
        header("Location: admin_ramkatha_registrations");
        exit;
    }

    // Confirm / Reject / Update Status + Send Email
    if (isset($_POST['action']) && $_POST['action'] === 'respond' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        $newStatus = trim((string)($_POST['status'] ?? 'Pending'));
        $roomNumber = trim((string)($_POST['room_number'] ?? ''));
        $adminRemarks = trim((string)($_POST['admin_remarks'] ?? ''));
        $emailOverride = trim((string)($_POST['guest_email'] ?? ''));
        $sendEmail = isset($_POST['send_email']) && $_POST['send_email'] === '1';

        if (!in_array($newStatus, ['Pending', 'Confirmed', 'Rejected'], true)) {
            $_SESSION['rk_msg'] = 'Invalid status selected.';
            $_SESSION['rk_msg_type'] = 'error';
            header("Location: admin_ramkatha_registrations");
            exit;
        }

        if ($emailOverride !== '' && !filter_var($emailOverride, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['rk_msg'] = 'The provided email address is invalid.';
            $_SESSION['rk_msg_type'] = 'error';
            header("Location: admin_ramkatha_registrations");
            exit;
        }

        // If Rejected, clear room number unless kept intentionally? Better clear if rejected
        $roomToSave = ($newStatus === 'Confirmed' && $roomNumber !== '') ? $roomNumber : ($newStatus === 'Confirmed' ? null : '');
        if ($newStatus !== 'Confirmed') {
            $roomToSave = null;
        }

        mysqli_begin_transaction($con);
        try {
            $stmtFetch = $con->prepare("SELECT * FROM tbl_ramkatha_registrations WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            $stmtFetch->bind_param("i", $id);
            $stmtFetch->execute();
            $resFetch = $stmtFetch->get_result();
            $guest = $resFetch ? $resFetch->fetch_assoc() : null;
            $stmtFetch->close();

            if (!$guest) {
                throw new Exception("Registration record not found.");
            }

            $finalEmail = $emailOverride !== '' ? $emailOverride : ($guest['email'] ?? null);
            $remarksOrNull = $adminRemarks !== '' ? $adminRemarks : null;

            $stmtUpd = $con->prepare("
                UPDATE tbl_ramkatha_registrations
                SET status = ?, room_number = ?, admin_remarks = ?, email = ?
                WHERE id = ? AND deleted_at IS NULL
            ");
            $stmtUpd->bind_param("ssssi", $newStatus, $roomToSave, $remarksOrNull, $finalEmail, $id);
            if (!$stmtUpd->execute()) {
                throw new Exception("Database update failed.");
            }
            $stmtUpd->close();

            mysqli_commit($con);

            // Merge updated values for mailer
            $guest['status'] = $newStatus;
            $guest['room_number'] = $roomToSave;
            $guest['admin_remarks'] = $remarksOrNull;
            $guest['email'] = $finalEmail;

            $mailNotice = '';
            if ($sendEmail && in_array($newStatus, ['Confirmed', 'Rejected'], true)) {
                if (!empty($finalEmail)) {
                    $mailRes = send_ramkatha_guest_email($guest, $newStatus);
                    if ($mailRes['success']) {
                        $stmtMail = $con->prepare("UPDATE tbl_ramkatha_registrations SET mail_sent = 1, mail_sent_at = NOW() WHERE id = ?");
                        $stmtMail->bind_param("i", $id);
                        $stmtMail->execute();
                        $stmtMail->close();
                        $mailNotice = " & email sent to {$finalEmail}.";
                        $_SESSION['rk_msg_type'] = 'success';
                    } else {
                        $mailNotice = " (Status saved, but email failed: " . $mailRes['error'] . ")";
                        $_SESSION['rk_msg_type'] = 'error';
                    }
                } else {
                    $mailNotice = " (Status saved, no email address available to notify.)";
                    $_SESSION['rk_msg_type'] = 'success';
                }
            } else {
                $_SESSION['rk_msg_type'] = 'success';
            }

            $_SESSION['rk_msg'] = "Registration {$guest['registration_code']} updated to '{$newStatus}'{$mailNotice}";
        } catch (Throwable $e) {
            mysqli_rollback($con);
            $_SESSION['rk_msg'] = "Error: " . $e->getMessage();
            $_SESSION['rk_msg_type'] = 'error';
        }

        header("Location: admin_ramkatha_registrations");
        exit;
    }
}

// 3. Fetch all non-deleted registrations and compute summary stats
$registrations = [];
$stats = [
    'total' => 0,
    'pending' => 0,
    'confirmed' => 0,
    'rejected' => 0,
    'total_members' => 0,
    'stay_persons' => 0,
    'food_persons' => 0,
    'elderly_groups' => 0,
    'donation_interested' => 0,
];

$q = mysqli_query($con, "SELECT * FROM tbl_ramkatha_registrations WHERE deleted_at IS NULL ORDER BY id DESC");
if ($q) {
    while ($row = mysqli_fetch_assoc($q)) {
        $registrations[] = $row;
        $stats['total']++;
        if ($row['status'] === 'Pending') $stats['pending']++;
        elseif ($row['status'] === 'Confirmed') $stats['confirmed']++;
        elseif ($row['status'] === 'Rejected') $stats['rejected']++;

        if ($row['status'] !== 'Rejected') {
            $stats['total_members'] += intval($row['total_members']);
            if ($row['need_stay'] === 'Yes') {
                $stats['stay_persons'] += intval($row['stay_persons']);
            }
            if ($row['need_food'] === 'Yes') {
                $stats['food_persons'] += intval($row['food_persons']);
            }
        }
        if ($row['has_elderly_or_children'] === 'Yes') {
            $stats['elderly_groups']++;
        }
        if (($row['willing_to_donate'] ?? 'No') === 'Yes') {
            $stats['donation_interested']++;
        }
    }
}

// Compute Public Form URL cleanly
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$scriptDir = dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/web/admin/x.php'));
$basePath = rtrim(str_replace('\\', '/', $scriptDir), '/');
$publicFormUrl = "{$scheme}://{$host}{$basePath}/ramkatha_registration";
?>

<?php include("header.php"); ?>

<main class="w-full px-4 sm:px-6 lg:px-8 py-6 space-y-6">

  <!-- Public Shareable Link Banner -->
  <div class="rounded-2xl p-5 sm:p-6 text-white relative overflow-hidden shadow-md" style="background: linear-gradient(135deg, #9A3412 0%, #C2410C 55%, #EA580C 100%);">
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
      <div>
        <div class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/15 border border-white/25 text-[11px] font-bold uppercase tracking-wider text-amber-100 mb-2">
          <i class="fa-solid fa-om"></i> पूज्य श्री मोरारी बापू की रामकथा – राजकोट (09 दिसंबर 2026)
        </div>
        <h2 class="text-xl sm:text-2xl font-extrabold tracking-tight">अतिथि पंजीकरण प्रबंधन (Ramkatha Guest Portal)</h2>
        <p class="text-xs sm:text-sm text-orange-100 mt-1">सीताराम छात्रालय, राजकोट में ठहरने व भोजन की व्यवस्था हेतु अतिथि पंजीकरण, सीट/रूम आवंटन एवं ईमेल सूचना।</p>
      </div>

      <div class="flex flex-wrap items-center gap-2.5">
        <div class="flex items-center bg-black/20 border border-white/25 rounded-xl px-3 py-2 text-xs font-mono text-amber-100 max-w-xs sm:max-w-sm truncate" id="publicUrlText">
          <?= rk_escape($publicFormUrl) ?>
        </div>
        <button type="button" onclick="copyPublicLink()" class="px-3.5 py-2 bg-white text-orange-800 hover:bg-orange-50 rounded-xl text-xs font-bold shadow-sm flex items-center gap-1.5 cursor-pointer transition">
          <i class="fa-regular fa-copy"></i> <span id="copyBtnLabel">Copy Form Link</span>
        </button>
        <a href="../ramkatha_registration" target="_blank" class="px-3.5 py-2 bg-white/15 hover:bg-white/25 text-white border border-white/30 rounded-xl text-xs font-bold flex items-center gap-1.5 transition">
          <i class="fa-solid fa-arrow-up-right-from-square"></i> Open Form
        </a>
      </div>
    </div>
  </div>

  <!-- Summary KPI Cards -->
  <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
    <div class="premium-card p-4 border border-slate-200/80">
      <div class="flex items-center justify-between">
        <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Registrations</span>
        <span class="w-8 h-8 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center"><i class="fa-solid fa-file-signature text-xs"></i></span>
      </div>
      <div class="text-2xl font-extrabold text-slate-900 mt-2"><?= $stats['total'] ?></div>
      <div class="text-[11px] text-slate-500 mt-0.5">Pending: <b class="text-amber-600"><?= $stats['pending'] ?></b> • Confirmed: <b class="text-emerald-600"><?= $stats['confirmed'] ?></b></div>
    </div>

    <div class="premium-card p-4 border border-slate-200/80">
      <div class="flex items-center justify-between">
        <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Total Guests</span>
        <span class="w-8 h-8 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center"><i class="fa-solid fa-users text-xs"></i></span>
      </div>
      <div class="text-2xl font-extrabold text-slate-900 mt-2"><?= $stats['total_members'] ?></div>
      <div class="text-[11px] text-slate-500 mt-0.5">Active members (excl. rejected)</div>
    </div>

    <div class="premium-card p-4 border border-slate-200/80">
      <div class="flex items-center justify-between">
        <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Stay Needed</span>
        <span class="w-8 h-8 rounded-lg bg-orange-50 text-orange-600 flex items-center justify-center"><i class="fa-solid fa-bed text-xs"></i></span>
      </div>
      <div class="text-2xl font-extrabold text-orange-700 mt-2"><?= $stats['stay_persons'] ?></div>
      <div class="text-[11px] text-slate-500 mt-0.5">Persons requesting room</div>
    </div>

    <div class="premium-card p-4 border border-slate-200/80">
      <div class="flex items-center justify-between">
        <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Food Needed</span>
        <span class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center"><i class="fa-solid fa-utensils text-xs"></i></span>
      </div>
      <div class="text-2xl font-extrabold text-emerald-700 mt-2"><?= $stats['food_persons'] ?></div>
      <div class="text-[11px] text-slate-500 mt-0.5">Persons requesting bhojan</div>
    </div>
  </div>

  <!-- Main Table Card -->
  <div class="premium-card overflow-hidden">
    <!-- Sub-Header / Action Bar -->
    <div class="page-subheader">
      <div class="page-subheader-left">
        <a href="index.php" class="btn-back-nav">
          <i class="fa-solid fa-arrow-left text-xs"></i>
        </a>
        <div>
          <h2 class="text-base font-bold text-slate-900">Guest Registrations</h2>
          <p class="text-xs text-slate-400 font-medium">Confirm seats, allocate rooms, and notify guests via email</p>
        </div>
      </div>

      <div class="page-subheader-right">
        <a href="?export=csv" class="px-3.5 py-2 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 rounded-xl text-xs font-bold flex items-center gap-1.5 transition">
          <i class="fa-solid fa-file-csv"></i> Export CSV
        </a>
        <div class="subheader-search">
          <i class="fa-solid fa-search subheader-search-icon"></i>
          <input type="search" id="searchInput" placeholder="Search name, mobile, email, city, room...">
        </div>
      </div>
    </div>

    <!-- Filter Tabs -->
    <div class="px-5 py-2.5 border-b border-slate-100 flex gap-2 overflow-x-auto bg-white">
      <button onclick="applyFilter('all')" class="filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-blue-600 text-white font-bold text-xs rounded-lg shadow-sm transition cursor-pointer" id="tab-all">All (<?= $stats['total'] ?>)</button>
      <button onclick="applyFilter('Pending')" class="filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold text-xs rounded-lg transition cursor-pointer" id="tab-Pending">
        <span class="inline-flex items-center gap-1.5"><span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>Pending (<?= $stats['pending'] ?>)</span>
      </button>
      <button onclick="applyFilter('Confirmed')" class="filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold text-xs rounded-lg transition cursor-pointer" id="tab-Confirmed">
        <span class="inline-flex items-center gap-1.5"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Confirmed (<?= $stats['confirmed'] ?>)</span>
      </button>
      <button onclick="applyFilter('Rejected')" class="filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold text-xs rounded-lg transition cursor-pointer" id="tab-Rejected">
        <span class="inline-flex items-center gap-1.5"><span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>Rejected (<?= $stats['rejected'] ?>)</span>
      </button>
      <button onclick="applyFilter('stay')" class="filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold text-xs rounded-lg transition cursor-pointer" id="tab-stay">
        <i class="fa-solid fa-bed text-orange-500 mr-1"></i>Stay Required
      </button>
      <button onclick="applyFilter('elderly')" class="filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold text-xs rounded-lg transition cursor-pointer" id="tab-elderly">
        <i class="fa-solid fa-wheelchair text-purple-500 mr-1"></i>Elderly/Children (<?= $stats['elderly_groups'] ?>)
      </button>
      <button onclick="applyFilter('donate')" class="filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold text-xs rounded-lg transition cursor-pointer" id="tab-donate">
        <i class="fa-solid fa-hand-holding-heart text-orange-500 mr-1"></i>Anudan / Donation (<?= $stats['donation_interested'] ?>)
      </button>
    </div>

    <!-- Flash Toast -->
    <?php if (isset($_SESSION['rk_msg'])): ?>
      <?php $isErr = ($_SESSION['rk_msg_type'] ?? '') === 'error'; ?>
      <div class="px-5 py-3 border-b border-slate-100 flex items-center gap-3 <?= $isErr ? 'bg-rose-50 text-rose-800' : 'bg-emerald-50 text-emerald-800' ?>">
        <i class="fa-solid <?= $isErr ? 'fa-triangle-exclamation' : 'fa-circle-check' ?> text-base"></i>
        <span class="text-xs font-semibold flex-1"><?= rk_escape($_SESSION['rk_msg']); unset($_SESSION['rk_msg'], $_SESSION['rk_msg_type']); ?></span>
        <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-600"><i class="fa-solid fa-xmark"></i></button>
      </div>
    <?php endif; ?>

    <?php if (empty($registrations)): ?>
      <div class="py-16 text-center">
        <div class="w-16 h-16 rounded-full bg-orange-50 flex items-center justify-center text-orange-400 text-2xl mb-3 mx-auto">
          <i class="fa-solid fa-om"></i>
        </div>
        <p class="text-sm font-bold text-slate-700">No Guest Registrations Yet</p>
        <p class="text-xs text-slate-400 mt-1">Share the public form link so guests can submit their arrival, stay, and food details.</p>
      </div>
    <?php else: ?>
      <!-- Desktop Table -->
      <div class="hidden md:block overflow-x-auto" style="max-height: calc(100vh - 280px);">
        <table class="w-full text-left border-collapse">
          <thead class="sticky top-0 z-10 bg-slate-50">
            <tr>
              <th class="premium-th px-4 py-3">Reg ID & Guest</th>
              <th class="premium-th px-4 py-3">Location</th>
              <th class="premium-th px-4 py-3">Arrival / Departure</th>
              <th class="premium-th px-4 py-3">Members / Stay / Food</th>
              <th class="premium-th px-4 py-3">Status & Room</th>
              <th class="premium-th px-4 py-3 text-center">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white">
            <?php foreach ($registrations as $r): ?>
              <?php
                $rowJson = htmlspecialchars(json_encode($r, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                $arrTxt = rk_format_date_label($r['arrival_date'], $r['arrival_other'], 'hi');
                $depTxt = rk_format_date_label($r['departure_date'], $r['departure_other'], 'hi');
                $status = $r['status'];
                $badgeCls = $status === 'Confirmed'
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : ($status === 'Rejected' ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-amber-50 text-amber-700 border-amber-200');
              ?>
              <tr class="hover:bg-slate-50/70 transition reg-row"
                  data-status="<?= rk_escape($status) ?>"
                  data-stay="<?= rk_escape($r['need_stay']) ?>"
                  data-elderly="<?= rk_escape($r['has_elderly_or_children']) ?>"
                  data-donate="<?= rk_escape($r['willing_to_donate'] ?? 'No') ?>">

                <!-- Guest -->
                <td class="px-4 py-3.5 align-top">
                  <div class="flex items-center gap-1.5 mb-1">
                    <span class="px-2 py-0.5 rounded bg-orange-50 text-orange-800 border border-orange-200 text-[10px] font-extrabold tracking-wide">
                      <?= rk_escape($r['registration_code']) ?>
                    </span>
                    <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 text-[10px] font-bold uppercase">
                      <?= $r['preferred_language'] === 'gu' ? 'GU' : 'HI' ?>
                    </span>
                  </div>
                  <div class="font-bold text-slate-900 text-sm"><?= rk_escape($r['full_name']) ?></div>
                  <div class="text-xs text-slate-500 mt-1 space-y-0.5">
                    <div><i class="fa-solid fa-phone w-4 text-slate-400"></i><a href="tel:<?= rk_escape($r['mobile']) ?>" class="hover:text-blue-600 font-medium"><?= rk_escape($r['mobile']) ?></a></div>
                    <?php if (!empty($r['email'])): ?>
                      <div class="text-blue-700 font-medium"><i class="fa-solid fa-envelope w-4 text-blue-400"></i><?= rk_escape($r['email']) ?></div>
                    <?php else: ?>
                      <div class="text-slate-400 italic"><i class="fa-regular fa-envelope w-4"></i>No email provided</div>
                    <?php endif; ?>
                  </div>
                </td>

                <!-- Location -->
                <td class="px-4 py-3.5 align-top text-xs text-slate-700">
                  <div class="font-bold text-slate-800"><?= rk_escape($r['village_city']) ?></div>
                  <div class="text-slate-500 mt-0.5">Tehsil: <?= rk_escape($r['tehsil']) ?></div>
                  <div class="text-slate-500">Dist: <?= rk_escape($r['district']) ?></div>
                </td>

                <!-- Arrival / Departure -->
                <td class="px-4 py-3.5 align-top text-xs">
                  <div class="mb-1.5">
                    <span class="text-[10px] uppercase font-bold text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded">Arrival</span>
                    <div class="font-semibold text-slate-800 mt-0.5"><?= rk_escape($arrTxt) ?></div>
                  </div>
                  <div>
                    <span class="text-[10px] uppercase font-bold text-orange-700 bg-orange-50 px-1.5 py-0.5 rounded">Departure</span>
                    <div class="font-semibold text-slate-800 mt-0.5"><?= rk_escape($depTxt) ?></div>
                  </div>
                </td>

                <!-- Stay / Food / Notes -->
                <td class="px-4 py-3.5 align-top text-xs space-y-1.5">
                  <div class="font-bold text-slate-900">
                    <i class="fa-solid fa-users text-indigo-500 mr-1"></i>Total: <?= intval($r['total_members']) ?>
                  </div>
                  <div class="flex flex-wrap gap-1.5">
                    <span class="px-2 py-0.5 rounded-md border font-semibold <?= $r['need_stay'] === 'Yes' ? 'bg-orange-50 text-orange-800 border-orange-200' : 'bg-slate-50 text-slate-500 border-slate-200' ?>">
                      Stay: <?= $r['need_stay'] === 'Yes' ? intval($r['stay_persons']) : 'No' ?>
                    </span>
                    <span class="px-2 py-0.5 rounded-md border font-semibold <?= $r['need_food'] === 'Yes' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-slate-50 text-slate-500 border-slate-200' ?>">
                      Food: <?= $r['need_food'] === 'Yes' ? intval($r['food_persons']) : 'No' ?>
                    </span>
                  </div>
                  <?php if ($r['has_elderly_or_children'] === 'Yes'): ?>
                    <div class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-purple-50 text-purple-700 border border-purple-200 font-bold text-[10.5px]">
                      <i class="fa-solid fa-wheelchair"></i> Special Care (Elderly/Child)
                    </div>
                  <?php endif; ?>
                  <?php if (($r['willing_to_donate'] ?? 'No') === 'Yes'): ?>
                    <div class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-amber-50 text-amber-800 border border-amber-300 font-bold text-[10.5px]">
                      <i class="fa-solid fa-hand-holding-heart text-orange-600"></i>
                      Anudan: Yes<?= !empty($r['donation_details']) ? ' (' . rk_escape($r['donation_details']) . ')' : '' ?>
                    </div>
                  <?php endif; ?>
                  <?php if (!empty($r['special_notes'])): ?>
                    <div class="text-[11px] text-slate-600 bg-slate-50 border border-slate-200 rounded-lg p-1.5 max-w-xs line-clamp-2" title="<?= rk_escape($r['special_notes']) ?>">
                      <i class="fa-regular fa-note-sticky text-slate-400 mr-1"></i><?= rk_escape($r['special_notes']) ?>
                    </div>
                  <?php endif; ?>
                </td>

                <!-- Status & Room -->
                <td class="px-4 py-3.5 align-top text-xs space-y-1.5">
                  <span class="inline-block px-2.5 py-1 rounded-full font-bold border <?= $badgeCls ?>"><?= rk_escape($status) ?></span>
                  <?php if (!empty($r['room_number'])): ?>
                    <div class="bg-amber-50 border border-amber-200 text-amber-900 px-2.5 py-1 rounded-lg font-bold text-[11px]">
                      <i class="fa-solid fa-door-open text-amber-600 mr-1"></i><?= rk_escape($r['room_number']) ?>
                    </div>
                  <?php endif; ?>
                  <?php if ($r['mail_sent']): ?>
                    <div class="text-[10.5px] text-emerald-700 font-semibold">
                      <i class="fa-solid fa-paper-plane mr-1"></i>Mail Sent
                    </div>
                  <?php endif; ?>
                </td>

                <!-- Actions -->
                <td class="px-4 py-3.5 align-top">
                  <div class="flex items-center justify-center gap-2">
                    <button type="button" onclick='openRespondModal(<?= $rowJson ?>)'
                      class="px-3 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm cursor-pointer transition">
                      <i class="fa-solid fa-reply"></i> Respond
                    </button>
                    <form method="POST" action="" onsubmit="return confirm('Archive registration <?= rk_escape($r['registration_code']) ?>?');">
                      <input type="hidden" name="csrf_token" value="<?= rk_escape($_SESSION['admin_rk_csrf']) ?>">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= intval($r['id']) ?>">
                      <button type="submit" class="w-8 h-8 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 border border-rose-200 flex items-center justify-center cursor-pointer transition" title="Archive">
                        <i class="fa-solid fa-trash text-xs"></i>
                      </button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <!-- Mobile Card View -->
      <div class="md:hidden divide-y divide-slate-100">
        <?php foreach ($registrations as $r): ?>
          <?php
            $rowJson = htmlspecialchars(json_encode($r, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
            $status = $r['status'];
            $badgeCls = $status === 'Confirmed'
                ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                : ($status === 'Rejected' ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-amber-50 text-amber-700 border-amber-200');
          ?>
          <div class="p-4 space-y-2.5 reg-row"
               data-status="<?= rk_escape($status) ?>"
               data-stay="<?= rk_escape($r['need_stay']) ?>"
               data-elderly="<?= rk_escape($r['has_elderly_or_children']) ?>"
               data-donate="<?= rk_escape($r['willing_to_donate'] ?? 'No') ?>">
            <div class="flex items-start justify-between gap-2">
              <div>
                <span class="px-2 py-0.5 rounded bg-orange-50 text-orange-800 border border-orange-200 text-[10px] font-extrabold"><?= rk_escape($r['registration_code']) ?></span>
                <div class="font-bold text-slate-900 text-sm mt-1"><?= rk_escape($r['full_name']) ?></div>
                <div class="text-xs text-slate-500"><?= rk_escape($r['mobile']) ?> • <?= rk_escape($r['village_city']) ?>, <?= rk_escape($r['district']) ?></div>
              </div>
              <span class="px-2.5 py-1 rounded-full text-[11px] font-bold border <?= $badgeCls ?>"><?= rk_escape($status) ?></span>
            </div>

            <div class="flex flex-wrap gap-1.5 text-[11px]">
              <span class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-700 font-bold">Members: <?= intval($r['total_members']) ?></span>
              <span class="px-2 py-0.5 rounded bg-orange-50 text-orange-800 font-semibold">Stay: <?= $r['need_stay'] === 'Yes' ? intval($r['stay_persons']) : 'No' ?></span>
              <span class="px-2 py-0.5 rounded bg-emerald-50 text-emerald-800 font-semibold">Food: <?= $r['need_food'] === 'Yes' ? intval($r['food_persons']) : 'No' ?></span>
              <?php if (!empty($r['room_number'])): ?>
                <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 font-bold">Room: <?= rk_escape($r['room_number']) ?></span>
              <?php endif; ?>
              <?php if (($r['willing_to_donate'] ?? 'No') === 'Yes'): ?>
                <span class="px-2 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-300 font-bold">Anudan: Yes<?= !empty($r['donation_details']) ? ' (' . rk_escape($r['donation_details']) . ')' : '' ?></span>
              <?php endif; ?>
            </div>

            <div class="flex items-center gap-2 pt-1">
              <button type="button" onclick='openRespondModal(<?= $rowJson ?>)'
                class="flex-1 py-2 rounded-xl bg-blue-600 text-white text-xs font-bold flex items-center justify-center gap-1.5">
                <i class="fa-solid fa-reply"></i> Confirm / Reject & Send Mail
              </button>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</main>

<!-- Respond & Room Allocation Modal -->
<div id="respondModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-sm p-4 overflow-y-auto">
  <div class="bg-white rounded-3xl w-full max-w-xl shadow-2xl border border-slate-200 overflow-hidden my-auto">
    <div class="px-6 py-4 bg-gradient-to-r from-orange-700 to-amber-600 text-white flex items-center justify-between">
      <div>
        <div class="text-[11px] font-bold uppercase tracking-wider text-amber-200" id="mRegCode">RK-2026-0000</div>
        <h3 class="text-lg font-extrabold" id="mGuestName">Guest Name</h3>
      </div>
      <button type="button" onclick="closeRespondModal()" class="w-8 h-8 rounded-full bg-white/15 hover:bg-white/25 flex items-center justify-center text-white cursor-pointer">
        <i class="fa-solid fa-xmark"></i>
      </button>
    </div>

    <form method="POST" action="" class="p-6 space-y-4">
      <input type="hidden" name="csrf_token" value="<?= rk_escape($_SESSION['admin_rk_csrf']) ?>">
      <input type="hidden" name="action" value="respond">
      <input type="hidden" name="id" id="mGuestId">

      <!-- Guest Info Summary -->
      <div class="bg-slate-50 border border-slate-200 rounded-2xl p-3.5 text-xs space-y-1.5" id="mGuestSummary"></div>

      <!-- Status Decision -->
      <div>
        <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-2">Decision (Seat / Room Confirmation)</label>
        <div class="grid grid-cols-3 gap-2.5">
          <label class="flex items-center justify-center gap-1.5 p-2.5 rounded-xl border border-slate-200 cursor-pointer has-[:checked]:bg-emerald-50 has-[:checked]:border-emerald-500 has-[:checked]:text-emerald-800 text-xs font-bold">
            <input type="radio" name="status" value="Confirmed" class="accent-emerald-600" onchange="onModalStatusChange()">
            <i class="fa-solid fa-circle-check"></i> Confirm
          </label>
          <label class="flex items-center justify-center gap-1.5 p-2.5 rounded-xl border border-slate-200 cursor-pointer has-[:checked]:bg-rose-50 has-[:checked]:border-rose-500 has-[:checked]:text-rose-800 text-xs font-bold">
            <input type="radio" name="status" value="Rejected" class="accent-rose-600" onchange="onModalStatusChange()">
            <i class="fa-solid fa-circle-xmark"></i> Reject
          </label>
          <label class="flex items-center justify-center gap-1.5 p-2.5 rounded-xl border border-slate-200 cursor-pointer has-[:checked]:bg-amber-50 has-[:checked]:border-amber-500 has-[:checked]:text-amber-800 text-xs font-bold">
            <input type="radio" name="status" value="Pending" class="accent-amber-600" onchange="onModalStatusChange()">
            <i class="fa-solid fa-clock"></i> Pending
          </label>
        </div>
      </div>

      <!-- Room Assignment -->
      <div id="mRoomWrap">
        <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">
          Allotted Room / Hall Details (कमरा / हॉल नंबर)
        </label>
        <input type="text" name="room_number" id="mRoomInput" maxlength="120"
          placeholder="e.g., Room No. 204 (2nd Floor), Sitaram Chhatralaya"
          class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-sm font-semibold focus:outline-none focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20">
        <div class="flex flex-wrap gap-1.5 mt-1.5">
          <button type="button" onclick="fillRoomPrefix('Room No. ')" class="text-[11px] px-2 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200 font-semibold cursor-pointer">+ Room No.</button>
          <button type="button" onclick="fillRoomPrefix('Hall A - Bed ')" class="text-[11px] px-2 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200 font-semibold cursor-pointer">+ Hall A</button>
          <button type="button" onclick="fillRoomPrefix('Ground Floor Room ')" class="text-[11px] px-2 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200 font-semibold cursor-pointer">+ Ground Floor (Elderly)</button>
        </div>
      </div>

      <!-- Guest Email -->
      <div>
        <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">
          Guest Email Address
        </label>
        <input type="email" name="guest_email" id="mGuestEmail" maxlength="150"
          placeholder="guest@example.com (leave empty if no email)"
          class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-sm focus:outline-none focus:border-blue-500">
      </div>

      <!-- Admin Remarks -->
      <div>
        <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1.5">
          Message / Instructions for Guest (Optional)
        </label>
        <textarea name="admin_remarks" id="mRemarks" rows="3" maxlength="800"
          placeholder="e.g., कृपया सुबह 08:00 बजे तक छात्रालय कार्यालय में रिपोर्ट करें।"
          class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-sm focus:outline-none focus:border-orange-500"></textarea>
      </div>

      <!-- Send Mail Toggle -->
      <label class="flex items-center gap-2.5 p-3 rounded-xl bg-blue-50/70 border border-blue-200 cursor-pointer select-none">
        <input type="checkbox" name="send_email" id="mSendEmail" value="1" class="w-4 h-4 accent-blue-600 rounded">
        <div class="text-xs">
          <div class="font-bold text-blue-900">Send Professional Confirmation / Rejection Email</div>
          <div class="text-blue-700" id="mEmailHint">A formatted devotional email with room & event details will be sent.</div>
        </div>
      </label>

      <div class="flex items-center justify-end gap-2.5 pt-2">
        <button type="button" onclick="closeRespondModal()" class="px-4 py-2.5 rounded-xl border border-slate-200 text-slate-600 text-xs font-bold hover:bg-slate-50 cursor-pointer">
          Cancel
        </button>
        <button type="submit" class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-orange-600 to-amber-600 hover:from-orange-700 hover:to-amber-700 text-white text-xs font-extrabold shadow-md cursor-pointer flex items-center gap-1.5">
          <i class="fa-solid fa-check"></i> Save & Send Response
        </button>
      </div>
    </form>
  </div>
</div>

<script>
let currentFilter = 'all';

function copyPublicLink() {
  const url = document.getElementById('publicUrlText').innerText.trim();
  const label = document.getElementById('copyBtnLabel');
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(url).then(() => {
      label.textContent = 'Copied!';
      setTimeout(() => label.textContent = 'Copy Form Link', 2000);
    });
  } else {
    prompt('Copy registration link:', url);
  }
}

function filterRows() {
  const query = (document.getElementById('searchInput').value || '').toLowerCase().trim();
  document.querySelectorAll('.reg-row').forEach(row => {
    const status = row.dataset.status;
    const stay = row.dataset.stay;
    const elderly = row.dataset.elderly;
    const donate = row.dataset.donate;
    const text = row.innerText.toLowerCase();

    let matchTab = true;
    if (currentFilter === 'Pending' || currentFilter === 'Confirmed' || currentFilter === 'Rejected') {
      matchTab = (status === currentFilter);
    } else if (currentFilter === 'stay') {
      matchTab = (stay === 'Yes');
    } else if (currentFilter === 'elderly') {
      matchTab = (elderly === 'Yes');
    } else if (currentFilter === 'donate') {
      matchTab = (donate === 'Yes');
    }

    const matchSearch = query === '' || text.includes(query);
    row.style.display = (matchTab && matchSearch) ? '' : 'none';
  });
}

function applyFilter(filterKey) {
  currentFilter = filterKey;
  document.querySelectorAll('.filter-tab-btn').forEach(btn => {
    btn.className = 'filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold text-xs rounded-lg transition cursor-pointer';
  });
  const activeBtn = document.getElementById('tab-' + filterKey);
  if (activeBtn) {
    activeBtn.className = 'filter-tab-btn flex-shrink-0 px-3.5 py-1.5 bg-blue-600 text-white font-bold text-xs rounded-lg shadow-sm transition cursor-pointer';
  }
  filterRows();
}

document.getElementById('searchInput')?.addEventListener('input', filterRows);

function openRespondModal(data) {
  document.getElementById('mGuestId').value = data.id;
  document.getElementById('mRegCode').textContent = data.registration_code || ('ID #' + data.id);
  document.getElementById('mGuestName').textContent = data.full_name || '';
  document.getElementById('mRoomInput').value = data.room_number || '';
  document.getElementById('mGuestEmail').value = data.email || '';
  document.getElementById('mRemarks').value = data.admin_remarks || '';

  const statusVal = data.status === 'Rejected' ? 'Rejected' : (data.status === 'Pending' ? 'Confirmed' : data.status);
  const radio = document.querySelector(`input[name="status"][value="${statusVal}"]`);
  if (radio) radio.checked = true;

  const sendMailChk = document.getElementById('mSendEmail');
  sendMailChk.checked = Boolean(data.email && data.email.trim() !== '');

  const arr = data.arrival_date === 'अन्य' && data.arrival_other ? `${data.arrival_date} (${data.arrival_other})` : data.arrival_date;
  const dep = data.departure_date === 'अन्य' && data.departure_other ? `${data.departure_date} (${data.departure_other})` : data.departure_date;

  const summaryHtml = `
    <div class="grid grid-cols-2 gap-1.5">
      <div><b>Mobile:</b> ${escapeHtml(data.mobile)}</div>
      <div><b>Members:</b> ${data.total_members}</div>
      <div><b>Location:</b> ${escapeHtml(data.village_city)}, ${escapeHtml(data.district)}</div>
      <div><b>Language:</b> ${data.preferred_language === 'gu' ? 'Gujarati' : 'Hindi'}</div>
      <div><b>Arrival:</b> ${escapeHtml(arr)}</div>
      <div><b>Departure:</b> ${escapeHtml(dep)}</div>
      <div><b>Stay:</b> ${data.need_stay === 'Yes' ? 'Yes (' + data.stay_persons + ' persons)' : 'No'}</div>
      <div><b>Food:</b> ${data.need_food === 'Yes' ? 'Yes (' + data.food_persons + ' persons)' : 'No'}</div>
    </div>
    ${data.has_elderly_or_children === 'Yes' ? '<div class="text-purple-700 font-bold pt-1"><i class="fa-solid fa-wheelchair mr-1"></i>Has Elderly / Children needing special care</div>' : ''}
    ${data.willing_to_donate === 'Yes' ? '<div class="text-orange-800 font-bold pt-1"><i class="fa-solid fa-hand-holding-heart mr-1"></i>Chhatralaya Anudan Interested: Yes' + (data.donation_details ? ' (' + escapeHtml(data.donation_details) + ')' : '') + '</div>' : ''}
    ${data.special_notes ? '<div class="pt-1 text-slate-700 border-t border-slate-200 mt-1"><b>Guest Note:</b> ' + escapeHtml(data.special_notes) + '</div>' : ''}
  `;
  document.getElementById('mGuestSummary').innerHTML = summaryHtml;

  onModalStatusChange();
  const modal = document.getElementById('respondModal');
  modal.classList.remove('hidden');
  modal.classList.add('flex');
}

function closeRespondModal() {
  const modal = document.getElementById('respondModal');
  modal.classList.add('hidden');
  modal.classList.remove('flex');
}

function onModalStatusChange() {
  const checked = document.querySelector('input[name="status"]:checked');
  const roomWrap = document.getElementById('mRoomWrap');
  if (!checked || !roomWrap) return;
  roomWrap.style.display = (checked.value === 'Confirmed') ? 'block' : 'none';
}

function fillRoomPrefix(prefix) {
  const input = document.getElementById('mRoomInput');
  if (input) {
    input.value = prefix;
    input.focus();
  }
}

function escapeHtml(str) {
  return String(str || '').replace(/[&<>"']/g, s => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  })[s]);
}
</script>

</body>
</html>
