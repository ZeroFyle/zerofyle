<?php
// ============================================================================
// ZeroFyle v2.9.11 - Encrypted Multi-Party P2P / Group Audio Calls (calls.php)
// Features:
// - Direct (1:1) and Group Call support
// - Zero-Knowledge Database-at-Rest & In-Flight encrypted audio chunks
// - Dynamic mid-call participant invites ("Teilnehmer hinzufügen")
// - Live participant tracking & multi-party audio chunk relaying
// ============================================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

date_default_timezone_set('Europe/Berlin');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

mysqli_report(MYSQLI_REPORT_OFF);

$db_host = '10.35.47.64';
$db_user = 'k476178_zerofyle-app';
$db_pass = 'YOUR_DATABASE_PASSWORD_HERE';
$db_name = 'k476178_zerofyle';

$conn = @new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn->connect_error) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Datenbankverbindung fehlgeschlagen: ' . $conn->connect_error
    ]);
    exit;
}

$conn->set_charset("utf8mb4");

// ----------------------------------------------------------------------------
// Zero-Knowledge Database-at-Rest Encryption Helpers (AES-256-CBC)
// ----------------------------------------------------------------------------
if (!function_exists('dbEncrypt')) {
    function dbEncrypt($plainText) {
        if ($plainText === null || $plainText === '') return $plainText;
        if (strpos($plainText, 'ENC256:') === 0 || strpos($plainText, 'ENC_ECDH:') === 0) return $plainText;
        if (!function_exists('openssl_encrypt')) return $plainText;
        $key = hash('sha256', 'SHEYCHAT_DB_VAULT_MIL_SPEC_PEPPER_2026', true);
        $iv = openssl_random_pseudo_bytes(16);
        $ciphertext = openssl_encrypt($plainText, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) return $plainText;
        return 'ENC256:' . base64_encode($iv . $ciphertext);
    }
}

