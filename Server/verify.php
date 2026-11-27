<?php
// ============================================================================
// ZeroFyle v2.4.0 - E-Mail Bestätigung (verify.php)
// MySQL Host: 10.35.47.64
// Database:   k476178_zerofyle
// Table:      user (email_verified, verify_token)
// ============================================================================

header('Access-Control-Allow-Origin: *');
date_default_timezone_set('Europe/Berlin');
mysqli_report(MYSQLI_REPORT_OFF);

$db_host = '10.35.47.64';
$db_user = 'k476178_zerofyle-app';
$db_pass = 'YOUR_DATABASE_PASSWORD_HERE';
$db_name = 'k476178_zerofyle';

// ----------------------------------------------------------------------------
// Zero-Knowledge Database-at-Rest Encryption Helpers (AES-256-CBC)
// ----------------------------------------------------------------------------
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

$token = isset($_GET['token']) ? trim($_GET['token']) : '';
$emailParam = isset($_GET['email']) ? trim($_GET['email']) : '';

$status = 'error';
$title = 'Bestätigung fehlgeschlagen';
$message = 'Ungültiger oder abgelaufener Bestätigungslink.';
$username = '';
$email = '';
$alreadyVerified = false;

if (!empty($token)) {
    $conn = @new mysqli($db_host, $db_user, $db_pass, $db_name);
    if (!$conn->connect_error) {
        $conn->set_charset("utf8mb4");

        // Ensure columns exist
        $colCheck = $conn->query("SHOW COLUMNS FROM `user` LIKE 'email_verified'");
        if ($colCheck && $colCheck->num_rows === 0) {
            @$conn->query("ALTER TABLE `user` ADD COLUMN `email_verified` TINYINT(1) DEFAULT 0");
        }
        $colCheckVt = $conn->query("SHOW COLUMNS FROM `user` LIKE 'verify_token'");
        if ($colCheckVt && $colCheckVt->num_rows === 0) {
            @$conn->query("ALTER TABLE `user` ADD COLUMN `verify_token` VARCHAR(64) DEFAULT NULL");
        }

        // Search user by verify_token
        $stmt = $conn->prepare("SELECT id, username, display_name, email, email_verified FROM `user` WHERE verify_token = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("s", $token);
            $stmt->execute();
            $res = $stmt->get_result();

            if ($row = $res->fetch_assoc()) {
                $userId = $row['id'];
                $username = dbDecrypt($row['username']);
                $displayName = !empty($row['display_name']) ? dbDecrypt($row['display_name']) : $username;
                $email = dbDecrypt($row['email']);

                // Activate account
                $stmtUpd = $conn->prepare("UPDATE `user` SET `email_verified` = 1, `verify_token` = NULL WHERE id = ?");
                if ($stmtUpd) {
                    $stmtUpd->bind_param("i", $userId);
                    $stmtUpd->execute();
                    $stmtUpd->close();
                }

                $status = 'success';
                $title = 'E-Mail erfolgreich bestätigt! 🎉';
                $message = 'Herzlich willkommen, <strong>' . htmlspecialchars($displayName) . '</strong>! Dein ZeroFyle-Konto wurde soeben erfolgreich freigeschaltet. Du kannst dich ab sofort im Web-Portal und in der Android-App einloggen.';
            } else if (!empty($emailParam)) {
                // Check if user with this email is already verified
                $eHash = hashLookup($emailParam);
                $stmtCheck = $conn->prepare("SELECT id, username, display_name, email_verified FROM `user` WHERE email_hash = ? OR LOWER(email) = LOWER(?) LIMIT 1");
                if ($stmtCheck) {
                    $stmtCheck->bind_param("ss", $eHash, $emailParam);
                    $stmtCheck->execute();
                    $resCheck = $stmtCheck->get_result();
                    if ($rowCheck = $resCheck->fetch_assoc()) {
                        if ((int)$rowCheck['email_verified'] === 1) {
                            $status = 'already_verified';
                            $title = 'Bereits bestätigt! ✅';
                            $message = 'Dein Konto wurde bereits erfolgreich aktiviert. Du kannst dich direkt anmelden.';
                            $username = dbDecrypt($rowCheck['username']);
                            $alreadyVerified = true;
                        }
                    }
                    $stmtCheck->close();
                }
            }
            $stmt->close();
        }
        $conn->close();
    } else {
        $message = 'Datenbankverbindung temporär nicht verfügbar. Bitte versuche es in wenigen Minuten erneut.';
    }
}

