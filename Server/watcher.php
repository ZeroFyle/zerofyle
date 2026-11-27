<?php
// ============================================================================
// ZeroFyle v2.4.0 - watcher.php (Hintergrund-Wächter API - Abruf alle 60s)
// Fragt alle Chats (Private Chats, Gruppen, Durchsagen, Anrufe) auf einmal ab
// MySQL Host: 10.35.47.64
// Database:   k476178_zerofyle
// ============================================================================

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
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
    echo json_encode(["status" => "error", "message" => "Datenbankverbindung fehlgeschlagen: " . $conn->connect_error]);
    exit;
}

$conn->set_charset("utf8mb4");

// Auto-Cleanup inaktiver Chat-Präsenzen
@$conn->query("DELETE FROM `active_chats` WHERE `last_ping` < NOW() - INTERVAL 30 SECOND");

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

// User-Details aus user-Tabelle auflösen
if (!function_exists('getUserDetailsFromDb')) {
    function getUserDetailsFromDb($conn, $identifier) {
        if (empty($identifier)) return null;
        $clean = strtolower(trim($identifier));
        $mHash = (strlen($clean) === 64 && ctype_xdigit($clean)) ? $clean : hashLookup($clean);
        
        try {
            $stmt = $conn->prepare("SELECT `username`, `display_name`, `email`, `avatar` FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(`email`)) = ? OR LOWER(TRIM(`username`)) = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("ssss", $mHash, $mHash, $clean, $clean);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($row = $res->fetch_assoc()) {
                    $stmt->close();
                    return [
                        "username" => dbDecrypt($row['username']),
                        "display_name" => dbDecrypt($row['display_name']),
                        "email" => dbDecrypt($row['email']),
                        "avatar" => dbDecrypt($row['avatar'])
                    ];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {}
        return null;
    }
}

// Aliase und Hashes eines Nutzers ermitteln
if (!function_exists('resolveUserAliases')) {
    function resolveUserAliases($conn, $identifier) {
        if (empty($identifier)) return [];
        $clean = strtolower(trim($identifier));
        $mHash = (strlen($clean) === 64 && ctype_xdigit($clean)) ? $clean : hashLookup($clean);
        $aliases = [$clean, $mHash];

        try {
            $stmt = $conn->prepare("SELECT `username`, `email` FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(`email`)) = ? OR LOWER(TRIM(`username`)) = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("ssss", $mHash, $mHash, $clean, $clean);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($row = $res->fetch_assoc()) {
                    $decU = strtolower(trim(dbDecrypt($row['username'])));
                    $decM = strtolower(trim(dbDecrypt($row['email'])));
                    if (!empty($decU)) {
                        $aliases[] = $decU;
                        $aliases[] = hashLookup($decU);
                    }
                    if (!empty($decM)) {
                        $aliases[] = $decM;
                        $aliases[] = hashLookup($decM);
                    }
                }
                $stmt->close();
            }
        } catch (Throwable $e) {}

        return array_values(array_unique(array_filter($aliases)));
    }
}

// Nachrichtenvorschau für Benachrichtigungen & Startseite formatieren
if (!function_exists('formatMessagePreview')) {
    function formatMessagePreview($rawMsg) {
        if (empty($rawMsg)) return "Neue Nachricht";
        $preview = strip_tags($rawMsg);
        if (strpos($preview, 'SHOPPING_LIST:') === 0) {
            $jsonStr = substr($preview, strlen('SHOPPING_LIST:'));
            $obj = json_decode($jsonStr, true);
            $title = !empty($obj['title']) ? $obj['title'] : 'Einkaufszettel';
            $cnt = isset($obj['items']) && is_array($obj['items']) ? count($obj['items']) : 0;
            return "🛒 Einkaufszettel: " . $title . ($cnt > 0 ? " ($cnt Artikel)" : "");
        }
        if (strpos($preview, 'SHOPPING_UPDATE:') === 0) {
            $jsonStr = substr($preview, strlen('SHOPPING_UPDATE:'));
            $obj = json_decode($jsonStr, true);
            $title = !empty($obj['title']) ? $obj['title'] : 'Einkaufszettel';
            $allDone = !empty($obj['all_done']) ? true : false;
            if ($allDone) {
                return "🛒 Einkaufszettel erledigt: " . $title . " (Alles erledigt)";
            }
            return "🛒 Einkaufszettel: " . $title;
        }
        if (strpos($preview, 'SHOPPING_DELETE:') === 0) {
            return "🗑️ Einkaufszettel wurde gelöscht";
        }
        if (strpos($preview, 'POLL:') === 0) {
            return "📊 Neue Abstimmung";
        }
        if (strpos($preview, 'APPOINTMENT:') === 0) {
            return "📅 Termineinladung";
        }
        if (strpos($preview, 'CALL:') === 0) {
            return "📞 Audioanruf";
        }
        if (strpos($preview, 'AUDIO:') === 0) {
            return "🎙️ Sprachnachricht";
        }
        if (strpos($preview, 'IMAGE:') === 0 || strpos($preview, 'data:image') === 0) {
            return "📷 Bild";
        }
        if (mb_strlen($preview) > 60) {
            $preview = mb_substr($preview, 0, 57) . '...';
        }
        return $preview;
    }
}

// Parameter einlesen
$user = isset($_REQUEST['user']) ? trim($_REQUEST['user']) : (isset($_REQUEST['user_email']) ? trim($_REQUEST['user_email']) : '');
if (empty($user)) {
    echo json_encode([
        "status" => "error",
        "message" => "Parameter 'user' (E-Mail oder Benutzername) erforderlich."
    ]);
    exit;
}

$userAliases = resolveUserAliases($conn, $user);
if (empty($userAliases)) {
    $clean = strtolower(trim($user));
    $userAliases = [$clean, hashLookup($clean)];
}

$userEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $userAliases)) . "'";