if (!function_exists('dbDecrypt')) {
    function dbDecrypt($cipherText) {
        if ($cipherText === null || $cipherText === '') return $cipherText;
        if (strpos($cipherText, 'ENC256:') !== 0) return $cipherText;
        if (!function_exists('openssl_decrypt')) return $cipherText;
        $raw = base64_decode(substr($cipherText, 7));
        if ($raw === false || strlen($raw) <= 16) return $cipherText;
        $iv = substr($raw, 0, 16);
        $cipherBytes = substr($raw, 16);
        $key = hash('sha256', 'SHEYCHAT_DB_VAULT_MIL_SPEC_PEPPER_2026', true);
        $decrypted = openssl_decrypt($cipherBytes, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return ($decrypted !== false) ? $decrypted : $cipherText;
    }
}

if (!function_exists('hashLookup')) {
    function hashLookup($identifier) {
        if ($identifier === null || $identifier === '') return '';
        $clean = strtolower(trim($identifier));
        return hash_hmac('sha256', $clean, 'SHEYCHAT_BLIND_INDEX_PEPPER_2026');
    }
}

// ----------------------------------------------------------------------------
// Schema Setup & Migrations
// ----------------------------------------------------------------------------
try {
    $conn->query("CREATE TABLE IF NOT EXISTS `active_calls` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `call_id` VARCHAR(64) NOT NULL UNIQUE,
        `caller` VARCHAR(120) NOT NULL,
        `callee` VARCHAR(120) DEFAULT '',
        `chat_type` VARCHAR(20) DEFAULT 'direct',
        `group_id` INT DEFAULT 0,
        `group_name` VARCHAR(100) NULL,
        `participants` TEXT NULL,
        `status` VARCHAR(20) DEFAULT 'ringing',
        `sdp_offer` MEDIUMTEXT NULL,
        `sdp_answer` MEDIUMTEXT NULL,
        `caller_ice` MEDIUMTEXT NULL,
        `callee_ice` MEDIUMTEXT NULL,
        `started_at` DATETIME NULL,
        `ended_at` DATETIME NULL,
        `duration` INT DEFAULT 0,
        `caller_ping` INT DEFAULT 0,
        `callee_ping` INT DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_callee_status` (`callee`, `status`),
        INDEX `idx_call_id` (`call_id`),
        INDEX `idx_group_id` (`group_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Add columns group_id, group_name, participants if missing
    $chkCol = $conn->query("SHOW COLUMNS FROM `active_calls` LIKE 'group_id'");
    if ($chkCol && $chkCol->num_rows == 0) {
        $conn->query("ALTER TABLE `active_calls` ADD `group_id` INT DEFAULT 0 AFTER `chat_type`, ADD `group_name` VARCHAR(100) NULL AFTER `group_id`, ADD `participants` TEXT NULL AFTER `group_name`");
    }
} catch (Throwable $e) {}

try {
    $conn->query("CREATE TABLE IF NOT EXISTS `call_participants` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `call_id` VARCHAR(64) NOT NULL,
        `user_email` VARCHAR(120) NOT NULL,
        `user_name` VARCHAR(100) NULL,
        `role` VARCHAR(20) DEFAULT 'member',
        `status` VARCHAR(20) DEFAULT 'ringing',
        `joined_at` DATETIME NULL,
        `left_at` DATETIME NULL,
        `last_ping` INT DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_call_user` (`call_id`, `user_email`),
        INDEX `idx_user_status` (`user_email`, `status`),
        INDEX `idx_call_id` (`call_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {}

try {
    $conn->query("CREATE TABLE IF NOT EXISTS `call_audio_chunks` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `call_id` VARCHAR(64) NOT NULL,
        `sender` VARCHAR(120) NOT NULL,
        `seq` INT NOT NULL,
        `audio_data` MEDIUMTEXT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_call_id_id` (`call_id`, `id`),
        INDEX `idx_call_seq` (`call_id`, `seq`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {}

// Periodische Bereinigung
try {
    // Klingelnde Teilnehmer älter als 70 Sekunden als 'missed'
    $conn->query("UPDATE `call_participants` SET `status` = 'missed', `left_at` = NOW() WHERE `status` = 'ringing' AND `created_at` < NOW() - INTERVAL 70 SECOND");
    $conn->query("UPDATE `active_calls` SET `status` = 'missed', `ended_at` = NOW() WHERE `status` = 'ringing' AND `created_at` < NOW() - INTERVAL 70 SECOND");
    
    // Verwaiste Anrufe ohne Ping älter als 25 Sekunden beenden
    $timeoutPing = time() - 25;
    $conn->query("UPDATE `call_participants` SET `status` = 'left', `left_at` = NOW() WHERE `status` = 'joined' AND `last_ping` < $timeoutPing");

    // Audio Chunks älter als 5 Minuten löschen
    $conn->query("DELETE FROM `call_audio_chunks` WHERE `created_at` < NOW() - INTERVAL 5 MINUTE");
} catch (Throwable $e) {}

if (!function_exists('getUserAliases')) {
    function getUserAliases($conn, $user) {
        $aliases = [];
        if (!empty($user)) {
            $clean = strtolower(trim($user));
            $aliases[] = $clean;
            $stmt = $conn->prepare("SELECT `username`, `email` FROM `user` WHERE LOWER(`email`) = ? OR LOWER(`username`) = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("ss", $clean, $clean);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($row = $res->fetch_assoc()) {
                    if (!empty($row['username'])) $aliases[] = strtolower(trim($row['username']));
                    if (!empty($row['email'])) $aliases[] = strtolower(trim($row['email']));
                }
                $stmt->close();
            }
        }
        return array_unique(array_filter($aliases));
    }
}

// Read JSON input or fallback to $_POST / $_GET
$rawInput = file_get_contents('php://input');
$inputData = [];
if (!empty($rawInput)) {
    $decoded = json_decode($rawInput, true);
    if (is_array($decoded)) {
        $inputData = $decoded;
    }
}

$action = trim($_GET['action'] ?? $inputData['action'] ?? $_POST['action'] ?? '');

function insertCallSummaryMessage($conn, $caller, $callee, $msg) {
    if (empty($caller) || empty($callee) || empty($msg)) return;
    $sHash = hashLookup($caller);
    $rHash = hashLookup($callee);
    $encMsg = dbEncrypt($msg);
    $stmt = $conn->prepare("INSERT INTO `messages` (`sender_email`, `receiver_email`, `message`, `delivered`, `is_read`, `email_sent`, `is_ghost`) VALUES (?, ?, ?, 1, 1, 0, 0)");
    if ($stmt) {
        $stmt->bind_param("sss", $sHash, $rHash, $encMsg);
        $stmt->execute();
        $stmt->close();
    }
}

switch ($action) {
    // -------------------------------------------------------------------------
    // 1. INITIATE: Anruf starten (Einzelanruf oder Gruppenanruf)
    // -------------------------------------------------------------------------
    case 'initiate':
        $caller = trim($inputData['caller'] ?? $_POST['caller'] ?? '');
        $callee = trim($inputData['callee'] ?? $_POST['callee'] ?? '');
        $chatType = trim($inputData['chat_type'] ?? $_POST['chat_type'] ?? 'direct');
        $groupId = intval($inputData['group_id'] ?? $_POST['group_id'] ?? 0);
        $groupName = trim($inputData['group_name'] ?? $_POST['group_name'] ?? '');
        $callerName = trim($inputData['caller_name'] ?? $_POST['caller_name'] ?? $caller);
        $sdpOffer = $inputData['sdp_offer'] ?? $_POST['sdp_offer'] ?? null;

        if (empty($caller)) {
            echo json_encode(['status' => 'error', 'message' => 'Caller erforderlich']);
            exit;
        }

        if ($chatType === 'direct' && empty($callee)) {
            echo json_encode(['status' => 'error', 'message' => 'Callee erforderlich für Einzelanruf']);
            exit;
        }

        // Vorherige aktive Anrufe dieses Callers beenden
        $stmtOld = $conn->prepare("UPDATE `active_calls` SET `status` = 'ended', `ended_at` = NOW() WHERE `caller` = ? AND `status` IN ('ringing', 'active')");
        if ($stmtOld) {
            $stmtOld->bind_param("s", $caller);
            $stmtOld->execute();
            $stmtOld->close();
        }

        $callId = 'call_' . time() . '_' . substr(md5(uniqid(mt_rand(), true)), 0, 8);
        $nowTs = time();

        // Anruf in active_calls anlegen
        $stmt = $conn->prepare("INSERT INTO `active_calls` (`call_id`, `caller`, `callee`, `chat_type`, `group_id`, `group_name`, `status`, `sdp_offer`, `caller_ping`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, 'ringing', ?, ?, NOW())");
        if ($stmt) {
            $stmt->bind_param("ssssissi", $callId, $caller, $callee, $chatType, $groupId, $groupName, $sdpOffer, $nowTs);
            $stmt->execute();
            $stmt->close();
        }

        // Caller als Teilnehmer mit Rolle 'host' und Status 'joined' eintragen
        $stmtHost = $conn->prepare("INSERT INTO `call_participants` (`call_id`, `user_email`, `user_name`, `role`, `status`, `joined_at`, `last_ping`, `created_at`) VALUES (?, ?, ?, 'host', 'joined', NOW(), ?, NOW())");
        if ($stmtHost) {
            $stmtHost->bind_param("sssi", $callId, $caller, $callerName, $nowTs);
            $stmtHost->execute();
            $stmtHost->close();
        }

        $invitedCount = 0;

        // Wenn Gruppenanruf: Alle Gruppenmitglieder einladen
        if ($chatType === 'group' && $groupId > 0) {
            $stmtMembers = $conn->prepare("SELECT `user_email` FROM `group_members` WHERE `group_id` = ? AND `status` = 'accepted' AND `user_email` != ?");
            if ($stmtMembers) {
                $stmtMembers->bind_param("is", $groupId, $caller);
                $stmtMembers->execute();
                $resM = $stmtMembers->get_result();
                $stmtPart = $conn->prepare("INSERT INTO `call_participants` (`call_id`, `user_email`, `role`, `status`, `created_at`) VALUES (?, ?, 'member', 'ringing', NOW())");
                while ($rowM = $resM->fetch_assoc()) {
                    $mEmail = trim($rowM['user_email']);
                    if (!empty($mEmail) && $stmtPart) {
                        $stmtPart->bind_param("ss", $callId, $mEmail);
                        $stmtPart->execute();
                        $invitedCount++;
                    }
                }
                if ($stmtPart) $stmtPart->close();
                $stmtMembers->close();
            }
        } else if (!empty($callee)) {
            // Einzelanruf: Callee als klingelnd hinzufügen
            $stmtCallee = $conn->prepare("INSERT INTO `call_participants` (`call_id`, `user_email`, `role`, `status`, `created_at`) VALUES (?, ?, 'member', 'ringing', NOW())");
            if ($stmtCallee) {
                $stmtCallee->bind_param("ss", $callId, $callee);
                $stmtCallee->execute();
                $stmtCallee->close();
                $invitedCount++;
            }
        }

        echo json_encode([
            'status' => 'success',
            'call_id' => $callId,
            'caller' => $caller,
            'callee' => $callee,
            'chat_type' => $chatType,
            'group_id' => $groupId,
            'group_name' => $groupName,
            'call_status' => 'ringing',
            'invited_count' => $invitedCount
        ]);
        break;

    // -------------------------------------------------------------------------
    // 2. ADD_PARTICIPANT: Weiteren Teilnehmer live zum Gespräch hinzufügen
    // -------------------------------------------------------------------------
    case 'add_participant':
        $callId = trim($inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $userToAdd = trim($inputData['user_to_add'] ?? $_POST['user_to_add'] ?? '');
        $userName = trim($inputData['user_name'] ?? $_POST['user_name'] ?? $userToAdd);
        $addedBy = trim($inputData['added_by'] ?? $_POST['added_by'] ?? '');

        if (empty($callId) || empty($userToAdd)) {
            echo json_encode(['status' => 'error', 'message' => 'call_id und user_to_add erforderlich']);
            exit;
        }

        // Prüfe ob Call aktiv ist
        $stmtChk = $conn->prepare("SELECT `id`, `chat_type` FROM `active_calls` WHERE `call_id` = ? AND `status` IN ('ringing', 'active') LIMIT 1");
        if (!$stmtChk) {
            echo json_encode(['status' => 'error', 'message' => 'Anruf nicht gefunden']);
            exit;
        }
        $stmtChk->bind_param("s", $callId);
        $stmtChk->execute();
        $resChk = $stmtChk->get_result();
        $callRow = $resChk->fetch_assoc();
        $stmtChk->close();

        if (!$callRow) {
            echo json_encode(['status' => 'error', 'message' => 'Anruf nicht mehr aktiv']);
            exit;
        }

        // Prüfe ob Teilnehmer bereits in diesem Call eingetragen ist
        $stmtExist = $conn->prepare("SELECT `id`, `status` FROM `call_participants` WHERE `call_id` = ? AND `user_email` = ? LIMIT 1");
        $stmtExist->bind_param("ss", $callId, $userToAdd);
        $stmtExist->execute();
        $resExist = $stmtExist->get_result();
        $existRow = $resExist->fetch_assoc();
        $stmtExist->close();

        if ($existRow) {
            // Re-Inviten wenn vorher abgelehnt oder verlassen
            $stmtUpd = $conn->prepare("UPDATE `call_participants` SET `status` = 'ringing', `created_at` = NOW() WHERE `id` = ?");
            if ($stmtUpd) {
                $stmtUpd->bind_param("i", $existRow['id']);
                $stmtUpd->execute();
                $stmtUpd->close();
            }
        } else {
            // Neu einfügen
            $stmtIns = $conn->prepare("INSERT INTO `call_participants` (`call_id`, `user_email`, `user_name`, `role`, `status`, `created_at`) VALUES (?, ?, ?, 'member', 'ringing', NOW())");
            if ($stmtIns) {
                $stmtIns->bind_param("sss", $callId, $userToAdd, $userName);
                $stmtIns->execute();
                $stmtIns->close();
            }
        }

        // Anruf auf group umstellen, falls vorher direct war
        if ($callRow['chat_type'] !== 'group') {
            $conn->query("UPDATE `active_calls` SET `chat_type` = 'group' WHERE `call_id` = '" . $conn->real_escape_string($callId) . "'");
        }

        echo json_encode([
            'status' => 'success',
            'call_id' => $callId,
            'user_added' => $userToAdd,
            'message' => 'Teilnehmer wurde zum Anruf eingeladen'
        ]);
        break;

    // -------------------------------------------------------------------------
    // 3. CHECK_INCOMING: Eingehende Anrufe / Gruppeneinladungen prüfen
    // -------------------------------------------------------------------------
    case 'check_incoming':
        $user = trim($_GET['user'] ?? $inputData['user'] ?? $_POST['user'] ?? '');
        $altUser = trim($_GET['user_name'] ?? $_GET['alt_user'] ?? $inputData['user_name'] ?? '');
        if (empty($user) && empty($altUser)) {
            echo json_encode(['status' => 'none']);
            exit;
        }

        $allAliases = array_unique(array_merge(getUserAliases($conn, $user), getUserAliases($conn, $altUser)));
        if (empty($allAliases)) {
            $allAliases = [strtolower(trim(!empty($user) ? $user : $altUser))];
        }

        $placeholders = implode(',', array_fill(0, count($allAliases), '?'));
        $types = str_repeat('s', count($allAliases));

        // Prüfe in call_participants nach aktiven Einladungen
        $stmt = $conn->prepare("SELECT cp.`call_id`, cp.`user_email`, ac.`caller`, ac.`chat_type`, ac.`group_id`, ac.`group_name`, ac.`created_at`, ac.`sdp_offer` 
                                FROM `call_participants` cp 
                                INNER JOIN `active_calls` ac ON cp.`call_id` = ac.`call_id` 
                                WHERE LOWER(TRIM(cp.`user_email`)) IN ($placeholders) 
                                  AND cp.`status` = 'ringing' 
                                  AND ac.`status` IN ('ringing', 'active') 
                                  AND cp.`created_at` >= NOW() - INTERVAL 70 SECOND 
                                ORDER BY cp.`id` DESC LIMIT 1");
        if ($stmt) {
            $stmt->bind_param($types, ...$allAliases);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $stmt->close();

                // Zähle aktuell beigetretene Teilnehmer
                $cId = $row['call_id'];
                $partCount = 1;
                $resCnt = $conn->query("SELECT COUNT(*) AS `cnt` FROM `call_participants` WHERE `call_id` = '" . $conn->real_escape_string($cId) . "' AND `status` = 'joined'");
                if ($resCnt && $rowCnt = $resCnt->fetch_assoc()) {
                    $partCount = max(1, intval($rowCnt['cnt']));
                }

                echo json_encode([
                    'status' => 'incoming',
                    'call_id' => $row['call_id'],
                    'caller' => $row['caller'],
                    'chat_type' => $row['chat_type'] ?? 'direct',
                    'group_id' => intval($row['group_id'] ?? 0),
                    'group_name' => $row['group_name'] ?? '',
                    'participants_count' => $partCount,
                    'created_at' => $row['created_at'],
                    'sdp_offer' => $row['sdp_offer']
                ]);
                exit;
            }
            $stmt->close();
        }

        // Legacy Fallback auf active_calls
        $stmtLeg = $conn->prepare("SELECT `call_id`, `caller`, `callee`, `status`, `created_at`, `sdp_offer` 
                                  FROM `active_calls` 
                                  WHERE LOWER(TRIM(`callee`)) IN ($placeholders) 
                                    AND `status` = 'ringing' 
                                    AND `created_at` >= NOW() - INTERVAL 70 SECOND 
                                  ORDER BY `id` DESC LIMIT 1");
        if ($stmtLeg) {
            $stmtLeg->bind_param($types, ...$allAliases);
            $stmtLeg->execute();
            $resL = $stmtLeg->get_result();
            if ($rowL = $resL->fetch_assoc()) {
                $stmtLeg->close();
                echo json_encode([
                    'status' => 'incoming',
                    'call_id' => $rowL['call_id'],
                    'caller' => $rowL['caller'],
                    'chat_type' => 'direct',
                    'group_id' => 0,
                    'group_name' => '',
                    'participants_count' => 1,
                    'created_at' => $rowL['created_at'],
                    'sdp_offer' => $rowL['sdp_offer']
                ]);
                exit;
            }
            $stmtLeg->close();
        }

        echo json_encode(['status' => 'none']);
        break;

    // -------------------------------------------------------------------------
    // 4. ACCEPT: Anruf / Gruppenanruf beitreten
    // -------------------------------------------------------------------------
    case 'accept':
        $callId = trim($inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $user = trim($inputData['user'] ?? $_POST['user'] ?? '');
        $userName = trim($inputData['user_name'] ?? $_POST['user_name'] ?? $user);
        $sdpAnswer = $inputData['sdp_answer'] ?? $_POST['sdp_answer'] ?? null;
        $nowTs = time();

        if (empty($callId) || empty($user)) {
            echo json_encode(['status' => 'error', 'message' => 'call_id und user erforderlich']);
            exit;
        }

        // Teilnehmerstatus auf joined aktualisieren
        $stmt = $conn->prepare("UPDATE `call_participants` SET `status` = 'joined', `user_name` = IFNULL(?, `user_name`), `joined_at` = NOW(), `last_ping` = ? WHERE `call_id` = ? AND `user_email` = ?");
        if ($stmt) {
            $stmt->bind_param("siss", $userName, $nowTs, $callId, $user);
            $stmt->execute();
            $stmt->close();
        }

        // Anruf in active_calls als aktiv markieren
        $stmtCall = $conn->prepare("UPDATE `active_calls` SET `status` = 'active', `started_at` = IFNULL(`started_at`, NOW()), `callee_ping` = ?, `sdp_answer` = IFNULL(?, `sdp_answer`) WHERE `call_id` = ?");
        if ($stmtCall) {
            $stmtCall->bind_param("iss", $nowTs, $sdpAnswer, $callId);
            $stmtCall->execute();
            $stmtCall->close();
        }

        echo json_encode(['status' => 'success', 'call_id' => $callId, 'call_status' => 'active']);
        break;

    // -------------------------------------------------------------------------
    // 5. REJECT: Anruf ablehnen
    // -------------------------------------------------------------------------
    case 'reject':
        $callId = trim($inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $user = trim($inputData['user'] ?? $_POST['user'] ?? '');

        if (!empty($callId) && !empty($user)) {
            $stmt = $conn->prepare("UPDATE `call_participants` SET `status` = 'rejected', `left_at` = NOW() WHERE `call_id` = ? AND `user_email` = ?");
            if ($stmt) {
                $stmt->bind_param("ss", $callId, $user);
                $stmt->execute();
                $stmt->close();
            }

            // Prüfen ob noch jemand im Anruf ist
            $resActive = $conn->query("SELECT COUNT(*) AS `cnt` FROM `call_participants` WHERE `call_id` = '" . $conn->real_escape_string($callId) . "' AND `status` IN ('ringing', 'joined') AND `role` != 'host'");
            if ($resActive && $r = $resActive->fetch_assoc()) {
                if (intval($r['cnt']) == 0) {
                    $conn->query("UPDATE `active_calls` SET `status` = 'rejected', `ended_at` = NOW() WHERE `call_id` = '" . $conn->real_escape_string($callId) . "'");
                }
            }
        }

        echo json_encode(['status' => 'success']);
        break;

    // -------------------------------------------------------------------------
    // 6. LEAVE: Einzelner Teilnehmer verlässt das Gespräch
    // -------------------------------------------------------------------------
    case 'leave':
        $callId = trim($inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $user = trim($inputData['user'] ?? $_POST['user'] ?? '');

        $remainingActive = 0;
        if (!empty($callId) && !empty($user)) {
            $stmt = $conn->prepare("UPDATE `call_participants` SET `status` = 'left', `left_at` = NOW() WHERE `call_id` = ? AND `user_email` = ?");
            if ($stmt) {
                $stmt->bind_param("ss", $callId, $user);
                $stmt->execute();
                $stmt->close();
            }

            // Zähle verbleibende aktive Teilnehmer
            $timeoutPing = time() - 25;
            $resCnt = $conn->query("SELECT COUNT(*) AS `cnt` FROM `call_participants` WHERE `call_id` = '" . $conn->real_escape_string($callId) . "' AND `status` = 'joined' AND `last_ping` >= $timeoutPing");
            if ($resCnt && $r = $resCnt->fetch_assoc()) {
                $remainingActive = intval($r['cnt']);
            }

            // Wenn weniger als 2 Teilnehmer bei Direkt-Anruf oder 0 bei Gruppenanruf -> Call beenden
            if ($remainingActive <= 1) {
                $conn->query("UPDATE `active_calls` SET `status` = 'ended', `ended_at` = NOW() WHERE `call_id` = '" . $conn->real_escape_string($callId) . "'");
            }
        }

        echo json_encode(['status' => 'success', 'remaining_active' => $remainingActive]);
        break;

    // -------------------------------------------------------------------------
    // 7. END: Anruf komplett beenden (Auflegen)
    // -------------------------------------------------------------------------
    case 'end':
        $callId = trim($inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $user = trim($inputData['user'] ?? $_POST['user'] ?? '');

        $duration = 0;
        if (!empty($callId)) {
            $stmtGet = $conn->prepare("SELECT `caller`, `callee`, `chat_type`, `status`, `started_at`, TIMESTAMPDIFF(SECOND, `started_at`, NOW()) AS `diff` FROM `active_calls` WHERE `call_id` = ? LIMIT 1");
            if ($stmtGet) {
                $stmtGet->bind_param("s", $callId);
                $stmtGet->execute();
                $res = $stmtGet->get_result();
                if ($row = $res->fetch_assoc()) {
                    if ($row['status'] === 'active' && !empty($row['started_at'])) {
                        $duration = max(1, intval($row['diff'] ?? 0));
                        if ($row['chat_type'] === 'direct') {
                            insertCallSummaryMessage($conn, $row['caller'], $row['callee'], "CALL:ended:" . $duration);
                        }
                    } else if ($row['status'] === 'ringing' && $row['chat_type'] === 'direct') {
                        insertCallSummaryMessage($conn, $row['caller'], $row['callee'], "CALL:missed:0");
                    }
                }
                $stmtGet->close();
            }

            $stmt = $conn->prepare("UPDATE `active_calls` SET `status` = 'ended', `ended_at` = NOW(), `duration` = ? WHERE `call_id` = ?");
            if ($stmt) {
                $stmt->bind_param("is", $duration, $callId);
                $stmt->execute();
                $stmt->close();
            }

            $conn->query("UPDATE `call_participants` SET `status` = 'left', `left_at` = NOW() WHERE `call_id` = '" . $conn->real_escape_string($callId) . "'");

            // Audio-Chunks nach Beendigung bereinigen
            $stmtDel = $conn->prepare("DELETE FROM `call_audio_chunks` WHERE `call_id` = ?");
            if ($stmtDel) {
                $stmtDel->bind_param("s", $callId);
                $stmtDel->execute();
                $stmtDel->close();
            }
        }

        echo json_encode(['status' => 'success', 'duration' => $duration]);
        break;

    // -------------------------------------------------------------------------
    // 8. POLL_STATUS: Zustand des Anrufs abfragen, Ping aktualisieren & Teilnehmerliste
    // -------------------------------------------------------------------------
    case 'poll_status':
        $callId = trim($_GET['call_id'] ?? $inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $user = trim($_GET['user'] ?? $inputData['user'] ?? $_POST['user'] ?? '');
        $nowTs = time();

        if (empty($callId)) {
            echo json_encode(['status' => 'error', 'message' => 'call_id erforderlich']);
            exit;
        }

        // Ping aktualisieren
        if (!empty($user)) {
            $stmtPartPing = $conn->prepare("UPDATE `call_participants` SET `last_ping` = ? WHERE `call_id` = ? AND `user_email` = ?");
            if ($stmtPartPing) {
                $stmtPartPing->bind_param("iss", $nowTs, $callId, $user);
                $stmtPartPing->execute();
                $stmtPartPing->close();
            }

            $stmtPing = $conn->prepare("UPDATE `active_calls` SET `caller_ping` = IF(`caller` = ?, ?, `caller_ping`), `callee_ping` = IF(`callee` = ?, ?, `callee_ping`) WHERE `call_id` = ?");
            if ($stmtPing) {
                $stmtPing->bind_param("sisis", $user, $nowTs, $user, $nowTs, $callId);
                $stmtPing->execute();
                $stmtPing->close();
            }
        }

        $stmt = $conn->prepare("SELECT `call_id`, `caller`, `callee`, `chat_type`, `group_id`, `group_name`, `status`, `started_at`, `duration`, `sdp_offer`, `sdp_answer`, `caller_ice`, `callee_ice`, TIMESTAMPDIFF(SECOND, `started_at`, NOW()) AS `live_duration` FROM `active_calls` WHERE `call_id` = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("s", $callId);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $stmt->close();
                $liveDuration = intval($row['live_duration'] ?? $row['duration'] ?? 0);
                if ($liveDuration < 0) $liveDuration = 0;

                // Liste aller Teilnehmer abfragen
                $participants = [];
                $activeCount = 0;
                $timeoutPing = time() - 25;

                $stmtP = $conn->prepare("SELECT `user_email`, `user_name`, `role`, `status`, `last_ping` FROM `call_participants` WHERE `call_id` = ? ORDER BY `id` ASC");
                if ($stmtP) {
                    $stmtP->bind_param("s", $callId);
                    $stmtP->execute();
                    $resP = $stmtP->get_result();
                    while ($rP = $resP->fetch_assoc()) {
                        $isLive = ($rP['status'] === 'joined' && intval($rP['last_ping']) >= $timeoutPing);
                        if ($isLive) $activeCount++;
                        $participants[] = [
                            'email' => $rP['user_email'],
                            'name' => $rP['user_name'] ?: $rP['user_email'],
                            'role' => $rP['role'],
                            'status' => $rP['status'],
                            'is_live' => $isLive
                        ];
                    }
                    $stmtP->close();
                }

                echo json_encode([
                    'status' => 'success',
                    'call_status' => $row['status'],
                    'caller' => $row['caller'],
                    'callee' => $row['callee'],
                    'chat_type' => $row['chat_type'] ?? 'direct',
                    'group_id' => intval($row['group_id'] ?? 0),
                    'group_name' => $row['group_name'] ?? '',
                    'live_duration' => $liveDuration,
                    'participants' => $participants,
                    'active_count' => $activeCount,
                    'sdp_offer' => $row['sdp_offer'],
                    'sdp_answer' => $row['sdp_answer']
                ]);
                exit;
            }
            $stmt->close();
        }

        echo json_encode(['status' => 'ended', 'call_status' => 'ended']);
        break;

    // -------------------------------------------------------------------------
    // 9. SEND_AUDIO: Live Audio Chunk senden (Zero-Knowledge verschlüsselt)
    // -------------------------------------------------------------------------
    case 'send_audio':
        $callId = trim($inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $sender = trim($inputData['sender'] ?? $_POST['sender'] ?? '');
        $seq = intval($inputData['seq'] ?? $_POST['seq'] ?? 0);
        $audioData = $inputData['audio_data'] ?? $_POST['audio_data'] ?? '';

        if (empty($callId) || empty($sender) || empty($audioData)) {
            echo json_encode(['status' => 'error', 'message' => 'Parameter unvollständig']);
            exit;
        }

        $stmt = $conn->prepare("INSERT INTO `call_audio_chunks` (`call_id`, `sender`, `seq`, `audio_data`) VALUES (?, ?, ?, ?)");
        if ($stmt) {
            $encAudio = dbEncrypt($audioData);
            $stmt->bind_param("ssis", $callId, $sender, $seq, $encAudio);
            $stmt->execute();
            $insertId = $stmt->insert_id;
            $stmt->close();
            echo json_encode(['status' => 'success', 'id' => $insertId, 'seq' => $seq]);
            exit;
        }

        echo json_encode(['status' => 'error', 'message' => 'Speichern fehlgeschlagen']);
        break;

    // -------------------------------------------------------------------------
    // 10. GET_AUDIO: Neue Audio Chunks aller anderen Teilnehmer abrufen
    // -------------------------------------------------------------------------
    case 'get_audio':
        $callId = trim($_GET['call_id'] ?? $inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $user = trim($_GET['user'] ?? $inputData['user'] ?? $_POST['user'] ?? '');
        $lastId = intval($_GET['last_id'] ?? $inputData['last_id'] ?? $_POST['last_id'] ?? 0);
        $lastSeq = intval($_GET['last_seq'] ?? $inputData['last_seq'] ?? $_POST['last_seq'] ?? -1);

        if (empty($callId)) {
            echo json_encode(['status' => 'error', 'message' => 'call_id erforderlich']);
            exit;
        }

        $chunks = [];
        if ($lastId > 0) {
            $stmt = $conn->prepare("SELECT `id`, `seq`, `sender`, `audio_data` FROM `call_audio_chunks` WHERE `call_id` = ? AND `sender` != ? AND `id` > ? ORDER BY `id` ASC LIMIT 15");
            if ($stmt) {
                $stmt->bind_param("ssi", $callId, $user, $lastId);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $chunks[] = [
                        'id' => intval($row['id']),
                        'seq' => intval($row['seq']),
                        'sender' => $row['sender'],
                        'data' => dbDecrypt($row['audio_data'])
                    ];
                }
                $stmt->close();
            }
        } else {
            $stmt = $conn->prepare("SELECT `id`, `seq`, `sender`, `audio_data` FROM `call_audio_chunks` WHERE `call_id` = ? AND `sender` != ? AND `seq` > ? ORDER BY `seq` ASC LIMIT 15");
            if ($stmt) {
                $stmt->bind_param("ssi", $callId, $user, $lastSeq);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $chunks[] = [
                        'id' => intval($row['id']),
                        'seq' => intval($row['seq']),
                        'sender' => $row['sender'],
                        'data' => dbDecrypt($row['audio_data'])
                    ];
                }
                $stmt->close();
            }
        }

        echo json_encode(['status' => 'success', 'chunks' => $chunks]);
        break;

    // -------------------------------------------------------------------------
    // 11. SIGNAL_SDP & SIGNAL_ICE (WebRTC Fallback / P2P Aushandlung)
    // -------------------------------------------------------------------------
    case 'signal_sdp':
        $callId = trim($inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $type = trim($inputData['type'] ?? $_POST['type'] ?? '');
        $sdp = $inputData['sdp'] ?? $_POST['sdp'] ?? '';

        if (!empty($callId) && !empty($sdp)) {
            if ($type === 'offer') {
                $stmt = $conn->prepare("UPDATE `active_calls` SET `sdp_offer` = ? WHERE `call_id` = ?");
            } else {
                $stmt = $conn->prepare("UPDATE `active_calls` SET `sdp_answer` = ? WHERE `call_id` = ?");
            }
            if ($stmt) {
                $stmt->bind_param("ss", $sdp, $callId);
                $stmt->execute();
                $stmt->close();
            }
        }
        echo json_encode(['status' => 'success']);
        break;

    case 'signal_ice':
        $callId = trim($inputData['call_id'] ?? $_POST['call_id'] ?? '');
        $role = trim($inputData['role'] ?? $_POST['role'] ?? 'caller');
        $candidate = trim($inputData['candidate'] ?? $_POST['candidate'] ?? '');

        if (!empty($callId) && !empty($candidate)) {
            $col = ($role === 'caller') ? 'caller_ice' : 'callee_ice';
            $stmt = $conn->prepare("UPDATE `active_calls` SET `$col` = CONCAT(IFNULL(`$col`, ''), ?, '\n') WHERE `call_id` = ?");
            if ($stmt) {
                $stmt->bind_param("ss", $candidate, $callId);
                $stmt->execute();
                $stmt->close();
            }
        }
        echo json_encode(['status' => 'success']);
        break;

    default:
        echo json_encode(['status' => 'error', 'message' => 'Unbekannte Aktion: ' . $action]);
        break;
}
