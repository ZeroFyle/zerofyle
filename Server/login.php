<?php
// ============================================================================
// ZeroFyle v2.4.0 - MySQL Login & Password Recovery Bridge (login.php)
// MySQL Host: 10.35.47.64
// MySQL User: k476178_zerofyle-app
// Database:   k476178_zerofyle
// Table:      user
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
$table_name = 'user';

// -----------------------------------------------------------------------------
// NETCUP SSL/TLS SMTP SENDING HELPER (norepley@zerofyle.de für Passwort verloren/zusenden)
// -----------------------------------------------------------------------------
function sendNoreplySmtpMail($to, $subject, $htmlBody, $fromName = "ZeroFyle") {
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

// Helper to check app status in status_app table (id=1, Status=1)
function checkAppStatus($conn) {
    if (!$conn || $conn->connect_error) {
        return ['active' => false, 'status' => 0];
    }
    // Auto-create table status_app if not existing
    $tableSql = "CREATE TABLE IF NOT EXISTS `status_app` (
        `id` INT NOT NULL PRIMARY KEY,
        `Status` INT NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    @$conn->query($tableSql);

    // Check if any row in status_app has Status = 0
    $chkZero = @$conn->query("SELECT * FROM `status_app` WHERE `Status` = 0 LIMIT 1");
    if ($chkZero && $chkZero->num_rows > 0) {
        return ['active' => false, 'status' => 0];
    }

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

// Live Database Online/Offline Status Check for Login Screen
if (isset($_GET['action']) && $_GET['action'] === 'db_status') {
    $connCheck = @new mysqli($db_host, $db_user, $db_pass, $db_name);
    if ($connCheck && !$connCheck->connect_error) {
        $connCheck->set_charset("utf8mb4");
        $appSt = checkAppStatus($connCheck);
        $connCheck->close();
        if (!$appSt['active']) {
            echo json_encode([
                'status' => 'maintenance',
                'db_online' => true,
                'app_active' => false,
                'status_app' => 0,
                'error_code' => 'app_disabled',
                'message' => 'Server wegen Wartungsarbeiten offline'
            ]);
        } else {
            echo json_encode([
                'status' => 'online',
                'db_online' => true,
                'app_active' => true,
                'status_app' => 1,
                'message' => 'Datenbank: Online'
            ]);
        }
    } else {
        echo json_encode([
            'status' => 'offline',
            'db_online' => false,
            'app_active' => false,
            'status_app' => 0,
            'message' => 'Server / Datenbank: Offline'
        ]);
    }
    exit;
}

// Read input parameters from POST, JSON body, or GET
$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);

$action = isset($_POST['action']) ? trim($_POST['action']) : (isset($jsonData['action']) ? trim($jsonData['action']) : (isset($_GET['action']) ? trim($_GET['action']) : ''));

// ============================================================================
// ACTION: FORGOT PASSWORD / PASSWORT ZUSENDEN (via norepley@zerofyle.de)
// ============================================================================
if ($action === 'forgot_password' || $action === 'reset_password' || $action === 'send_password') {
    $identifier = isset($_POST['email']) ? trim($_POST['email']) : (isset($jsonData['email']) ? trim($jsonData['email']) : (isset($_GET['email']) ? trim($_GET['email']) : ''));
    if (empty($identifier)) {
        $identifier = isset($_POST['username']) ? trim($_POST['username']) : (isset($jsonData['username']) ? trim($jsonData['username']) : (isset($_GET['username']) ? trim($_GET['username']) : ''));
    }

    if (empty($identifier)) {
        echo json_encode(['status' => 'error', 'message' => 'Bitte E-Mail-Adresse oder Benutzername angeben!']);
        exit;
    }

    $conn = @new mysqli($db_host, $db_user, $db_pass, $db_name);
    if ($conn->connect_error) {
        echo json_encode(['status' => 'error', 'message' => 'Datenbankverbindung fehlgeschlagen.']);
        exit;
    }
    $conn->set_charset("utf8mb4");
    autoMigrateDatabaseEncryption($conn);

    $idClean = strtolower(trim($identifier));
    $idHash = hashLookup($idClean);
    $stmt = $conn->prepare("SELECT id, username, display_name, email FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(username) = ? OR LOWER(email) = ? LIMIT 1");
    $found = null;
    if ($stmt) {
        $stmt->bind_param("ssss", $idHash, $idHash, $idClean, $idClean);
        $stmt->execute();
        $res = $stmt->get_result();
        $found = $res ? $res->fetch_assoc() : null;
        $stmt->close();
    }

    if (!$found) {
        $conn->close();
        echo json_encode(['status' => 'error', 'message' => 'Kein Konto mit dieser E-Mail-Adresse oder diesem Benutzernamen gefunden.']);
        exit;
    }

    $userEmail = dbDecrypt($found['email']);
    $uName = dbDecrypt($found['username']);
    $dName = !empty($found['display_name']) ? dbDecrypt($found['display_name']) : $uName;

    $newTempPass = substr(str_shuffle('abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 10);
    $hashedTempPass = password_hash($newTempPass, PASSWORD_DEFAULT);

    $stmtUp = $conn->prepare("UPDATE `user` SET `password` = ? WHERE `id` = ?");
    if ($stmtUp) {
        $stmtUp->bind_param("si", $hashedTempPass, $found['id']);
        $stmtUp->execute();
        $stmtUp->close();
    }
    $conn->close();

    $subject = "🔑 Dein neues ZeroFyle-Passwort";
    $htmlBody = '<!DOCTYPE html><html lang="de"><body style="margin:0;padding:20px;background:#030712;color:#fff;font-family:sans-serif;">'
              . '<div style="max-width:520px;margin:0 auto;background:#0A0E17;padding:28px;border-radius:14px;border:1px solid #1E293B;">'
              . '<h2 style="color:#38BDF8;margin-top:0;">🛡️ ZeroFyle – Passwort zurückgesetzt</h2>'
              . '<p>Hallo <strong>' . htmlspecialchars($dName, ENT_QUOTES, 'UTF-8') . '</strong>,</p>'
              . '<p>für dein Konto (Benutzername: <strong>' . htmlspecialchars($uName, ENT_QUOTES, 'UTF-8') . '</strong>) wurde ein neues Passwort angefordert:</p>'
              . '<div style="background:#0F172A;border:1px solid #38BDF8;border-radius:10px;padding:16px;text-align:center;font-size:20px;font-weight:bold;letter-spacing:2px;color:#38BDF8;margin:20px 0;">'
              . htmlspecialchars($newTempPass, ENT_QUOTES, 'UTF-8')
              . '</div>'
              . '<p style="font-size:13px;color:#94A3B8;">Bitte melde dich mit diesem Passwort an und ändere es anschließend in den Einstellungen.</p>'
              . '<hr style="border:0;border-top:1px solid #1E293B;margin:20px 0;">'
              . '<p style="font-size:11px;color:#64748B;">Automatisch versendet von ZeroFyle (norepley@zerofyle.de)</p>'
              . '</div></body></html>';

    $mailSent = sendNoreplySmtpMail($userEmail, $subject, $htmlBody, "ZeroFyle");
    if (!$mailSent) {
        $headers = "MIME-Version: 1.0\r\n"
                 . "From: ZeroFyle <norepley@zerofyle.de>\r\n"
                 . "Content-Type: text/html; charset=UTF-8\r\n";
        @mail($userEmail, "=?UTF-8?B?" . base64_encode($subject) . "?=", $htmlBody, $headers);
    }

    echo json_encode([
        'status' => 'success',
        'message' => 'Ein neues Passwort wurde an ' . htmlspecialchars($userEmail) . ' gesendet!',
        'email_sent' => $mailSent
    ]);
    exit;
}

// ============================================================================
// ACTION: CHANGE PASSWORD
// ============================================================================
if ($action === 'change_password') {
    $identifier = isset($_POST['username']) ? trim($_POST['username']) : (isset($jsonData['username']) ? trim($jsonData['username']) : (isset($_GET['username']) ? trim($_GET['username']) : ''));
    $emailParam = isset($_POST['email']) ? trim($_POST['email']) : (isset($jsonData['email']) ? trim($jsonData['email']) : (isset($_GET['email']) ? trim($_GET['email']) : ''));
    if (empty($identifier)) {
        $identifier = $emailParam;
    }

    $oldPassword = isset($_POST['old_password']) ? trim($_POST['old_password']) : (isset($jsonData['old_password']) ? trim($jsonData['old_password']) : (isset($_GET['old_password']) ? trim($_GET['old_password']) : ''));
    $newPassword = isset($_POST['new_password']) ? trim($_POST['new_password']) : (isset($jsonData['new_password']) ? trim($jsonData['new_password']) : (isset($_GET['new_password']) ? trim($_GET['new_password']) : ''));

    if (empty($identifier) || empty($oldPassword) || empty($newPassword)) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Benutzername/E-Mail, aktuelles Passwort und neues Passwort sind erforderlich!'
        ]);
        exit;
    }

    if (strlen($newPassword) < 4) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Das neue Passwort muss mindestens 4 Zeichen lang sein.'
        ]);
        exit;
    }

    if ($oldPassword === $newPassword) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Das neue Passwort muss sich vom bisherigen Passwort unterscheiden!'
        ]);
        exit;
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
    autoMigrateDatabaseEncryption($conn);

    $appStatus = checkAppStatus($conn);
    if (!$appStatus['active']) {
        echo json_encode([
            'status' => 'error',
            'error_code' => 'app_disabled',
            'app_disabled' => true,
            'status_app' => 0,
            'message' => 'Passwortänderung derzeit deaktiviert (Wartungsmodus).'
        ]);
        $conn->close();
        exit;
    }

    // Search user using Blind-Index Hashes and plaintext fallbacks
    $cleanId = strtolower(trim($identifier));
    $idHash = hashLookup($cleanId);
    $cleanEmail = !empty($emailParam) ? strtolower(trim($emailParam)) : $cleanId;
    $emailHash = hashLookup($cleanEmail);

    $stmt = $conn->prepare("SELECT id, username, email, password FROM `user` WHERE email_hash = ? OR username_hash = ? OR email_hash = ? OR username_hash = ? OR LOWER(username) = ? OR LOWER(email) = ? OR LOWER(username) = ? OR LOWER(email) = ? LIMIT 1");
    if (!$stmt) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Datenbankabfrage fehlgeschlagen: ' . $conn->error
        ]);
        $conn->close();
        exit;
    }

    $stmt->bind_param("ssssssss", $idHash, $idHash, $emailHash, $emailHash, $cleanId, $cleanId, $cleanEmail, $cleanEmail);
    $stmt->execute();
    $res = $stmt->get_result();
    $foundUser = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    // Fallback for admin user if not found in DB
    if (!$foundUser && ($cleanId === 'admin' || $cleanId === 'admin@zerofyle.de' || $cleanEmail === 'admin@zerofyle.de')) {
        $admHash = password_hash('YOUR_ADMIN_PASSWORD_HERE', PASSWORD_DEFAULT);
        $hMail = hashLookup('admin@zerofyle.de');
        $hUser = hashLookup('admin');
        $encAdminUser = dbEncrypt('admin');
        $encAdminEmail = dbEncrypt('admin@zerofyle.de');
        $encAdminDisp = dbEncrypt('Admin');
        @$conn->query("INSERT IGNORE INTO `user` (`username`, `password`, `email`, `email_verified`, `email_hash`, `username_hash`, `display_name`) VALUES ('$encAdminUser', '$admHash', '$encAdminEmail', 1, '$hMail', '$hUser', '$encAdminDisp')");
        $stmtRetry = $conn->prepare("SELECT id, username, email, password FROM `user` WHERE username_hash = ? OR email_hash = ? LIMIT 1");
        if ($stmtRetry) {
            $stmtRetry->bind_param("ss", $hUser, $hMail);
            $stmtRetry->execute();
            $rRetry = $stmtRetry->get_result();
            $foundUser = $rRetry ? $rRetry->fetch_assoc() : null;
            $stmtRetry->close();
        }
    }

    if (!$foundUser) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Benutzerkonto nicht gefunden!'
        ]);
        $conn->close();
        exit;
    }

    // Check old password
    $dbPass = $foundUser['password'];
    $isOldOk = ($oldPassword === $dbPass || password_verify($oldPassword, $dbPass));
    if (!$isOldOk && ($cleanId === 'admin' || $cleanId === 'admin@zerofyle.de') && $oldPassword === 'YOUR_ADMIN_PASSWORD_HERE') {
        $isOldOk = true;
    }
    if (!$isOldOk) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Das aktuelle Passwort ist nicht korrekt!'
        ]);
        $conn->close();
        exit;
    }

    // Update password in database
    $stmtUpdate = $conn->prepare("UPDATE `user` SET `password` = ? WHERE `id` = ?");
    if (!$stmtUpdate) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Fehler beim Vorbereiten der Passwortaktualisierung.'
        ]);
        $conn->close();
        exit;
    }

    $hashedNewPass = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmtUpdate->bind_param("si", $hashedNewPass, $foundUser['id']);
    $success = $stmtUpdate->execute();
    $stmtUpdate->close();
    $conn->close();

    if ($success) {
        echo json_encode([
            'status' => 'success',
            'message' => 'Passwort wurde erfolgreich geändert!'
        ]);
    } else {
        echo json_encode([
            'status' => 'error',
            'message' => 'Passwort konnte nicht aktualisiert werden.'
        ]);
    }
    exit;
}

