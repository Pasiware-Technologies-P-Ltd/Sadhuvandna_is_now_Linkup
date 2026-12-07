<?php
/**
 * Mailer Helper for Ramkatha Guest Registrations
 * Sends professional, devotional bilingual (Hindi / Gujarati) emails via PHPMailer.
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/src/Exception.php';
require_once __DIR__ . '/src/PHPMailer.php';
require_once __DIR__ . '/src/SMTP.php';

if (!function_exists('rk_escape')) {
    function rk_escape(?string $str): string {
        return htmlspecialchars((string)$str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('rk_format_date_label')) {
    function rk_format_date_label(string $val, ?string $other, string $lang = 'hi'): string {
        $mapGu = [
            '08 जनवरी 2027' => '08 જાન્યુઆરી 2027',
            '09 जनवरी 2027' => '09 જાન્યુઆરી 2027',
            '10 जनवरी 2027' => '10 જાન્યુઆરી 2027',
            '08 दिसंबर 2026' => '08 ડિસેમ્બર 2026',
            '09 दिसंबर 2026' => '09 ડિસેમ્બર 2026',
            '10 दिसंबर 2026' => '10 ડિસેમ્બર 2026',
            'अन्य' => 'અન્ય',
        ];
        if ($val === 'अन्य' && !empty($other)) {
            $prefix = ($lang === 'gu') ? 'અન્ય' : 'अन्य';
            return $prefix . ' (' . $other . ')';
        }
        if ($lang === 'gu' && isset($mapGu[$val])) {
            return $mapGu[$val];
        }
        return $val;
    }
}

if (!function_exists('rk_build_email_template')) {
    /**
     * Build a structured devotional HTML email for registration events.
     *
     * @param array  $guest Guest row from tbl_ramkatha_registrations
     * @param string $type  'received' | 'Confirmed' | 'Rejected'
     * @return array{subject:string, body:string, altBody:string}
     */
    function rk_build_email_template(array $guest, string $type): array {
        $lang = (($guest['preferred_language'] ?? 'hi') === 'gu') ? 'gu' : 'hi';
        $isGu = ($lang === 'gu');

        $name       = rk_escape($guest['full_name'] ?? '');
        $regCode    = rk_escape($guest['registration_code'] ?? ('RK-' . ($guest['id'] ?? '')));
        $mobile     = rk_escape($guest['mobile'] ?? '');
        $location   = rk_escape(trim(($guest['village_city'] ?? '') . ', ' . ($guest['tehsil'] ?? '') . ', ' . ($guest['district'] ?? ''), ', '));
        $members    = intval($guest['total_members'] ?? 1);
        $arrival    = rk_escape(rk_format_date_label($guest['arrival_date'] ?? '', $guest['arrival_other'] ?? null, $lang));
        $departure  = rk_escape(rk_format_date_label($guest['departure_date'] ?? '', $guest['departure_other'] ?? null, $lang));
        $needStay   = ($guest['need_stay'] ?? 'No') === 'Yes';
        $stayCount  = intval($guest['stay_persons'] ?? 0);
        $needFood   = ($guest['need_food'] ?? 'No') === 'Yes';
        $foodCount  = intval($guest['food_persons'] ?? 0);
        $willDonate = ($guest['willing_to_donate'] ?? 'No') === 'Yes';
        $donateDet  = rk_escape(trim((string)($guest['donation_details'] ?? '')));
        $roomNo     = rk_escape($guest['room_number'] ?? '');
        $remarks    = nl2br(rk_escape($guest['admin_remarks'] ?? ''));

        $stayText = $needStay
            ? ($isGu ? "હા ({$stayCount} વ્યક્તિ)" : "हां ({$stayCount} व्यक्ति)")
            : ($isGu ? "ના" : "नहीं");
        $foodText = $needFood
            ? ($isGu ? "હા ({$foodCount} વ્યક્તિ)" : "हां ({$foodCount} व्यक्ति)")
            : ($isGu ? "ના" : "नहीं");
        $donateText = $willDonate
            ? (($isGu ? "હા" : "हां") . ($donateDet !== '' ? " ({$donateDet})" : ''))
            : ($isGu ? "ના" : "नहीं");

        // Text dictionary for clean Hindi & Gujarati emails
        $t = $isGu ? [
            'jai'       => '॥ જય સિયારામ ॥',
            'title'     => 'પૂજ્ય શ્રી મોરારી બાપુની રામકથા – રાજકોટ',
            'venue'     => 'સ્થળ : સીતારામ છાત્રાલય, રાજકોટ  |  તારીખ : 09 જાન્યુઆરી 2027',
            'greeting'  => "આદરણીય <b>{$name}</b> જી,",
            'committee' => 'આયોજન વ્યવસ્થા સમિતિ',
            'place'     => 'સીતારામ છાત્રાલય, રાજકોટ',
            'samaj'     => 'શ્રી માર્ગી વૈષ્ણવ સાધુ સમાજ રાજકોટ',
            'regLabel'  => 'નોંધણી ક્રમાંક',
            'memLabel'  => 'કુલ સભ્યો',
            'locLabel'  => 'ગામ / જિલ્લો',
            'arrLabel'  => 'આગમન તારીખ',
            'depLabel'  => 'પ્રસ્થાન તારીખ',
            'stayLabel' => 'આવાસ વ્યવસ્થા',
            'foodLabel' => 'ભોજન વ્યવસ્થા',
            'donateLabel'=> 'છાત્રાલયમાં અનુદાન કરવામાં ઈચ્છુક',
            'roomLabel' => 'ફાળવેલ રૂમ / હોલ',
            'noteLabel' => 'સમિતિની વિશેષ સૂચના',
            'footerNote'=> 'આ એક સ્વચાલિત સૂચના ઇમેઇલ છે. કૃપા કરીને આયોજન સ્થળ પર પહોંચતી વખતે તમારો નોંધણી ક્રમાંક સાથે રાખો.',
        ] : [
            'jai'       => '॥ जय सियाराम ॥',
            'title'     => 'पूज्य श्री मोरारी बापू की रामकथा – राजकोट',
            'venue'     => 'स्थान : सीताराम छात्रालय, राजकोट  |  दिनांक : 09 जनवरी 2027',
            'greeting'  => "आदरणीय <b>{$name}</b> जी,",
            'committee' => 'आयोजन व्यवस्था समिति',
            'place'     => 'सीताराम छात्रालय, राजकोट',
            'samaj'     => 'श्री मार्गी वैष्णव साधु समाज राजकोट',
            'regLabel'  => 'पंजीकरण क्रमांक',
            'memLabel'  => 'कुल सदस्य',
            'locLabel'  => 'गांव / जिला',
            'arrLabel'  => 'आगमन दिनांक',
            'depLabel'  => 'प्रस्थान दिनांक',
            'stayLabel' => 'आवास व्यवस्था',
            'foodLabel' => 'भोजन व्यवस्था',
            'donateLabel'=> 'छात्रालय में अनुदान करने में इच्छुक',
            'roomLabel' => 'आवंटित कमरा / हॉल',
            'noteLabel' => 'समिति की विशेष सूचना',
            'footerNote'=> 'यह एक स्वचालित सूचना ईमेल है। कृपया आयोजन स्थल पर पहुँचते समय अपना पंजीकरण क्रमांक साथ रखें।',
        ];

        if ($type === 'Confirmed') {
            $badgeBg     = '#ECFDF5';
            $badgeBorder = '#10B981';
            $badgeColor  = '#065F46';
            $badgeText   = $isGu ? '✓ બેઠક અને આવાસ પુષ્ટિ (CONFIRMED)' : '✓ सीट एवं आवास की पुष्टि (CONFIRMED)';
            $subject     = $isGu
                ? "સીટ અને રૂમ ફાળવણી પુષ્ટિ ({$regCode}) - પૂજ્ય શ્રી મોરારી બાપુની રામકથા, રાજકોટ"
                : "सीट एवं कक्ष आवंटन पुष्टि ({$regCode}) - पूज्य श्री मोरारी बापू की रामकथा, राजकोट";
            $introMsg    = $isGu
                ? 'અત્યંત આનંદ સાથે જણાવવાનું કે પૂજ્ય શ્રી મોરારી બાપુની પાવન રામકથા પ્રસંગે સીતારામ છાત્રાલય, રાજકોટ ખાતે આપની અતિથિ નોંધણી <b>સ્વીકારવામાં (Confirm)</b> આવી છે.'
                : 'अत्यंत हर्ष के साथ सूचित किया जाता है कि पूज्य श्री मोरारी बापू की पावन रामकथा के अवसर पर सीताराम छात्रालय, राजकोट में आपका अतिथि पंजीकरण <b>स्वीकृत (Confirm)</b> कर लिया गया है।';
            $closingMsg  = $isGu
                ? 'કૃપા કરીને નિર્ધારિત સમયે પધારશો. રાજકોટમાં આપનું હાર્દિક સ્વાગત છે.'
                : 'कृपया निर्धारित समय पर पधारें। राजकोट में आपका हार्दिक स्वागत है।';
        } elseif ($type === 'Rejected') {
            $badgeBg     = '#FEF2F2';
            $badgeBorder = '#EF4444';
            $badgeColor  = '#991B1B';
            $badgeText   = $isGu ? '✕ નોંધણી અસ્વીકૃત / અસમર્થતા (DECLINED)' : '✕ पंजीकरण अस्वीकृत / असमर्थता (DECLINED)';
            $subject     = $isGu
                ? "અતિથિ નોંધણી અંગે અપડેટ ({$regCode}) - સીતારામ છાત્રાલય, રાજકોટ"
                : "अतिथि पंजीकरण सूचना ({$regCode}) - सीताराम छात्रालय, राजकोट";
            $introMsg    = $isGu
                ? 'ખેદ સાથે જણાવવાનું કે આવાસ અને વ્યવસ્થાની મર્યાદિત ક્ષમતા અથવા અન્ય અનિવાર્ય કારણોસર હાલમાં આપની આ અતિથિ નોંધણી <b>સ્વીકારી શકાઈ નથી (Rejected)</b>.'
                : 'खेद के साथ सूचित किया जाता है कि आवास एवं व्यवस्था की सीमित क्षमता अथवा अन्य अपरिहार्य कारणों से वर्तमान में आपका यह पंजीकरण <b>स्वीकृत नहीं किया जा सका है (Rejected)</b>।';
            $closingMsg  = $isGu
                ? 'થયેલી અસુવિધા બદલ અમે ક્ષમાપ્રાર્થી છીએ. કથા શ્રવણ માટે આપનું સદૈવ સ્વાગત છે.'
                : 'हुई असुविधा के लिए हम क्षमाप्रार्थी हैं। कथा श्रवण हेतु आपका सदैव स्वागत है।';
        } else {
            // 'received'
            $badgeBg     = '#FFFBEB';
            $badgeBorder = '#F59E0B';
            $badgeColor  = '#92400E';
            $badgeText   = $isGu ? '⏳ નોંધણી પ્રાપ્ત થઈ (પુષ્ટિ બાકી)' : '⏳ पंजीकरण प्राप्त हुआ (समीक्षाधीन)';
            $subject     = $isGu
                ? "અતિથિ નોંધણી પ્રાપ્ત થઈ ({$regCode}) - સીતારામ છાત્રાલય, રાજકોટ"
                : "अतिथि पंजीकरण प्राप्त हुआ ({$regCode}) - सीताराम छात्रालय, राजकोट";
            $introMsg    = $isGu
                ? 'પૂજ્ય શ્રી મોરારી બાપુની પાવન રામકथा માટે આપની અતિથિ નોંધણી સફળતાપૂર્વક પ્રાપ્ત થઈ ગઈ છે. આયોજન વ્યવસ્થા સમિતિ દ્વારા ચકાસણી કર્યા બાદ આપને સીટ અને રૂમની માહિતી ઈમેલ દ્વારા મોકલવામાં આવશે.'
                : 'पूज्य श्री मोरारी बापू की पावन रामकथा हेतु आपका अतिथि पंजीकरण सफलतापूर्वक प्राप्त हो गया है। आयोजन व्यवस्था समिति द्वारा समीक्षा के उपरांत सीट एवं कक्ष आवंटन की सूचना आपको ईमेल द्वारा भेजी जाएगी।';
            $closingMsg  = $isGu
                ? 'આપની ધીરજ અને સહકાર બદલ આભાર.'
                : 'आपके धैर्य एवं सहयोग के लिए धन्यवाद।';
        }

        // Room Highlight Block (for Confirmed with room assigned)
        $roomBlockHtml = '';
        if ($type === 'Confirmed' && $roomNo !== '') {
            $roomBlockHtml = "
            <tr>
              <td style='padding: 0 28px 20px 28px;'>
                <div style='background: linear-gradient(135deg, #FFF7ED 0%, #FEF3C7 100%); border: 2px solid #F59E0B; border-radius: 12px; padding: 18px; text-align: center;'>
                  <div style='font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.8px; color: #9A3412; margin-bottom: 6px;'>{$t['roomLabel']}</div>
                  <div style='font-size: 22px; font-weight: 800; color: #7C2D12;'>{$roomNo}</div>
                </div>
              </td>
            </tr>";
        }

        // Remarks Block
        $remarksBlockHtml = '';
        if ($remarks !== '') {
            $remarksBlockHtml = "
            <tr>
              <td style='padding: 0 28px 20px 28px;'>
                <div style='background: #F8FAFC; border-left: 4px solid #EA580C; border-radius: 6px; padding: 14px 16px;'>
                  <div style='font-size: 12px; font-weight: 700; color: #9A3412; margin-bottom: 4px;'>{$t['noteLabel']}</div>
                  <div style='font-size: 14px; color: #334155; line-height: 1.6;'>{$remarks}</div>
                </div>
              </td>
            </tr>";
        }

        $body = "<!DOCTYPE html>
<html lang='{$lang}'>
<head><meta charset='UTF-8'></head>
<body style='margin:0; padding:0; background-color:#FFF7ED; font-family: \"Segoe UI\", Arial, sans-serif; color:#1E293B;'>
  <table role='presentation' width='100%' cellspacing='0' cellpadding='0' style='background-color:#FFF7ED; padding: 28px 12px;'>
    <tr>
      <td align='center'>
        <table role='presentation' width='620' cellspacing='0' cellpadding='0' style='max-width:620px; width:100%; background:#FFFFFF; border-radius:16px; overflow:hidden; border:1px solid #FDBA74; box-shadow:0 10px 25px rgba(154,52,18,0.08);'>
          
          <!-- Header -->
          <tr>
            <td style='background: linear-gradient(135deg, #9A3412 0%, #C2410C 50%, #EA580C 100%); padding: 28px 24px; text-align:center; color:#FFFFFF;'>
              <div style='font-size:15px; font-weight:700; color:#FEF08A; letter-spacing:1px; margin-bottom:6px;'>{$t['jai']}</div>
              <div style='font-size:21px; font-weight:800; line-height:1.35; margin-bottom:8px;'>{$t['title']}</div>
              <div style='display:inline-block; background:rgba(255,255,255,0.16); border:1px solid rgba(255,255,255,0.3); border-radius:20px; padding:5px 14px; font-size:12px; color:#FFF7ED;'>{$t['venue']}</div>
            </td>
          </tr>

          <!-- Status Pill -->
          <tr>
            <td style='padding: 24px 28px 12px 28px; text-align:center;'>
              <span style='display:inline-block; background:{$badgeBg}; color:{$badgeColor}; border:1px solid {$badgeBorder}; border-radius:999px; padding:7px 18px; font-size:13px; font-weight:700;'>
                {$badgeText}
              </span>
            </td>
          </tr>

          <!-- Greeting & Intro -->
          <tr>
            <td style='padding: 8px 28px 18px 28px; font-size:15px; line-height:1.7; color:#334155;'>
              <p style='margin:0 0 10px 0;'>{$t['greeting']}</p>
              <p style='margin:0;'>{$introMsg}</p>
            </td>
          </tr>

          {$roomBlockHtml}

          <!-- Registration Details Table -->
          <tr>
            <td style='padding: 0 28px 20px 28px;'>
              <table width='100%' cellspacing='0' cellpadding='0' style='border-collapse:collapse; border:1px solid #E2E8F0; border-radius:10px; overflow:hidden; font-size:13.5px;'>
                <tr style='background:#FFFBEB;'>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#64748B; font-weight:600; width:42%;'>{$t['regLabel']}</td>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#0F172A; font-weight:800;'>{$regCode}</td>
                </tr>
                <tr>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#64748B; font-weight:600;'>{$t['memLabel']}</td>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#0F172A; font-weight:700;'>{$members}</td>
                </tr>
                <tr style='background:#FAFAFA;'>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#64748B; font-weight:600;'>{$t['locLabel']}</td>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#0F172A;'>{$location}</td>
                </tr>
                <tr>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#64748B; font-weight:600;'>{$t['arrLabel']}</td>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#0F172A; font-weight:600;'>{$arrival}</td>
                </tr>
                <tr style='background:#FAFAFA;'>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#64748B; font-weight:600;'>{$t['depLabel']}</td>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#0F172A; font-weight:600;'>{$departure}</td>
                </tr>
                <tr>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#64748B; font-weight:600;'>{$t['stayLabel']}</td>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#0F172A; font-weight:600;'>{$stayText}</td>
                </tr>
                <tr style='background:#FAFAFA;'>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#64748B; font-weight:600;'>{$t['foodLabel']}</td>
                  <td style='padding:10px 14px; border-bottom:1px solid #E2E8F0; color:#0F172A; font-weight:600;'>{$foodText}</td>
                </tr>
                <tr>
                  <td style='padding:10px 14px; color:#64748B; font-weight:600;'>{$t['donateLabel']}</td>
                  <td style='padding:10px 14px; color:#9A3412; font-weight:700;'>{$donateText}</td>
                </tr>
              </table>
            </td>
          </tr>

          {$remarksBlockHtml}

          <!-- Closing & Signature -->
          <tr>
            <td style='padding: 4px 28px 24px 28px; font-size:14.5px; line-height:1.65; color:#334155;'>
              <p style='margin:0 0 14px 0;'>{$closingMsg}</p>
              <div style='border-top:1px dashed #CBD5E1; padding-top:14px;'>
                <div style='font-weight:800; color:#9A3412;'>{$t['committee']}</div>
                <div style='font-size:13.5px; color:#475569; font-weight:600;'>{$t['place']}</div>
                <div style='font-size:13.5px; color:#9A3412; font-weight:700; margin-top:2px;'>{$t['samaj']}</div>
                <div style='font-size:14px; color:#C2410C; font-weight:800; margin-top:4px;'>{$t['jai']}</div>
              </div>
            </td>
          </tr>

          <!-- Footer -->
          <tr>
            <td style='background:#F8FAFC; padding:14px 24px; text-align:center; font-size:11.5px; color:#64748B; border-top:1px solid #E2E8F0;'>
              {$t['footerNote']}
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>";

        $altBody = "{$t['jai']}\n{$t['title']}\n{$t['venue']}\n\n{$badgeText}\n{$t['regLabel']}: {$regCode}\n"
            . ($roomNo !== '' ? "{$t['roomLabel']}: {$roomNo}\n" : '')
            . "{$t['memLabel']}: {$members}\n{$t['arrLabel']}: {$arrival}\n{$t['depLabel']}: {$departure}\n"
            . "{$t['stayLabel']}: {$stayText}\n{$t['foodLabel']}: {$foodText}\n{$t['donateLabel']}: {$donateText}\n\n{$t['committee']}, {$t['place']}";

        return [
            'subject' => $subject,
            'body'    => $body,
            'altBody' => $altBody,
        ];
    }
}