// Return JSON if requested
if ((isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) || (isset($_GET['format']) && $_GET['format'] === 'json')) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => $status,
        'title' => $title,
        'message' => strip_tags($message),
        'username' => $username,
        'email' => $email
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> – ZeroFyle</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>⚡</text></svg>">
    <style>
        :root {
            --bg-page: #030712;
            --bg-card: rgba(15, 23, 42, 0.95);
            --border-line: rgba(56, 189, 248, 0.25);
            --accent: #38BDF8;
            --accent-grad: linear-gradient(135deg, #0284C7, #38BDF8);
            --success: #10B981;
            --error: #EF4444;
            --text-main: #F8FAFC;
            --text-sub: #94A3B8;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
        }

        body {
            background-color: var(--bg-page);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background-image: 
                radial-gradient(circle at 15% 50%, rgba(2, 132, 199, 0.12), transparent 25%),
                radial-gradient(circle at 85% 30%, rgba(16, 185, 129, 0.10), transparent 25%);
        }

        .verify-card {
            background: var(--bg-card);
            border: 1px solid var(--border-line);
            border-radius: 20px;
            padding: 36px 28px;
            max-width: 480px;
            width: 100%;
            box-shadow: 0 20px 45px rgba(0, 0, 0, 0.65), 0 0 30px rgba(2, 132, 199, 0.15);
            text-align: center;
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
        }

        .icon-badge {
            width: 72px;
            height: 72px;
            border-radius: 50%;
            margin: 0 auto 20px auto;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 36px;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.4);
        }

        .icon-success {
            background: linear-gradient(135deg, #10B981, #059669);
            box-shadow: 0 0 25px rgba(16, 185, 129, 0.5);
        }

        .icon-error {
            background: linear-gradient(135deg, #EF4444, #DC2626);
            box-shadow: 0 0 25px rgba(239, 68, 68, 0.5);
        }

        .brand-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.5px;
            color: var(--accent);
            text-transform: uppercase;
            margin-bottom: 12px;
            background: rgba(2, 132, 199, 0.12);
            padding: 4px 12px;
            border-radius: 12px;
            border: 1px solid rgba(56, 189, 248, 0.2);
        }

        h1 {
            font-size: 24px;
            font-weight: 800;
            color: #FFFFFF;
            margin-bottom: 14px;
            line-height: 1.3;
        }

        p {
            font-size: 15px;
            color: var(--text-sub);
            line-height: 1.6;
            margin-bottom: 24px;
        }

        p strong {
            color: #FFFFFF;
        }

        .btn-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            width: 100%;
            padding: 14px 20px;
            background: var(--accent-grad);
            color: #FFFFFF;
            text-decoration: none;
            font-size: 15px;
            font-weight: 700;
            border-radius: 12px;
            box-shadow: 0 6px 20px rgba(2, 132, 199, 0.45);
            transition: transform 0.2s, box-shadow 0.2s;
            border: none;
            cursor: pointer;
        }

        .btn-action:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(2, 132, 199, 0.6);
        }

        .btn-action:active {
            transform: translateY(0);
        }

        .app-hint {
            margin-top: 20px;
            padding-top: 18px;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
            font-size: 13px;
            color: #64748B;
        }

        .app-hint span {
            color: #38BDF8;
            font-weight: 600;
        }
    </style>
</head>
<body>
    <div class="verify-card">
        <div class="brand-pill">
            <span>🛡️</span>
            <span>ZeroFyle Sicherheit</span>
        </div>

        <?php if ($status === 'success' || $status === 'already_verified'): ?>
            <div class="icon-badge icon-success">✅</div>
            <h1><?= htmlspecialchars($title) ?></h1>
            <p><?= $message ?></p>
            <a href="https://zerofyle.de/?verified=1" class="btn-action">
                <span>🚀</span>
                <span>Jetzt zu ZeroFyle</span>
            </a>
            <div class="app-hint">
                📱 <strong>Android-App:</strong> Du kannst dich ab sofort auch direkt in der <span>ZeroFyle-App</span> mit deinen Zugangsdaten anmelden!
            </div>
        <?php else: ?>
            <div class="icon-badge icon-error">⚠️</div>
            <h1><?= htmlspecialchars($title) ?></h1>
            <p><?= htmlspecialchars($message) ?></p>
            <a href="https://zerofyle.de/" class="btn-action" style="background: linear-gradient(135deg, #334155, #1E293B);">
                <span>←</span>
                <span>Zurück zur Startseite</span>
            </a>
            <div class="app-hint">
                Tipp: Solltest du noch kein Konto besitzen, kannst du dich auf <span>zerofyle.de</span> kostenlos registrieren.
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