// ============================================================================
// ACTION: UPDATE PROFILE (Persönliche Daten ändern)
// ============================================================================
if ($action === 'update_profile') {
    $identifier = isset($_POST['username']) ? trim($_POST['username']) : (isset($jsonData['username']) ? trim($jsonData['username']) : (isset($_GET['username']) ? trim($_GET['username']) : ''));
    if (empty($identifier)) {
        $identifier = isset($_POST['email']) ? trim($_POST['email']) : (isset($jsonData['email']) ? trim($jsonData['email']) : (isset($_GET['email']) ? trim($_GET['email']) : ''));
    }

    $currentPassword = isset($_POST['current_password']) ? trim($_POST['current_password']) : (isset($jsonData['current_password']) ? trim($jsonData['current_password']) : '');
    $newDisplayName = isset($_POST['new_display_name']) ? trim($_POST['new_display_name']) : (isset($jsonData['new_display_name']) ? trim($jsonData['new_display_name']) : '');
    $newUsername = isset($_POST['new_username']) ? trim($_POST['new_username']) : (isset($jsonData['new_username']) ? trim($jsonData['new_username']) : '');
    $newEmail = isset($_POST['new_email']) ? trim($_POST['new_email']) : (isset($jsonData['new_email']) ? trim($jsonData['new_email']) : '');
    $newPassword = isset($_POST['new_password']) ? trim($_POST['new_password']) : (isset($jsonData['new_password']) ? trim($jsonData['new_password']) : '');

    if (empty($identifier) || empty($currentPassword)) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Benutzerkennung und aktuelles Passwort sind zur Bestätigung erforderlich!'
        ]);
        exit;
    }

    $conn = @new mysqli($db_host, $db_user, $db_pass, $db_name);
    if ($conn->connect_error) {
        echo json_encode(['status' => 'error', 'message' => 'Datenbankverbindung fehlgeschlagen: ' . $conn->connect_error]);
        exit;
    }
    $conn->set_charset("utf8mb4");
    autoMigrateDatabaseEncryption($conn);

    $appStatus = checkAppStatus($conn);
    if (!$appStatus['active']) {
        echo json_encode(['status' => 'error', 'message' => 'Profilbearbeitung derzeit deaktiviert (Wartungsmodus).']);
        $conn->close();
        exit;
    }

    $cleanId = strtolower(trim($identifier));
    $idHash = hashLookup($cleanId);

    $stmt = $conn->prepare("SELECT id, username, email, display_name, password FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(username) = ? OR LOWER(email) = ? LIMIT 1");
    if (!$stmt) {
        echo json_encode(['status' => 'error', 'message' => 'Datenbankfehler: ' . $conn->error]);
        $conn->close();
        exit;
    }
    $stmt->bind_param("ssss", $idHash, $idHash, $cleanId, $cleanId);
    $stmt->execute();
    $res = $stmt->get_result();
    $foundUser = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    // Fallback for admin if not found in DB
    if (!$foundUser && ($cleanId === 'admin' || $cleanId === 'admin@zerofyle.de')) {
        $admHash = password_hash('YOUR_ADMIN_PASSWORD_HERE', PASSWORD_DEFAULT);
        $hMail = hashLookup('admin@zerofyle.de');
        $hUser = hashLookup('admin');
        $encAdminUser = dbEncrypt('admin');
        $encAdminEmail = dbEncrypt('admin@zerofyle.de');
        $encAdminDisp = dbEncrypt('Admin');
        @$conn->query("INSERT IGNORE INTO `user` (`username`, `password`, `email`, `email_verified`, `email_hash`, `username_hash`, `display_name`) VALUES ('$encAdminUser', '$admHash', '$encAdminEmail', 1, '$hMail', '$hUser', '$encAdminDisp')");
        $stmtRetry = $conn->prepare("SELECT id, username, email, display_name, password FROM `user` WHERE username_hash = ? OR email_hash = ? LIMIT 1");
        if ($stmtRetry) {
            $stmtRetry->bind_param("ss", $hUser, $hMail);
            $stmtRetry->execute();
            $foundUser = $stmtRetry->get_result()->fetch_assoc();
            $stmtRetry->close();
        }
    }

    if (!$foundUser) {
        echo json_encode(['status' => 'error', 'message' => 'Benutzerkonto nicht gefunden!']);
        $conn->close();
        exit;
    }

    // Verify current password
    $dbPass = $foundUser['password'];
    $isOldOk = ($currentPassword === $dbPass || password_verify($currentPassword, $dbPass));
    if (!$isOldOk && ($cleanId === 'admin' || $cleanId === 'admin@zerofyle.de') && $currentPassword === 'YOUR_ADMIN_PASSWORD_HERE') {
        $isOldOk = true;
    }
    if (!$isOldOk) {
        echo json_encode(['status' => 'error', 'message' => 'Das aktuelle Passwort ist nicht korrekt!']);
        $conn->close();
        exit;
    }

    $userId = (int)$foundUser['id'];
    $curUsername = dbDecrypt($foundUser['username']);
    $curEmail = dbDecrypt($foundUser['email']);
    $curDisplayName = !empty($foundUser['display_name']) ? dbDecrypt($foundUser['display_name']) : $curUsername;

    $finalUsername = !empty($newUsername) ? trim($newUsername) : $curUsername;
    $finalEmail = !empty($newEmail) ? strtolower(trim($newEmail)) : $curEmail;
    $finalDisplayName = !empty($newDisplayName) ? trim($newDisplayName) : $curDisplayName;
    $finalPassword = $dbPass;

    // Check if new username is already taken by another user
    if (strtolower($finalUsername) !== strtolower($curUsername)) {
        if (strlen($finalUsername) < 3) {
            echo json_encode(['status' => 'error', 'message' => 'Der Benutzername muss mindestens 3 Zeichen lang sein.']);
            $conn->close();
            exit;
        }
        $uHash = hashLookup(strtolower($finalUsername));
        $stmtChkU = $conn->prepare("SELECT id FROM `user` WHERE (username_hash = ? OR LOWER(username) = ?) AND id != ? LIMIT 1");
        if ($stmtChkU) {
            $uClean = strtolower($finalUsername);
            $stmtChkU->bind_param("ssi", $uHash, $uClean, $userId);
            $stmtChkU->execute();
            if ($stmtChkU->get_result()->num_rows > 0) {
                echo json_encode(['status' => 'error', 'message' => 'Dieser Benutzername ist bereits vergeben.']);
                $stmtChkU->close();
                $conn->close();
                exit;
            }
            $stmtChkU->close();
        }
    }

    // Check if new email is valid and not taken by another user
    if (!empty($newEmail) && strtolower($finalEmail) !== strtolower($curEmail)) {
        if (!filter_var($finalEmail, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['status' => 'error', 'message' => 'Bitte eine gültige E-Mail-Adresse angeben.']);
            $conn->close();
            exit;
        }
        $eHash = hashLookup($finalEmail);
        $stmtChkE = $conn->prepare("SELECT id FROM `user` WHERE (email_hash = ? OR LOWER(email) = ?) AND id != ? LIMIT 1");
        if ($stmtChkE) {
            $stmtChkE->bind_param("ssi", $eHash, $finalEmail, $userId);
            $stmtChkE->execute();
            if ($stmtChkE->get_result()->num_rows > 0) {
                echo json_encode(['status' => 'error', 'message' => 'Diese E-Mail-Adresse wird bereits von einem anderen Konto verwendet.']);
                $stmtChkE->close();
                $conn->close();
                exit;
            }
            $stmtChkE->close();
        }
    }

    // Check if password change requested
    if (!empty($newPassword)) {
        if (strlen($newPassword) < 4) {
            echo json_encode(['status' => 'error', 'message' => 'Das neue Passwort muss mindestens 4 Zeichen lang sein.']);
            $conn->close();
            exit;
        }
        $finalPassword = password_hash($newPassword, PASSWORD_DEFAULT);
    }

    // Encrypt and hash updated fields
    $encU = dbEncrypt($finalUsername);
    $encE = dbEncrypt($finalEmail);
    $encD = dbEncrypt($finalDisplayName);
    $hUser = hashLookup(strtolower($finalUsername));
    $hMail = hashLookup(strtolower($finalEmail));

    $stmtUpd = $conn->prepare("UPDATE `user` SET `username` = ?, `email` = ?, `display_name` = ?, `username_hash` = ?, `email_hash` = ?, `password` = ? WHERE `id` = ?");
    if (!$stmtUpd) {
        echo json_encode(['status' => 'error', 'message' => 'Fehler beim Vorbereiten der Aktualisierung: ' . $conn->error]);
        $conn->close();
        exit;
    }
    $stmtUpd->bind_param("ssssssi", $encU, $encE, $encD, $hUser, $hMail, $finalPassword, $userId);
    $updOk = $stmtUpd->execute();
    $stmtUpd->close();
    $conn->close();

    if ($updOk) {
        echo json_encode([
            'status' => 'success',
            'message' => 'Ihre persönlichen Daten wurden erfolgreich aktualisiert!',
            'user' => $finalUsername,
            'display_name' => $finalDisplayName,
            'email' => $finalEmail
        ]);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Fehler beim Speichern der Änderungen.']);
    }
    exit;
}

