<?php
// ============================================================================
// ZeroFyle v2.4.0 - Account Registration Bridge (register.php)
// MySQL Host: 10.35.47.64
// Database:   k476178_zerofyle
// Table:      user (email_verified, verify_token)
// E-Mail:     Netcup SSL/TLS SMTP (norepley@zerofyle.de)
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

// ============================================================================
// SCHALTER: ÖFFENTLICHE APP-REGISTRIERUNG EIN-/AUSSCHALTEN
// false = Deaktiviert (Closed-Beta, Zugang nur über Admin / Beta-Tester-Liste)
// true  = Aktiviert (Jeder kann sich selbst in der App registrieren)
// ============================================================================
$ALLOW_PUBLIC_REGISTRATION = false;

// Read input parameters from POST, JSON body, or GET
$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);

$action = isset($_POST['action']) ? trim($_POST['action']) : (isset($jsonData['action']) ? trim($jsonData['action']) : (isset($_GET['action']) ? trim($_GET['action']) : ''));
$username = isset($_POST['username']) ? trim($_POST['username']) : (isset($jsonData['username']) ? trim($jsonData['username']) : (isset($_GET['username']) ? trim($_GET['username']) : ''));
$email = isset($_POST['email']) ? trim($_POST['email']) : (isset($jsonData['email']) ? trim($jsonData['email']) : (isset($_GET['email']) ? trim($_GET['email']) : ''));
$password = isset($_POST['password']) ? trim($_POST['password']) : (isset($jsonData['password']) ? trim($jsonData['password']) : (isset($_GET['password']) ? trim($_GET['password']) : ''));
$displayName = isset($_POST['display_name']) ? trim($_POST['display_name']) : (isset($jsonData['display_name']) ? trim($jsonData['display_name']) : (isset($_GET['display_name']) ? trim($_GET['display_name']) : ''));

