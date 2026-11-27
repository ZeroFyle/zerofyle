<?php
// ============================================================================
// Sheychat v2 - friends.php (v1.0.8 - Mit direkter Avatar-Auslieferung aus SQL)
// ============================================================================
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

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

// Automated migration: Ensures 100% AES-256 encryption & blind index consistency
function autoMigrateDatabaseEncryption($conn) {
    if (!$conn) return;

    // 1. User table schema expansion
    @$conn->query("ALTER TABLE `user` MODIFY `username` VARCHAR(255) DEFAULT NULL");
    @$conn->query("ALTER TABLE `user` MODIFY `email` VARCHAR(255) DEFAULT NULL");
    @$conn->query("ALTER TABLE `user` MODIFY `display_name` VARCHAR(255) DEFAULT NULL");

    $chkEH = @$conn->query("SHOW COLUMNS FROM `user` LIKE 'email_hash'");
    if ($chkEH && $chkEH->num_rows === 0) {
        @$conn->query("ALTER TABLE `user` ADD `email_hash` VARCHAR(64) DEFAULT NULL");
        @$conn->query("ALTER TABLE `user` ADD INDEX `idx_email_hash` (`email_hash`)");
    }
    $chkUH = @$conn->query("SHOW COLUMNS FROM `user` LIKE 'username_hash'");
    if ($chkUH && $chkUH->num_rows === 0) {
        @$conn->query("ALTER TABLE `user` ADD `username_hash` VARCHAR(64) DEFAULT NULL");
        @$conn->query("ALTER TABLE `user` ADD INDEX `idx_username_hash` (`username_hash`)");
    }
    // Drop old UNIQUE index on username if present to allow ciphertext flexibility
    $idxCheck = @$conn->query("SHOW INDEX FROM `user` WHERE Key_name = 'username'");
    if ($idxCheck && $idxCheck->num_rows > 0) {
        @$conn->query("ALTER TABLE `user` DROP INDEX `username`");
    }

    // 2. Scan user table and migrate any unencrypted fields or missing hashes
    $res = @$conn->query("SELECT id, username, email, display_name, email_hash, username_hash, password FROM `user`");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $id = (int)$row['id'];
            $uRaw = $row['username'];
            $eRaw = $row['email'];
            $dRaw = $row['display_name'];
            $pRaw = isset($row['password']) ? $row['password'] : '';
            $eHash = $row['email_hash'];
            $uHash = $row['username_hash'];

            // Auto-hash plaintext passwords with bcrypt
            if (!empty($pRaw) && strpos($pRaw, '$2y$') !== 0 && strpos($pRaw, '$2a$') !== 0) {
                $hashedPass = password_hash($pRaw, PASSWORD_DEFAULT);
                @$conn->query("UPDATE `user` SET `password` = '" . $conn->real_escape_string($hashedPass) . "' WHERE `id` = $id");
            }

            $needsUpdate = false;
            $uPlain = dbDecrypt($uRaw);
            $ePlain = dbDecrypt($eRaw);
            $dPlain = dbDecrypt($dRaw);

            if ($uRaw !== null && strpos($uRaw, 'ENC256:') !== 0) {
                $uEnc = dbEncrypt($uPlain);
                $needsUpdate = true;
            } else {
                $uEnc = $uRaw;
            }

            if ($eRaw !== null && strpos($eRaw, 'ENC256:') !== 0) {
                $eEnc = dbEncrypt($ePlain);
                $needsUpdate = true;
            } else {
                $eEnc = $eRaw;
            }

            if ($dRaw !== null && $dRaw !== '' && strpos($dRaw, 'ENC256:') !== 0) {
                $dEnc = dbEncrypt($dPlain);
                $needsUpdate = true;
            } else {
                $dEnc = $dRaw;
            }

            $expUHash = hashLookup($uPlain);
            $expEHash = hashLookup($ePlain);
            if (empty($uHash) || $uHash !== $expUHash) {
                $uHash = $expUHash;
                $needsUpdate = true;
            }
            if (!empty($ePlain) && (empty($eHash) || $eHash !== $expEHash)) {
                $eHash = $expEHash;
                $needsUpdate = true;
            }

            if ($needsUpdate) {
                $stmtUp = $conn->prepare("UPDATE `user` SET `username` = ?, `email` = ?, `display_name` = ?, `email_hash` = ?, `username_hash` = ? WHERE `id` = ?");
                if ($stmtUp) {
                    $stmtUp->bind_param("sssssi", $uEnc, $eEnc, $dEnc, $eHash, $uHash, $id);
                    $stmtUp->execute();
                    $stmtUp->close();
                }
            }
        }
    }

    // 3. Friend requests table column expansions
    @$conn->query("ALTER TABLE `friend_requests` MODIFY `sender_email` VARCHAR(255) NOT NULL");
    @$conn->query("ALTER TABLE `friend_requests` MODIFY `sender_username` VARCHAR(255) NOT NULL");
    @$conn->query("ALTER TABLE `friend_requests` MODIFY `receiver_email` VARCHAR(255) NOT NULL");
    @$conn->query("ALTER TABLE `friend_requests` MODIFY `receiver_username` VARCHAR(255) NOT NULL");
}

// Synchronize MySQL session timezone with Germany (Europe/Berlin)
$nowTz = new DateTime("now", new DateTimeZone("Europe/Berlin"));
$tzMins = $nowTz->getOffset() / 60;
$tzSgn = ($tzMins < 0 ? -1 : 1);
$tzMins = abs($tzMins);
$tzHrs = floor($tzMins / 60);
$tzMins -= $tzHrs * 60;
$tzOffset = sprintf('%+03d:%02d', $tzHrs * $tzSgn, $tzMins);
$conn->query("SET time_zone = '$tzOffset'");

// 1. Ensure table user exists with avatar column
$conn->query("CREATE TABLE IF NOT EXISTS `user` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(255) DEFAULT NULL,
    `password` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255) DEFAULT NULL,
    `display_name` VARCHAR(255) DEFAULT NULL,
    `avatar` MEDIUMTEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

$colCheck = $conn->query("SHOW COLUMNS FROM `user` LIKE 'avatar'");
if ($colCheck && $colCheck->num_rows === 0) {
    $conn->query("ALTER TABLE `user` ADD `avatar` MEDIUMTEXT DEFAULT NULL");
}

$colCheckD = $conn->query("SHOW COLUMNS FROM `user` LIKE 'display_name'");
if ($colCheckD && $colCheckD->num_rows === 0) {
    $conn->query("ALTER TABLE `user` ADD `display_name` VARCHAR(255) DEFAULT NULL AFTER `username`");
}

$colCheckL = $conn->query("SHOW COLUMNS FROM `user` LIKE 'last_seen'");
if ($colCheckL && $colCheckL->num_rows === 0) {
    $conn->query("ALTER TABLE `user` ADD `last_seen` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `display_name`");
}