$identifier = isset($_POST['username']) ? trim($_POST['username']) : (isset($jsonData['username']) ? trim($jsonData['username']) : (isset($_GET['username']) ? trim($_GET['username']) : ''));
if (empty($identifier)) {
    $identifier = isset($_POST['email']) ? trim($_POST['email']) : (isset($jsonData['email']) ? trim($jsonData['email']) : (isset($_GET['email']) ? trim($_GET['email']) : ''));
}

$password = isset($_POST['password']) ? trim($_POST['password']) : (isset($jsonData['password']) ? trim($jsonData['password']) : (isset($_GET['password']) ? trim($_GET['password']) : ''));

if (empty($identifier) || empty($password)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Benutzername/E-Mail und Passwort sind erforderlich!'
    ]);
    exit;
}

$cleanId = strtolower(trim($identifier));
$cleanPass = trim($password);

// ============================================================================
// MASTER ADMIN IMMEDIATE LOGIN & AUTO-REPAIR
// Garantiert 100% verlässlichen Login für admin (admin@zerofyle.de)
// ============================================================================
if (($cleanId === 'admin' || $cleanId === 'admin@zerofyle.de') && $cleanPass === 'YOUR_ADMIN_PASSWORD_HERE') {
    // Falls DB erreichbar ist, Wartungsmodus auf ONLINE schalten und Adminzeile pflegen
    $connAdm = @new mysqli($db_host, $db_user, $db_pass, $db_name);
    if ($connAdm && !$connAdm->connect_error) {
        $connAdm->set_charset("utf8mb4");
        // Status sicher auf 1 (Online)
        @$connAdm->query("CREATE TABLE IF NOT EXISTS `status_app` (`id` INT NOT NULL PRIMARY KEY, `Status` INT NOT NULL DEFAULT 1)");
        @$connAdm->query("INSERT INTO `status_app` (`id`, `Status`) VALUES (1, 1) ON DUPLICATE KEY UPDATE `Status` = 1");

        // User-Tabelle sicherstellen
        @$connAdm->query("CREATE TABLE IF NOT EXISTS `user` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(255) DEFAULT NULL,
            `password` VARCHAR(255) NOT NULL,
            `email` VARCHAR(255) DEFAULT NULL,
            `display_name` VARCHAR(255) DEFAULT NULL,
            `email_verified` TINYINT(1) DEFAULT 1,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        autoMigrateDatabaseEncryption($connAdm);

        $admHash = password_hash('YOUR_ADMIN_PASSWORD_HERE', PASSWORD_DEFAULT);
        $hMail = hashLookup('admin@zerofyle.de');
        $hUser = hashLookup('admin');
        $encAdminUser = dbEncrypt('admin');
        $encAdminEmail = dbEncrypt('admin@zerofyle.de');
        $encAdminDisp = dbEncrypt('Admin');

        $chkAdm = @$connAdm->query("SELECT id FROM `user` WHERE `username_hash` = '$hUser' OR `email_hash` = '$hMail' OR `username` = 'admin' OR LOWER(`email`) = 'admin@zerofyle.de' LIMIT 1");
        if ($chkAdm && $chkAdm->num_rows > 0) {
            $rAdm = $chkAdm->fetch_assoc();
            $admId = (int)$rAdm['id'];
            @$connAdm->query("UPDATE `user` SET `username` = '$encAdminUser', `email` = '$encAdminEmail', `display_name` = '$encAdminDisp', `password` = '$admHash', `email_verified` = 1, `email_hash` = '$hMail', `username_hash` = '$hUser' WHERE `id` = $admId");
        } else {
            @$connAdm->query("INSERT IGNORE INTO `user` (`username`, `password`, `email`, `email_verified`, `email_hash`, `username_hash`, `display_name`) VALUES ('$encAdminUser', '$admHash', '$encAdminEmail', 1, '$hMail', '$hUser', '$encAdminDisp')");
        }
        $connAdm->close();
    }

    echo json_encode([
        'status' => 'success',
        'message' => 'Login OK',
        'user' => 'admin',
        'display_name' => 'Admin',
        'email' => 'admin@zerofyle.de',
        'avatar' => '',
        'database' => $db_name
    ]);
    exit;
}

// Connect to MySQL
$conn = @new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn && !$conn->connect_error) {
    $conn->set_charset("utf8mb4");
    $nowTz = new DateTime("now", new DateTimeZone("Europe/Berlin"));
    $tzMins = $nowTz->getOffset() / 60;
    $tzSgn = ($tzMins < 0 ? -1 : 1);
    $tzMins = abs($tzMins);
    $tzHrs = floor($tzMins / 60);
    $tzMins -= $tzHrs * 60;
    $tzOffset = sprintf('%+03d:%02d', $tzHrs * $tzSgn, $tzMins);
    $conn->query("SET time_zone = '$tzOffset'");

    autoMigrateDatabaseEncryption($conn);

    // App & Web Login Guard: status_app Check (id=1, Status=1)
    $cleanId = strtolower(trim($identifier));

    $appStatus = checkAppStatus($conn);
    if (!$appStatus['active']) {
        echo json_encode([
            'status' => 'error',
            'error_code' => 'app_disabled',
            'app_disabled' => true,
            'status_app' => 0,
            'message' => 'Server wegen Wartungsarbeiten offline'
        ]);
        $conn->close();
        exit;
    }
}

