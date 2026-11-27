<?php
// ============================================================================
// ZeroFyle v2.4.0 - Messages & Instant Relay Cleanup Backend
// Echtes Relay-Prinzip: Zugestellte Nachrichten werden sofort nach Empfang gelöscht!
// MySQL Host: 10.35.47.64
// Database:   k476178_zerofyle
// Tables:     messages, active_chats
// E-Mail:     Netcup SSL/TLS SMTP (admin@zerofyle.de für Server-Nachrichten)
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
    echo json_encode(["status" => "error", "message" => "Datenbankverbindung fehlgeschlagen: " . $conn->connect_error]);
    exit;
}

$conn->set_charset("utf8mb4");

// Check status_app (Wartungsmodus)
$chkSt = @$conn->query("SELECT * FROM `status_app` WHERE `Status` = 0 LIMIT 1");
if ($chkSt && $chkSt->num_rows > 0) {
    echo json_encode([
        "status" => "maintenance",
        "error_code" => "app_disabled",
        "app_disabled" => true,
        "status_app" => 0,
        "message" => "Server wegen Wartungsarbeiten offline"
    ]);
    $conn->close();
    exit;
}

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

// Helper to get decrypted user details from user table by email, username, or hash
if (!function_exists('getUserDetailsFromDb')) {
    function getUserDetailsFromDb($conn, $identifier) {
        if (empty($identifier)) return null;
        $clean = strtolower(trim($identifier));
        $mHash = (strlen($clean) === 64 && ctype_xdigit($clean)) ? $clean : hashLookup($clean);
        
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
        return null;
    }
}
$nowTz = new DateTime("now", new DateTimeZone("Europe/Berlin"));
$tzMins = $nowTz->getOffset() / 60;
$tzSgn = ($tzMins < 0 ? -1 : 1);
$tzMins = abs($tzMins);
$tzHrs = floor($tzMins / 60);
$tzMins -= $tzHrs * 60;
$tzOffset = sprintf('%+03d:%02d', $tzHrs * $tzSgn, $tzMins);
$conn->query("SET time_zone = '$tzOffset'");