// ----------------------------------------------------------------------------
// 1. PRIVATE CHATS: Ungelesene 1:1 Nachrichten abfragen
// ----------------------------------------------------------------------------
$privateSenders = [];
$totalPrivateUnread = 0;

try {
    $sqlPriv = "
        SELECT id, sender_email, message, created_at, DATE_FORMAT(created_at, '%H:%i') as time_str
        FROM `messages`
        WHERE LOWER(TRIM(`receiver_email`)) IN ($userEsc)
          AND `delivered` = 0
          AND (is_ghost = 0 OR is_ghost IS NULL)
        ORDER BY id DESC
    ";
    $resPriv = $conn->query($sqlPriv);
    if ($resPriv) {
        while ($row = $resPriv->fetch_assoc()) {
            $totalPrivateUnread++;
            $sndKey = strtolower(trim($row['sender_email']));
            
            if (!isset($privateSenders[$sndKey])) {
                $sndDetails = getUserDetailsFromDb($conn, $sndKey);
                $dispName = ($sndDetails && !empty($sndDetails['display_name'])) ? $sndDetails['display_name'] : ($sndDetails ? $sndDetails['username'] : $sndKey);
                $rawMsg = dbDecrypt($row['message']);
                
                // Textvorschau säubern & begrenzen
                $preview = formatMessagePreview($rawMsg);
                
                $trueKey = ($sndDetails && !empty($sndDetails['email'])) ? $sndDetails['email'] : (($sndDetails && !empty($sndDetails['username'])) ? $sndDetails['username'] : $sndKey);
                
                $privateSenders[$sndKey] = [
                    "sender_key" => $trueKey,
                    "display_name" => $dispName,
                    "unread_count" => 0,
                    "latest_message" => $preview,
                    "latest_time" => $row['time_str'],
                    "latest_id" => (int)$row['id']
                ];
            }
            $privateSenders[$sndKey]["unread_count"]++;
        }
    }
} catch (Throwable $e) {}

// ----------------------------------------------------------------------------
// 2. GROUP CHATS: Ungelesene Gruppen-Nachrichten abfragen
// ----------------------------------------------------------------------------
$groupChats = [];
$totalGroupUnread = 0;

try {
    $sqlGroups = "
        SELECT q.id, q.group_id, q.sender_name, q.message, DATE_FORMAT(q.created_at, '%H:%i') as time_str,
               g.name as group_name
        FROM `group_messages_queue` q
        LEFT JOIN `chat_groups` g ON g.id = q.group_id
        WHERE LOWER(TRIM(q.recipient_email)) IN ($userEsc)
        ORDER BY q.id DESC
    ";
    $resGroups = $conn->query($sqlGroups);
    if ($resGroups) {
        while ($row = $resGroups->fetch_assoc()) {
            $totalGroupUnread++;
            $gId = (int)$row['group_id'];
            
            if (!isset($groupChats[$gId])) {
                $rawGName = !empty($row['group_name']) ? dbDecrypt($row['group_name']) : ("Gruppe #" . $gId);
                $gName = !empty($rawGName) ? $rawGName : ("Gruppe #" . $gId);
                $rawMsg = dbDecrypt($row['message']);
                $preview = formatMessagePreview($rawMsg);
                
                $groupChats[$gId] = [
                    "group_id" => $gId,
                    "group_name" => $gName,
                    "latest_sender" => $row['sender_name'],
                    "unread_count" => 0,
                    "latest_message" => $preview,
                    "latest_time" => $row['time_str'],
                    "latest_id" => (int)$row['id']
                ];
            }
            $groupChats[$gId]["unread_count"]++;
        }
    }
} catch (Throwable $e) {}

