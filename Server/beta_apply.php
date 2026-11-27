<?php
// ============================================================================
// ZeroFyle v2.4.0 - Beta-Tester Bewerbung & NDA-Registrierung (beta_apply.php)
// MySQL Host: 10.35.47.64
// Database:   k476178_zerofyle
// Table:      beta_testers
// E-Mail:     Benachrichtigung an admin@zerofyle.de & Bestätigung via norepley@zerofyle.de
// ============================================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

date_default_timezone_set('Europe/Berlin');
mysqli_report(MYSQLI_REPORT_OFF);

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$db_host = '10.35.47.64';
$db_user = 'k476178_zerofyle-app';
$db_pass = 'YOUR_DATABASE_PASSWORD_HERE';
$db_name = 'k476178_zerofyle';

$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);

$name = isset($_POST['name']) ? trim($_POST['name']) : (isset($jsonData['name']) ? trim($jsonData['name']) : '');
$email = isset($_POST['email']) ? trim($_POST['email']) : (isset($jsonData['email']) ? trim($jsonData['email']) : '');
$ndaAccepted = isset($_POST['nda_accepted']) ? (int)$_POST['nda_accepted'] : (isset($jsonData['nda_accepted']) ? (int)$jsonData['nda_accepted'] : 0);

if (empty($name) || strlen($name) < 2) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Bitte gib deinen vollständigen Namen (oder Rufnamen) an.'
    ]);
    exit;
}

if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Bitte gib eine gültige E-Mail-Adresse an.'
    ]);
    exit;
}

if ($ndaAccepted !== 1) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Bitte akzeptiere die Verschwiegenheitsklausel (NDA), um dich als Beta-Tester einzutragen.'
    ]);
    exit;
}

// SMTP Helper
function sendZeroFyleSmtp($smtpUser, $to, $subject, $htmlBody, $fromName = "ZeroFyle Beta-Programm", $replyTo = "") {
    $smtpHost = "ssl://mx2f41.netcup.net";
    $smtpPort = 465;
    $smtpPass = "YOUR_ADMIN_PASSWORD_HERE";

    $socket = @fsockopen($smtpHost, $smtpPort, $errno, $errstr, 12);
    if (!$socket) return false;

    $read = function() use ($socket) {
        $response = "";
        while ($str = fgets($socket, 515)) {
            $response .= $str;
            if (substr($str, 3, 1) === " ") break;
        }
        return $response;
    };
    $write = function($cmd) use ($socket) { fwrite($socket, $cmd . "\r\n"); };

    if (substr($read(), 0, 3) !== "220") { fclose($socket); return false; }
    $write("EHLO zerofyle.de"); $read();
    $write("AUTH LOGIN");
    if (substr($read(), 0, 3) !== "334") { fclose($socket); return false; }
    $write(base64_encode($smtpUser));
    if (substr($read(), 0, 3) !== "334") { fclose($socket); return false; }
    $write(base64_encode($smtpPass));
    if (substr($read(), 0, 3) !== "235") { fclose($socket); return false; }
    $write("MAIL FROM:<$smtpUser>");
    if (substr($read(), 0, 3) !== "250") { fclose($socket); return false; }
    $write("RCPT TO:<$to>");
    if (substr($read(), 0, 3) !== "250") { fclose($socket); return false; }
    $write("DATA");
    if (substr($read(), 0, 3) !== "354") { fclose($socket); return false; }

    $encodedSubject = "=?UTF-8?B?" . base64_encode($subject) . "?=";
    $encodedFromName = "=?UTF-8?B?" . base64_encode($fromName) . "?=";
    $rep = !empty($replyTo) ? $replyTo : $smtpUser;

    $headers = [
        "From: $encodedFromName <$smtpUser>",
        "Reply-To: <$rep>",
        "To: <$to>",
        "Subject: $encodedSubject",
        "MIME-Version: 1.0",
        "Content-Type: text/html; charset=UTF-8",
        "Date: " . date("r")
    ];

    $write(implode("\r\n", $headers) . "\r\n\r\n" . $htmlBody . "\r\n.");
    $r = $read();
    $write("QUIT"); $read();
    fclose($socket);

    return (substr($r, 0, 3) === "250");
}