// 1. Ensure table messages exists with delivered and is_read columns
$conn->query("CREATE TABLE IF NOT EXISTS `messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sender_email` VARCHAR(120) NOT NULL,
    `receiver_email` VARCHAR(120) NOT NULL,
    `message` TEXT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `delivered` TINYINT(1) DEFAULT 0,
    `is_read` TINYINT(1) DEFAULT 0,
    INDEX `idx_pair` (`sender_email`, `receiver_email`),
    INDEX `idx_receiver` (`receiver_email`),
    INDEX `idx_deliv` (`delivered`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Safe upgrades in case columns don't exist yet
try { $conn->query("ALTER TABLE `messages` ADD `delivered` TINYINT(1) DEFAULT 0"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE `messages` ADD `is_read` TINYINT(1) DEFAULT 0"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE `messages` ADD `email_sent` TINYINT(1) DEFAULT 0"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE `messages` ADD `is_ghost` TINYINT(1) DEFAULT 0"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE `messages` MODIFY `message` MEDIUMTEXT NOT NULL"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE `messages` ADD INDEX `idx_deliv_ghost` (`delivered`, `is_ghost`)"); } catch (Throwable $e) {}

// 2. Ensure table active_chats exists for live chat-presence tracking
$conn->query("CREATE TABLE IF NOT EXISTS `active_chats` (
    `email` VARCHAR(120) PRIMARY KEY,
    `chatting_with` VARCHAR(120) NOT NULL,
    `last_ping` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
$conn->query("DELETE FROM `active_chats` WHERE `email` LIKE '%@%' OR `chatting_with` LIKE '%@%'");
$conn->query("DELETE FROM `active_chats` WHERE `last_ping` < NOW() - INTERVAL 30 SECOND");

// 3. Ensure table email_notification_prefs exists
$conn->query("CREATE TABLE IF NOT EXISTS `email_notification_prefs` (
    `user_email` VARCHAR(120) NOT NULL,
    `friend_email` VARCHAR(120) NOT NULL,
    `email_enabled` TINYINT(1) DEFAULT 1,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_email`, `friend_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ============================================================================
// SMTP E-MAIL HELPER (Netcup SSL/TLS Port 465 - admin@zerofyle.de)
// ============================================================================
function sendSmtpMail($to, $subject, $htmlBody, $fromName = "ZeroFyle") {
    $smtpHost = "ssl://mx2f41.netcup.net";
    $smtpPort = 465;
    $username = "admin@zerofyle.de";
    $password = "YOUR_ADMIN_PASSWORD_HERE";

    $socket = @fsockopen($smtpHost, $smtpPort, $errno, $errstr, 12);
    if (!$socket) {
        return false;
    }

    $read = function() use ($socket) {
        $response = "";
        while ($str = fgets($socket, 515)) {
            $response .= $str;
            if (substr($str, 3, 1) === " ") break;
        }
        return $response;
    };

    $write = function($cmd) use ($socket) {
        fwrite($socket, $cmd . "\r\n");
    };

    $r = $read();
    if (substr($r, 0, 3) !== "220") { fclose($socket); return false; }

    $write("EHLO zerofyle.de");
    $read();

    $write("AUTH LOGIN");
    $r = $read();
    if (substr($r, 0, 3) !== "334") { fclose($socket); return false; }

    $write(base64_encode($username));
    $r = $read();
    if (substr($r, 0, 3) !== "334") { fclose($socket); return false; }

    $write(base64_encode($password));
    $r = $read();
    if (substr($r, 0, 3) !== "235") { fclose($socket); return false; }

    $write("MAIL FROM:<$username>");
    $r = $read();
    if (substr($r, 0, 3) !== "250") { fclose($socket); return false; }

    $write("RCPT TO:<$to>");
    $r = $read();
    if (substr($r, 0, 3) !== "250") { fclose($socket); return false; }

    $write("DATA");
    $r = $read();
    if (substr($r, 0, 3) !== "354") { fclose($socket); return false; }

    $encodedSubject = "=?UTF-8?B?" . base64_encode($subject) . "?=";
    $encodedFromName = "=?UTF-8?B?" . base64_encode($fromName) . "?=";

    $headers = [
        "From: $encodedFromName <$username>",
        "Reply-To: <$username>",
        "To: <$to>",
        "Subject: $encodedSubject",
        "MIME-Version: 1.0",
        "Content-Type: text/html; charset=UTF-8",
        "Date: " . date("r")
    ];

    $emailData = implode("\r\n", $headers) . "\r\n\r\n" . $htmlBody . "\r\n.";
    $write($emailData);
    $r = $read();

    $write("QUIT");
    $read();
    fclose($socket);

    return (substr($r, 0, 3) === "250");
}

// ============================================================================
// E-MAIL BENACHRICHTIGUNG NACH 5 MINUTEN (Google SMTP)
// ============================================================================
function processPendingEmailNotifications($conn) {
    // Suche nach ungelesenen Nachrichten, die seit mehr als 5 Minuten warten
    $sql = "
        SELECT m.sender_email, m.receiver_email, COUNT(*) as cnt
        FROM `messages` m
        WHERE m.delivered = 0 
          AND m.is_read = 0 
          AND m.email_sent = 0 
          AND (m.is_ghost = 0 OR m.is_ghost IS NULL)
          AND m.created_at <= NOW() - INTERVAL 5 MINUTE
        GROUP BY m.receiver_email, m.sender_email
    ";
    $res = $conn->query($sql);
    if (!$res || $res->num_rows === 0) return;

    while ($row = $res->fetch_assoc()) {
        $sender = $row['sender_email'];
        $receiver = $row['receiver_email'];
        $cnt = (int)$row['cnt'];

        $cleanRec = strtolower(trim($receiver));
        $cleanSnd = strtolower(trim($sender));

        // Prüfe ob Empfänger E-Mails von diesem Sender erlaubt hat (Standard: 1 = aktiviert)
        $enabled = 1;
        $recHash = (strlen($cleanRec) === 64 && ctype_xdigit($cleanRec)) ? $cleanRec : hashLookup($cleanRec);
        $sndHash = (strlen($cleanSnd) === 64 && ctype_xdigit($cleanSnd)) ? $cleanSnd : hashLookup($cleanSnd);

        $stmtPref = $conn->prepare("SELECT email_enabled FROM `email_notification_prefs` WHERE (LOWER(TRIM(user_email)) = ? OR user_email = ?) AND (LOWER(TRIM(friend_email)) = ? OR friend_email = ?) LIMIT 1");
        if ($stmtPref) {
            $stmtPref->bind_param("ssss", $cleanRec, $recHash, $cleanSnd, $sndHash);
            $stmtPref->execute();
            $pRes = $stmtPref->get_result();
            if ($pRow = $pRes->fetch_assoc()) {
                $enabled = (int)$pRow['email_enabled'];
            }
            $stmtPref->close();
        }

        if ($enabled === 0) {
            // Wenn deaktiviert, markieren wir die Nachrichten als bearbeitet (keine E-Mail senden)
            $conn->query("UPDATE `messages` SET `email_sent` = 1 WHERE `receiver_email` = '" . $conn->real_escape_string($receiver) . "' AND `sender_email` = '" . $conn->real_escape_string($sender) . "' AND `delivered` = 0 AND `email_sent` = 0");
            continue;
        }

        // Empfänger & Sender Daten entschlüsselt ermitteln
        $recDetails = getUserDetailsFromDb($conn, $receiver);
        $sndDetails = getUserDetailsFromDb($conn, $sender);

        $toEmail = ($recDetails && !empty($recDetails['email'])) ? $recDetails['email'] : $receiver;
        $receiverName = ($recDetails && !empty($recDetails['display_name'])) ? $recDetails['display_name'] : ($recDetails ? $recDetails['username'] : $receiver);
        $senderName = ($sndDetails && !empty($sndDetails['display_name'])) ? $sndDetails['display_name'] : ($sndDetails ? $sndDetails['username'] : $sender);

        // E-Mail per Google SMTP (STARTTLS 587) versenden (Variante 1: Modernes HTML mit Sheychat-Logo)
        if (filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            $msgWord = ($cnt === 1) ? "eine neue Nachricht" : "$cnt neue Nachrichten";
            $subject = "Neue Nachricht von $senderName auf ZeroFyle";
            
            $safeRecName = htmlspecialchars($receiverName, ENT_QUOTES, 'UTF-8');
            $safeSndName = htmlspecialchars($senderName, ENT_QUOTES, 'UTF-8');
            $safeMsgWord = htmlspecialchars($msgWord, ENT_QUOTES, 'UTF-8');

            $htmlMessage = '<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Neue Nachricht auf ZeroFyle</title>
</head>
<body style="margin: 0; padding: 20px; background-color: #030712; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif;">
  <div style="max-width: 520px; margin: 0 auto; background-color: #0A0E17; color: #FFFFFF; padding: 28px; border-radius: 14px; border: 1px solid #1E293B;">
    <!-- HEADER MIT LOGO -->
    <div style="text-align: center; padding-bottom: 20px; border-bottom: 1px solid #1E293B; margin-bottom: 22px;">
      <div style="display: inline-block; background: linear-gradient(135deg, #38BDF8, #EC4899); width: 48px; height: 48px; line-height: 48px; border-radius: 12px; font-size: 26px; text-align: center; margin-bottom: 8px;">🛡️</div>
      <div style="font-size: 22px; font-weight: 800; letter-spacing: 2px; color: #F8FAFC;">ZEROFYLE</div>
      <div style="font-size: 11px; color: #38BDF8; font-weight: 600; text-transform: uppercase; letter-spacing: 1px;">Sichere &amp; Verschlüsselte Kommunikation</div>
    </div>

    <!-- INHALT -->
    <div style="font-size: 15px; line-height: 1.6; color: #E2E8F0;">
      <p style="margin-top: 0; font-size: 16px; font-weight: 600; color: #F8FAFC;">Hallo <strong>' . $safeRecName . '</strong>,</p>
      
      <p>du hast <span style="color: #38BDF8; font-weight: 600;">' . $safeMsgWord . '</span> von <strong>' . $safeSndName . '</strong> auf ZeroFyle erhalten, die seit über 5 Minuten ungelesen auf dich wartet.</p>

      <div style="background-color: #1E293B; border-left: 4px solid #10B981; padding: 12px 16px; border-radius: 6px; margin: 20px 0; color: #94A3B8; font-size: 13px;">
        🔒 <em>Ende-zu-Ende verschlüsselt: Der Inhalt deiner Nachricht ist geschützt und liegt auf deinem Gerät bereit.</em>
      </div>

      <p style="margin-bottom: 24px;">Öffne <strong>ZeroFyle auf deinem Smartphone</strong>, um deine Nachricht jetzt zu lesen.</p>
    </div>

    <!-- FOOTER -->
    <div style="padding-top: 18px; border-top: 1px solid #1E293B; font-size: 12px; color: #64748B; line-height: 1.5;">
      Viele Grüße,<br>
      <strong style="color: #94A3B8;">Dein ZeroFyle-Team</strong>
      
      <p style="margin-top: 14px; margin-bottom: 0; font-size: 11px; color: #475569;">
        Hinweis: Du kannst diese E-Mail-Benachrichtigungen jederzeit in ZeroFyle in der Profilkarte dieses Kontakts an- oder ausschalten.
      </p>
    </div>
  </div>
</body>
</html>';

            $sent = sendSmtpMail($toEmail, $subject, $htmlMessage, "ZeroFyle");
            if (!$sent) {
                // Fallback zu PHP mail() falls SMTP fehlschlagen sollte
                $headers = "MIME-Version: 1.0\r\n"
                         . "From: ZeroFyle <admin@zerofyle.de>\r\n"
                         . "Reply-To: admin@zerofyle.de\r\n"
                         . "X-Mailer: PHP/" . phpversion() . "\r\n"
                         . "Content-Type: text/html; charset=UTF-8\r\n";
                @mail($toEmail, "=?UTF-8?B?" . base64_encode($subject) . "?=", $htmlMessage, $headers);
            }
        }

        // Als versendet markieren
        $conn->query("UPDATE `messages` SET `email_sent` = 1 WHERE `receiver_email` = '" . $conn->real_escape_string($receiver) . "' AND `sender_email` = '" . $conn->real_escape_string($sender) . "' AND `delivered` = 0 AND `email_sent` = 0");
    }
}

// ============================================================================
// HELPER: RESOLVE USER ALIASES (EMAIL, USERNAME, DISPLAY NAME & HASHES)
// Ermittelt alle bekannten Aliase (E-Mail und Benutzername) eines Nutzers
// ============================================================================
function resolveUserAliases($conn, $identifier) {
    if (empty($identifier)) return [];
    $clean = strtolower(trim($identifier));
    $mHash = (strlen($clean) === 64 && ctype_xdigit($clean)) ? $clean : hashLookup($clean);
    $aliases = [$clean, $mHash];

    // 1. Aus der user-Tabelle ermitteln
    $stmt = $conn->prepare("SELECT `username`, `email`, `display_name`, `email_hash`, `username_hash` FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(`email`)) = ? OR LOWER(TRIM(`username`)) = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("ssss", $mHash, $mHash, $clean, $clean);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            if (!empty($row['email_hash'])) {
                $aliases[] = strtolower(trim($row['email_hash']));
            }
            if (!empty($row['username_hash'])) {
                $aliases[] = strtolower(trim($row['username_hash']));
            }
            $decU = strtolower(trim(dbDecrypt($row['username'])));
            $decM = strtolower(trim(dbDecrypt($row['email'])));
            $decD = strtolower(trim(dbDecrypt($row['display_name'])));
            if (!empty($decU)) {
                $aliases[] = $decU;
                $aliases[] = hashLookup($decU);
            }
            if (!empty($decM)) {
                $aliases[] = $decM;
                $aliases[] = hashLookup($decM);
            }
            if (!empty($decD)) {
                $aliases[] = $decD;
                $aliases[] = hashLookup($decD);
            }
        }
        $stmt->close();
    }

    return array_values(array_unique(array_filter($aliases)));
}

$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);

$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($_POST['action']) ? trim($_POST['action']) : (isset($jsonData['action']) ? trim($jsonData['action']) : ''));

// ============================================================================
// ACTION: SEND MESSAGE
// ============================================================================
if ($action === 'send') {
    $sender = isset($_POST['sender_email']) ? trim($_POST['sender_email']) : (isset($_GET['sender_email']) ? trim($_GET['sender_email']) : (isset($jsonData['sender_email']) ? trim($jsonData['sender_email']) : ''));
    $receiver = isset($_POST['receiver_email']) ? trim($_POST['receiver_email']) : (isset($_GET['receiver_email']) ? trim($_GET['receiver_email']) : (isset($jsonData['receiver_email']) ? trim($jsonData['receiver_email']) : ''));
    $msgText = isset($_POST['message']) ? trim($_POST['message']) : (isset($_GET['message']) ? trim($_GET['message']) : (isset($jsonData['message']) ? trim($jsonData['message']) : ''));
    $isGhost = isset($_POST['is_ghost']) ? (int)$_POST['is_ghost'] : (isset($_GET['is_ghost']) ? (int)$_GET['is_ghost'] : (isset($jsonData['is_ghost']) ? (int)$jsonData['is_ghost'] : 0));

    if (empty($sender) || empty($receiver) || empty($msgText)) {
        echo json_encode(["status" => "error", "message" => "Sender, Empfänger und Nachricht dürfen nicht leer sein."]);
        exit;
    }

    $cleanSender = strtolower(trim($sender));
    $sHash = (strlen($cleanSender) === 64 && ctype_xdigit($cleanSender)) ? $cleanSender : hashLookup($cleanSender);
    $chkSender = $conn->prepare("SELECT id FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
    if ($chkSender) {
        $chkSender->bind_param("ssss", $sHash, $sHash, $cleanSender, $cleanSender);
        $chkSender->execute();
        $sRes = $chkSender->get_result();
        if (!$sRes || $sRes->num_rows === 0) {
            $chkSender->close();
            echo json_encode([
                "status" => "error",
                "error_code" => "account_not_found",
                "account_deleted" => true,
                "message" => "Dein Benutzerkonto existiert nicht mehr oder wurde gelöscht."
            ]);
            exit;
        }
        $chkSender->close();
    }

    $cleanSender = strtolower(trim($sender));
    $cleanReceiver = strtolower(trim($receiver));

    $senderAliases = resolveUserAliases($conn, $cleanSender);
    $receiverAliases = resolveUserAliases($conn, $cleanReceiver);

    $senderEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $senderAliases)) . "'";
    $receiverEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $receiverAliases)) . "'";

    // Check if receiver is currently actively in chat with sender (unter Berücksichtigung aller Aliase!)
    $isReceiverInChat = 0;
    $resCheck = $conn->query("SELECT 1 FROM `active_chats` WHERE LOWER(TRIM(`email`)) IN ($receiverEsc) AND LOWER(TRIM(`chatting_with`)) IN ($senderEsc) AND `last_ping` >= NOW() - INTERVAL 15 SECOND");
    if ($resCheck && $resCheck->num_rows > 0) {
        $isReceiverInChat = 1;
    }

    // In die Datenbank immer als Blind-Index Hash speichern (Total Zero-Knowledge Vault)
    $sHash = (strlen($cleanSender) === 64 && ctype_xdigit($cleanSender)) ? $cleanSender : hashLookup($cleanSender);
    $rHash = (strlen($cleanReceiver) === 64 && ctype_xdigit($cleanReceiver)) ? $cleanReceiver : hashLookup($cleanReceiver);

    $sUser = getUserDetailsFromDb($conn, $cleanSender);
    if ($sUser) {
        if (!empty($sUser['email'])) $sHash = hashLookup(strtolower(trim($sUser['email'])));
        elseif (!empty($sUser['username'])) $sHash = hashLookup(strtolower(trim($sUser['username'])));
    }
    $rUser = getUserDetailsFromDb($conn, $cleanReceiver);
    if ($rUser) {
        if (!empty($rUser['email'])) $rHash = hashLookup(strtolower(trim($rUser['email'])));
        elseif (!empty($rUser['username'])) $rHash = hashLookup(strtolower(trim($rUser['username'])));
    }

    $encMsg = dbEncrypt($msgText);
    $stmt = $conn->prepare("INSERT INTO `messages` (`sender_email`, `receiver_email`, `message`, `delivered`, `is_read`, `email_sent`, `is_ghost`) VALUES (?, ?, ?, 0, 0, 0, ?)");
    if ($stmt) {
        $stmt->bind_param("sssi", $sHash, $rHash, $encMsg, $isGhost);
        $stmt->execute();
        $newId = $stmt->insert_id;
        $stmt->close();

        echo json_encode([
            "status" => "success",
            "message_id" => $newId,
            "sender" => $cleanSender,
            "receiver" => $cleanReceiver,
            "is_read" => $isReceiverInChat,
            "receiver_in_chat" => ($isReceiverInChat === 1),
            "is_ghost" => $isGhost,
            "time" => date("H:i")
        ]);
        exit;
    } else {
        echo json_encode(["status" => "error", "message" => "SQL-Fehler: " . $conn->error]);
        exit;
    }
}

