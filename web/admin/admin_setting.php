<?php
include("../connection.php");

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

if (empty($_SESSION['admin_set_csrf'])) {
    $_SESSION['admin_set_csrf'] = bin2hex(random_bytes(24));
}

function upsert_setting(mysqli $con, string $key, string $val): void {
    $chk = $con->prepare("SELECT id FROM tbl_settings WHERE `key` = ? LIMIT 1");
    $chk->bind_param("s", $key);
    $chk->execute();
    $exists = ($chk->get_result()->num_rows > 0);
    $chk->close();

    if ($exists) {
        $upd = $con->prepare("UPDATE tbl_settings SET `value` = ?, updated_at = NOW() WHERE `key` = ?");
        $upd->bind_param("ss", $val, $key);
        $upd->execute();
        $upd->close();
    } else {
        $ins = $con->prepare("INSERT INTO tbl_settings (`key`, `value`) VALUES (?, ?)");
        $ins->bind_param("ss", $key, $val);
        $ins->execute();
        $ins->close();
    }
}

$settingDefaults = [
    'matrimony_profile_fee'       => '0',
    'android_latest_version_code' => '70',
    'android_latest_version_name' => '1.70.0',
    'android_force_update'        => '0',
    'android_update_title'        => 'New Update Available!',
    'android_update_message'      => 'A new version of Linkup is available on Google Play Store with improvements and new features. Please update now.',
    'android_play_store_url'      => 'https://play.google.com/store/apps/details?id=com.sadhuvandna.app',
];

// Handle form submits
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['admin_set_csrf'], $csrf)) {
        $_SESSION['msg'] = "Security token expired. Please try again.";
        header('Location: admin_setting.php');
        exit;
    }

    if (isset($_POST['form_type']) && $_POST['form_type'] === 'app_update') {
        $vCode  = max(1, intval($_POST['android_latest_version_code'] ?? 70));
        $vName  = trim((string)($_POST['android_latest_version_name'] ?? '1.70.0'));
        $force  = isset($_POST['android_force_update']) ? '1' : '0';
        $title  = trim((string)($_POST['android_update_title'] ?? 'New Update Available!'));
        $msgTxt = trim((string)($_POST['android_update_message'] ?? ''));
        $url    = trim((string)($_POST['android_play_store_url'] ?? 'https://play.google.com/store/apps/details?id=com.sadhuvandna.app'));

        if ($vName === '') $vName = '1.' . $vCode . '.0';
        if ($title === '') $title = $settingDefaults['android_update_title'];
        if ($msgTxt === '') $msgTxt = $settingDefaults['android_update_message'];
        if ($url === '') $url = $settingDefaults['android_play_store_url'];

        upsert_setting($con, 'android_latest_version_code', (string)$vCode);
        upsert_setting($con, 'android_latest_version_name', $vName);
        upsert_setting($con, 'android_force_update', $force);
        upsert_setting($con, 'android_update_title', $title);
        upsert_setting($con, 'android_update_message', $msgTxt);
        upsert_setting($con, 'android_play_store_url', $url);

        $_SESSION['msg'] = "App Update & Play Store settings saved! (Latest Version Code: {$vCode})";
        header('Location: admin_setting.php');
        exit;
    }

    if (isset($_POST['matrimony_profile_fee'])) {
        $fee_raw = trim((string)$_POST['matrimony_profile_fee']);
        $fee = preg_replace('/[^0-9.]/', '', $fee_raw);

        if ($fee === '') {
            $_SESSION['msg'] = "Please enter a valid fee.";
            header('Location: admin_setting.php');
            exit;
        }

        upsert_setting($con, 'matrimony_profile_fee', $fee);
        $_SESSION['msg'] = "Matrimony profile fee updated successfully.";
        header('Location: admin_setting.php');
        exit;
    }
}

// Fetch all settings cleanly and seed missing defaults
$cfg = $settingDefaults;
$keys = array_keys($settingDefaults);
$placeholders = implode(',', array_fill(0, count($keys), '?'));
$types = str_repeat('s', count($keys));
$stmtFetch = $con->prepare("SELECT `key`, `value` FROM tbl_settings WHERE `key` IN ($placeholders)");
if ($stmtFetch) {
    $stmtFetch->bind_param($types, ...$keys);
    $stmtFetch->execute();
    $resFetch = $stmtFetch->get_result();
    $found = [];
    while ($r = $resFetch->fetch_assoc()) {
        $k = (string)$r['key'];
        $found[$k] = true;
        if ((string)$r['value'] !== '') {
            $cfg[$k] = (string)$r['value'];
        }
    }
    $stmtFetch->close();

    foreach ($settingDefaults as $dk => $dv) {
        if (!isset($found[$dk])) {
            upsert_setting($con, $dk, $dv);
        }
    }
}
?>

<?php include("header.php"); ?>

<main class="w-full px-4 sm:px-6 lg:px-8 py-6">

<?php if(isset($_SESSION['msg'])): ?>
<div class="mb-5 max-w-4xl mx-auto p-4 rounded-xl flex items-center justify-between border bg-emerald-50 border-emerald-200 text-emerald-800">
  <div class="flex items-center gap-3">
    <i class="fa-solid fa-circle-check text-emerald-600 text-lg"></i>
    <span class="text-xs font-semibold"><?= htmlspecialchars((string)$_SESSION['msg']); unset($_SESSION['msg']); ?></span>
  </div>
  <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-600 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
</div>
<?php endif; ?>