if (!function_exists('send_ramkatha_guest_email')) {
    /**
     * Send email to guest using PHPMailer.
     *
     * @return array{success:bool, error:string}
     */
    function send_ramkatha_guest_email(array $guest, string $type): array {
        $toEmail = trim((string)($guest['email'] ?? ''));
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Valid guest email address is not provided.'];
        }

        $smtpHost = getenv('SMTP_HOST') ?: 'smtp.hostinger.com';
        $smtpUser = getenv('SMTP_USER') ?: 'info@linksup.in';
        $smtpPass = getenv('SMTP_PASS') ?: 'Info$%^&*756';
        $smtpPort = intval(getenv('SMTP_PORT') ?: 587);
        $fromName = getenv('SMTP_FROM_NAME') ?: 'Sitaram Chhatralaya Rajkot';

        $template = rk_build_email_template($guest, $type);

        $mail = new PHPMailer(true);
        try {
            $mail->CharSet = 'UTF-8';
            $mail->Encoding = 'base64';
            $mail->isSMTP();
            $mail->Host       = $smtpHost;
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtpUser;
            $mail->Password   = $smtpPass;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $smtpPort;

            $mail->setFrom($smtpUser, $fromName);
            $mail->addAddress($toEmail, (string)($guest['full_name'] ?? 'Guest'));

            $mail->isHTML(true);
            $mail->Subject = $template['subject'];
            $mail->Body    = $template['body'];
            $mail->AltBody = $template['altBody'];

            $mail->send();
            return ['success' => true, 'error' => ''];
        } catch (Exception $e) {
            error_log('[Ramkatha Mailer Error] ' . $mail->ErrorInfo);
            return ['success' => false, 'error' => $mail->ErrorInfo ?: $e->getMessage()];
        }
    }
}