$colCheckPK = $conn->query("SHOW COLUMNS FROM `user` LIKE 'public_key'");
if ($colCheckPK && $colCheckPK->num_rows === 0) {
    $conn->query("ALTER TABLE `user` ADD `public_key` TEXT DEFAULT NULL");
}

// 2. Ensure table friend_requests exists
$conn->query("CREATE TABLE IF NOT EXISTS `friend_requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sender_email` VARCHAR(255) NOT NULL,
    `sender_username` VARCHAR(255) NOT NULL,
    `receiver_email` VARCHAR(255) NOT NULL,
    `receiver_username` VARCHAR(255) NOT NULL,
    `status` VARCHAR(20) DEFAULT 'pending',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_sender_email` (`sender_email`),
    KEY `idx_receiver_email` (`receiver_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

$conn->query("CREATE TABLE IF NOT EXISTS `email_notification_prefs` (
    `user_email` VARCHAR(120) NOT NULL,
    `friend_email` VARCHAR(120) NOT NULL,
    `email_enabled` TINYINT(1) DEFAULT 1,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_email`, `friend_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Bereinigung: Nur echte E-Mail-Adressen (mit @) in email_notification_prefs behalten
@$conn->query("DELETE FROM `email_notification_prefs` WHERE `user_email` NOT LIKE '%@%' OR `friend_email` NOT LIKE '%@%'");

$colCheckE = $conn->query("SHOW COLUMNS FROM `messages` LIKE 'email_sent'");
if ($colCheckE && $colCheckE->num_rows === 0) {
    $conn->query("ALTER TABLE `messages` ADD `email_sent` TINYINT(1) DEFAULT 0");
}

// Execute auto-migration to ensure 100% encryption and valid hashes for all users
autoMigrateDatabaseEncryption($conn);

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

function processPendingEmailNotifications($conn) {
    $sql = "
        SELECT m.sender_email, m.receiver_email, COUNT(*) as cnt
        FROM `messages` m
        WHERE m.delivered = 0 
          AND m.is_read = 0 
          AND m.email_sent = 0 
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

        $enabled = 1;
        $stmtPref = $conn->prepare("SELECT email_enabled FROM `email_notification_prefs` WHERE LOWER(TRIM(user_email)) = ? AND LOWER(TRIM(friend_email)) = ? LIMIT 1");
        if ($stmtPref) {
            $stmtPref->bind_param("ss", $cleanRec, $cleanSnd);
            $stmtPref->execute();
            $pRes = $stmtPref->get_result();
            if ($pRow = $pRes->fetch_assoc()) {
                $enabled = (int)$pRow['email_enabled'];
            }
            $stmtPref->close();
        }

        if ($enabled === 0) {
            $conn->query("UPDATE `messages` SET `email_sent` = 1 WHERE `receiver_email` = '" . $conn->real_escape_string($receiver) . "' AND `sender_email` = '" . $conn->real_escape_string($sender) . "' AND `delivered` = 0 AND `email_sent` = 0");
            continue;
        }

        $toEmail = $receiver;
        $receiverName = $receiver;
        $recHash = hashLookup($cleanRec);
        $stmtU = $conn->prepare("SELECT username, display_name, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
        if ($stmtU) {
            $stmtU->bind_param("ssss", $recHash, $recHash, $cleanRec, $cleanRec);
            $stmtU->execute();
            $uRes = $stmtU->get_result();
            if ($uRow = $uRes->fetch_assoc()) {
                $decMail = dbDecrypt($uRow['email']);
                $decUName = dbDecrypt($uRow['username']);
                if (!empty($decMail)) $toEmail = $decMail;
                $receiverName = !empty($uRow['display_name']) ? dbDecrypt($uRow['display_name']) : $decUName;
            }
            $stmtU->close();
        }

        $senderName = $sender;
        $sndHash = hashLookup($cleanSnd);
        $stmtS = $conn->prepare("SELECT username, display_name FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
        if ($stmtS) {
            $stmtS->bind_param("ssss", $sndHash, $sndHash, $cleanSnd, $cleanSnd);
            $stmtS->execute();
            $sRes = $stmtS->get_result();
            if ($sRow = $sRes->fetch_assoc()) {
                $senderName = !empty($sRow['display_name']) ? dbDecrypt($sRow['display_name']) : dbDecrypt($sRow['username']);
            }
            $stmtS->close();
        }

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
                $headers = "MIME-Version: 1.0\r\n"
                         . "From: ZeroFyle <admin@zerofyle.de>\r\n"
                         . "Reply-To: admin@zerofyle.de\r\n"
                         . "X-Mailer: PHP/" . phpversion() . "\r\n"
                         . "Content-Type: text/html; charset=UTF-8\r\n";
                @mail($toEmail, "=?UTF-8?B?" . base64_encode($subject) . "?=", $htmlMessage, $headers);
            }
        }

        $conn->query("UPDATE `messages` SET `email_sent` = 1 WHERE `receiver_email` = '" . $conn->real_escape_string($receiver) . "' AND `sender_email` = '" . $conn->real_escape_string($sender) . "' AND `delivered` = 0 AND `email_sent` = 0");
    }
}

// Helper: Format last online timestamp
function formatLastSeen($datetimeStr) {
    if (empty($datetimeStr)) {
        return "zuletzt online";
    }
    $ts = strtotime($datetimeStr);
    if (!$ts) {
        return "zuletzt online";
    }
    $diff = time() - $ts;
    if ($diff < 180) { // < 3 minutes
        return "gerade online";
    } elseif ($diff < 3600) {
        $mins = max(1, round($diff / 60));
        return "zuletzt online vor " . $mins . " Min.";
    } elseif ($diff < 86400 && date('Y-m-d', $ts) === date('Y-m-d')) {
        return "zuletzt online heute um " . date('H:i', $ts);
    } elseif (date('Y-m-d', $ts) === date('Y-m-d', strtotime('-1 day'))) {
        return "zuletzt online gestern um " . date('H:i', $ts);
    } else {
        return "zuletzt online am " . date('d.m., H:i', $ts);
    }
}

// Helper: Get user details (display_name, avatar, last_seen) from user table
function getUserDetailsFromDb($dbConn, $identifier) {
    if (empty($identifier)) return ['display_name' => '', 'avatar' => '', 'last_seen' => '', 'last_seen_text' => 'zuletzt online', 'public_key' => '', 'email' => '', 'username' => ''];
    $idClean = strtolower(trim($identifier));
    $idHash = hashLookup($idClean);
    $stmt = $dbConn->prepare("SELECT `username`, `display_name`, `email`, `last_seen`, `avatar`, `public_key` FROM `user` WHERE email_hash = ? OR username_hash = ? OR email_hash = ? OR username_hash = ? OR LOWER(email) = ? OR LOWER(username) = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("ssssss", $idHash, $idHash, $idClean, $idClean, $idClean, $idClean);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            $stmt->close();
            $uName = dbDecrypt($row['username']);
            $uMail = dbDecrypt($row['email']);
            $dName = !empty($row['display_name']) ? trim(dbDecrypt($row['display_name'])) : $uName;
            $av = !empty($row['avatar']) ? dbDecrypt($row['avatar']) : '';
            if (!empty($av) && strpos($av, 'data:image') !== 0) {
                $av = 'data:image/png;base64,' . $av;
            }
            $ls = !empty($row['last_seen']) ? $row['last_seen'] : '';
            $pk = !empty($row['public_key']) ? trim($row['public_key']) : '';
            return [
                'username' => $uName,
                'email' => $uMail,
                'display_name' => $dName,
                'avatar' => $av,
                'last_seen' => $ls,
                'last_seen_text' => formatLastSeen($ls),
                'public_key' => $pk
            ];
        }
        $stmt->close();
    }
    return ['display_name' => '', 'avatar' => '', 'last_seen' => '', 'last_seen_text' => 'zuletzt online', 'public_key' => '', 'email' => '', 'username' => ''];
}