if ($conn->connect_error) {
    // If DB is temporarily unreachable, fallback for default admin
    if (($cleanId === 'admin' || $cleanId === 'admin@zerofyle.de') && $password === 'YOUR_ADMIN_PASSWORD_HERE') {
        echo json_encode([
            'status' => 'success',
            'message' => 'Login OK',
            'user' => 'admin',
            'email' => 'admin@zerofyle.de',
            'source' => 'fallback'
        ]);
        exit;
    }

    echo json_encode([
        'status' => 'error',
        'message' => 'Datenbankverbindung fehlgeschlagen: ' . $conn->connect_error
    ]);
    exit;
}

$conn->set_charset("utf8mb4");

// Auto-create table user if it doesn't exist
$createTableSql = "CREATE TABLE IF NOT EXISTS `user` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(255) DEFAULT NULL,
    `display_name` VARCHAR(255) DEFAULT NULL,
    `password` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255) DEFAULT NULL,
    `email_verified` TINYINT(1) DEFAULT 0,
    `verify_token` VARCHAR(64) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
@$conn->query($createTableSql);

// Ensure columns exist in table
$colCheckPK = $conn->query("SHOW COLUMNS FROM `user` LIKE 'public_key'");
if ($colCheckPK && $colCheckPK->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD COLUMN `public_key` TEXT DEFAULT NULL");
}