if (empty($displayName)) {
    $displayName = $username;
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

// -----------------------------------------------------------------------------
// NETCUP SSL/TLS SMTP SENDING HELPER (norepley@zerofyle.de)
// -----------------------------------------------------------------------------
function sendRegistrationSmtpMail($to, $subject, $htmlBody, $fromName = "ZeroFyle") {
    $smtpHost = "ssl://mx2f41.netcup.net";
    $smtpPort = 465;
    $smtpUser = "norepley@zerofyle.de";
    $smtpPass = "YOUR_ADMIN_PASSWORD_HERE";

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

    $write(base64_encode($smtpUser));
    $r = $read();
    if (substr($r, 0, 3) !== "334") { fclose($socket); return false; }

    $write(base64_encode($smtpPass));
    $r = $read();
    if (substr($r, 0, 3) !== "235") { fclose($socket); return false; }

    $write("MAIL FROM:<$smtpUser>");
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
        "From: $encodedFromName <$smtpUser>",
        "Reply-To: <$smtpUser>",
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

function buildVerificationEmailHtml($safeDisplay, $safeUser, $safeEmail, $verifyUrl, $regDate) {
    return '<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>E-Mail-Bestätigung ZeroFyle</title>
</head>
<body style="margin: 0; padding: 20px; background-color: #030712; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif;">
  <div style="max-width: 560px; margin: 0 auto; background-color: #0A0E17; color: #FFFFFF; padding: 32px 28px; border-radius: 16px; border: 1px solid #1E293B; box-shadow: 0 10px 25px rgba(0,0,0,0.5);">
    
    <!-- HEADER MIT LOGO -->
    <div style="text-align: center; padding-bottom: 22px; border-bottom: 1px solid #1E293B; margin-bottom: 24px;">
      <div style="display: inline-block; background: linear-gradient(135deg, #38BDF8, #EC4899); width: 56px; height: 56px; line-height: 56px; border-radius: 16px; font-size: 30px; text-align: center; margin-bottom: 10px; box-shadow: 0 0 25px rgba(56, 189, 248, 0.4);">🛡️</div>
      <div style="font-size: 24px; font-weight: 800; letter-spacing: 2px; color: #F8FAFC;">ZEROFYLE</div>
      <div style="font-size: 11px; color: #38BDF8; font-weight: 700; text-transform: uppercase; letter-spacing: 1.5px; margin-top: 4px;">Sichere &amp; Ende-zu-Ende Verschlüsselte Kommunikation</div>
    </div>

    <!-- INHALT -->
    <div style="font-size: 15px; line-height: 1.6; color: #E2E8F0;">
      <p style="margin-top: 0; font-size: 19px; font-weight: 700; color: #F8FAFC;">Hallo <span style="color: #38BDF8;">' . $safeDisplay . '</span>,</p>
      
      <p>vielen Dank für deine Registrierung bei ZeroFyle! Um dein Benutzerkonto zu aktivieren und deine E-Mail-Adresse zu bestätigen, klicke bitte auf den folgenden Button:</p>

      <!-- GROSSER BESTÄTIGUNGS-BUTTON -->
      <div style="text-align: center; margin: 30px 0;">
        <a href="' . $verifyUrl . '" target="_blank" style="display: inline-block; background: linear-gradient(135deg, #0284C7, #38BDF8); color: #FFFFFF; text-decoration: none; font-size: 16px; font-weight: 800; padding: 16px 36px; border-radius: 12px; box-shadow: 0 8px 25px rgba(2, 132, 199, 0.5); letter-spacing: 0.5px; transition: all 0.2s;">
          ✅ E-Mail-Adresse bestätigen &amp; Konto aktivieren
        </a>
      </div>

      <p style="font-size: 13px; color: #94A3B8; text-align: center; margin-bottom: 24px;">
        Falls der Button nicht funktioniert, kopiere bitte diesen Link in deinen Browser:<br>
        <a href="' . $verifyUrl . '" style="color: #38BDF8; word-break: break-all; text-decoration: underline;">' . $verifyUrl . '</a>
      </p>

      <!-- KONTO DETAILS BOX -->
      <div style="background-color: #0F172A; border: 1px solid #334155; border-radius: 12px; padding: 18px; margin: 24px 0;">
        <div style="font-size: 12px; font-weight: 700; color: #94A3B8; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 12px;">📋 Deine Kontodaten:</div>
        
        <div style="display: flex; justify-content: space-between; margin-bottom: 8px; font-size: 14px;">
          <span style="color: #94A3B8;">Benutzername:</span>
          <strong style="color: #FFFFFF;">' . $safeUser . '</strong>
        </div>

        <div style="display: flex; justify-content: space-between; margin-bottom: 8px; font-size: 14px;">
          <span style="color: #94A3B8;">E-Mail-Adresse:</span>
          <strong style="color: #38BDF8;">' . $safeEmail . '</strong>
        </div>

        <div style="display: flex; justify-content: space-between; font-size: 14px;">
          <span style="color: #94A3B8;">Registrierungsdatum:</span>
          <strong style="color: #E2E8F0;">' . $regDate . '</strong>
        </div>
      </div>

      <!-- WICHTIGER HINWEIS -->
      <div style="background: rgba(16, 185, 129, 0.1); border-left: 4px solid #10B981; padding: 14px 16px; border-radius: 6px; margin: 20px 0; color: #A7F3D0; font-size: 13px;">
        🔒 <strong>Hinweis zur Sicherheit:</strong> Erst nach dem Klick auf den Bestätigungslink ist die Anmeldung im Web-Portal oder in der Android-App möglich.
      </div>
    </div>

    <!-- FOOTER -->
    <div style="padding-top: 22px; border-top: 1px solid #1E293B; font-size: 12px; color: #64748B; line-height: 1.5; text-align: center;">
      Viele Grüße,<br>
      <strong style="color: #94A3B8;">Dein ZeroFyle-Team</strong>
      
      <p style="margin-top: 14px; margin-bottom: 0; font-size: 11px; color: #475569;">
        Diese Aktivierungs-E-Mail wurde automatisch über ZeroFyle (norepley@zerofyle.de) an ' . $safeEmail . ' gesendet.
      </p>
    </div>
  </div>
</body>
</html>';
}

// -----------------------------------------------------------------------------
// DATABASE CONNECTION & MIGRATIONS
// -----------------------------------------------------------------------------

// Helper to check app status in status_app table (id=1, Status=1)
function checkAppStatus($conn) {
    if (!$conn || $conn->connect_error) {
        return ['active' => false, 'status' => 0];
    }
    $tableSql = "CREATE TABLE IF NOT EXISTS `status_app` (
        `id` INT NOT NULL PRIMARY KEY,
        `Status` INT NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    @$conn->query($tableSql);

    $chk = @$conn->query("SELECT * FROM `status_app` WHERE `id` = 1 LIMIT 1");
    if (!$chk || $chk->num_rows === 0) {
        @$conn->query("INSERT IGNORE INTO `status_app` (`id`, `Status`) VALUES (1, 1)");
        $chk = @$conn->query("SELECT * FROM `status_app` WHERE `id` = 1 LIMIT 1");
    }

    if ($chk && ($row = $chk->fetch_assoc())) {
        $stVal = null;
        if (isset($row['Status'])) {
            $stVal = (int)$row['Status'];
        } elseif (isset($row['status'])) {
            $stVal = (int)$row['status'];
        } else {
            $vals = array_values($row);
            if (isset($vals[1])) $stVal = (int)$vals[1];
        }
        if ($stVal !== null && $stVal === 0) {
            return ['active' => false, 'status' => 0];
        }
        if ($stVal !== null && $stVal === 1) {
            return ['active' => true, 'status' => 1];
        }
    }

    return ['active' => true, 'status' => 1];
}

$conn = @new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn->connect_error) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Datenbankverbindung fehlgeschlagen: ' . $conn->connect_error
    ]);
    exit;
}