// Connect to DB and store beta tester entry
$conn = @new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn && !$conn->connect_error) {
    $conn->set_charset("utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS `beta_testers` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(150) NOT NULL,
        `email` VARCHAR(180) NOT NULL,
        `nda_accepted` TINYINT(1) NOT NULL DEFAULT 1,
        `ip_hash` VARCHAR(64) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_beta_email` (`email`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $cleanEmail = strtolower($email);
    $stmtChk = $conn->prepare("SELECT id FROM `beta_testers` WHERE LOWER(email) = ? LIMIT 1");
    if ($stmtChk) {
        $stmtChk->bind_param("s", $cleanEmail);
        $stmtChk->execute();
        $resChk = $stmtChk->get_result();
        if ($resChk && $resChk->num_rows > 0) {
            $stmtChk->close();
            $conn->close();
            echo json_encode([
                'status' => 'info',
                'message' => 'Du stehst bereits mit dieser E-Mail-Adresse auf der Beta-Tester-Liste! Sobald dein Beta-Zugang freigeschaltet wird, erhältst du deine Zugangsdaten per E-Mail vom Admin.'
            ]);
            exit;
        }
        $stmtChk->close();
    }

    $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0') . '_ZERO_BETA_2026');
    $stmtIns = $conn->prepare("INSERT INTO `beta_testers` (`name`, `email`, `nda_accepted`, `ip_hash`) VALUES (?, ?, 1, ?)");
    if ($stmtIns) {
        $stmtIns->bind_param("sss", $name, $cleanEmail, $ipHash);
        $stmtIns->execute();
        $stmtIns->close();
    }
    $conn->close();
}

$safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
$safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
$applyDate = date('d.m.Y - H:i:s') . ' Uhr';

// 1. E-Mail an admin@zerofyle.de
$adminSubject = "🧪 Neuer Beta-Tester Eintrag: $name ($email)";
$adminHtml = '<!DOCTYPE html>
<html lang="de">
<body style="margin:0;padding:24px;background-color:#060911;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#F8FAFC;">
  <div style="max-width:580px;margin:0 auto;background-color:#0B1120;border:1px solid #1E293B;border-radius:16px;padding:30px;box-shadow:0 12px 30px rgba(0,0,0,0.6);">
    <div style="text-align:center;border-bottom:1px solid #1E293B;padding-bottom:18px;margin-bottom:22px;">
      <div style="font-size:24px;font-weight:800;color:#38BDF8;letter-spacing:1px;">🛡️ ZEROFYLE BETA-PROGRAMM</div>
      <div style="font-size:12px;color:#10B981;font-weight:700;text-transform:uppercase;margin-top:4px;">Neuer Eintrag in der Beta-Tester-Liste</div>
    </div>

    <p style="font-size:15px;line-height:1.6;color:#E2E8F0;margin-top:0;">
      Ein neuer Besucher hat sich auf <strong>zerofyle.de</strong> als Beta-Tester eingetragen, um das Programm auf Herz und Nieren zu prüfen:
    </p>

    <div style="background-color:#0F172A;border:1px solid #38BDF8;border-radius:12px;padding:18px;margin:20px 0;">
      <div style="margin-bottom:10px;font-size:14px;">
        <span style="color:#94A3B8;">👤 Name:</span><br>
        <strong style="color:#FFFFFF;font-size:16px;">' . $safeName . '</strong>
      </div>
      <div style="margin-bottom:10px;font-size:14px;">
        <span style="color:#94A3B8;">📧 E-Mail-Adresse:</span><br>
        <a href="mailto:' . $safeEmail . '" style="color:#38BDF8;font-size:16px;font-weight:700;text-decoration:none;">' . $safeEmail . '</a>
      </div>
      <div style="margin-bottom:10px;font-size:14px;">
        <span style="color:#94A3B8;">🕒 Eingetragen am:</span><br>
        <strong style="color:#E2E8F0;">' . $applyDate . '</strong>
      </div>
      <div style="font-size:13px;color:#10B981;margin-top:12px;padding-top:10px;border-top:1px solid #1E293B;">
        ✅ <strong>Verschwiegenheitsklausel (NDA) akzeptiert:</strong><br>
        Der Bewerber hat verbindlich bestätigt, Stillschweigen zu bewahren und bis zum Abschluss der Beta-Phase weder Schrift, noch Video oder Bild im Netz zu verbreiten.
      </div>
    </div>

    <p style="font-size:13px;color:#94A3B8;line-height:1.5;margin-bottom:0;">
      💡 <strong>Nächster Schritt:</strong> Wenn du diesem Tester einen Beta-Zugang gewähren möchtest, sende ihm von <code>admin@zerofyle.de</code> eine E-Mail mit seinen persönlichen Zugangsdaten (du kannst direkt auf diese E-Mail antworten).
    </p>
  </div>
</body>
</html>';

$sentToAdmin = sendZeroFyleSmtp("admin@zerofyle.de", "admin@zerofyle.de", $adminSubject, $adminHtml, "ZeroFyle Beta-Liste", $email);
if (!$sentToAdmin) {
    $headers = "MIME-Version: 1.0\r\n"
             . "From: ZeroFyle Beta-Liste <admin@zerofyle.de>\r\n"
             . "Reply-To: " . $email . "\r\n"
             . "Content-Type: text/html; charset=UTF-8\r\n";
    @mail("admin@zerofyle.de", "=?UTF-8?B?" . base64_encode($adminSubject) . "?=", $adminHtml, $headers);
}

// 2. Kurze Eingangsbestätigung an den Bewerber von norepley@zerofyle.de
$userSubject = "🛡️ Deine Eintragung als ZeroFyle Beta-Tester";
$userHtml = '<!DOCTYPE html>
<html lang="de">
<body style="margin:0;padding:24px;background-color:#060911;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#F8FAFC;">
  <div style="max-width:560px;margin:0 auto;background-color:#0B1120;border:1px solid #1E293B;border-radius:16px;padding:30px;">
    <div style="text-align:center;border-bottom:1px solid #1E293B;padding-bottom:18px;margin-bottom:22px;">
      <div style="font-size:24px;font-weight:800;color:#38BDF8;letter-spacing:1px;">🛡️ ZEROFYLE BETA-PROGRAMM</div>
      <div style="font-size:12px;color:#10B981;font-weight:700;text-transform:uppercase;margin-top:4px;">Eintragung erfolgreich</div>
    </div>

    <p style="font-size:16px;color:#F8FAFC;font-weight:700;margin-top:0;">Hallo ' . $safeName . ',</p>
    <p style="font-size:14px;line-height:1.6;color:#CBD5E1;">
      vielen Dank, dass du dich als Beta-Tester für <strong>ZeroFyle</strong> zur Verfügung stellst, um unsere Plattform auf Herz und Nieren zu prüfen!
    </p>

    <div style="background-color:#0F172A;border-left:4px solid #38BDF8;border-radius:8px;padding:16px;margin:20px 0;font-size:14px;color:#E2E8F0;line-height:1.6;">
      🔑 <strong>Wie geht es weiter?</strong><br>
      Jeder ausgewählte Teilnehmer erhält seinen Beta-Zugang direkt per E-Mail. Sobald dein Beta-Zugang bereitsteht, bekommst du eine separate E-Mail vom <strong>Admin (admin@zerofyle.de)</strong> mit deinen persönlichen Zugangsdaten zugeschickt.
    </div>

    <div style="background-color:rgba(244,63,94,0.1);border:1px solid rgba(244,63,94,0.35);border-radius:10px;padding:14px;margin:20px 0;font-size:12px;color:#FDA4AF;line-height:1.5;">
      🔒 <strong>Erinnerung an die akzeptierte Verschwiegenheitsklausel (NDA):</strong><br>
      Bis die offizielle Beta-Phase vollständig abgeschlossen ist, unterliegen alle Funktionen, Ansichten und Tests der Geheimhaltung. Es dürfen weder Texte/Schrift, noch Videos oder Bilder/Screenshots von ZeroFyle im Internet oder an Dritte verbreitet werden.
    </div>

    <p style="font-size:12px;color:#64748B;text-align:center;margin-top:24px;margin-bottom:0;border-top:1px solid #1E293B;padding-top:16px;">
      Viele Grüße,<br><strong style="color:#94A3B8;">Dein ZeroFyle-Team</strong> (zerofyle.de)
    </p>
  </div>
</body>
</html>';

sendZeroFyleSmtp("norepley@zerofyle.de", $email, $userSubject, $userHtml, "ZeroFyle");

echo json_encode([
    'status' => 'success',
    'message' => 'Vielen Dank, ' . $safeName . '! Du wurdest erfolgreich in die Beta-Tester-Liste eingetragen. Sobald dein Beta-Zugang freigeschaltet wird, erhältst du eine E-Mail vom Admin (admin@zerofyle.de) mit deinen Zugangsdaten.'
]);
exit;
?>