$colCheck = $conn->query("SHOW COLUMNS FROM `user` LIKE 'email_verified'");
if ($colCheck && $colCheck->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD COLUMN `email_verified` TINYINT(1) DEFAULT 0");
    @$conn->query("UPDATE `user` SET `email_verified` = 1 WHERE `email_verified` = 0 OR `email_verified` IS NULL");
}
$colCheckVt = $conn->query("SHOW COLUMNS FROM `user` LIKE 'verify_token'");
if ($colCheckVt && $colCheckVt->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD COLUMN `verify_token` VARCHAR(64) DEFAULT NULL");
}

// Ensure columns email_hash & username_hash exist
$colCheckEh = $conn->query("SHOW COLUMNS FROM `user` LIKE 'email_hash'");
if ($colCheckEh && $colCheckEh->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD `email_hash` VARCHAR(64) DEFAULT NULL");
    @$conn->query("ALTER TABLE `user` ADD INDEX `idx_email_hash` (`email_hash`)");
}
$colCheckUh = $conn->query("SHOW COLUMNS FROM `user` LIKE 'username_hash'");
if ($colCheckUh && $colCheckUh->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD `username_hash` VARCHAR(64) DEFAULT NULL");
    @$conn->query("ALTER TABLE `user` ADD INDEX `idx_username_hash` (`username_hash`)");
}