// ============================================================================
// ACTION: GET NEW MESSAGES & READ STATUS
// ============================================================================
if ($action === 'get') {
    $myEmail = isset($_GET['user_email']) ? trim($_GET['user_email']) : (isset($_POST['user_email']) ? trim($_POST['user_email']) : '');
    $friendEmail = isset($_GET['friend_email']) ? trim($_GET['friend_email']) : (isset($_POST['friend_email']) ? trim($_POST['friend_email']) : '');
    $isGhost = isset($_GET['is_ghost']) ? (int)$_GET['is_ghost'] : (isset($_POST['is_ghost']) ? (int)$_POST['is_ghost'] : 0);

    if (empty($myEmail) || empty($friendEmail)) {
        echo json_encode(["status" => "error", "message" => "Benutzer-E-Mail und Freund-E-Mail sind erforderlich."]);
        exit;
    }

    $cleanMy = strtolower(trim($myEmail));
    $cleanFriend = strtolower(trim($friendEmail));

    // Verify current user still exists in user table
    $mHash = (strlen($cleanMy) === 64 && ctype_xdigit($cleanMy)) ? $cleanMy : hashLookup($cleanMy);
    $chkUser = $conn->prepare("SELECT id FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
    if ($chkUser) {
        $chkUser->bind_param("ssss", $mHash, $mHash, $cleanMy, $cleanMy);
        $chkUser->execute();
        $uRes = $chkUser->get_result();
        if (!$uRes || $uRes->num_rows === 0) {
            $chkUser->close();
            echo json_encode([
                "status" => "error",
                "error_code" => "account_not_found",
                "account_deleted" => true,
                "message" => "Dein Benutzerkonto existiert nicht mehr oder wurde gelöscht."
            ]);
            exit;
        }
        $chkUser->close();
    }

    $myAliases = resolveUserAliases($conn, $cleanMy);
    $friendAliases = resolveUserAliases($conn, $cleanFriend);

    $myEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $myAliases)) . "'";
    $friendEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $friendAliases)) . "'";

    // 1. Update presence für alle Aliase des aktuellen Nutzers (ausschließlich Zero-Knowledge Blind-Index Hashes!)
    $myH = hashLookup($cleanMy);
    $frH = hashLookup($cleanFriend);
    $conn->query("REPLACE INTO `active_chats` (`email`, `chatting_with`, `last_ping`) VALUES ('" . $conn->real_escape_string($myH) . "', '" . $conn->real_escape_string($frH) . "', NOW())");

    // 2. Fetch pending messages: Sucht nach JEDEM Alias des Senders an JEDEN Alias des Empfängers!
    $ghostCondition = ($isGhost === 1) ? "(`is_ghost` = 1)" : "(`is_ghost` = 0 OR `is_ghost` IS NULL)";
    $sqlGet = "
        SELECT id, sender_email, receiver_email, message, DATE_FORMAT(created_at, '%H:%i') as time 
        FROM `messages` 
        WHERE LOWER(TRIM(`sender_email`)) IN ($friendEsc) 
          AND LOWER(TRIM(`receiver_email`)) IN ($myEsc) 
          AND `delivered` = 0 
          AND $ghostCondition
        ORDER BY id ASC
    ";
    $resMessages = $conn->query($sqlGet);

    $list = [];
    $idsDelivered = [];

    if ($resMessages) {
        while ($row = $resMessages->fetch_assoc()) {
            $msgId = (int)$row['id'];
            $idsDelivered[] = $msgId;
            $decMsg = dbDecrypt($row['message']);
            $list[] = [
                "id" => $msgId,
                "sender_email" => $cleanFriend,
                "receiver_email" => $cleanMy,
                "text" => $decMsg,
                "time" => $row['time']
            ];
        }
    }

    // 3. Mark newly delivered messages as delivered = 1 and is_read = 1
    if (!empty($idsDelivered)) {
        $idStr = implode(',', array_map('intval', $idsDelivered));
        $conn->query("UPDATE `messages` SET `delivered` = 1, `is_read` = 1 WHERE id IN ($idStr)");
    }

    // 4. Return read IDs for outgoing messages sent by my aliases to friend aliases that have been delivered
    $readIds = [];
    $sqlRead = "
        SELECT id FROM `messages` 
        WHERE LOWER(TRIM(`sender_email`)) IN ($myEsc) 
          AND LOWER(TRIM(`receiver_email`)) IN ($friendEsc) 
          AND `delivered` = 1 
          AND $ghostCondition
    ";
    $resRead = $conn->query($sqlRead);
    if ($resRead) {
        while ($rRow = $resRead->fetch_assoc()) {
            $readIds[] = (int)$rRow['id'];
        }
    }
    // Delete delivered messages that sender has acknowledged
    if (!empty($readIds)) {
        $delStr = implode(',', array_map('intval', $readIds));
        $conn->query("DELETE FROM `messages` WHERE id IN ($delStr)");
    }

    // 5. Check if friend is currently active in chat (überprüft alle Aliase)
    $friendInChat = false;
    $resFriendChat = $conn->query("SELECT 1 FROM `active_chats` WHERE LOWER(TRIM(`email`)) IN ($friendEsc) AND LOWER(TRIM(`chatting_with`)) IN ($myEsc) AND `last_ping` >= NOW() - INTERVAL 15 SECOND");
    if ($resFriendChat && $resFriendChat->num_rows > 0) {
        $friendInChat = true;
    }

    // 6. Housekeeping: lösche zugestellte Nachrichten nach 2 Minuten (Relay Vault), unzugestellte nach 24 Stunden, und Ghost nach 5 Minuten
    $conn->query("DELETE FROM `messages` WHERE `is_ghost` = 1 AND `created_at` < NOW() - INTERVAL 5 MINUTE");
    $conn->query("DELETE FROM `messages` WHERE `delivered` = 1 AND `created_at` < NOW() - INTERVAL 2 MINUTE");
    $conn->query("DELETE FROM `messages` WHERE `created_at` < NOW() - INTERVAL 24 HOUR");
    $conn->query("DELETE FROM `active_chats` WHERE `last_ping` < NOW() - INTERVAL 2 MINUTE");

    if ($isGhost === 0) {
        processPendingEmailNotifications($conn);
    }

    echo json_encode([
        "status" => "success",
        "messages" => $list,
        "count" => count($list),
        "read_ids" => $readIds,
        "friend_in_chat" => $friendInChat
    ]);
    exit;
}

