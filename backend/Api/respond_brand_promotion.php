<?php
include 'headers.php';
require_once 'connection.php';
require_once 'lc_reward_helper.php';

if (!$con) {
    echo json_encode(['status' => 'error', 'message' => 'Database connection failed']);
    exit;
}

ensure_lc_reward_tables($con);

$data = lc_get_json_input();
$userId      = intval($_POST['user_id'] ?? $data['user_id'] ?? 0);
$promoId     = intval($_POST['promotion_id'] ?? $data['promotion_id'] ?? 0);
$action      = strtolower(trim((string)($_POST['action'] ?? $data['action'] ?? '')));
$proofLink   = trim((string)($_POST['proof_link'] ?? $data['proof_link'] ?? ''));
$creatorNote = trim((string)($_POST['creator_note'] ?? $data['creator_note'] ?? ''));

$user = lc_verify_active_user($con, $userId);
if (!$user) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or blocked user']);
    exit;
}

if ($promoId <= 0 || !in_array($action, ['accept', 'decline', 'submit'], true)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid brand promotion action']);
    exit;
}

if ($proofLink !== '' && strlen($proofLink) > 490) {
    $proofLink = substr($proofLink, 0, 490);
}
if ($creatorNote !== '' && strlen($creatorNote) > 1000) {
    $creatorNote = substr($creatorNote, 0, 1000);
}

mysqli_begin_transaction($con);
try {
    $stmt = $con->prepare("SELECT * FROM tbl_brand_promotions WHERE id = ? AND user_id = ? AND deleted_at IS NULL FOR UPDATE");
    $stmt->bind_param("ii", $promoId, $userId);
    $stmt->execute();
    $promo = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$promo) {
        throw new Exception('Brand promotion offer not found.');
    }

    $currStatus = $promo['status'];

    if ($action === 'accept') {
        if ($currStatus !== 'pending_acceptance') {
            throw new Exception("This offer is already {$currStatus}.");
        }
        $stmtU = $con->prepare("UPDATE tbl_brand_promotions SET status = 'accepted', accepted_at = NOW() WHERE id = ?");
        $stmtU->bind_param("i", $promoId);
        $stmtU->execute();
        $stmtU->close();
        $msg = 'Brand promotion accepted! Create your promotion video/reel and submit it for verification.';
    } elseif ($action === 'decline') {
        if ($currStatus !== 'pending_acceptance') {
            throw new Exception("Only pending offers can be declined.");
        }
        $stmtU = $con->prepare("UPDATE tbl_brand_promotions SET status = 'declined', declined_at = NOW(), creator_note = ? WHERE id = ?");
        $stmtU->bind_param("si", $creatorNote, $promoId);
        $stmtU->execute();
        $stmtU->close();
        $msg = 'Brand promotion offer declined.';
    } else {
        // submit proof / mark promoted
        if (!in_array($currStatus, ['accepted', 'submitted'], true)) {
            throw new Exception("Please accept the promotion before submitting.");
        }
        if ($proofLink === '' && $creatorNote === '') {
            throw new Exception("Please enter the Reel/Video link or short note showing you completed the promotion.");
        }
        $stmtU = $con->prepare("
            UPDATE tbl_brand_promotions
            SET status = 'submitted',
                proof_link = ?,
                creator_note = ?,
                submitted_at = COALESCE(submitted_at, NOW())
            WHERE id = ?
        ");
        $stmtU->bind_param("ssi", $proofLink, $creatorNote, $promoId);
        $stmtU->execute();
        $stmtU->close();
        $msg = 'Promotion proof submitted! Admin will review and credit the amount to your wallet.';
    }

    mysqli_commit($con);

    echo json_encode([
        'status' => 'success',
        'message' => $msg,
    ]);
} catch (Throwable $e) {
    mysqli_rollback($con);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage(),
    ]);
}