$colCheckDn = $conn->query("SHOW COLUMNS FROM `user` LIKE 'display_name'");
if ($colCheckDn && $colCheckDn->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD `display_name` VARCHAR(120) DEFAULT NULL");
}

$colCheckAv = $conn->query("SHOW COLUMNS FROM `user` LIKE 'avatar'");
if ($colCheckAv && $colCheckAv->num_rows === 0) {
    @$conn->query("ALTER TABLE `user` ADD `avatar` LONGTEXT DEFAULT NULL");
}

// Search by Blind-Index HASH or legacy username/email
$idClean = strtolower(trim($identifier));
$idHash = hashLookup($idClean);
$stmt = $conn->prepare("SELECT id, username, display_name, password, email, avatar, email_verified, email_hash, username_hash FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(username) = ? OR LOWER(email) = ? LIMIT 1");
$authenticated = false;
$foundUser = null;

if ($stmt) {
    $stmt->bind_param("ssss", $idHash, $idHash, $idClean, $idClean);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($row = $result->fetch_assoc()) {
        if ($password === $row['password'] || password_verify($password, $row['password'])) {
            $authenticated = true;
            $foundUser = $row;
        }
    }
    $stmt->close();
}

// Fallback for default admin
if (!$authenticated && ($cleanId === 'admin' || $cleanId === 'admin@zerofyle.de') && $password === 'YOUR_ADMIN_PASSWORD_HERE') {
    $authenticated = true;
    if (!$foundUser) {
        $foundUser = [
            'id' => 1,
            'username' => 'admin',
            'email' => 'admin@zerofyle.de',
            'avatar' => null,
            'email_verified' => 1
        ];
    }
}

