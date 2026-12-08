<?php
include 'headers.php';
require_once 'connection.php';

if (!$con) {
    echo json_encode(['status' => 'error', 'message' => 'Database connection failed']);
    exit;
}

$platform           = strtolower(trim((string)($_GET['platform'] ?? 'android')));
$currentVersionCode = intval($_GET['version_code'] ?? 0);
$currentVersionName = trim((string)($_GET['version_name'] ?? ''));

$defaults = [
    'android_latest_version_code' => '70',
    'android_latest_version_name' => '1.70.0',
    'android_force_update'        => '0',
    'android_update_title'        => 'New Update Available!',
    'android_update_message'      => 'A new version of Linkup is available on Google Play Store with improvements and new features. Please update now.',
    'android_play_store_url'      => 'https://play.google.com/store/apps/details?id=com.sadhuvandna.app',
];

// Fetch configured update settings
$settings = $defaults;
$keys = array_keys($defaults);
$placeholders = implode(',', array_fill(0, count($keys), '?'));
$types = str_repeat('s', count($keys));

$stmt = $con->prepare("SELECT `key`, `value` FROM tbl_settings WHERE `key` IN ($placeholders)");
if ($stmt) {
    $stmt->bind_param($types, ...$keys);
    $stmt->execute();
    $res = $stmt->get_result();
    $found = [];
    while ($row = $res->fetch_assoc()) {
        $k = (string)$row['key'];
        $val = (string)($row['value'] ?? '');
        $found[$k] = true;
        if ($val !== '') {
            $settings[$k] = $val;
        }
    }
    $stmt->close();

    // Seed any missing defaults additively so Admin Settings stays aligned
    $stmtIns = $con->prepare("INSERT INTO tbl_settings (`key`, `value`) VALUES (?, ?)");
    if ($stmtIns) {
        foreach ($defaults as $dk => $dv) {
            if (!isset($found[$dk])) {
                $stmtIns->bind_param("ss", $dk, $dv);
                @$stmtIns->execute();
            }
        }
        $stmtIns->close();
    }
}

$latestVersionCode = intval($settings['android_latest_version_code']);
$latestVersionName = trim($settings['android_latest_version_name']);
$forceUpdate       = (intval($settings['android_force_update']) === 1);
$playStoreUrl      = trim($settings['android_play_store_url']);

// Extract package id for native Play Store deep link (market://details?id=...)
$packageId = 'com.sadhuvandna.app';
if (preg_match('/[?&]id=([a-zA-Z0-9._]+)/', $playStoreUrl, $m)) {
    $packageId = $m[1];
}
$marketUrl = "market://details?id=" . $packageId;

$updateAvailable = false;
if ($platform === 'android' && $latestVersionCode > 0 && $currentVersionCode > 0) {
    $updateAvailable = ($latestVersionCode > $currentVersionCode);
} elseif ($platform === 'android' && $latestVersionName !== '' && $currentVersionName !== '') {
    $updateAvailable = version_compare($latestVersionName, $currentVersionName, '>');
}

echo json_encode([
    'status'               => 'success',
    'platform'             => $platform,
    'update_available'     => $updateAvailable,
    'force_update'         => $updateAvailable ? $forceUpdate : false,
    'latest_version_code'  => $latestVersionCode,
    'latest_version_name'  => $latestVersionName,
    'current_version_code' => $currentVersionCode,
    'current_version_name' => $currentVersionName,
    'title'                => $settings['android_update_title'],
    'message'              => $settings['android_update_message'],
    'play_store_url'       => $playStoreUrl,
    'market_url'           => $marketUrl,
]);