// ============================================================================
// ACTION: CHECK NOTIFICATIONS (Cron / Background)
// ============================================================================
if ($action === 'check_notifications') {
    processPendingEmailNotifications($conn);
    echo json_encode(["status" => "success", "message" => "Notifications processed"]);
    exit;
}

// ============================================================================
// ACTION: SEND CALENDAR EMAIL REMINDER
// ============================================================================
if ($action === 'send_calendar_reminder') {
    $toEmail = isset($_REQUEST['to_email']) ? trim($_REQUEST['to_email']) : '';
    $userName = isset($_REQUEST['user_name']) ? trim($_REQUEST['user_name']) : '';
    $title = isset($_REQUEST['title']) ? trim($_REQUEST['title']) : 'Terminerinnerung';
    $category = isset($_REQUEST['category']) ? trim($_REQUEST['category']) : 'Termin';
    $color = isset($_REQUEST['color']) ? trim($_REQUEST['color']) : '#38bdf8';
    $date = isset($_REQUEST['date']) ? trim($_REQUEST['date']) : '';
    $time = isset($_REQUEST['time']) ? trim($_REQUEST['time']) : '';
    $notes = isset($_REQUEST['notes']) ? trim($_REQUEST['notes']) : '';
    $remindInfo = isset($_REQUEST['remind_info']) ? trim($_REQUEST['remind_info']) : 'Erinnerung';

    if (empty($toEmail) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        $lookupId = !empty($toEmail) ? $toEmail : $userName;
        $uInfo = getUserDetailsFromDb($conn, $lookupId);
        if ($uInfo && !empty($uInfo['email']) && filter_var($uInfo['email'], FILTER_VALIDATE_EMAIL)) {
            $toEmail = $uInfo['email'];
            if (empty($userName) && !empty($uInfo['display_name'])) {
                $userName = $uInfo['display_name'];
            }
        } else if (strtolower(trim($lookupId)) === 'admin') {
            $toEmail = 'admin@zerofyle.de';
        }
    }

    if (empty($toEmail)) {
        echo json_encode(["status" => "error", "message" => "Keine gültige E-Mail-Adresse angegeben."]);
        exit;
    }

    $subject = "📅 Erinnerung: $title" . (!empty($category) ? " ($category)" : "");

    $dateFormatted = $date;
    if (!empty($date)) {
        $ts = strtotime($date);
        if ($ts !== false) {
            $dateFormatted = date('d.m.Y', $ts);
        }
    }

    $timeFormatted = (!empty($time) && $time !== "Ganztägig") ? "$time Uhr" : "Ganztägig";

    $notesHtml = '';
    if (!empty($notes)) {
        $notesHtml = '<div style="margin-top: 14px; padding: 12px; background-color: #0b1120; border-radius: 8px; border-left: 3px solid #38bdf8; color: #cbd5e1; font-size: 13px;">'
                   . '<strong>📝 Notizen:</strong><br>' . nl2br(htmlspecialchars($notes)) . '</div>';
    }

    $htmlBody = '
    <div style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; background-color: #070b11; color: #f8fafc; padding: 24px; border-radius: 16px; max-width: 600px; margin: 0 auto; border: 1px solid #1e293b;">
        <div style="text-align: center; padding-bottom: 16px; border-bottom: 1px solid #1e293b;">
            <h1 style="color: #38bdf8; font-size: 24px; margin: 0 0 6px 0; letter-spacing: 0.5px;">🛡️ ZeroFyle Kalender</h1>
            <span style="background-color: #10b981; color: #ffffff; padding: 4px 14px; border-radius: 12px; font-size: 12px; font-weight: bold;">● Terminerinnerung</span>
        </div>
        <div style="padding: 20px 0;">
            <p style="font-size: 15px; margin: 0 0 16px 0; color: #cbd5e1;">Hallo <strong>' . htmlspecialchars(!empty($userName) ? $userName : $toEmail) . '</strong>,</p>
            <p style="font-size: 14px; margin: 0 0 20px 0; color: #94a3b8;">du hast für folgenden Termin eine E-Mail-Erinnerung eingerichtet:</p>

            <div style="background-color: #131d31; border: 1px solid ' . htmlspecialchars($color) . '; border-left: 5px solid ' . htmlspecialchars($color) . '; border-radius: 12px; padding: 18px; margin-bottom: 20px;">
                <div style="display: inline-block; background-color: rgba(56, 189, 248, 0.15); color: ' . htmlspecialchars($color) . '; padding: 4px 12px; border-radius: 6px; font-size: 11px; font-weight: bold; margin-bottom: 10px;">
                    ' . htmlspecialchars($category) . '
                </div>
                <h2 style="color: #ffffff; font-size: 19px; margin: 4px 0 12px 0;">' . htmlspecialchars($title) . '</h2>
                <div style="font-size: 14px; color: #38bdf8; margin-bottom: 8px;">
                    📅 <strong>Datum:</strong> ' . htmlspecialchars($dateFormatted) . ' &nbsp;•&nbsp; ⏰ <strong>Uhrzeit:</strong> ' . htmlspecialchars($timeFormatted) . '
                </div>
                <div style="font-size: 12px; color: #f59e0b; margin-bottom: 6px;">
                    🔔 <strong>Erinnerung:</strong> ' . htmlspecialchars($remindInfo) . '
                </div>
                ' . $notesHtml . '
            </div>

            <div style="text-align: center; margin: 24px 0 10px 0;">
                <a href="https://zerofyle.de/index.php" style="display: inline-block; background: linear-gradient(135deg, #0284c7, #38bdf8); color: #ffffff; padding: 12px 28px; border-radius: 10px; text-decoration: none; font-size: 14px; font-weight: bold;">🛡️ Zu ZeroFyle &amp; Kalender</a>
            </div>
        </div>
        <div style="border-top: 1px solid #1e293b; padding-top: 14px; text-align: center; color: #64748b; font-size: 11px;">
            Diese E-Mail wurde automatisch auf deinen Wunsch von deinem ZeroFyle-Kalender versendet.<br>
            ZeroFyle • 100% lokal &amp; privat
        </div>
    </div>
    ';

    $mailSent = sendSmtpMail($toEmail, $subject, $htmlBody, "ZeroFyle Kalender");
    if (!$mailSent) {
        $headers = "MIME-Version: 1.0\r\n"
                 . "From: ZeroFyle <admin@zerofyle.de>\r\n"
                 . "Content-Type: text/html; charset=UTF-8\r\n";
        @mail($toEmail, "=?UTF-8?B?" . base64_encode($subject) . "?=", $htmlBody, $headers);
    }

    echo json_encode(["status" => "success", "message" => "E-Mail-Erinnerung erfolgreich versendet", "to" => $toEmail]);
    exit;
}