// ----------------------------------------------------------------------------
// 3. ADMIN ANNOUNCEMENTS: Aktive System-Durchsagen prüfen
// ----------------------------------------------------------------------------
$announcement = null;
try {
    $sqlAnn = "SELECT a.* 
               FROM `system_announcements` a
               LEFT JOIN `announcement_reads` r 
                 ON a.announcement_id = r.announcement_id 
                AND LOWER(r.user_identifier) IN ($userEsc)
               WHERE a.is_active = 1
                 AND r.id IS NULL
                 AND (a.expires_at IS NULL OR a.expires_at > NOW())
                 AND (
                     a.target_type = 'all' 
                     OR LOWER(a.target_user) IN ($userEsc)
                 )
               ORDER BY a.id DESC 
               LIMIT 1";
    $resAnn = $conn->query($sqlAnn);
    if ($resAnn && $annRow = $resAnn->fetch_assoc()) {
        $announcement = [
            "id" => (int)$annRow['id'],
            "announcement_id" => $annRow['announcement_id'],
            "title" => $annRow['title'],
            "message" => $annRow['message'],
            "type" => $annRow['type'],
            "countdown_seconds" => isset($annRow['countdown_seconds']) ? (int)$annRow['countdown_seconds'] : 5
        ];
    }
} catch (Throwable $e) {}

// ----------------------------------------------------------------------------
// 4. INCOMING CALLS: Klingelnde Audio-Anrufe prüfen (Einzel- & Gruppenanrufe)
// ----------------------------------------------------------------------------
$incomingCall = null;
try {
    $sqlCall = "
        SELECT cp.call_id, ac.caller, ac.chat_type, ac.group_name, cp.status, cp.created_at
        FROM `call_participants` cp
        INNER JOIN `active_calls` ac ON cp.call_id = ac.call_id
        WHERE LOWER(TRIM(cp.user_email)) IN ($userEsc)
          AND cp.status = 'ringing'
          AND ac.status IN ('ringing', 'active')
          AND cp.created_at >= NOW() - INTERVAL 50 SECOND
        ORDER BY cp.id DESC LIMIT 1
    ";
    $resCall = $conn->query($sqlCall);
    if ($resCall && $resCall->num_rows > 0) {
        $cRow = $resCall->fetch_assoc();
        $callerKey = strtolower(trim($cRow['caller']));
        $cDetails = getUserDetailsFromDb($conn, $callerKey);
        $callerName = ($cDetails && !empty($cDetails['display_name'])) ? $cDetails['display_name'] : ($cDetails ? $cDetails['username'] : $callerKey);
        if ($cRow['chat_type'] === 'group' && !empty($cRow['group_name'])) {
            $callerName = $cRow['group_name'] . " (" . $callerName . ")";
        }
        $incomingCall = [
            "call_id" => $cRow['call_id'],
            "caller" => $callerKey,
            "caller_name" => $callerName,
            "chat_type" => $cRow['chat_type'] ?? 'direct'
        ];
    } else {
        // Fallback active_calls
        $sqlCallOld = "
            SELECT call_id, caller, chat_type, group_name, status, created_at
            FROM `active_calls`
            WHERE LOWER(TRIM(callee)) IN ($userEsc)
              AND status = 'ringing'
              AND created_at >= NOW() - INTERVAL 50 SECOND
            ORDER BY id DESC LIMIT 1
        ";
        $resCallOld = $conn->query($sqlCallOld);
        if ($resCallOld && $resCallOld->num_rows > 0) {
            $cRow = $resCallOld->fetch_assoc();
            $callerKey = strtolower(trim($cRow['caller']));
            $cDetails = getUserDetailsFromDb($conn, $callerKey);
            $callerName = ($cDetails && !empty($cDetails['display_name'])) ? $cDetails['display_name'] : ($cDetails ? $cDetails['username'] : $callerKey);
            $incomingCall = [
                "call_id" => $cRow['call_id'],
                "caller" => $callerKey,
                "caller_name" => $callerName,
                "chat_type" => $cRow['chat_type'] ?? 'direct'
            ];
        }
    }
} catch (Throwable $e) {}

$conn->close();

$hasNew = ($totalPrivateUnread > 0 || $totalGroupUnread > 0 || $announcement !== null || $incomingCall !== null);

echo json_encode([
    "status" => "success",
    "interval_seconds" => 60,
    "has_new" => $hasNew,
    "total_unread" => ($totalPrivateUnread + $totalGroupUnread),
    "private_chats" => [
        "total_unread" => $totalPrivateUnread,
        "senders" => array_values($privateSenders)
    ],
    "group_chats" => [
        "total_unread" => $totalGroupUnread,
        "groups" => array_values($groupChats)
    ],
    "announcement" => $announcement,
    "incoming_call" => $incomingCall
], JSON_UNESCAPED_UNICODE);
?>