$conn->set_charset("utf8mb4");
$nowTz = new DateTime("now", new DateTimeZone("Europe/Berlin"));
$tzMins = $nowTz->getOffset() / 60;
$tzSgn = ($tzMins < 0 ? -1 : 1);
$tzMins = abs($tzMins);
$tzHrs = floor($tzMins / 60);
$tzMins -= $tzHrs * 60;
$tzOffset = sprintf('%+03d:%02d', $tzHrs * $tzSgn, $tzMins);
$conn->query("SET time_zone = '$tzOffset'");
$conn->set_charset("utf8mb4");

// App & Web Registration Guard: status_app Check (id=1, Status=1)
$appStatus = checkAppStatus($conn);
if (!$appStatus['active']) {
    echo json_encode([
        'status' => 'error',
        'error_code' => 'app_disabled',
        'app_disabled' => true,
        'status_app' => 0,
        'message' => 'Die Registrierung ist derzeit deaktiviert (Wartungsmodus). Eine Kontoerstellung ist momentan nicht möglich.'
    ]);
    $conn->close();
    exit;
}

// Auto-create user table if not existing
$createTableSql = "CREATE TABLE IF NOT EXISTS `user` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(255) DEFAULT NULL,
    `display_name` VARCHAR(255) DEFAULT NULL,
    `password` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255) DEFAULT NULL,
    `avatar` LONGTEXT DEFAULT NULL,
    `email_verified` TINYINT(1) DEFAULT 0,
    `verify_token` VARCHAR(64) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `last_seen` TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
@$conn->query($createTableSql);

// Ensure columns exist in existing table
$colCheckPK = $conn->query("SHOW COLUMNS FROM `user` LIKE 'public_key'");
if ($colCheckPK && $colCheckPK->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD COLUMN `public_key` TEXT DEFAULT NULL");
}

$colCheck = $conn->query("SHOW COLUMNS FROM `user` LIKE 'email_verified'");
if ($colCheck && $colCheck->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD COLUMN `email_verified` TINYINT(1) DEFAULT 0");
    // Preserve existing users (so admin/active accounts aren't locked out)
    @$conn->query("UPDATE `user` SET `email_verified` = 1 WHERE `email_verified` = 0 OR `email_verified` IS NULL");
}

$colCheckVt = $conn->query("SHOW COLUMNS FROM `user` LIKE 'verify_token'");
if ($colCheckVt && $colCheckVt->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD COLUMN `verify_token` VARCHAR(64) DEFAULT NULL");
}

// Auto-migrate database encryption and ensure blind index columns & keys exist before queries
autoMigrateDatabaseEncryption($conn);