<div class="max-w-4xl mx-auto grid grid-cols-1 lg:grid-cols-2 gap-6">

  <!-- Card 1: App Update & Play Store Redirect -->
  <div class="premium-card overflow-hidden">
    <div class="page-subheader">
      <div class="page-subheader-left">
        <a href="index.php" class="btn-back-nav">
          <i class="fa-solid fa-arrow-left text-xs"></i>
        </a>
        <div>
          <h2 class="text-base font-bold text-slate-900">App Update Popup (Play Store)</h2>
          <p class="text-xs text-slate-400 font-medium">Trigger Play Store update popup when users open the app</p>
        </div>
      </div>
    </div>

    <div class="p-6">
      <form method="post" class="space-y-4">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_set_csrf']) ?>">
        <input type="hidden" name="form_type" value="app_update">

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Latest Version Code *</label>
            <input name="android_latest_version_code" type="number" min="1" required
              value="<?= htmlspecialchars($cfg['android_latest_version_code']) ?>"
              class="w-full px-3.5 py-2.5 bg-slate-50 hover:bg-white focus:bg-white border border-slate-200 rounded-xl focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 outline-none text-sm text-slate-800 font-bold transition" />
            <p class="text-[11px] text-slate-400 mt-1">e.g. set to 71 after releasing v71 on Play Console</p>
          </div>
          <div>
            <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Latest Version Name *</label>
            <input name="android_latest_version_name" type="text" required placeholder="1.70.0"
              value="<?= htmlspecialchars($cfg['android_latest_version_name']) ?>"
              class="w-full px-3.5 py-2.5 bg-slate-50 hover:bg-white focus:bg-white border border-slate-200 rounded-xl focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 outline-none text-sm text-slate-800 font-medium transition" />
          </div>
        </div>

        <label class="flex items-start gap-2.5 p-3 rounded-xl bg-amber-50 border border-amber-200 cursor-pointer select-none">
          <input type="checkbox" name="android_force_update" value="1" <?= $cfg['android_force_update'] === '1' ? 'checked' : '' ?>
            class="mt-0.5 rounded border-slate-300 text-amber-600 focus:ring-amber-500" />
          <div>
            <span class="block text-xs font-bold text-amber-900">Force Update (Mandatory)</span>
            <span class="block text-[11px] text-amber-700 mt-0.5">If checked, "Later" button is hidden — user must update on Play Store to continue.</span>
          </div>
        </label>

        <div>
          <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Popup Title</label>
          <input name="android_update_title" type="text" required
            value="<?= htmlspecialchars($cfg['android_update_title']) ?>"
            class="w-full px-3.5 py-2.5 bg-slate-50 hover:bg-white focus:bg-white border border-slate-200 rounded-xl focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 outline-none text-sm text-slate-800 font-medium transition" />
        </div>

        <div>
          <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Popup Message</label>
          <textarea name="android_update_message" rows="3" required
            class="w-full px-3.5 py-2.5 bg-slate-50 hover:bg-white focus:bg-white border border-slate-200 rounded-xl focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 outline-none text-sm text-slate-800 transition"><?= htmlspecialchars($cfg['android_update_message']) ?></textarea>
        </div>

        <div>
          <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Google Play Store URL</label>
          <input name="android_play_store_url" type="url" required
            value="<?= htmlspecialchars($cfg['android_play_store_url']) ?>"
            class="w-full px-3.5 py-2.5 bg-slate-50 hover:bg-white focus:bg-white border border-slate-200 rounded-xl focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 outline-none text-xs text-slate-700 font-mono transition" />
        </div>

        <div class="pt-1">
          <button type="submit" class="btn-brand-primary text-xs font-semibold px-5 py-2.5 rounded-xl cursor-pointer">
            <i class="fa-solid fa-rocket text-xs mr-1"></i>
            Save App Update Settings
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- Card 2: Matrimony Fee -->
  <div class="premium-card overflow-hidden h-fit">
    <div class="page-subheader">
      <div class="page-subheader-left">
        <div>
          <h2 class="text-base font-bold text-slate-900">Global Platform Fees</h2>
          <p class="text-xs text-slate-400 font-medium">Configure platform-level settings and fees</p>
        </div>
      </div>
    </div>

    <div class="p-6 space-y-5">
      <div>
        <h3 class="text-sm font-bold text-slate-800 mb-4 flex items-center gap-2">
          <i class="fa-solid fa-indian-rupee-sign text-blue-600"></i>
          Matrimony Profile Fee
        </h3>

        <form method="post" class="space-y-4">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_set_csrf']) ?>">
          <div>
            <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Fee Amount (₹)</label>
            <input name="matrimony_profile_fee" type="number" step="0.01" min="0" value="<?= htmlspecialchars($cfg['matrimony_profile_fee']) ?>"
              class="w-full px-3.5 py-2.5 bg-slate-50 hover:bg-white focus:bg-white border border-slate-200 rounded-xl focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 outline-none text-sm text-slate-800 font-medium transition" />
          </div>

          <div class="flex items-center gap-3 pt-2">
            <button type="submit" class="btn-brand-primary text-xs font-semibold px-5 py-2.5 rounded-xl cursor-pointer">
              <i class="fa-solid fa-check text-xs mr-1"></i>
              Save Fee Settings
            </button>
            <a href="index.php" class="px-4 py-2.5 rounded-xl border border-slate-200 text-xs font-semibold text-slate-600 hover:bg-slate-100 transition">Cancel</a>
          </div>
        </form>
      </div>
    </div>
  </div>

</div>

</main>

</body>
</html>