function getUserAvatarFromDb($dbConn, $identifier) {
    $details = getUserDetailsFromDb($dbConn, $identifier);
    return $details['avatar'];
}

$action = isset($_REQUEST['action']) ? trim($_REQUEST['action']) : 'list';
$userEmail = isset($_REQUEST['user_email']) ? trim($_REQUEST['user_email']) : '';
$userName = isset($_REQUEST['user_name']) ? trim($_REQUEST['user_name']) : 'User';
$friendQuery = isset($_REQUEST['friend_email']) ? trim($_REQUEST['friend_email']) : (isset($_REQUEST['query']) ? trim($_REQUEST['query']) : '');
$requestId = isset($_REQUEST['request_id']) ? intval($_REQUEST['request_id']) : 0;
$responseStatus = isset($_REQUEST['response']) ? trim($_REQUEST['response']) : 'accepted';

// -----------------------------------------------------------------------------
// ACTION: SET / UPDATE PUBLIC KEY (E2EE)
// -----------------------------------------------------------------------------
if ($action === 'set_public_key') {
    $myEmail = isset($_REQUEST['user_email']) ? trim($_REQUEST['user_email']) : '';
    $pubKey = isset($_REQUEST['public_key']) ? trim($_REQUEST['public_key']) : '';
    if (!empty($myEmail) && !empty($pubKey)) {
        $cleanMail = strtolower(trim($myEmail));
        $mHash = hashLookup($cleanMail);
        $stmt = $conn->prepare("UPDATE `user` SET `public_key` = ? WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ?");
        if ($stmt) {
            $stmt->bind_param("sssss", $pubKey, $mHash, $mHash, $cleanMail, $cleanMail);
            $stmt->execute();
            $stmt->close();
        }
        echo json_encode(["status" => "success", "message" => "Public key updated."]);
        $conn->close();
        exit;
    }
    echo json_encode(["status" => "error", "message" => "Missing parameters."]);
    $conn->close();
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: ADD / SEND REQUEST
// -----------------------------------------------------------------------------
if ($action === 'add' || $action === 'send_request') {
    if (empty($friendQuery)) {
        echo json_encode(["status" => "error", "message" => "Bitte eine E-Mail-Adresse oder einen Benutzernamen eingeben!"]);
        $conn->close();
        exit;
    }

    if (!empty($userEmail) && strtolower($userEmail) === strtolower($friendQuery)) {
        echo json_encode(["status" => "error", "message" => "Du kannst dich nicht selbst als Freund hinzufügen."]);
        $conn->close();
        exit;
    }

    $cleanQuery = strtolower($friendQuery);
    $qHash = hashLookup($cleanQuery);

    $stmt = $conn->prepare("SELECT id, username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("ssss", $qHash, $qHash, $cleanQuery, $cleanQuery);
        $stmt->execute();
        $res = $stmt->get_result();

        if ($row = $res->fetch_assoc()) {
            $foundUser = dbDecrypt($row['username']);
            $foundMail = dbDecrypt($row['email']);
            if (empty($foundMail)) $foundMail = $foundUser;
            $stmt->close();

            $sHash = hashLookup($userEmail);
            $rHash = hashLookup($foundMail);
            $chk = $conn->prepare("SELECT id, status FROM `friend_requests` WHERE 
                ((sender_email = ? OR sender_email = ?) AND (receiver_email = ? OR receiver_email = ?)) OR 
                ((sender_email = ? OR sender_email = ?) AND (receiver_email = ? OR receiver_email = ?))");
            if ($chk) {
                $chk->bind_param("ssssssss", $userEmail, $sHash, $foundMail, $rHash, $foundMail, $rHash, $userEmail, $sHash);
                $chk->execute();
                $chkRes = $chk->get_result();
                if ($existing = $chkRes->fetch_assoc()) {
                    $chk->close();
                    if ($existing['status'] === 'accepted') {
                        echo json_encode(["status" => "error", "message" => "Ihr seid bereits befreundet!"]);
                    } else if ($existing['status'] === 'rejected') {
                        echo json_encode([
                            "status" => "error",
                            "message" => "Deine vorherige Anfrage an diesen Nutzer wurde abgelehnt. Der Nutzer muss diese erst unter Einstellungen löschen, bevor du eine neue Einladung senden kannst."
                        ]);
                    } else {
                        echo json_encode(["status" => "error", "message" => "Eine Freundschaftsanfrage ist bereits offen."]);
                    }
                    $conn->close();
                    exit;
                }
                $chk->close();
            }

            $senderName = !empty($userName) ? $userName : $userEmail;
            $sEncUser = dbEncrypt($senderName);
            $rEncUser = dbEncrypt($foundUser);
            $ins = $conn->prepare("INSERT INTO `friend_requests` (`sender_email`, `sender_username`, `receiver_email`, `receiver_username`, `status`) VALUES (?, ?, ?, ?, 'pending')");
            if ($ins) {
                $ins->bind_param("ssss", $sHash, $sEncUser, $rHash, $rEncUser);
                $ins->execute();
                $ins->close();
            }

            echo json_encode([
                "status" => "success",
                "message" => "Freundschaftsanfrage an " . $foundUser . " gesendet! (Wartet auf Bestätigung)",
                "friend" => [
                    "username" => $foundUser,
                    "email" => $foundMail,
                    "status" => "pending"
                ]
            ]);
            $conn->close();
            exit;
        }
        $stmt->close();
    }

    echo json_encode([
        "status" => "error",
        "message" => "Kein Benutzer mit '" . $friendQuery . "' in der Datenbank gefunden."
    ]);
    $conn->close();
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: RESPOND TO REQUEST
// -----------------------------------------------------------------------------
if ($action === 'respond') {
    $senderEmail = isset($_REQUEST['sender_email']) ? trim($_REQUEST['sender_email']) : '';
    $reqId = isset($_REQUEST['request_id']) ? intval($_REQUEST['request_id']) : 0;
    if (empty($userEmail) && $reqId <= 0) {
        echo json_encode(["status" => "error", "message" => "Parameter fehlen."]);
        $conn->close();
        exit;
    }

    $newStatus = ($responseStatus === 'rejected') ? 'rejected' : 'accepted';

    // Falls angenommen, Teilnehmer ermitteln, um E-Mail-Einstellung direkt auf 1 zu setzen
    $u1_mail = ''; $u1_name = ''; $u2_mail = ''; $u2_name = '';

    if ($reqId > 0) {
        $qReq = $conn->query("SELECT sender_email, sender_username, receiver_email, receiver_username FROM `friend_requests` WHERE id = $reqId LIMIT 1");
        if ($qReq && $rRow = $qReq->fetch_assoc()) {
            $u1_mail = $rRow['sender_email'];
            $u1_name = $rRow['sender_username'];
            $u2_mail = $rRow['receiver_email'];
            $u2_name = $rRow['receiver_username'];
        }
        $stmt = $conn->prepare("UPDATE `friend_requests` SET `status` = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("si", $newStatus, $reqId);
            $stmt->execute();
            $stmt->close();
        }
    } else {
        $cleanUser = strtolower(trim($userEmail));
        $cleanSender = strtolower(trim($senderEmail));
        $uAliases = [$cleanUser, hashLookup($cleanUser)];
        $sAliases = [$cleanSender, hashLookup($cleanSender)];

        // Get details from user table for user
        $stmtU = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(email) = ? OR LOWER(username) = ? LIMIT 1");
        if ($stmtU) {
            $uh = hashLookup($cleanUser);
            $stmtU->bind_param("ssss", $uh, $uh, $cleanUser, $cleanUser);
            $stmtU->execute();
            $resU = $stmtU->get_result();
            if ($rowU = $resU->fetch_assoc()) {
                $du = strtolower(trim(dbDecrypt($rowU['username'])));
                $de = strtolower(trim(dbDecrypt($rowU['email'])));
                if (!empty($du)) { $uAliases[] = $du; $uAliases[] = hashLookup($du); }
                if (!empty($de)) { $uAliases[] = $de; $uAliases[] = hashLookup($de); }
            }
            $stmtU->close();
        }

        // Get details from user table for sender
        $stmtS = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(email) = ? OR LOWER(username) = ? LIMIT 1");
        if ($stmtS) {
            $sh = hashLookup($cleanSender);
            $stmtS->bind_param("ssss", $sh, $sh, $cleanSender, $cleanSender);
            $stmtS->execute();
            $resS = $stmtS->get_result();
            if ($rowS = $resS->fetch_assoc()) {
                $du = strtolower(trim(dbDecrypt($rowS['username'])));
                $de = strtolower(trim(dbDecrypt($rowS['email'])));
                if (!empty($du)) { $sAliases[] = $du; $sAliases[] = hashLookup($du); }
                if (!empty($de)) { $sAliases[] = $de; $sAliases[] = hashLookup($de); }
            }
            $stmtS->close();
        }

        $uAliases = array_values(array_unique(array_filter($uAliases)));
        $sAliases = array_values(array_unique(array_filter($sAliases)));

        $uIn = "'" . implode("','", array_map([$conn, 'real_escape_string'], $uAliases)) . "'";
        $sIn = "'" . implode("','", array_map([$conn, 'real_escape_string'], $sAliases)) . "'";

        $whereClause = "WHERE 
            (
                (LOWER(TRIM(sender_email)) IN ($sIn) OR LOWER(TRIM(sender_username)) IN ($sIn)) AND 
                (LOWER(TRIM(receiver_email)) IN ($uIn) OR LOWER(TRIM(receiver_username)) IN ($uIn))
            ) OR (
                (LOWER(TRIM(sender_email)) IN ($uIn) OR LOWER(TRIM(sender_username)) IN ($uIn)) AND 
                (LOWER(TRIM(receiver_email)) IN ($sIn) OR LOWER(TRIM(receiver_username)) IN ($sIn))
            )";

        $qReq = $conn->query("SELECT id, sender_email, sender_username, receiver_email, receiver_username FROM `friend_requests` $whereClause LIMIT 1");
        if ($qReq && $rRow = $qReq->fetch_assoc()) {
            $targetId = (int)$rRow['id'];
            $u1_mail = $rRow['sender_email'];
            $u1_name = $rRow['sender_username'];
            $u2_mail = $rRow['receiver_email'];
            $u2_name = $rRow['receiver_username'];
            $conn->query("UPDATE `friend_requests` SET `status` = '$newStatus' WHERE id = $targetId");
        } else {
            $conn->query("UPDATE `friend_requests` SET `status` = '$newStatus' $whereClause");
        }
    }

    if ($newStatus === 'accepted') {
        if (empty($u1_mail) && empty($u1_name)) {
            $u1_mail = $senderEmail;
            $u1_name = $senderEmail;
            $u2_mail = $userEmail;
            $u2_name = $userEmail;
        }

        // Aliase von Nutzer 1 ermitteln (inklusive Entschlüsselung)
        $u1Aliases = array_values(array_unique(array_filter([
            strtolower(trim(dbDecrypt($u1_mail))),
            strtolower(trim(dbDecrypt($u1_name)))
        ])));
        $c1 = !empty($u1_mail) ? strtolower(trim(dbDecrypt($u1_mail))) : strtolower(trim(dbDecrypt($u1_name)));
        $c1h = hashLookup($c1);
        $stmtU1 = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
        if ($stmtU1) {
            $stmtU1->bind_param("ssss", $c1h, $c1h, $c1, $c1);
            $stmtU1->execute();
            $resU1 = $stmtU1->get_result();
            if ($rU1 = $resU1->fetch_assoc()) {
                $du = strtolower(trim(dbDecrypt($rU1['username'])));
                $dm = strtolower(trim(dbDecrypt($rU1['email'])));
                if (!empty($du)) $u1Aliases[] = $du;
                if (!empty($dm)) $u1Aliases[] = $dm;
            }
            $stmtU1->close();
        }
        $u1Aliases = array_values(array_unique(array_filter($u1Aliases)));

        // Aliase von Nutzer 2 ermitteln (inklusive Entschlüsselung)
        $u2Aliases = array_values(array_unique(array_filter([
            strtolower(trim(dbDecrypt($u2_mail))),
            strtolower(trim(dbDecrypt($u2_name)))
        ])));
        $c2 = !empty($u2_mail) ? strtolower(trim(dbDecrypt($u2_mail))) : strtolower(trim(dbDecrypt($u2_name)));
        $c2h = hashLookup($c2);
        $stmtU2 = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
        if ($stmtU2) {
            $stmtU2->bind_param("ssss", $c2h, $c2h, $c2, $c2);
            $stmtU2->execute();
            $resU2 = $stmtU2->get_result();
            if ($rU2 = $resU2->fetch_assoc()) {
                $du = strtolower(trim(dbDecrypt($rU2['username'])));
                $dm = strtolower(trim(dbDecrypt($rU2['email'])));
                if (!empty($du)) $u2Aliases[] = $du;
                if (!empty($dm)) $u2Aliases[] = $dm;
            }
            $stmtU2->close();
        }
        $u2Aliases = array_values(array_unique(array_filter($u2Aliases)));

        // Echte E-Mail-Adressen beider Nutzer bestimmen
        $primaryEmail1 = '';
        foreach ($u1Aliases as $a) {
            if (strpos($a, '@') !== false) {
                $primaryEmail1 = $a;
                break;
            }
        }
        $primaryEmail2 = '';
        foreach ($u2Aliases as $a) {
            if (strpos($a, '@') !== false) {
                $primaryEmail2 = $a;
                break;
            }
        }

        // Sicherstellen, dass Tabelle email_notification_prefs existiert
        $conn->query("CREATE TABLE IF NOT EXISTS `email_notification_prefs` (
            `user_email` VARCHAR(120) NOT NULL,
            `friend_email` VARCHAR(120) NOT NULL,
            `email_enabled` TINYINT(1) DEFAULT 1,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`user_email`, `friend_email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Exakt 2 Zeilen (1 Eintrag pro Richtung) zwischen den beiden echten E-Mail-Adressen
        if (!empty($primaryEmail1) && !empty($primaryEmail2) && $primaryEmail1 !== $primaryEmail2) {
            $e1 = $conn->real_escape_string($primaryEmail1);
            $e2 = $conn->real_escape_string($primaryEmail2);
            $conn->query("INSERT INTO `email_notification_prefs` (`user_email`, `friend_email`, `email_enabled`) 
                VALUES ('$e1', '$e2', 1) ON DUPLICATE KEY UPDATE `email_enabled` = `email_enabled`");
            $conn->query("INSERT INTO `email_notification_prefs` (`user_email`, `friend_email`, `email_enabled`) 
                VALUES ('$e2', '$e1', 1) ON DUPLICATE KEY UPDATE `email_enabled` = `email_enabled`");
        }
    }

    echo json_encode([
        "status" => "success",
        "message" => ($newStatus === 'accepted') ? "Anfrage bestätigt! Ihr seid jetzt befreundet." : "Anfrage abgelehnt."
    ]);
    $conn->close();
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: DELETE REJECTED REQUEST (Dauerhaft aus der SQL-Datenbank löschen!)
// -----------------------------------------------------------------------------
if ($action === 'delete_rejected' || $action === 'delete_request') {
    $reqId = isset($_REQUEST['request_id']) ? intval($_REQUEST['request_id']) : 0;
    $senderEmail = isset($_REQUEST['sender_email']) ? trim($_REQUEST['sender_email']) : '';
    $friendEmail = isset($_REQUEST['friend_email']) ? trim($_REQUEST['friend_email']) : $senderEmail;

    $deletedCount = 0;

    // 1. Primär direkt über die eindeutige Datensatz-ID löschen
    if ($reqId > 0) {
        $stmt = $conn->prepare("DELETE FROM `friend_requests` WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("i", $reqId);
            $stmt->execute();
            $deletedCount += $stmt->affected_rows;
            $stmt->close();
        }
    }

    // 2. Fallback oder Ergänzung: Über E-Mail / Benutzername in beide Richtungen löschen
    if (!empty($friendEmail) && !empty($userEmail)) {
        $cleanU = strtolower(trim($userEmail));
        $cleanF = strtolower(trim($friendEmail));
        $uList = [$cleanU, hashLookup($cleanU)];
        $fList = [$cleanF, hashLookup($cleanF)];

        $uh = hashLookup($cleanU);
        $stmtU = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
        if ($stmtU) {
            $stmtU->bind_param("ssss", $uh, $uh, $cleanU, $cleanU);
            $stmtU->execute();
            $uRes = $stmtU->get_result();
            if ($uRow = $uRes->fetch_assoc()) {
                $du = strtolower(trim(dbDecrypt($uRow['username'])));
                $dm = strtolower(trim(dbDecrypt($uRow['email'])));
                if (!empty($du)) { $uList[] = $du; $uList[] = hashLookup($du); }
                if (!empty($dm)) { $uList[] = $dm; $uList[] = hashLookup($dm); }
            }
            $stmtU->close();
        }

        $fh = hashLookup($cleanF);
        $stmtF = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
        if ($stmtF) {
            $stmtF->bind_param("ssss", $fh, $fh, $cleanF, $cleanF);
            $stmtF->execute();
            $fRes = $stmtF->get_result();
            if ($fRow = $fRes->fetch_assoc()) {
                $du = strtolower(trim(dbDecrypt($fRow['username'])));
                $dm = strtolower(trim(dbDecrypt($fRow['email'])));
                if (!empty($du)) { $fList[] = $du; $fList[] = hashLookup($du); }
                if (!empty($dm)) { $fList[] = $dm; $fList[] = hashLookup($dm); }
            }
            $stmtF->close();
        }

        $uList = array_values(array_unique(array_filter($uList)));
        $fList = array_values(array_unique(array_filter($fList)));

        $uIn = "'" . implode("','", array_map([$conn, 'real_escape_string'], $uList)) . "'";
        $fIn = "'" . implode("','", array_map([$conn, 'real_escape_string'], $fList)) . "'";

        // Vollständig aus der MySQL-Tabelle entfernen
        $conn->query("DELETE FROM `friend_requests` WHERE 
            ((LOWER(TRIM(sender_email)) IN ($fIn) OR LOWER(TRIM(sender_username)) IN ($fIn)) AND 
             (LOWER(TRIM(receiver_email)) IN ($uIn) OR LOWER(TRIM(receiver_username)) IN ($uIn)))
            OR
            ((LOWER(TRIM(sender_email)) IN ($uIn) OR LOWER(TRIM(sender_username)) IN ($uIn)) AND 
             (LOWER(TRIM(receiver_email)) IN ($fIn) OR LOWER(TRIM(receiver_username)) IN ($fIn)))");
        $deletedCount += $conn->affected_rows;
    }

    echo json_encode([
        "status" => "success",
        "message" => "Anfrage wurde endgültig aus der Datenbank gelöscht.",
        "affected" => $deletedCount
    ]);
    $conn->close();
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: SET DISPLAY NAME (Update Display Name in SQL)
// -----------------------------------------------------------------------------
if ($action === 'set_display_name' || $action === 'update_profile') {
    $email = isset($_REQUEST['email']) ? trim($_REQUEST['email']) : (isset($_REQUEST['user_email']) ? trim($_REQUEST['user_email']) : '');
    $newDisplayName = isset($_REQUEST['display_name']) ? trim($_REQUEST['display_name']) : '';

    if (empty($email)) {
        echo json_encode(["status" => "error", "message" => "E-Mail ist erforderlich."]);
        $conn->close();
        exit;
    }

    $cleanEmail = strtolower($email);
    $mHash = hashLookup($cleanEmail);
    $encDisplayName = dbEncrypt($newDisplayName);
    $stmt = $conn->prepare("UPDATE `user` SET `display_name` = ? WHERE email_hash = ? OR username_hash = ? OR LOWER(email) = ? OR LOWER(username) = ?");
    if ($stmt) {
        $stmt->bind_param("sssss", $encDisplayName, $mHash, $mHash, $cleanEmail, $cleanEmail);
        $stmt->execute();
        $stmt->close();
    }

    // Special admin sync
    if ($cleanEmail === 'admin' || $cleanEmail === 'admin@zerofyle.de') {
        $stmtAdmin = $conn->prepare("UPDATE `user` SET `display_name` = ? WHERE username = 'admin' OR LOWER(email) = 'admin@zerofyle.de'");
        if ($stmtAdmin) {
            $stmtAdmin->bind_param("s", $encDisplayName);
            $stmtAdmin->execute();
            $stmtAdmin->close();
        }
    }

    echo json_encode([
        "status" => "success",
        "message" => "Anzeigename erfolgreich gespeichert!",
        "display_name" => $newDisplayName
    ]);
    $conn->close();
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: SET EMAIL NOTIFICATION PREFERENCE PER FRIEND
// -----------------------------------------------------------------------------
if ($action === 'set_email_notification') {
    $uMail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : '';
    $fMail = isset($_REQUEST['friend_email']) ? strtolower(trim($_REQUEST['friend_email'])) : '';
    $enabled = isset($_REQUEST['enabled']) ? intval($_REQUEST['enabled']) : 1;

    if (empty($uMail) || empty($fMail)) {
        echo json_encode(["status" => "error", "message" => "user_email und friend_email erforderlich."]);
        $conn->close();
        exit;
    }

    $conn->query("CREATE TABLE IF NOT EXISTS `email_notification_prefs` (
        `user_email` VARCHAR(120) NOT NULL,
        `friend_email` VARCHAR(120) NOT NULL,
        `email_enabled` TINYINT(1) DEFAULT 1,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`user_email`, `friend_email`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $stmt = $conn->prepare("REPLACE INTO `email_notification_prefs` (`user_email`, `friend_email`, `email_enabled`) VALUES (?, ?, ?)");
    if ($stmt) {
        $stmt->bind_param("ssi", $uMail, $fMail, $enabled);
        $stmt->execute();
        $stmt->close();
    }

    echo json_encode([
        "status" => "success",
        "message" => ($enabled === 1 ? "E-Mail-Benachrichtigung aktiviert" : "E-Mail-Benachrichtigung deaktiviert"),
        "user_email" => $uMail,
        "friend_email" => $fMail,
        "email_enabled" => $enabled
    ]);
    $conn->close();
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: REMOVE FRIEND / DELETE REQUEST
// -----------------------------------------------------------------------------
if ($action === 'remove' || $action === 'delete') {
    $targetEmail = isset($_REQUEST['friend_email']) ? trim($_REQUEST['friend_email']) : (isset($_REQUEST['email']) ? trim($_REQUEST['email']) : '');
    if (empty($userEmail) || empty($targetEmail)) {
        echo json_encode(["status" => "error", "message" => "user_email und friend_email erforderlich."]);
        $conn->close();
        exit;
    }

    // Ermittle alle Aliase (Email & Username) des anfragenden Nutzers
    $cleanU = strtolower(trim($userEmail));
    $uAliases = [$cleanU, hashLookup($cleanU)];
    $uh = hashLookup($cleanU);
    $stmtU = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
    if ($stmtU) {
        $stmtU->bind_param("ssss", $uh, $uh, $cleanU, $cleanU);
        $stmtU->execute();
        $uRes = $stmtU->get_result();
        if ($uRow = $uRes->fetch_assoc()) {
            $du = strtolower(trim(dbDecrypt($uRow['username'])));
            $dm = strtolower(trim(dbDecrypt($uRow['email'])));
            if (!empty($du)) { $uAliases[] = $du; $uAliases[] = hashLookup($du); }
            if (!empty($dm)) { $uAliases[] = $dm; $uAliases[] = hashLookup($dm); }
        }
        $stmtU->close();
    }
    $uAliases = array_values(array_unique(array_filter($uAliases)));
    $uIn = "'" . implode("','", array_map([$conn, 'real_escape_string'], $uAliases)) . "'";

    // Ermittle alle Aliase (Email & Username) des Zielkontakts
    $cleanT = strtolower(trim($targetEmail));
    $tAliases = [$cleanT, hashLookup($cleanT)];
    $th = hashLookup($cleanT);
    $stmtT = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
    if ($stmtT) {
        $stmtT->bind_param("ssss", $th, $th, $cleanT, $cleanT);
        $stmtT->execute();
        $tRes = $stmtT->get_result();
        if ($tRow = $tRes->fetch_assoc()) {
            $du = strtolower(trim(dbDecrypt($tRow['username'])));
            $dm = strtolower(trim(dbDecrypt($tRow['email'])));
            if (!empty($du)) { $tAliases[] = $du; $tAliases[] = hashLookup($du); }
            if (!empty($dm)) { $tAliases[] = $dm; $tAliases[] = hashLookup($dm); }
        }
        $stmtT->close();
    }
    $tAliases = array_values(array_unique(array_filter($tAliases)));
    $tIn = "'" . implode("','", array_map([$conn, 'real_escape_string'], $tAliases)) . "'";

    $delSql = "DELETE FROM `friend_requests` WHERE 
        ((LOWER(TRIM(sender_email)) IN ($uIn) OR LOWER(TRIM(sender_username)) IN ($uIn)) AND 
         (LOWER(TRIM(receiver_email)) IN ($tIn) OR LOWER(TRIM(receiver_username)) IN ($tIn)))
        OR
        ((LOWER(TRIM(sender_email)) IN ($tIn) OR LOWER(TRIM(sender_username)) IN ($tIn)) AND 
         (LOWER(TRIM(receiver_email)) IN ($uIn) OR LOWER(TRIM(receiver_username)) IN ($uIn)))";

    $conn->query($delSql);
    $affected = $conn->affected_rows;

    echo json_encode([
        "status" => "success",
        "message" => "Freundschaft oder Anfrage erfolgreich entfernt.",
        "affected" => $affected
    ]);
    $conn->close();
    exit;
}

// -----------------------------------------------------------------------------
// ACTION: LIST (Confirmed friends, incoming, outgoing + SQL Avatars & Display Names!)
// -----------------------------------------------------------------------------
if ($action === 'list') {
    $confirmedFriends = [];
    $incomingRequests = [];
    $outgoingPending = [];
    $rejectedRequests = [];

    if (!empty($userEmail)) {
        // Update current user's last_seen
        $cleanMe = strtolower($userEmail);
        $conn->query("UPDATE `user` SET `last_seen` = NOW() WHERE LOWER(email) = '" . $conn->real_escape_string($cleanMe) . "' OR LOWER(username) = '" . $conn->real_escape_string($cleanMe) . "'");

        // Automatisch nach 5 Minuten ungelesene Nachrichten per E-Mail melden
        processPendingEmailNotifications($conn);

        // Alle E-Mail- und Benutzernamen-Aliase des aktuellen Nutzers ermitteln
        $cleanParam = strtolower(trim($userEmail));
        $myAliases = [$cleanParam, hashLookup($cleanParam)];
        $foundUserRow = false;
        $stmtMe = $conn->prepare("SELECT username, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
        if ($stmtMe) {
            $mHash = hashLookup($cleanParam);
            $stmtMe->bind_param("ssss", $mHash, $mHash, $cleanParam, $cleanParam);
            $stmtMe->execute();
            $meRes = $stmtMe->get_result();
            if ($mRow = $meRes->fetch_assoc()) {
                $foundUserRow = true;
                $decU = strtolower(trim(dbDecrypt($mRow['username'])));
                $decM = strtolower(trim(dbDecrypt($mRow['email'])));
                if (!empty($decU)) {
                    $myAliases[] = $decU;
                    $myAliases[] = hashLookup($decU);
                }
                if (!empty($decM)) {
                    $myAliases[] = $decM;
                    $myAliases[] = hashLookup($decM);
                }
            }
            $stmtMe->close();
        }

        // Falls das Benutzerkonto nicht in der Datenbank existiert (gelöscht / Reset)
        if (!$foundUserRow) {
            echo json_encode([
                "status" => "error",
                "error_code" => "account_not_found",
                "account_deleted" => true,
                "message" => "Dein Benutzerkonto existiert nicht mehr oder wurde gelöscht."
            ]);
            $conn->close();
            exit;
        }
        $myAliases = array_values(array_unique(array_filter($myAliases)));
        $escapedMy = "'" . implode("','", array_map([$conn, 'real_escape_string'], $myAliases)) . "'";

        // Zähle wartende ungelesene Nachrichten in der messages-Tabelle für JEDEN Alias
        $unreadCounts = [];
        try {
            $conn->query("ALTER TABLE `messages` ADD `is_ghost` TINYINT(1) DEFAULT 0");
        } catch (Throwable $e) {}

        $sqlCounts = "
            SELECT LOWER(TRIM(sender_email)) as sender, COUNT(*) as cnt 
            FROM `messages` 
            WHERE LOWER(TRIM(receiver_email)) IN ($escapedMy) AND delivered = 0 AND (is_ghost = 0 OR is_ghost IS NULL)
            GROUP BY LOWER(TRIM(sender_email))
        ";
        try {
            $resCounts = $conn->query($sqlCounts);
        } catch (Throwable $e) {
            $resCounts = null;
        }
        if (!$resCounts) {
            try {
                $resCounts = $conn->query("
                    SELECT LOWER(TRIM(sender_email)) as sender, COUNT(*) as cnt 
                    FROM `messages` 
                    WHERE LOWER(TRIM(receiver_email)) IN ($escapedMy) AND delivered = 0
                    GROUP BY LOWER(TRIM(sender_email))
                ");
            } catch (Throwable $e) {
                $resCounts = null;
            }
        }
        if ($resCounts) {
            while ($cRow = $resCounts->fetch_assoc()) {
                $unreadCounts[$cRow['sender']] = (int)$cRow['cnt'];
            }
        }

        // Sicherstellen, dass Tabelle existiert und fehlende Einträge für angenommene Freunde mit Standard email_enabled = 1 initialisiert sind
        try {
            $conn->query("CREATE TABLE IF NOT EXISTS `email_notification_prefs` (
                `user_email` VARCHAR(120) NOT NULL,
                `friend_email` VARCHAR(120) NOT NULL,
                `email_enabled` TINYINT(1) DEFAULT 1,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_email`, `friend_email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

            // Nur echte E-Mail-Adressen (mit '@') initialisieren
            $conn->query("INSERT IGNORE INTO `email_notification_prefs` (`user_email`, `friend_email`, `email_enabled`)
                SELECT LOWER(TRIM(sender_email)), LOWER(TRIM(receiver_email)), 1 FROM `friend_requests` WHERE status = 'accepted' AND sender_email LIKE '%@%' AND receiver_email LIKE '%@%'");
            $conn->query("INSERT IGNORE INTO `email_notification_prefs` (`user_email`, `friend_email`, `email_enabled`)
                SELECT LOWER(TRIM(receiver_email)), LOWER(TRIM(sender_email)), 1 FROM `friend_requests` WHERE status = 'accepted' AND sender_email LIKE '%@%' AND receiver_email LIKE '%@%'");
        } catch (Throwable $e) {}

        // Lade E-Mail-Benachrichtigungseinstellungen des Nutzers
        $emailPrefs = [];
        try {
            $resPrefs = $conn->query("
                SELECT LOWER(TRIM(friend_email)) as f_email, email_enabled 
                FROM `email_notification_prefs` 
                WHERE LOWER(TRIM(user_email)) IN ($escapedMy)
            ");
            if ($resPrefs) {
                while ($pRow = $resPrefs->fetch_assoc()) {
                    $emailPrefs[$pRow['f_email']] = (int)$pRow['email_enabled'];
                }
            }
        } catch (Throwable $e) {}

        // 1. Confirmed friends
        $res = $conn->query("SELECT * FROM `friend_requests` WHERE status = 'accepted' AND (
            LOWER(TRIM(sender_email)) IN ($escapedMy) OR 
            LOWER(TRIM(sender_username)) IN ($escapedMy) OR 
            LOWER(TRIM(receiver_email)) IN ($escapedMy) OR 
            LOWER(TRIM(receiver_username)) IN ($escapedMy)
        )");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $isSender = in_array(strtolower(trim($r['sender_email'])), $myAliases) || in_array(strtolower(trim($r['sender_username'])), $myAliases);
                $friendUser = $isSender ? dbDecrypt($r['receiver_username']) : dbDecrypt($r['sender_username']);
                $friendMail = $isSender ? $r['receiver_email'] : $r['sender_email'];

                $details = getUserDetailsFromDb($conn, $friendMail);
                if (empty($details['display_name'])) {
                    $details = getUserDetailsFromDb($conn, $friendUser);
                }
                $trueUser = !empty($details['username']) ? $details['username'] : $friendUser;
                $trueMail = !empty($details['email']) ? $details['email'] : $friendMail;
                $dispName = !empty($details['display_name']) ? $details['display_name'] : $trueUser;

                $cleanFriendMail = strtolower(trim($friendMail));
                $cleanFriendUser = strtolower(trim($friendUser));
                $fAliases = [$cleanFriendMail, $cleanFriendUser];
                if (!empty($trueMail)) {
                    $fAliases[] = strtolower(trim($trueMail));
                    $fAliases[] = hashLookup($trueMail);
                }
                if (!empty($trueUser)) {
                    $fAliases[] = strtolower(trim($trueUser));
                    $fAliases[] = hashLookup($trueUser);
                }
                $fAliases = array_values(array_unique(array_filter($fAliases)));

                $cnt = 0;
                foreach ($fAliases as $fa) {
                    if (isset($unreadCounts[$fa])) {
                        $cnt += $unreadCounts[$fa];
                    }
                }

                $prefEnabled = 1; // Standard: aktiviert (1)
                foreach ($fAliases as $fa) {
                    if (isset($emailPrefs[$fa])) {
                        $prefEnabled = $emailPrefs[$fa];
                        break;
                    }
                }

                $confirmedFriends[] = [
                    "username" => $trueUser,
                    "display_name" => $dispName,
                    "email" => $trueMail,
                    "avatar" => $details['avatar'],
                    "last_seen" => $details['last_seen'],
                    "last_seen_text" => $details['last_seen_text'],
                    "public_key" => !empty($details['public_key']) ? $details['public_key'] : "",
                    "unread_count" => $cnt,
                    "email_notification" => ($prefEnabled === 1)
                ];
            }
            if ($res) {
                $res->close();
            }
        }

        // 2. Incoming pending requests
        $stmt2 = $conn->prepare("SELECT id, sender_username as username, sender_email as email, created_at FROM `friend_requests` WHERE (receiver_email = ? OR receiver_email = ?) AND status = 'pending'");
        if ($stmt2) {
            $uHash = hashLookup($userEmail);
            $stmt2->bind_param("ss", $userEmail, $uHash);
            $stmt2->execute();
            $res2 = $stmt2->get_result();
            while ($r2 = $res2->fetch_assoc()) {
                $decUser = dbDecrypt($r2['username']);
                $details = getUserDetailsFromDb($conn, $r2['email']);
                if (empty($details['display_name'])) {
                    $details = getUserDetailsFromDb($conn, $decUser);
                }
                $r2['username'] = !empty($details['username']) ? $details['username'] : $decUser;
                $r2['email'] = !empty($details['email']) ? $details['email'] : $r2['email'];
                $r2['display_name'] = !empty($details['display_name']) ? $details['display_name'] : $r2['username'];
                $r2['avatar'] = $details['avatar'];
                $incomingRequests[] = $r2;
            }
            $stmt2->close();
        }

        // 3. Outgoing pending requests
        $stmt3 = $conn->prepare("SELECT id, receiver_username as username, receiver_email as email, created_at FROM `friend_requests` WHERE (sender_email = ? OR sender_email = ?) AND status = 'pending'");
        if ($stmt3) {
            $uHash = hashLookup($userEmail);
            $stmt3->bind_param("ss", $userEmail, $uHash);
            $stmt3->execute();
            $res3 = $stmt3->get_result();
            while ($r3 = $res3->fetch_assoc()) {
                $decUser = dbDecrypt($r3['username']);
                $details = getUserDetailsFromDb($conn, $r3['email']);
                if (empty($details['display_name'])) {
                    $details = getUserDetailsFromDb($conn, $decUser);
                }
                $r3['username'] = !empty($details['username']) ? $details['username'] : $decUser;
                $r3['email'] = !empty($details['email']) ? $details['email'] : $r3['email'];
                $r3['display_name'] = !empty($details['display_name']) ? $details['display_name'] : $r3['username'];
                $r3['avatar'] = $details['avatar'];
                $outgoingPending[] = $r3;
            }
            $stmt3->close();
        }

        // 4. Rejected requests (received by current user)
        $rejectedRequests = [];
        $stmt4 = $conn->prepare("SELECT id, sender_username as username, sender_email as email, created_at FROM `friend_requests` WHERE (receiver_email = ? OR receiver_email = ? OR receiver_username = ?) AND status = 'rejected'");
        if ($stmt4) {
            $uHash = hashLookup($userEmail);
            $stmt4->bind_param("sss", $userEmail, $uHash, $userEmail);
            $stmt4->execute();
            $res4 = $stmt4->get_result();
            while ($r4 = $res4->fetch_assoc()) {
                $decUser = dbDecrypt($r4['username']);
                $details = getUserDetailsFromDb($conn, $r4['email']);
                if (empty($details['display_name'])) {
                    $details = getUserDetailsFromDb($conn, $decUser);
                }
                $r4['username'] = !empty($details['username']) ? $details['username'] : $decUser;
                $r4['email'] = !empty($details['email']) ? $details['email'] : $r4['email'];
                $r4['display_name'] = !empty($details['display_name']) ? $details['display_name'] : $r4['username'];
                $r4['avatar'] = $details['avatar'];
                $rejectedRequests[] = $r4;
            }
            $stmt4->close();
        }
        // Zähle ungelesene Gruppennachrichten für die Startseite & Badge
        $totalGroupUnread = 0;
        try {
            $resGrpUnread = $conn->query("
                SELECT COUNT(*) as unread_cnt 
                FROM `group_messages_queue` 
                WHERE LOWER(TRIM(`recipient_email`)) IN ($escapedMy) 
                  AND LOWER(TRIM(`sender_email`)) NOT IN ($escapedMy)
            ");
            if ($resGrpUnread && $guRow = $resGrpUnread->fetch_assoc()) {
                $totalGroupUnread = (int)$guRow['unread_cnt'];
            }
        } catch (Throwable $e) {}
    }

    echo json_encode([
        "status" => "success",
        "confirmed" => $confirmedFriends,
        "incoming" => $incomingRequests,
        "outgoing" => $outgoingPending,
        "rejected" => $rejectedRequests,
        "total_group_unread" => $totalGroupUnread
    ]);
    $conn->close();
    exit;
}

$conn->close();
?>