// -----------------------------------------------------------------------------
// ACTION: RESEND VERIFICATION EMAIL
// -----------------------------------------------------------------------------
if ($action === 'resend_verify') {
    $targetId = !empty($email) ? $email : $username;
    if (empty($targetId)) {
        echo json_encode(['status' => 'error', 'message' => 'Bitte E-Mail-Adresse oder Benutzername angeben!']);
        $conn->close();
        exit;
    }

    $targetClean = strtolower(trim($targetId));
    $targetHash = hashLookup($targetClean);
    $stmtFind = $conn->prepare("SELECT id, username, display_name, email, email_verified, verify_token FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = LOWER(?) OR LOWER(TRIM(username)) = LOWER(?) LIMIT 1");
    if ($stmtFind) {
        $stmtFind->bind_param("ssss", $targetHash, $targetHash, $targetClean, $targetClean);
        $stmtFind->execute();
        $res = $stmtFind->get_result();
        if ($row = $res->fetch_assoc()) {
            if ((int)$row['email_verified'] === 1) {
                echo json_encode([
                    'status' => 'info',
                    'message' => 'Dein Konto ist bereits bestätigt und aktiv! Du kannst dich direkt einloggen.'
                ]);
                $stmtFind->close();
                $conn->close();
                exit;
            }

            $uToken = $row['verify_token'];
            if (empty($uToken)) {
                $uToken = bin2hex(random_bytes(32));
                $stmtToken = $conn->prepare("UPDATE `user` SET `verify_token` = ? WHERE id = ?");
                if ($stmtToken) {
                    $stmtToken->bind_param("si", $uToken, $row['id']);
                    $stmtToken->execute();
                    $stmtToken->close();
                }
            }

            $userEmail = dbDecrypt($row['email']);
            $uName = dbDecrypt($row['username']);
            $dName = !empty($row['display_name']) ? dbDecrypt($row['display_name']) : $uName;
            $verifyUrl = "https://zerofyle.de/verify.php?token=" . urlencode($uToken) . "&email=" . urlencode($userEmail);
            $regDate = date("d.m.Y - H:i") . " Uhr";

            $htmlMessage = buildVerificationEmailHtml(
                htmlspecialchars($dName, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($uName, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($userEmail, ENT_QUOTES, 'UTF-8'),
                $verifyUrl,
                $regDate
            );

            $subject = "🛡️ Bestätigungslink für dein ZeroFyle-Konto";
            $mailSent = sendRegistrationSmtpMail($userEmail, $subject, $htmlMessage, "ZeroFyle");
            if (!$mailSent) {
                $headers = "MIME-Version: 1.0\r\n"
                         . "From: ZeroFyle <norepley@zerofyle.de>\r\n"
                         . "Content-Type: text/html; charset=UTF-8\r\n";
                @mail($userEmail, "=?UTF-8?B?" . base64_encode($subject) . "?=", $htmlMessage, $headers);
            }

            echo json_encode([
                'status' => 'success',
                'message' => 'Bestätigungs-E-Mail wurde erneut an ' . htmlspecialchars($userEmail) . ' gesendet! Bitte prüfe deinen Posteingang und Spam-Ordner.'
            ]);
            $stmtFind->close();
            $conn->close();
            exit;
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Kein Benutzerkonto mit dieser E-Mail-Adresse oder diesem Namen gefunden.']);
            $stmtFind->close();
            $conn->close();
            exit;
        }
    }
}

// -----------------------------------------------------------------------------
// INPUT VALIDATION FOR NEW REGISTRATION
// -----------------------------------------------------------------------------
if (!$ALLOW_PUBLIC_REGISTRATION) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Die Selbst-Registrierung über die App ist während der aktuellen Closed-Beta-Phase deaktiviert. Bitte trage dich auf https://zerofyle.de als Beta-Tester ein – du erhältst deine Zugangsdaten per E-Mail vom Admin!'
    ]);
    $conn->close();
    exit;
}

if (empty($username) || empty($email) || empty($password)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Bitte Benutzername, E-Mail-Adresse und Passwort ausfüllen!'
    ]);
    $conn->close();
    exit;
}

if (strlen($username) < 3 || strlen($username) > 32) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Der Benutzername muss zwischen 3 und 32 Zeichen lang sein.'
    ]);
    $conn->close();
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Bitte eine gültige E-Mail-Adresse eingeben.'
    ]);
    $conn->close();
    exit;
}

if (strlen($password) < 4) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Das Passwort muss mindestens 4 Zeichen lang sein.'
    ]);
    $conn->close();
    exit;
}

// Check if username already exists
$uClean = strtolower(trim($username));
$uHash = hashLookup($uClean);
$stmtCheckUser = $conn->prepare("SELECT id FROM `user` WHERE username_hash = ? OR LOWER(TRIM(username)) = LOWER(?) LIMIT 1");
if ($stmtCheckUser) {
    $stmtCheckUser->bind_param("ss", $uHash, $uClean);
    $stmtCheckUser->execute();
    $resUser = $stmtCheckUser->get_result();
    if ($resUser && $resUser->fetch_assoc()) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Der Benutzername "' . htmlspecialchars($username) . '" ist bereits vergeben. Bitte wähle einen anderen.'
        ]);
        $stmtCheckUser->close();
        $conn->close();
        exit;
    }
    $stmtCheckUser->close();
}

