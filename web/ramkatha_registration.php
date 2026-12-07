<?php
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/ramkatha_schema.php';
require_once __DIR__ . '/ramkatha_mailer.php';

if (!$con) {
    http_response_code(500);
    die('Database connection unavailable. Please try again shortly.');
}

ensure_ramkatha_table($con);

// Ensure CSRF token exists for this visitor session (no login required)
if (empty($_SESSION['ramkatha_csrf'])) {
    $_SESSION['ramkatha_csrf'] = bin2hex(random_bytes(24));
}

$errors = [];
$old = [
    'full_name' => '',
    'mobile' => '',
    'email' => '',
    'village_city' => '',
    'tehsil' => '',
    'district' => '',
    'total_members' => '1',
    'arrival_date' => '08 जनवरी 2027',
    'arrival_other' => '',
    'departure_date' => '09 जनवरी 2027',
    'departure_other' => '',
    'need_stay' => 'Yes',
    'stay_persons' => '1',
    'need_food' => 'Yes',
    'food_persons' => '1',
    'has_elderly_or_children' => 'No',
    'willing_to_donate' => 'No',
    'donation_details' => '',
    'special_notes' => '',
    'preferred_language' => ($_GET['lang'] ?? 'hi') === 'gu' ? 'gu' : 'hi',
];

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_registration'])) {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    $lang = (($_POST['preferred_language'] ?? 'hi') === 'gu') ? 'gu' : 'hi';

    $old = [
        'full_name' => trim((string)($_POST['full_name'] ?? '')),
        'mobile' => preg_replace('/\s+/', '', trim((string)($_POST['mobile'] ?? ''))),
        'email' => trim((string)($_POST['email'] ?? '')),
        'village_city' => trim((string)($_POST['village_city'] ?? '')),
        'tehsil' => trim((string)($_POST['tehsil'] ?? '')),
        'district' => trim((string)($_POST['district'] ?? '')),
        'total_members' => trim((string)($_POST['total_members'] ?? '')),
        'arrival_date' => trim((string)($_POST['arrival_date'] ?? '')),
        'arrival_other' => trim((string)($_POST['arrival_other'] ?? '')),
        'departure_date' => trim((string)($_POST['departure_date'] ?? '')),
        'departure_other' => trim((string)($_POST['departure_other'] ?? '')),
        'need_stay' => trim((string)($_POST['need_stay'] ?? '')),
        'stay_persons' => trim((string)($_POST['stay_persons'] ?? '0')),
        'need_food' => trim((string)($_POST['need_food'] ?? '')),
        'food_persons' => trim((string)($_POST['food_persons'] ?? '0')),
        'has_elderly_or_children' => trim((string)($_POST['has_elderly_or_children'] ?? '')),
        'willing_to_donate' => trim((string)($_POST['willing_to_donate'] ?? 'No')),
        'donation_details' => trim((string)($_POST['donation_details'] ?? '')),
        'special_notes' => trim((string)($_POST['special_notes'] ?? '')),
        'preferred_language' => $lang,
    ];

    if (!hash_equals($_SESSION['ramkatha_csrf'], $csrf)) {
        $errors[] = $lang === 'gu'
            ? 'સત્ર સમાપ્ત થઈ ગયું છે. કૃપા કરીને પેજ રિફ્રેશ કરીને ફરી પ્રયાસ કરો.'
            : 'सत्र समाप्त हो गया है। कृपया पेज रिफ्रेश करके पुनः प्रयास करें।';
    }

    if ($old['full_name'] === '' || mb_strlen($old['full_name']) < 2) {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને તમારું પૂરું નામ લખો.' : 'कृपया अपना पूरा नाम दर्ज करें।';
    }

    $digitsMobile = preg_replace('/\D/', '', $old['mobile']);
    if (strlen($digitsMobile) < 10 || strlen($digitsMobile) > 13) {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને માન્ય 10 અંકનો મોબાઇલ નંબર લખો.' : 'कृपया मान्य 10 अंकों का मोबाइल नंबर दर्ज करें।';
    }

    if ($old['email'] !== '' && !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને સાચું ઈમેલ સરનામું લખો.' : 'कृपया मान्य ईमेल पता दर्ज करें।';
    }

    if ($old['village_city'] === '') {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને ગામ / શહેરનું નામ લખો.' : 'कृपया गांव / शहर का नाम दर्ज करें।';
    }
    if ($old['tehsil'] === '') {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને તાલુકો લખો.' : 'कृपया तहसील दर्ज करें।';
    }
    if ($old['district'] === '') {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને જિલ્લો લખો.' : 'कृपया जिला दर्ज करें।';
    }

    $totalMembers = filter_var($old['total_members'], FILTER_VALIDATE_INT);
    if ($totalMembers === false || $totalMembers < 1 || $totalMembers > 500) {
        $errors[] = $lang === 'gu' ? 'કુલ સભ્યોની સંખ્યા ઓછામાં ઓછી 1 હોવી જોઈએ.' : 'कुल सदस्यों की संख्या कम से कम 1 होनी चाहिए।';
    }

    $validArrivals = ['08 जनवरी 2027', '09 जनवरी 2027', 'अन्य'];
    if (!in_array($old['arrival_date'], $validArrivals, true)) {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને આગમન તારીખ પસંદ કરો.' : 'कृपया राजकोट पहुंचने की तिथि चुनें।';
    } elseif ($old['arrival_date'] === 'अन्य' && $old['arrival_other'] === '') {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને આગમનની અન્ય તારીખ/વિગત લખો.' : 'कृपया आगमन की अन्य तिथि/विवरण लिखें।';
    }

    $validDepartures = ['09 जनवरी 2027', '10 जनवरी 2027', 'अन्य'];
    if (!in_array($old['departure_date'], $validDepartures, true)) {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને પ્રસ્થાન તારીખ પસંદ કરો.' : 'कृपया राजकोट से प्रस्थान की तिथि चुनें।';
    } elseif ($old['departure_date'] === 'अन्य' && $old['departure_other'] === '') {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને પ્રસ્થાનની અન્ય તારીખ/વિગત લખો.' : 'कृपया प्रस्थान की अन्य तिथि/विवरण लिखें।';
    }

    $needStay = ($old['need_stay'] === 'Yes') ? 'Yes' : (($old['need_stay'] === 'No') ? 'No' : '');
    if ($needStay === '') {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને આવાસ વ્યવસ્થા માટે હા કે ના પસંદ કરો.' : 'कृपया ठहरने की व्यवस्था के लिए हां या नहीं चुनें।';
    }
    $stayPersons = ($needStay === 'Yes') ? intval($old['stay_persons']) : 0;
    if ($needStay === 'Yes' && ($stayPersons < 1 || $stayPersons > 500)) {
        $errors[] = $lang === 'gu' ? 'રહેવા માટે વ્યક્તિઓની સંખ્યા ઓછામાં ઓછી 1 લખો.' : 'ठहरने के लिए व्यक्तियों की संख्या कम से कम 1 दर्ज करें।';
    }

    $needFood = ($old['need_food'] === 'Yes') ? 'Yes' : (($old['need_food'] === 'No') ? 'No' : '');
    if ($needFood === '') {
        $errors[] = $lang === 'gu' ? 'કૃપા કરીને ભોજન વ્યવસ્થા માટે હા કે ના પસંદ કરો.' : 'कृपया भोजन व्यवस्था के लिए हां या नहीं चुनें।';
    }
    $foodPersons = ($needFood === 'Yes') ? intval($old['food_persons']) : 0;
    if ($needFood === 'Yes' && ($foodPersons < 1 || $foodPersons > 500)) {
        $errors[] = $lang === 'gu' ? 'ભોજન માટે વ્યક્તિઓની સંખ્યા ઓછામાં ઓછી 1 લખો.' : 'भोजन के लिए व्यक्तियों की संख्या कम से कम 1 दर्ज करें।';
    }

    $hasElderly = ($old['has_elderly_or_children'] === 'Yes') ? 'Yes' : 'No';
    $willingDonate = ($old['willing_to_donate'] === 'Yes') ? 'Yes' : 'No';
    $donateDetailsOrNull = ($willingDonate === 'Yes' && $old['donation_details'] !== '') ? $old['donation_details'] : null;

    if (empty($errors)) {
        mysqli_begin_transaction($con);
        try {
            $stmt = $con->prepare("
                INSERT INTO tbl_ramkatha_registrations (
                    full_name, mobile, email, village_city, tehsil, district,
                    total_members, arrival_date, arrival_other, departure_date, departure_other,
                    need_stay, stay_persons, need_food, food_persons,
                    has_elderly_or_children, willing_to_donate, donation_details,
                    special_notes, preferred_language, status
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending')
            ");

            if (!$stmt) {
                throw new Exception('Prepare failed');
            }

            $emailOrNull = $old['email'] !== '' ? $old['email'] : null;
            $arrOtherOrNull = ($old['arrival_date'] === 'अन्य') ? $old['arrival_other'] : null;
            $depOtherOrNull = ($old['departure_date'] === 'अन्य') ? $old['departure_other'] : null;
            $notesOrNull = $old['special_notes'] !== '' ? $old['special_notes'] : null;

            $stmt->bind_param(
                'ssssssisssssisssssss',
                $old['full_name'],
                $old['mobile'],
                $emailOrNull,
                $old['village_city'],
                $old['tehsil'],
                $old['district'],
                $totalMembers,
                $old['arrival_date'],
                $arrOtherOrNull,
                $old['departure_date'],
                $depOtherOrNull,
                $needStay,
                $stayPersons,
                $needFood,
                $foodPersons,
                $hasElderly,
                $willingDonate,
                $donateDetailsOrNull,
                $notesOrNull,
                $lang
            );

            if (!$stmt->execute()) {
                throw new Exception('Insert failed: ' . $stmt->error);
            }

            $newId = $stmt->insert_id;
            $stmt->close();

            $regCode = 'RK-2027-' . str_pad((string)$newId, 4, '0', STR_PAD_LEFT);
            $upd = $con->prepare("UPDATE tbl_ramkatha_registrations SET registration_code = ? WHERE id = ?");
            $upd->bind_param('si', $regCode, $newId);
            $upd->execute();
            $upd->close();

            mysqli_commit($con);

            // Send initial acknowledgement mail if email provided
            if ($emailOrNull !== null) {
                $guestData = [
                    'id' => $newId,
                    'registration_code' => $regCode,
                    'full_name' => $old['full_name'],
                    'mobile' => $old['mobile'],
                    'email' => $emailOrNull,
                    'village_city' => $old['village_city'],
                    'tehsil' => $old['tehsil'],
                    'district' => $old['district'],
                    'total_members' => $totalMembers,
                    'arrival_date' => $old['arrival_date'],
                    'arrival_other' => $arrOtherOrNull,
                    'departure_date' => $old['departure_date'],
                    'departure_other' => $depOtherOrNull,
                    'need_stay' => $needStay,
                    'stay_persons' => $stayPersons,
                    'need_food' => $needFood,
                    'food_persons' => $foodPersons,
                    'willing_to_donate' => $willingDonate,
                    'donation_details' => $donateDetailsOrNull,
                    'preferred_language' => $lang,
                ];
                send_ramkatha_guest_email($guestData, 'received');
            }

            // Regenerate CSRF & store flash receipt token
            $_SESSION['ramkatha_csrf'] = bin2hex(random_bytes(24));
            $_SESSION['ramkatha_last_code'] = $regCode;

            header('Location: ramkatha_registration?submitted=1&code=' . urlencode($regCode) . '&lang=' . urlencode($lang));
            exit;
        } catch (Throwable $e) {
            mysqli_rollback($con);
            error_log('[Ramkatha Registration Error] ' . $e->getMessage());
            $errors[] = $lang === 'gu'
                ? 'નોંધણી સાચવવામાં તકનીકી સમસ્યા આવી. કૃપા કરીને થોડીવાર પછી ફરી પ્રયાસ કરો.'
                : 'पंजीकरण सहेजने में तकनीकी समस्या आई। कृपया कुछ समय बाद पुनः प्रयास करें।';
        }
    }
}

// Load receipt if redirected after submission
$submittedGuest = null;
$activeLang = (($_GET['lang'] ?? $old['preferred_language']) === 'gu') ? 'gu' : 'hi';
if (isset($_GET['submitted']) && $_GET['submitted'] === '1' && !empty($_GET['code'])) {
    $code = trim((string)$_GET['code']);
    $stmt = $con->prepare("SELECT * FROM tbl_ramkatha_registrations WHERE registration_code = ? AND deleted_at IS NULL LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('s', $code);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && $res->num_rows === 1) {
            $submittedGuest = $res->fetch_assoc();
            if (!isset($_GET['lang'])) {
                $activeLang = ($submittedGuest['preferred_language'] === 'gu') ? 'gu' : 'hi';
            }
        }
        $stmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="<?= $activeLang ?>">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>अतिथि पंजीकरण फॉर्म | पूज्य श्री मोरारी बापू की रामकथा – राजकोट</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Devanagari:wght@400;500;600;700;800&family=Noto+Sans+Gujarati:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet" />
  <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" />
  <style>
    :root {
      --saffron: #C2410C;
      --saffron-deep: #7C2D12;
      --saffron-light: #FFF7ED;
      --gold: #D97706;
    }
    body {
      font-family: 'Noto Sans Devanagari', 'Noto Sans Gujarati', 'Plus Jakarta Sans', sans-serif;
      background: linear-gradient(180deg, #FFF7ED 0%, #FEF3C7 35%, #FFFBEB 100%);
      color: #1E293B;
      min-height: 100vh;
    }
    .hero-banner {
      background-color: #9A3412;
      background-image:
        radial-gradient(rgba(255, 255, 255, 0.14) 1.2px, transparent 1.2px),
        linear-gradient(135deg, #7C2D12 0%, #B45309 48%, #EA580C 100%);
      background-size: 22px 22px, 100% 100%;
      position: relative;
      overflow: hidden;
      color: #FFFFFF;
    }
    .hero-pill {
      background: rgba(255, 255, 255, 0.16);
      border: 1px solid rgba(255, 255, 255, 0.30);
      color: #FFFFFF;
    }
    .submit-btn-saffron {
      background: linear-gradient(90deg, #C2410C 0%, #EA580C 50%, #D97706 100%);
      color: #FFFFFF;
    }
    .submit-btn-saffron:hover {
      background: linear-gradient(90deg, #9A3412 0%, #C2410C 50%, #B45309 100%);
    }
    .form-card {
      background: #FFFFFF;
      border: 1px solid #FED7AA;
      box-shadow: 0 20px 45px -15px rgba(124, 45, 18, 0.14);
    }
    .section-badge {
      background: linear-gradient(135deg, #EA580C 0%, #C2410C 100%);
      color: #FFFFFF;
    }
    .input-field {
      width: 100%;
      border: 1.5px solid #E2E8F0;
      background: #F8FAFC;
      border-radius: 12px;
      padding: 11px 14px;
      font-size: 15px;
      color: #0F172A;
      transition: all 0.18s ease;
      outline: none;
    }
    .input-field:focus {
      background: #FFFFFF;
      border-color: #EA580C;
      box-shadow: 0 0 0 4px rgba(234, 88, 12, 0.12);
    }
    .radio-card {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 11px 14px;
      border: 1.5px solid #E2E8F0;
      border-radius: 12px;
      background: #F8FAFC;
      cursor: pointer;
      transition: all 0.16s ease;
      user-select: none;
    }
    .radio-card:hover {
      border-color: #FDBA74;
      background: #FFF7ED;
    }
    .radio-card input:checked + span {
      color: #9A3412;
      font-weight: 700;
    }
    .radio-card:has(input:checked) {
      border-color: #EA580C;
      background: #FFF7ED;
      box-shadow: 0 2px 10px rgba(234, 88, 12, 0.12);
    }
    .lang-pill-active {
      background: #FFFFFF;
      color: #9A3412;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
    }
    .lang-pill-inactive {
      color: #FFF7ED;
    }
    .lang-pill-inactive:hover {
      background: rgba(255, 255, 255, 0.15);
    }
    @media print {
      .no-print { display: none !important; }
      body { background: #FFFFFF !important; }
      .form-card { box-shadow: none !important; border: 1px solid #CBD5E1 !important; }
    }
  </style>
</head>
<body class="py-5 px-3 sm:px-6 lg:px-8">

<div class="max-w-3xl mx-auto">

  <!-- Top Utility / Language Switcher Bar -->
  <div class="flex flex-wrap items-center justify-between gap-3 mb-4 no-print">
    <div class="inline-flex items-center gap-2 text-xs sm:text-sm font-bold text-orange-900 bg-orange-100/90 border border-orange-200 px-3.5 py-1.5 rounded-full">
      <i class="fa-solid fa-om text-orange-600"></i>
      <span data-i18n="topTag">सीताराम छात्रालय, राजकोट</span>
    </div>

    <div class="inline-flex items-center gap-1.5 bg-gradient-to-r from-orange-700 to-amber-700 p-1 rounded-full shadow-md" role="group" aria-label="Language switcher">
      <span class="text-[11px] font-semibold text-amber-100 pl-2.5 pr-1 hidden sm:inline">
        <i class="fa-solid fa-language mr-1"></i><span data-i18n="langLabel">भाषा:</span>
      </span>
      <button type="button" id="btn-lang-hi" onclick="setLanguage('hi')"
        class="px-3.5 py-1.5 rounded-full text-xs sm:text-sm font-bold transition cursor-pointer">
        हिन्दी
      </button>
      <button type="button" id="btn-lang-gu" onclick="setLanguage('gu')"
        class="px-3.5 py-1.5 rounded-full text-xs sm:text-sm font-bold transition cursor-pointer">
        ગુજરાતી
      </button>
    </div>
  </div>

  <!-- Main Card -->
  <div class="form-card rounded-3xl overflow-hidden">

    <!-- Devotional Header Banner -->
    <header class="hero-banner px-6 sm:px-10 py-8 text-center text-white">
      <div class="inline-block px-4 py-1 rounded-full text-sm sm:text-base font-extrabold tracking-wide mb-3"
           style="background: rgba(251, 191, 36, 0.22); border: 1px solid rgba(254, 240, 138, 0.45); color: #FEF08A;"
           data-i18n="jaiSiyaram">
        ॥ जय सियाराम ॥
      </div>

      <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight leading-snug text-white drop-shadow-sm" style="color: #FFFFFF;" data-i18n="mainTitle">
        पूज्य श्री मोरारी बापू की रामकथा – राजकोट
      </h1>

      <div class="mt-2 inline-flex items-center gap-2 text-base sm:text-lg font-bold" style="color: #FEF3C7;">
        <span class="w-6 h-[2px] rounded-full" style="background: rgba(252, 211, 77, 0.75);"></span>
        <span data-i18n="subTitle">अतिथि पंजीकरण फॉर्म</span>
        <span class="w-6 h-[2px] rounded-full" style="background: rgba(252, 211, 77, 0.75);"></span>
      </div>

      <div class="mt-5 flex flex-wrap items-center justify-center gap-3 text-xs sm:text-sm font-semibold">
        <div class="hero-pill inline-flex items-center gap-2 backdrop-blur-sm px-4 py-2 rounded-xl">
          <i class="fa-solid fa-location-dot" style="color: #FCD34D;"></i>
          <span data-i18n="venueLine">स्थान : सीताराम छात्रालय, राजकोट</span>
        </div>
        <div class="hero-pill inline-flex items-center gap-2 backdrop-blur-sm px-4 py-2 rounded-xl">
          <i class="fa-solid fa-gopuram" style="color: #FCD34D;"></i>
          <span data-i18n="samajLine">श्री मार्गी वैष्णव साधु समाज राजकोट</span>
        </div>
        <div class="hero-pill inline-flex items-center gap-2 backdrop-blur-sm px-4 py-2 rounded-xl">
          <i class="fa-solid fa-calendar-days" style="color: #FCD34D;"></i>
          <span data-i18n="dateLine">दिनांक : 09 जनवरी 2027</span>
        </div>
      </div>
    </header>

    <?php if ($submittedGuest): ?>
      <!-- Confirmation / Receipt View -->
      <div class="p-6 sm:p-10">
        <div class="bg-emerald-50 border-2 border-emerald-200 rounded-2xl p-6 text-center mb-6">
          <div class="w-16 h-16 rounded-full bg-emerald-100 text-emerald-600 flex items-center justify-center text-3xl mx-auto mb-3 shadow-inner">
            <i class="fa-solid fa-circle-check"></i>
          </div>
          <h2 class="text-xl sm:text-2xl font-extrabold text-emerald-900" data-i18n="successHeading">
            आपका पंजीकरण सफलतापूर्वक दर्ज हो गया है!
          </h2>
          <p class="text-sm text-emerald-700 mt-1.5 max-w-xl mx-auto" data-i18n="successDesc">
            आयोजन व्यवस्था समिति द्वारा आपकी जानकारी प्राप्त कर ली गई है। यदि आपने ईमेल दर्ज किया है, तो सीट एवं कक्ष आवंटन की पुष्टि ईमेल द्वारा भेजी जाएगी।
          </p>

          <div class="mt-5 inline-block bg-white border border-emerald-300 rounded-xl px-6 py-3 shadow-sm">
            <div class="text-[11px] uppercase tracking-wider font-bold text-slate-400" data-i18n="regCodeLabel">पंजीकरण क्रमांक / Registration ID</div>
            <div class="text-2xl font-extrabold text-orange-700 tracking-wider mt-0.5"><?= rk_escape($submittedGuest['registration_code']) ?></div>
          </div>
        </div>

        <div class="border border-slate-200 rounded-2xl overflow-hidden text-sm mb-6">
          <div class="bg-orange-50 px-5 py-3 border-b border-orange-100 font-bold text-orange-900 flex items-center gap-2">
            <i class="fa-solid fa-clipboard-list text-orange-600"></i>
            <span data-i18n="summaryTitle">पंजीकरण विवरण</span>
          </div>
          <div class="divide-y divide-slate-100">
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1">
              <span class="text-slate-500 font-medium" data-i18n="q1Label">1. पूरा नाम</span>
              <span class="font-bold text-slate-900"><?= rk_escape($submittedGuest['full_name']) ?></span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1 bg-slate-50/50">
              <span class="text-slate-500 font-medium" data-i18n="q2Label">2. मोबाइल नंबर</span>
              <span class="font-bold text-slate-900"><?= rk_escape($submittedGuest['mobile']) ?></span>
            </div>
            <?php if (!empty($submittedGuest['email'])): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1">
              <span class="text-slate-500 font-medium" data-i18n="qEmailLabel">ईमेल पता (Email)</span>
              <span class="font-semibold text-slate-900"><?= rk_escape($submittedGuest['email']) ?></span>
            </div>
            <?php endif; ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1 bg-slate-50/50">
              <span class="text-slate-500 font-medium" data-i18n="locSummaryLabel">स्थान (गांव / तहसील / जिला)</span>
              <span class="font-semibold text-slate-900"><?= rk_escape($submittedGuest['village_city'] . ', ' . $submittedGuest['tehsil'] . ', ' . $submittedGuest['district']) ?></span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1">
              <span class="text-slate-500 font-medium" data-i18n="q6Label">6. कुल सदस्यों की संख्या</span>
              <span class="font-bold text-slate-900"><?= intval($submittedGuest['total_members']) ?></span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1 bg-slate-50/50">
              <span class="text-slate-500 font-medium" data-i18n="q7Label">7. राजकोट आगमन</span>
              <span class="font-semibold text-slate-900"><?= rk_escape(rk_format_date_label($submittedGuest['arrival_date'], $submittedGuest['arrival_other'], $activeLang)) ?></span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1">
              <span class="text-slate-500 font-medium" data-i18n="q8Label">8. राजकोट से प्रस्थान</span>
              <span class="font-semibold text-slate-900"><?= rk_escape(rk_format_date_label($submittedGuest['departure_date'], $submittedGuest['departure_other'], $activeLang)) ?></span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1 bg-slate-50/50">
              <span class="text-slate-500 font-medium" data-i18n="staySummaryLabel">आवास व्यवस्था</span>
              <span class="font-bold text-slate-900">
                <?= $submittedGuest['need_stay'] === 'Yes'
                    ? ($activeLang === 'gu' ? 'હા (' . intval($submittedGuest['stay_persons']) . ' વ્યક્તિ)' : 'हां (' . intval($submittedGuest['stay_persons']) . ' व्यक्ति)')
                    : ($activeLang === 'gu' ? 'ના' : 'नहीं') ?>
              </span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1">
              <span class="text-slate-500 font-medium" data-i18n="foodSummaryLabel">भोजन व्यवस्था</span>
              <span class="font-bold text-slate-900">
                <?= $submittedGuest['need_food'] === 'Yes'
                    ? ($activeLang === 'gu' ? 'હા (' . intval($submittedGuest['food_persons']) . ' વ્યક્તિ)' : 'हां (' . intval($submittedGuest['food_persons']) . ' व्यक्ति)')
                    : ($activeLang === 'gu' ? 'ના' : 'नहीं') ?>
              </span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 px-5 py-3 gap-1 bg-slate-50/50">
              <span class="text-slate-500 font-medium" data-i18n="donateSummaryLabel">छात्रालय में अनुदान करने में इच्छुक</span>
              <span class="font-bold text-orange-800">
                <?php if (($submittedGuest['willing_to_donate'] ?? 'No') === 'Yes'): ?>
                  <?= $activeLang === 'gu' ? 'હા' : 'हां' ?>
                  <?= !empty($submittedGuest['donation_details']) ? ' (' . rk_escape($submittedGuest['donation_details']) . ')' : '' ?>
                <?php else: ?>
                  <?= $activeLang === 'gu' ? 'ના' : 'नहीं' ?>
                <?php endif; ?>
              </span>
            </div>
          </div>
        </div>

        <div class="flex flex-wrap items-center justify-center gap-3 no-print">
          <button type="button" onclick="window.print()"
            class="px-5 py-2.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 font-bold text-sm flex items-center gap-2 cursor-pointer transition">
            <i class="fa-solid fa-print"></i>
            <span data-i18n="printBtn">प्रिंट / सेव करें</span>
          </button>
          <a href="ramkatha_registration?lang=<?= urlencode($activeLang) ?>"
            class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-orange-600 to-amber-600 hover:from-orange-700 hover:to-amber-700 text-white font-bold text-sm flex items-center gap-2 shadow-md transition">
            <i class="fa-solid fa-plus"></i>
            <span data-i18n="newRegBtn">नया पंजीकरण भरें</span>
          </a>
        </div>
      </div>
    <?php else: ?>
      <!-- Registration Form View -->
      <div class="p-5 sm:p-9">

        <!-- Intro Paragraph -->
        <div class="bg-amber-50/80 border border-amber-200 rounded-2xl p-4 sm:p-5 mb-6 text-sm sm:text-[15px] leading-relaxed text-amber-950 space-y-2">
          <p data-i18n="intro1">
            पूज्य श्री मोरारी बापू की पावन रामकथा के अवसर पर राजकोट के बाहर से आने वाले अतिथियों के लिए सीताराम छात्रालय में ठहरने एवं भोजन की व्यवस्था की जा रही है।
          </p>
          <p class="font-semibold text-orange-900" data-i18n="intro2">
            व्यवस्था को सुचारु रूप से संचालित करने तथा आने वाले अतिथियों की संख्या का पूर्व अनुमान प्राप्त करने के लिए कृपया नीचे दी गई जानकारी भरें।
          </p>
        </div>

        <?php if (!empty($errors)): ?>
          <div class="bg-rose-50 border border-rose-200 rounded-2xl p-4 mb-6 text-rose-800 text-sm">
            <div class="font-bold flex items-center gap-2 mb-1.5">
              <i class="fa-solid fa-triangle-exclamation text-rose-600"></i>
              <span data-i18n="errorHeading">कृपया निम्नलिखित त्रुटियों को सुधारें:</span>
            </div>
            <ul class="list-disc pl-5 space-y-1 text-xs sm:text-sm">
              <?php foreach ($errors as $err): ?>
                <li><?= rk_escape($err) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <form method="POST" action="ramkatha_registration" id="ramkathaForm" class="space-y-8">
          <input type="hidden" name="csrf_token" value="<?= rk_escape($_SESSION['ramkatha_csrf']) ?>" />
          <input type="hidden" name="preferred_language" id="preferred_language" value="<?= rk_escape($activeLang) ?>" />

          <!-- SECTION 1 -->
          <section class="space-y-4">
            <div class="flex items-center gap-3 pb-2 border-b border-orange-100">
              <span class="section-badge w-8 h-8 rounded-xl flex items-center justify-center font-extrabold text-sm shadow-sm">1</span>
              <h2 class="text-lg sm:text-xl font-extrabold text-orange-950" data-i18n="sec1Title">1. अतिथि की व्यक्तिगत जानकारी</h2>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <!-- 1. Full Name -->
              <div class="sm:col-span-2">
                <label class="block text-sm font-bold text-slate-800 mb-1.5">
                  <span data-i18n="q1Label">1. पूरा नाम</span> <span class="text-rose-500">*</span>
                </label>
                <input type="text" name="full_name" required maxlength="150"
                  value="<?= rk_escape($old['full_name']) ?>"
                  data-i18n-placeholder="q1Ph"
                  placeholder="अपना पूरा नाम लिखें" class="input-field" />
              </div>

              <!-- 2. Mobile Number -->
              <div>
                <label class="block text-sm font-bold text-slate-800 mb-1.5">
                  <span data-i18n="q2Label">2. मोबाइल नंबर</span> <span class="text-rose-500">*</span>
                </label>
                <input type="tel" name="mobile" required maxlength="15" inputmode="numeric"
                  value="<?= rk_escape($old['mobile']) ?>"
                  data-i18n-placeholder="q2Ph"
                  placeholder="10 अंकों का मोबाइल नंबर" class="input-field" />
              </div>

              <!-- Email (for Seat/Room Confirmation) -->
              <div>
                <label class="block text-sm font-bold text-slate-800 mb-1.5">
                  <span data-i18n="qEmailLabel">ईमेल पता (Email)</span>
                  <span class="text-[11px] font-semibold text-orange-700 bg-orange-50 px-2 py-0.5 rounded-md ml-1" data-i18n="emailBadge">पुष्टि के लिए</span>
                </label>
                <input type="email" name="email" maxlength="150"
                  value="<?= rk_escape($old['email']) ?>"
                  data-i18n-placeholder="qEmailPh"
                  placeholder="example@email.com (सीट/कक्ष की जानकारी हेतु)" class="input-field" />
                <p class="text-[11.5px] text-slate-500 mt-1" data-i18n="emailHelp">सीट एवं कमरे की पुष्टि (Confirmation) ईमेल पर प्राप्त करने के लिए भरें।</p>
              </div>

              <!-- 3. Village / City -->
              <div>
                <label class="block text-sm font-bold text-slate-800 mb-1.5">
                  <span data-i18n="q3Label">3. गांव / शहर</span> <span class="text-rose-500">*</span>
                </label>
                <input type="text" name="village_city" required maxlength="150"
                  value="<?= rk_escape($old['village_city']) ?>"
                  data-i18n-placeholder="q3Ph"
                  placeholder="गांव या शहर का नाम" class="input-field" />
              </div>

              <!-- 4. Tehsil -->
              <div>
                <label class="block text-sm font-bold text-slate-800 mb-1.5">
                  <span data-i18n="q4Label">4. तहसील</span> <span class="text-rose-500">*</span>
                </label>
                <input type="text" name="tehsil" required maxlength="150"
                  value="<?= rk_escape($old['tehsil']) ?>"
                  data-i18n-placeholder="q4Ph"
                  placeholder="तहसील का नाम" class="input-field" />
              </div>

              <!-- 5. District -->
              <div>
                <label class="block text-sm font-bold text-slate-800 mb-1.5">
                  <span data-i18n="q5Label">5. जिला</span> <span class="text-rose-500">*</span>
                </label>
                <input type="text" name="district" required maxlength="150"
                  value="<?= rk_escape($old['district']) ?>"
                  data-i18n-placeholder="q5Ph"
                  placeholder="जिले का नाम" class="input-field" />
              </div>

              <!-- 6. Total Members -->
              <div>
                <label class="block text-sm font-bold text-slate-800 mb-1.5">
                  <span data-i18n="q6Label">6. आपके साथ आने वाले कुल सदस्यों की संख्या</span> <span class="text-rose-500">*</span>
                </label>
                <input type="number" name="total_members" id="total_members" required min="1" max="500"
                  value="<?= rk_escape($old['total_members']) ?>"
                  data-i18n-placeholder="q6Ph"
                  placeholder="जैसे: 2" class="input-field font-bold" />
              </div>
            </div>
          </section>

          <!-- SECTION 2 -->
          <section class="space-y-5">
            <div class="flex items-center gap-3 pb-2 border-b border-orange-100">
              <span class="section-badge w-8 h-8 rounded-xl flex items-center justify-center font-extrabold text-sm shadow-sm">2</span>
              <h2 class="text-lg sm:text-xl font-extrabold text-orange-950" data-i18n="sec2Title">2. आगमन एवं प्रस्थान की जानकारी</h2>
            </div>

            <!-- 7. Arrival Date -->
            <div>
              <label class="block text-sm font-bold text-slate-800 mb-2">
                <span data-i18n="q7Label">7. आप राजकोट कब पहुंचेंगे?</span> <span class="text-rose-500">*</span>
              </label>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <label class="radio-card">
                  <input type="radio" name="arrival_date" value="08 जनवरी 2027" class="accent-orange-600 w-4 h-4"
                    <?= $old['arrival_date'] === '08 जनवरी 2027' ? 'checked' : '' ?> onchange="toggleOtherInput('arrival')" />
                  <span class="text-sm font-medium" data-i18n="optJan08">08 जनवरी 2027</span>
                </label>
                <label class="radio-card">
                  <input type="radio" name="arrival_date" value="09 जनवरी 2027" class="accent-orange-600 w-4 h-4"
                    <?= $old['arrival_date'] === '09 जनवरी 2027' ? 'checked' : '' ?> onchange="toggleOtherInput('arrival')" />
                  <span class="text-sm font-medium" data-i18n="optJan09">09 जनवरी 2027</span>
                </label>
                <label class="radio-card">
                  <input type="radio" name="arrival_date" value="अन्य" class="accent-orange-600 w-4 h-4"
                    <?= $old['arrival_date'] === 'अन्य' ? 'checked' : '' ?> onchange="toggleOtherInput('arrival')" />
                  <span class="text-sm font-medium" data-i18n="optOther">अन्य</span>
                </label>
              </div>
              <div id="arrival_other_wrap" class="mt-2.5 <?= $old['arrival_date'] === 'अन्य' ? '' : 'hidden' ?>">
                <input type="text" name="arrival_other" id="arrival_other" maxlength="150"
                  value="<?= rk_escape($old['arrival_other']) ?>"
                  data-i18n-placeholder="arrOtherPh"
                  placeholder="कृपया पहुंचने की तिथि व संभावित समय लिखें" class="input-field" />
              </div>
            </div>

            <!-- 8. Departure Date -->
            <div>
              <label class="block text-sm font-bold text-slate-800 mb-2">
                <span data-i18n="q8Label">8. आप राजकोट से कब प्रस्थान करेंगे?</span> <span class="text-rose-500">*</span>
              </label>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <label class="radio-card">
                  <input type="radio" name="departure_date" value="09 जनवरी 2027" class="accent-orange-600 w-4 h-4"
                    <?= $old['departure_date'] === '09 जनवरी 2027' ? 'checked' : '' ?> onchange="toggleOtherInput('departure')" />
                  <span class="text-sm font-medium" data-i18n="optJan09">09 जनवरी 2027</span>
                </label>
                <label class="radio-card">
                  <input type="radio" name="departure_date" value="10 जनवरी 2027" class="accent-orange-600 w-4 h-4"
                    <?= $old['departure_date'] === '10 जनवरी 2027' ? 'checked' : '' ?> onchange="toggleOtherInput('departure')" />
                  <span class="text-sm font-medium" data-i18n="optJan10">10 जनवरी 2027</span>
                </label>
                <label class="radio-card">
                  <input type="radio" name="departure_date" value="अन्य" class="accent-orange-600 w-4 h-4"
                    <?= $old['departure_date'] === 'अन्य' ? 'checked' : '' ?> onchange="toggleOtherInput('departure')" />
                  <span class="text-sm font-medium" data-i18n="optOther">अन्य</span>
                </label>
              </div>
              <div id="departure_other_wrap" class="mt-2.5 <?= $old['departure_date'] === 'अन्य' ? '' : 'hidden' ?>">
                <input type="text" name="departure_other" id="departure_other" maxlength="150"
                  value="<?= rk_escape($old['departure_other']) ?>"
                  data-i18n-placeholder="depOtherPh"
                  placeholder="कृपया प्रस्थान की तिथि व संभावित समय लिखें" class="input-field" />
              </div>
            </div>
          </section>

          <!-- SECTION 3 -->
          <section class="space-y-5">
            <div class="flex items-center gap-3 pb-2 border-b border-orange-100">
              <span class="section-badge w-8 h-8 rounded-xl flex items-center justify-center font-extrabold text-sm shadow-sm">3</span>
              <h2 class="text-lg sm:text-xl font-extrabold text-orange-950" data-i18n="sec3Title">3. आवास एवं भोजन की व्यवस्था</h2>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <!-- 9. Need Stay -->
              <div>
                <label class="block text-sm font-bold text-slate-800 mb-2">
                  <span data-i18n="q9Label">9. क्या आपको सीताराम छात्रालय में ठहरने की व्यवस्था चाहिए?</span> <span class="text-rose-500">*</span>
                </label>
                <div class="grid grid-cols-2 gap-3">
                  <label class="radio-card">
                    <input type="radio" name="need_stay" value="Yes" class="accent-orange-600 w-4 h-4"
                      <?= $old['need_stay'] === 'Yes' ? 'checked' : '' ?> onchange="togglePersonsField('stay')" />
                    <span class="text-sm font-medium" data-i18n="optYes">हां</span>
                  </label>
                  <label class="radio-card">
                    <input type="radio" name="need_stay" value="No" class="accent-orange-600 w-4 h-4"
                      <?= $old['need_stay'] === 'No' ? 'checked' : '' ?> onchange="togglePersonsField('stay')" />
                    <span class="text-sm font-medium" data-i18n="optNo">नहीं</span>
                  </label>
                </div>
              </div>

              <!-- 10. Stay Persons -->
              <div id="stay_persons_wrap">
                <label class="block text-sm font-bold text-slate-800 mb-2">
                  <span data-i18n="q10Label">10. कितने व्यक्तियों के लिए ठहरने की व्यवस्था चाहिए?</span>
                </label>
                <input type="number" name="stay_persons" id="stay_persons" min="0" max="500"
                  value="<?= rk_escape($old['stay_persons']) ?>"
                  data-i18n-placeholder="personsPh"
                  placeholder="व्यक्तियों की संख्या" class="input-field font-bold" />
              </div>

              <!-- 11. Need Food -->
              <div>
                <label class="block text-sm font-bold text-slate-800 mb-2">
                  <span data-i18n="q11Label">11. क्या आपको भोजन की व्यवस्था चाहिए?</span> <span class="text-rose-500">*</span>
                </label>
                <div class="grid grid-cols-2 gap-3">
                  <label class="radio-card">
                    <input type="radio" name="need_food" value="Yes" class="accent-orange-600 w-4 h-4"
                      <?= $old['need_food'] === 'Yes' ? 'checked' : '' ?> onchange="togglePersonsField('food')" />
                    <span class="text-sm font-medium" data-i18n="optYes">हां</span>
                  </label>
                  <label class="radio-card">
                    <input type="radio" name="need_food" value="No" class="accent-orange-600 w-4 h-4"
                      <?= $old['need_food'] === 'No' ? 'checked' : '' ?> onchange="togglePersonsField('food')" />
                    <span class="text-sm font-medium" data-i18n="optNo">नहीं</span>
                  </label>
                </div>
              </div>

              <!-- 12. Food Persons -->
              <div id="food_persons_wrap">
                <label class="block text-sm font-bold text-slate-800 mb-2">
                  <span data-i18n="q12Label">12. कितने व्यक्तियों के लिए भोजन की व्यवस्था चाहिए?</span>
                </label>
                <input type="number" name="food_persons" id="food_persons" min="0" max="500"
                  value="<?= rk_escape($old['food_persons']) ?>"
                  data-i18n-placeholder="personsPh"
                  placeholder="व्यक्तियों की संख्या" class="input-field font-bold" />
              </div>
            </div>

            <!-- 13. Elderly or Children Special Needs -->
            <div>
              <label class="block text-sm font-bold text-slate-800 mb-2">
                <span data-i18n="q13Label">13. क्या आपके साथ कोई विशेष आवश्यकता वाले बुजुर्ग या बच्चे हैं?</span> <span class="text-rose-500">*</span>
              </label>
              <div class="grid grid-cols-2 sm:w-1/2 gap-3">
                <label class="radio-card">
                  <input type="radio" name="has_elderly_or_children" value="Yes" class="accent-orange-600 w-4 h-4"
                    <?= $old['has_elderly_or_children'] === 'Yes' ? 'checked' : '' ?> />
                  <span class="text-sm font-medium" data-i18n="optYes">हां</span>
                </label>
                <label class="radio-card">
                  <input type="radio" name="has_elderly_or_children" value="No" class="accent-orange-600 w-4 h-4"
                    <?= $old['has_elderly_or_children'] === 'No' ? 'checked' : '' ?> />
                  <span class="text-sm font-medium" data-i18n="optNo">नहीं</span>
                </label>
              </div>
            </div>
          </section>

          <!-- SECTION 4 -->
          <section class="space-y-5">
            <div class="flex items-center gap-3 pb-2 border-b border-orange-100">
              <span class="section-badge w-8 h-8 rounded-xl flex items-center justify-center font-extrabold text-sm shadow-sm">4</span>
              <h2 class="text-lg sm:text-xl font-extrabold text-orange-950" data-i18n="sec4Title">4. अन्य जानकारी</h2>
            </div>

            <!-- 14. Chhatralaya Anudan (Donation Willingness) -->
            <div class="bg-orange-50/60 border border-orange-200/80 rounded-2xl p-4 sm:p-5 space-y-3">
              <label class="block text-sm font-bold text-orange-950">
                <i class="fa-solid fa-hand-holding-heart text-orange-600 mr-1.5"></i>
                <span data-i18n="q14Label">14. क्या आप छात्रालय में अनुदान करने में इच्छुक हैं?</span>
              </label>
              <div class="grid grid-cols-2 sm:w-1/2 gap-3">
                <label class="radio-card bg-white">
                  <input type="radio" name="willing_to_donate" value="Yes" class="accent-orange-600 w-4 h-4"
                    <?= $old['willing_to_donate'] === 'Yes' ? 'checked' : '' ?> onchange="toggleDonationField()" />
                  <span class="text-sm font-medium" data-i18n="optYes">हां</span>
                </label>
                <label class="radio-card bg-white">
                  <input type="radio" name="willing_to_donate" value="No" class="accent-orange-600 w-4 h-4"
                    <?= $old['willing_to_donate'] === 'No' ? 'checked' : '' ?> onchange="toggleDonationField()" />
                  <span class="text-sm font-medium" data-i18n="optNo">नहीं</span>
                </label>
              </div>
              <div id="donation_details_wrap" class="<?= $old['willing_to_donate'] === 'Yes' ? '' : 'hidden' ?> pt-1">
                <label class="block text-xs font-bold text-slate-700 mb-1" data-i18n="q14DetailLabel">
                  अनुदान राशि या सहयोग विवरण (वैकल्पिक) :
                </label>
                <input type="text" name="donation_details" id="donation_details" maxlength="255"
                  value="<?= rk_escape($old['donation_details']) ?>"
                  data-i18n-placeholder="q14DetailPh"
                  placeholder="जैसे: ₹1100, ₹5100 या अन्य सहयोग विवरण" class="input-field bg-white" />
              </div>
            </div>

            <div>
              <label class="block text-sm font-bold text-slate-800 mb-1.5" data-i18n="q15Label">
                15. कोई विशेष सूचना या आवश्यक जानकारी :
              </label>
              <textarea name="special_notes" rows="3" maxlength="1000"
                data-i18n-placeholder="q15Ph"
                placeholder="यदि कोई विशेष आवश्यकता, स्वास्थ्य संबंधी सूचना या अन्य विवरण हो तो यहाँ लिखें..."
                class="input-field resize-y"><?= rk_escape($old['special_notes']) ?></textarea>
            </div>
          </section>

          <!-- Important Appeal Box -->
          <div class="bg-gradient-to-br from-orange-50 to-amber-50 border border-orange-200 rounded-2xl p-5 space-y-2.5">
            <div class="flex items-center gap-2 text-orange-900 font-extrabold text-base">
              <i class="fa-solid fa-hands-praying text-orange-600"></i>
              <span data-i18n="appealTitle">महत्वपूर्ण निवेदन</span>
            </div>
            <p class="text-xs sm:text-sm text-slate-700 leading-relaxed" data-i18n="appeal1">
              सभी अतिथियों से विनम्र निवेदन है कि भोजन एवं आवास की उचित व्यवस्था सुनिश्चित करने के लिए सही जानकारी अवश्य भरें।
            </p>
            <p class="text-xs sm:text-sm text-slate-700 leading-relaxed" data-i18n="appeal2">
              आपके द्वारा दी गई जानकारी के आधार पर ही अतिथियों की संख्या का अनुमान लगाकर आवश्यक व्यवस्थाएं की जाएंगी।
            </p>
          </div>

          <!-- Submit Button -->
          <div class="pt-1">
            <button type="submit" name="submit_registration" value="1"
              class="submit-btn-saffron w-full py-3.5 px-6 rounded-2xl text-white font-extrabold text-base shadow-lg flex items-center justify-center gap-2.5 transition transform active:scale-[0.99] cursor-pointer">
              <i class="fa-solid fa-paper-plane"></i>
              <span data-i18n="submitBtn">पंजीकरण सबमिट करें</span>
            </button>
          </div>
        </form>
      </div>
    <?php endif; ?>

    <!-- Card Footer -->
    <footer class="bg-orange-50/70 border-t border-orange-100 px-6 py-6 text-center">
      <div class="text-sm sm:text-base font-extrabold text-orange-950" data-i18n="footerOrg">आयोजन व्यवस्था समिति</div>
      <div class="text-xs sm:text-sm font-semibold text-slate-600 mt-0.5" data-i18n="footerPlace">सीताराम छात्रालय, राजकोट</div>
      <div class="text-xs sm:text-sm font-bold text-orange-900 mt-0.5" data-i18n="samajLine">श्री मार्गी वैष्णव साधु समाज राजकोट</div>
      <div class="text-sm font-extrabold text-orange-700 mt-2" data-i18n="jaiSiyaram">॥ जय सियाराम ॥</div>
    </footer>

  </div>
</div>

<script>
const TRANSLATIONS = {
  hi: {
    topTag: 'सीताराम छात्रालय, राजकोट',
    langLabel: 'भाषा:',
    jaiSiyaram: '॥ जय सियाराम ॥',
    mainTitle: 'पूज्य श्री मोरारी बापू की रामकथा – राजकोट',
    subTitle: 'अतिथि पंजीकरण फॉर्म',
    venueLine: 'स्थान : सीताराम छात्रालय, राजकोट',
    samajLine: 'श्री मार्गी वैष्णव साधु समाज राजकोट',
    dateLine: 'दिनांक : 09 जनवरी 2027',
    intro1: 'पूज्य श्री मोरारी बापू की पावन रामकथा के अवसर पर राजकोट के बाहर से आने वाले अतिथियों के लिए सीताराम छात्रालय में ठहरने एवं भोजन की व्यवस्था की जा रही है।',
    intro2: 'व्यवस्था को सुचारु रूप से संचालित करने तथा आने वाले अतिथियों की संख्या का पूर्व अनुमान प्राप्त करने के लिए कृपया नीचे दी गई जानकारी भरें।',
    sec1Title: '1. अतिथि की व्यक्तिगत जानकारी',
    q1Label: '1. पूरा नाम',
    q1Ph: 'अपना पूरा नाम लिखें',
    q2Label: '2. मोबाइल नंबर',
    q2Ph: '10 अंकों का मोबाइल नंबर',
    qEmailLabel: 'ईमेल पता (Email)',
    emailBadge: 'पुष्टि के लिए',
    qEmailPh: 'example@email.com (सीट/कक्ष की जानकारी हेतु)',
    emailHelp: 'सीट एवं कमरे की पुष्टि (Confirmation) ईमेल पर प्राप्त करने के लिए भरें।',
    q3Label: '3. गांव / शहर',
    q3Ph: 'गांव या शहर का नाम',
    q4Label: '4. तहसील',
    q4Ph: 'तहसील का नाम',
    q5Label: '5. जिला',
    q5Ph: 'जिले का नाम',
    q6Label: '6. आपके साथ आने वाले कुल सदस्यों की संख्या',
    q6Ph: 'जैसे: 2',
    sec2Title: '2. आगमन एवं प्रस्थान की जानकारी',
    q7Label: '7. आप राजकोट कब पहुंचेंगे?',
    q8Label: '8. आप राजकोट से कब प्रस्थान करेंगे?',
    optJan08: '08 जनवरी 2027',
    optJan09: '09 जनवरी 2027',
    optJan10: '10 जनवरी 2027',
    optOther: 'अन्य',
    arrOtherPh: 'कृपया पहुंचने की तिथि व संभावित समय लिखें',
    depOtherPh: 'कृपया प्रस्थान की तिथि व संभावित समय लिखें',
    sec3Title: '3. आवास एवं भोजन की व्यवस्था',
    q9Label: '9. क्या आपको सीताराम छात्रालय में ठहरने की व्यवस्था चाहिए?',
    q10Label: '10. कितने व्यक्तियों के लिए ठहरने की व्यवस्था चाहिए?',
    q11Label: '11. क्या आपको भोजन की व्यवस्था चाहिए?',
    q12Label: '12. कितने व्यक्तियों के लिए भोजन की व्यवस्था चाहिए?',
    q13Label: '13. क्या आपके साथ कोई विशेष आवश्यकता वाले बुजुर्ग या बच्चे हैं?',
    optYes: 'हां',
    optNo: 'नहीं',
    personsPh: 'व्यक्तियों की संख्या',
    sec4Title: '4. अन्य जानकारी',
    q14Label: '14. क्या आप छात्रालय में अनुदान करने में इच्छुक हैं?',
    q14DetailLabel: 'अनुदान राशि या सहयोग विवरण (वैकल्पिक) :',
    q14DetailPh: 'जैसे: ₹1100, ₹5100 या अन्य सहयोग विवरण',
    q15Label: '15. कोई विशेष सूचना या आवश्यक जानकारी :',
    q15Ph: 'यदि कोई विशेष आवश्यकता, स्वास्थ्य संबंधी सूचना या अन्य विवरण हो तो यहाँ लिखें...',
    appealTitle: 'महत्वपूर्ण निवेदन',
    appeal1: 'सभी अतिथियों से विनम्र निवेदन है कि भोजन एवं आवास की उचित व्यवस्था सुनिश्चित करने के लिए सही जानकारी अवश्य भरें।',
    appeal2: 'आपके द्वारा दी गई जानकारी के आधार पर ही अतिथियों की संख्या का अनुमान लगाकर आवश्यक व्यवस्थाएं की जाएंगी।',
    submitBtn: 'पंजीकरण सबमिट करें',
    footerOrg: 'आयोजन व्यवस्था समिति',
    footerPlace: 'सीताराम छात्रालय, राजकोट',
    errorHeading: 'कृपया निम्नलिखित त्रुटियों को सुधारें:',
    successHeading: 'आपका पंजीकरण सफलतापूर्वक दर्ज हो गया है!',
    successDesc: 'आयोजन व्यवस्था समिति द्वारा आपकी जानकारी प्राप्त कर ली गई है। यदि आपने ईमेल दर्ज किया है, तो सीट एवं कक्ष आवंटन की पुष्टि ईमेल द्वारा भेजी जाएगी।',
    regCodeLabel: 'पंजीकरण क्रमांक / Registration ID',
    summaryTitle: 'पंजीकरण विवरण',
    locSummaryLabel: 'स्थान (गांव / तहसील / जिला)',
    staySummaryLabel: 'आवास व्यवस्था',
    foodSummaryLabel: 'भोजन व्यवस्था',
    donateSummaryLabel: 'छात्रालय में अनुदान करने में इच्छुक',
    printBtn: 'प्रिंट / सेव करें',
    newRegBtn: 'नया पंजीकरण भरें',
  },
  gu: {
    topTag: 'સીતારામ છાત્રાલય, રાજકોટ',
    langLabel: 'ભાષા:',
    jaiSiyaram: '॥ જય સિયારામ ॥',
    mainTitle: 'પૂજ્ય શ્રી મોરારી બાપુની રામકથા – રાજકોટ',
    subTitle: 'અતિથિ નોંધણી ફોર્મ',
    venueLine: 'સ્થળ : સીતારામ છાત્રાલય, રાજકોટ',
    samajLine: 'શ્રી માર્ગી વૈષ્ણવ સાધુ સમાજ રાજકોટ',
    dateLine: 'તારીખ : 09 જાન્યુઆરી 2027',
    intro1: 'પૂજ્ય શ્રી મોરારી બાપુની પાવન રામકથાના પ્રસંગે રાજકોટ બહારથી પધારનારા અતિથિઓ માટે સીતારામ છાત્રાલયમાં રહેવાની તથા ભોજનની વ્યવસ્થા કરવામાં આવી રહી છે.',
    intro2: 'વ્યવસ્થાને સુચારુ રૂપે ચલાવવા તથા આવનાર અતિથિઓની સંખ્યાનો પૂર્વ અંદાજ મેળવવા માટે કૃપા કરીને નીચે આપેલી માહિતી ભરો.',
    sec1Title: '૧. અતિથિની વ્યક્તિગત માહિતી',
    q1Label: '૧. પૂરું નામ',
    q1Ph: 'તમારું પૂરું નામ લખો',
    q2Label: '૨. મોબાઇલ નંબર',
    q2Ph: '10 અંકનો મોબાઇલ નંબર',
    qEmailLabel: 'ઈમેલ સરનામું (Email)',
    emailBadge: 'પુષ્ટિ માટે',
    qEmailPh: 'example@email.com (સીટ/રૂમની માહિતી માટે)',
    emailHelp: 'સીટ અને રૂમની પુષ્ટિ (Confirmation) ઈમેલ પર મેળવવા માટે ભરો.',
    q3Label: '૩. ગામ / શહેર',
    q3Ph: 'ગામ અથવા શહેરનું નામ',
    q4Label: '૪. તાલુકો',
    q4Ph: 'તાલુકાનું નામ',
    q5Label: '૫. જિલ્લો',
    q5Ph: 'જિલ્લાનું નામ',
    q6Label: '૬. તમારી સાથે આવનાર કુલ સભ્યોની સંખ્યા',
    q6Ph: 'જેમ કે: 2',
    sec2Title: '૨. આગમન અને પ્રસ્થાનની માહિતી',
    q7Label: '૭. તમે રાજકોટ ક્યારે પહોંચશો?',
    q8Label: '૮. તમે રાજકોટથી ક્યારે પ્રસ્થાન કરશો?',
    optJan08: '08 જાન્યુઆરી 2027',
    optJan09: '09 જાન્યુઆરી 2027',
    optJan10: '10 જાન્યુઆરી 2027',
    optOther: 'અન્ય',
    arrOtherPh: 'કૃપા કરીને પહોંચવાની તારીખ અને અંદાજિત સમય લખો',
    depOtherPh: 'કૃપા કરીને પ્રસ્થાનની તારીખ અને અંદાજિત સમય લખો',
    sec3Title: '૩. આવાસ અને ભોજનની વ્યવસ્થા',
    q9Label: '૯. શું તમને સીતારામ છાત્રાલયમાં રહેવાની વ્યવસ્થા જોઈએ છે?',
    q10Label: '૧૦. કેટલા વ્યક્તિઓ માટે રહેવાની વ્યવસ્થા જોઈએ છે?',
    q11Label: '૧૧. શું તમને ભોજનની વ્યવસ્થા જોઈએ છે?',
    q12Label: '૧૨. કેટલા વ્યક્તિઓ માટે ભોજનની વ્યવસ્થા જોઈએ છે?',
    q13Label: '૧૩. શું તમારી સાથે કોઈ વિશેષ જરૂરિયાત ધરાવતા વડીલો કે બાળકો છે?',
    optYes: 'હા',
    optNo: 'ના',
    personsPh: 'વ્યક્તિઓની સંખ્યા',
    sec4Title: '૪. અન્ય માહિતી',
    q14Label: '૧૪. શું તમે છાત્રાલયમાં અનુદાન કરવામાં ઈચ્છુક છો?',
    q14DetailLabel: 'અનુદાન રકમ અથવા સહયોગ વિગત (વૈકલ્પિક) :',
    q14DetailPh: 'જેમ કે: ₹1100, ₹5100 અથવા અન્ય સહયોગ વિગત',
    q15Label: '૧૫. કોઈ વિશેષ સૂચના કે જરૂરી માહિતી :',
    q15Ph: 'જો કોઈ વિશેષ જરૂરિયાત, આરોગ્ય સંબંધિત માહિતી કે અન્ય વિગત હોય તો અહીં લખો...',
    appealTitle: 'મહત્વપૂર્ણ વિનંતી',
    appeal1: 'સર્વે અતિથિઓને નમ્ર વિનંતી છે કે ભોજન અને આવાસની યોગ્ય વ્યવસ્થા સુનિશ્ચિત કરવા માટે સાચી માહિતી અવશ્ય ભરો.',
    appeal2: 'તમારા દ્વારા આપવામાં આવેલી માહિતીના આધારે જ અતિથિઓની સંખ્યાનો અંદાજ લગાવીને જરૂરી વ્યવસ્થાઓ કરવામાં આવશે.',
    submitBtn: 'નોંધણી સબમિટ કરો',
    footerOrg: 'આયોજન વ્યવસ્થા સમિતિ',
    footerPlace: 'સીતારામ છાત્રાલય, રાજકોટ',
    errorHeading: 'કૃપા કરીને નીચેની ભૂલો સુધારો:',
    successHeading: 'તમારી નોંધણી સફળતાપૂર્વક નોંધાઈ ગઈ છે!',
    successDesc: 'આયોજન વ્યવસ્થા સમિતિ દ્વારા તમારી માહિતી પ્રાપ્ત થઈ ગઈ છે. જો તમે ઈમેલ ભર્યો હોય, તો સીટ અને રૂમની પુષ્ટિ ઈમેલ દ્વારા મોકલવામાં આવશે.',
    regCodeLabel: 'નોંધણી ક્રમાંક / Registration ID',
    summaryTitle: 'નોંધણી વિગતો',
    locSummaryLabel: 'સ્થળ (ગામ / તાલુકો / જિલ્લો)',
    staySummaryLabel: 'આવાસ વ્યવસ્થા',
    foodSummaryLabel: 'ભોજન વ્યવસ્થા',
    donateSummaryLabel: 'છાત્રાલયમાં અનુદાન કરવામાં ઈચ્છુક',
    printBtn: 'પ્રિન્ટ / સેવ કરો',
    newRegBtn: 'નવી નોંધણી ભરો',
  }
};

function setLanguage(lang) {
  const dict = TRANSLATIONS[lang] || TRANSLATIONS.hi;
  document.documentElement.lang = lang;

  const langInput = document.getElementById('preferred_language');
  if (langInput) langInput.value = lang;

  const btnHi = document.getElementById('btn-lang-hi');
  const btnGu = document.getElementById('btn-lang-gu');
  if (btnHi && btnGu) {
    btnHi.className = 'px-3.5 py-1.5 rounded-full text-xs sm:text-sm font-bold transition cursor-pointer ' + (lang === 'hi' ? 'lang-pill-active' : 'lang-pill-inactive');
    btnGu.className = 'px-3.5 py-1.5 rounded-full text-xs sm:text-sm font-bold transition cursor-pointer ' + (lang === 'gu' ? 'lang-pill-active' : 'lang-pill-inactive');
  }

  document.querySelectorAll('[data-i18n]').forEach(el => {
    const key = el.getAttribute('data-i18n');
    if (dict[key]) el.textContent = dict[key];
  });

  document.querySelectorAll('[data-i18n-placeholder]').forEach(el => {
    const key = el.getAttribute('data-i18n-placeholder');
    if (dict[key]) el.setAttribute('placeholder', dict[key]);
  });

  try { localStorage.setItem('ramkatha_lang', lang); } catch (e) {}
}

function toggleOtherInput(prefix) {
  const checked = document.querySelector(`input[name="${prefix}_date"]:checked`);
  const wrap = document.getElementById(`${prefix}_other_wrap`);
  const input = document.getElementById(`${prefix}_other`);
  if (!wrap || !input) return;

  if (checked && checked.value === 'अन्य') {
    wrap.classList.remove('hidden');
    input.required = true;
  } else {
    wrap.classList.add('hidden');
    input.required = false;
  }
}

function togglePersonsField(type) {
  const checked = document.querySelector(`input[name="need_${type}"]:checked`);
  const wrap = document.getElementById(`${type}_persons_wrap`);
  const input = document.getElementById(`${type}_persons`);
  const totalInput = document.getElementById('total_members');
  if (!wrap || !input) return;

  if (checked && checked.value === 'Yes') {
    wrap.style.opacity = '1';
    input.disabled = false;
    input.required = true;
    input.min = '1';
    if (!input.value || input.value === '0') {
      input.value = (totalInput && totalInput.value) ? totalInput.value : '1';
    }
  } else {
    wrap.style.opacity = '0.5';
    input.value = '0';
    input.min = '0';
    input.required = false;
    input.disabled = true;
  }
}

function toggleDonationField() {
  const checked = document.querySelector('input[name="willing_to_donate"]:checked');
  const wrap = document.getElementById('donation_details_wrap');
  if (!wrap) return;
  if (checked && checked.value === 'Yes') {
    wrap.classList.remove('hidden');
  } else {
    wrap.classList.add('hidden');
  }
}

document.addEventListener('DOMContentLoaded', () => {
  const urlParams = new URLSearchParams(window.location.search);
  const urlLang = urlParams.get('lang');
  let savedLang = null;
  try { savedLang = localStorage.getItem('ramkatha_lang'); } catch (e) {}

  const initialLang = (urlLang === 'gu' || urlLang === 'hi')
    ? urlLang
    : ((savedLang === 'gu' || savedLang === 'hi') ? savedLang : '<?= $activeLang ?>');

  setLanguage(initialLang);
  toggleOtherInput('arrival');
  toggleOtherInput('departure');
  togglePersonsField('stay');
  togglePersonsField('food');
  toggleDonationField();

  // Enable stay/food inputs before submit so POST sends 0 cleanly if disabled
  const form = document.getElementById('ramkathaForm');
  if (form) {
    form.addEventListener('submit', () => {
      const stayIn = document.getElementById('stay_persons');
      const foodIn = document.getElementById('food_persons');
      if (stayIn) stayIn.disabled = false;
      if (foodIn) foodIn.disabled = false;
    });
  }
});
</script>

</body>
</html>