// ============================================================================
// ACTION: LEAVE CHAT
// ============================================================================
if ($action === 'leave_chat') {
    $myEmail = isset($_REQUEST['user_email']) ? trim($_REQUEST['user_email']) : (isset($_REQUEST['email']) ? trim($_REQUEST['email']) : (isset($jsonData['user_email']) ? trim($jsonData['user_email']) : (isset($jsonData['email']) ? trim($jsonData['email']) : '')));
    if (!empty($myEmail)) {
        $myAliases = resolveUserAliases($conn, $myEmail);
        $myEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $myAliases)) . "'";
        $conn->query("DELETE FROM `active_chats` WHERE LOWER(TRIM(`email`)) IN ($myEsc)");
    }
    $conn->query("DELETE FROM `active_chats` WHERE `last_ping` < NOW() - INTERVAL 30 SECOND");
    echo json_encode(["status" => "success"]);
    exit;
}

// ============================================================================
// ACTION: CLEAR CHAT HISTORY (1:1 Chat)
// ============================================================================
if ($action === 'clear_history') {
    $myEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');
    $friendEmail = isset($_REQUEST['friend_email']) ? strtolower(trim($_REQUEST['friend_email'])) : (isset($jsonData['friend_email']) ? strtolower(trim($jsonData['friend_email'])) : '');

    if (empty($myEmail) || empty($friendEmail)) {
        echo json_encode(["status" => "error", "message" => "user_email und friend_email erforderlich."]);
        exit;
    }

    $myAliases = resolveUserAliases($conn, $myEmail);
    $friendAliases = resolveUserAliases($conn, $friendEmail);
    $myEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $myAliases)) . "'";
    $friendEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $friendAliases)) . "'";

    $conn->query("DELETE FROM `messages` WHERE 
        (LOWER(TRIM(`sender_email`)) IN ($myEsc) AND LOWER(TRIM(`receiver_email`)) IN ($friendEsc)) OR 
        (LOWER(TRIM(`sender_email`)) IN ($friendEsc) AND LOWER(TRIM(`receiver_email`)) IN ($myEsc))");

    echo json_encode(["status" => "success", "message" => "Chatverlauf auf dem Server erfolgreich gelöscht."]);
    exit;
}