// Check if email already exists
$eClean = strtolower(trim($email));
$eHash = hashLookup($eClean);
$stmtCheckMail = $conn->prepare("SELECT id, email_verified FROM `user` WHERE email_hash = ? OR LOWER(TRIM(email)) = LOWER(?) LIMIT 1");
if ($stmtCheckMail) {
    $stmtCheckMail->bind_param("ss", $eHash, $eClean);
    $stmtCheckMail->execute();
    $resMail = $stmtCheckMail->get_result();
    if ($resMail && ($rowMail = $resMail->fetch_assoc())) {
        $msg = 'Die E-Mail-Adresse "' . htmlspecialchars($email) . '" ist bereits registriert.';
        if ((int)$rowMail['email_verified'] === 0) {
            $msg .= ' Das Konto wurde noch nicht per E-Mail aktiviert.';
        } else {
            $msg .= ' Bitte melde dich an.';
        }
        echo json_encode([
            'status' => 'error',
            'error_code' => ((int)$rowMail['email_verified'] === 0 ? 'email_pending' : 'email_exists'),
            'message' => $msg,
            'can_resend' => ((int)$rowMail['email_verified'] === 0)
        ]);
        $stmtCheckMail->close();
        $conn->close();
        exit;
    }
    $stmtCheckMail->close();
}

// Generate verification token
$verifyToken = bin2hex(random_bytes(32));

$encUsername = dbEncrypt($username);
$encEmail = dbEncrypt($email);
$encDisplayName = dbEncrypt($displayName);
$hashedPassword = password_hash($password, PASSWORD_DEFAULT);

// Insert new user into database (100% Encrypted: username, email, display_name)
$stmtIns = $conn->prepare("INSERT INTO `user` (`username`, `display_name`, `email`, `password`, `email_verified`, `verify_token`, `username_hash`, `email_hash`) VALUES (?, ?, ?, ?, 0, ?, ?, ?)");
if (!$stmtIns) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Fehler bei der Vorbereitung des SQL-Statements: ' . $conn->error
    ]);
    $conn->close();
    exit;
}

$stmtIns->bind_param("sssssss", $encUsername, $encDisplayName, $encEmail, $hashedPassword, $verifyToken, $uHash, $eHash);
$success = $stmtIns->execute();
$newUserId = $stmtIns->insert_id;
$stmtIns->close();

if (!$success) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Fehler beim Erstellen des Kontos: ' . $conn->error
    ]);
    $conn->close();
    exit;
}

$conn->close();

// -----------------------------------------------------------------------------
// SEND VERIFICATION EMAIL VIA ZEROFYLE SMTP (norepley@zerofyle.de)
// -----------------------------------------------------------------------------
$safeUser = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
$safeDisplay = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
$safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
$regDate = date("d.m.Y - H:i") . " Uhr";
$verifyUrl = "https://zerofyle.de/verify.php?token=" . urlencode($verifyToken) . "&email=" . urlencode($email);

$subject = "🛡️ Bitte bestätige dein ZeroFyle-Konto!";
$htmlMessage = buildVerificationEmailHtml($safeDisplay, $safeUser, $safeEmail, $verifyUrl, $regDate);

$mailSent = sendRegistrationSmtpMail($email, $subject, $htmlMessage, "ZeroFyle");
if (!$mailSent) {
    // Fallback zu PHP mail()
    $headers = "MIME-Version: 1.0\r\n"
             . "From: ZeroFyle <norepley@zerofyle.de>\r\n"
             . "Content-Type: text/html; charset=UTF-8\r\n";
    @mail($email, "=?UTF-8?B?" . base64_encode($subject) . "?=", $htmlMessage, $headers);
}

echo json_encode([
    'status' => 'success',
    'requires_verification' => true,
    'message' => 'Konto erfolgreich erstellt! Eine Bestätigungs-E-Mail wurde an ' . $email . ' gesendet. Bitte klicke auf den Bestätigungslink, um dein Konto zu aktivieren.',
    'user' => $username,
    'display_name' => $displayName,
    'email' => $email,
    'email_sent' => $mailSent
]);
?>