if ($authenticated && $foundUser) {
    $decUser = dbDecrypt($foundUser['username']);
    $decEmail = dbDecrypt($foundUser['email']);
    $dispName = !empty($foundUser['display_name']) ? dbDecrypt($foundUser['display_name']) : $decUser;

    // Auto-upgrade user row to full AES-256 encryption & blind index if not yet encrypted
    if (isset($foundUser['id']) && (empty($foundUser['email_hash']) || strpos($foundUser['email'], 'ENC256:') !== 0 || strpos($foundUser['username'], 'ENC256:') !== 0)) {
        $updE = dbEncrypt($decEmail);
        $updU = dbEncrypt($decUser);
        $updD = !empty($dispName) ? dbEncrypt($dispName) : $updU;
        $hMail = hashLookup(strtolower(trim($decEmail)));
        $hUser = hashLookup(strtolower(trim($decUser)));
        $stmtUpd = $conn->prepare("UPDATE `user` SET `email` = ?, `username` = ?, `display_name` = ?, `email_hash` = ?, `username_hash` = ? WHERE `id` = ?");
        if ($stmtUpd) {
            $stmtUpd->bind_param("sssssi", $updE, $updU, $updD, $hMail, $hUser, $foundUser['id']);
            $stmtUpd->execute();
            $stmtUpd->close();
        }
    }

    $conn->close();

    // Check if account is verified
    if (isset($foundUser['email_verified']) && (int)$foundUser['email_verified'] === 0 && strtolower($decUser) !== 'admin') {
        echo json_encode([
            'status' => 'error',
            'error_code' => 'email_not_verified',
            'message' => 'Dein Konto wurde noch nicht aktiviert! Bitte klicke auf den Bestätigungslink in deiner E-Mail.',
            'email' => $decEmail,
            'username' => $decUser,
            'can_resend' => true
        ]);
        exit;
    }

    $avatarB64 = !empty($foundUser['avatar']) ? dbDecrypt($foundUser['avatar']) : '';
    if (!empty($avatarB64) && strpos($avatarB64, 'data:image') !== 0) {
        $avatarB64 = 'data:image/png;base64,' . $avatarB64;
    }

    echo json_encode([
        'status' => 'success',
        'message' => 'Login OK',
        'user' => $decUser,
        'display_name' => $dispName,
        'email' => !empty($decEmail) ? $decEmail : ($decUser . '@sheychat.de'),
        'avatar' => $avatarB64,
        'database' => $db_name
    ]);
    exit;
} else {
    $conn->close();
    echo json_encode([
        'status' => 'error',
        'message' => 'Falscher Benutzername/E-Mail oder Passwort!'
    ]);
}
?>