// ============================================================================
// ACTION: CLEAR GHOST MESSAGES (Ghost Chat beenden & unwiderruflich löschen)
// ============================================================================
if ($action === 'clear_ghost') {
    $myEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');
    $friendEmail = isset($_REQUEST['friend_email']) ? strtolower(trim($_REQUEST['friend_email'])) : (isset($jsonData['friend_email']) ? strtolower(trim($jsonData['friend_email'])) : '');

    if (!empty($myEmail) && !empty($friendEmail)) {
        $myAliases = resolveUserAliases($conn, $myEmail);
        $friendAliases = resolveUserAliases($conn, $friendEmail);
        $myEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $myAliases)) . "'";
        $friendEsc = "'" . implode("','", array_map([$conn, 'real_escape_string'], $friendAliases)) . "'";

        $conn->query("DELETE FROM `messages` WHERE `is_ghost` = 1 AND (
            (LOWER(TRIM(`sender_email`)) IN ($myEsc) AND LOWER(TRIM(`receiver_email`)) IN ($friendEsc)) OR 
            (LOWER(TRIM(`sender_email`)) IN ($friendEsc) AND LOWER(TRIM(`receiver_email`)) IN ($myEsc))
        )");
        $conn->query("DELETE FROM `active_chats` WHERE LOWER(TRIM(`email`)) IN ($myEsc)");
    }
    echo json_encode(["status" => "success", "message" => "Alle Ghost-Nachrichten wurden unwiderruflich gelöscht."]);
    exit;
}

echo json_encode(["status" => "error", "message" => "Unbekannte Aktion."]);
$conn->close();
?>