<?php
// ============================================================================
// Sheychat v2 - Avatar SQL Backend (Kein FTP Upload, 100% MySQL Base64 Encrypted)
// ============================================================================
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

mysqli_report(MYSQLI_REPORT_OFF);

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

$db_host = '10.35.47.64';
$db_user = 'k476178_zerofyle-app';
$db_pass = 'YOUR_DATABASE_PASSWORD_HERE';
$db_name = 'k476178_zerofyle';

$db = @new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($db && !$db->connect_error) {
    $db->set_charset("utf8mb4");
    $colCheck = $db->query("SHOW COLUMNS FROM `user` LIKE 'avatar'");
    if ($colCheck && $colCheck->num_rows === 0) {
        $db->query("ALTER TABLE `user` ADD `avatar` MEDIUMTEXT DEFAULT NULL");
    }
}

$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);

$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($_POST['action']) ? trim($_POST['action']) : (isset($jsonData['action']) ? trim($jsonData['action']) : ''));

// Form helper for WebView
if ($action === 'form') {
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><title>Avatar Uploader</title></head>
<body>
<div id="status">ready</div>
<script>
function uploadAvatar(email, base64) {
    document.getElementById('status').innerText = 'uploading';
    var fd = new FormData();
    fd.append('action', 'upload');
    fd.append('email', email);
    fd.append('image_base64', base64);
    fetch('avatar.php', { method: 'POST', body: fd })
        .then(function(r) { return r.json(); })
        .then(function(j) { document.getElementById('status').innerText = 'done:' + JSON.stringify(j); })
        .catch(function(e) { document.getElementById('status').innerText = 'error:' + e.message; });
}
</script>
</body>
</html>
    <?php
    exit;
}

// UPLOAD AVATAR -> DIRECTLY INTO SQL
if ($action === 'upload') {
    $email = isset($_POST['email']) ? trim($_POST['email']) : (isset($_GET['email']) ? trim($_GET['email']) : (isset($jsonData['email']) ? trim($jsonData['email']) : ''));
    $base64 = isset($_POST['image_base64']) ? trim($_POST['image_base64']) : (isset($jsonData['image_base64']) ? trim($jsonData['image_base64']) : '');

    if (empty($email) || empty($base64)) {
        echo json_encode(["status" => "error", "message" => "E-Mail und Bilddaten erforderlich."]);
        exit;
    }

    if (strpos($base64, 'data:image') !== 0) {
        $base64 = 'data:image/png;base64,' . $base64;
    }

    $cleanEmail = strtolower(trim($email));

    if (!$db || $db->connect_error) {
        echo json_encode(["status" => "error", "message" => "Datenbankverbindung fehlgeschlagen."]);
        exit;
    }

    $encBase64 = dbEncrypt($base64);
    $mHash = hashLookup($cleanEmail);

    $stmt = $db->prepare("UPDATE `user` SET `avatar` = ? WHERE email_hash = ? OR username_hash = ? OR LOWER(email) = ? OR LOWER(username) = ?");
    if ($stmt) {
        $stmt->bind_param("sssss", $encBase64, $mHash, $mHash, $cleanEmail, $cleanEmail);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        // Admin alias sync in SQL
        if ($cleanEmail === 'admin' || $cleanEmail === 'admin@zerofyle.de') {
            $admUserHash = hashLookup('admin');
            $admMailHash = hashLookup('admin@zerofyle.de');
            $stmtAdmin = $db->prepare("UPDATE `user` SET `avatar` = ? WHERE username_hash = ? OR email_hash = ?");
            if ($stmtAdmin) {
                $stmtAdmin->bind_param("sss", $encBase64, $admUserHash, $admMailHash);
                $stmtAdmin->execute();
                $stmtAdmin->close();
            }
        }

        echo json_encode([
            "status" => "success",
            "message" => "Avatar erfolgreich direkt in der SQL-Datenbank gespeichert!",
            "email" => $email,
            "has_avatar" => true
        ]);
        exit;
    } else {
        echo json_encode(["status" => "error", "message" => "Fehler bei SQL-Update."]);
        exit;
    }
}

// GET AVATAR -> DIRECTLY FROM SQL
if ($action === 'get' || isset($_GET['email'])) {
    $email = isset($_GET['email']) ? trim($_GET['email']) : (isset($_POST['email']) ? trim($_POST['email']) : '');
    if (empty($email)) {
        echo json_encode(["status" => "error", "message" => "E-Mail erforderlich."]);
        exit;
    }

    $cleanEmail = strtolower(trim($email));
    $avatarB64 = '';

    if ($db && !$db->connect_error) {
        $mHash = hashLookup($cleanEmail);
        $stmt = $db->prepare("SELECT `avatar` FROM `user` WHERE (email_hash = ? OR username_hash = ? OR LOWER(email) = ? OR LOWER(username) = ?) AND `avatar` IS NOT NULL AND `avatar` != '' LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("ssss", $mHash, $mHash, $cleanEmail, $cleanEmail);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $avatarB64 = $row['avatar'];
            }
            $stmt->close();
        }

        if (empty($avatarB64) && ($cleanEmail === 'admin' || $cleanEmail === 'admin@zerofyle.de')) {
            $admUserHash = hashLookup('admin');
            $admMailHash = hashLookup('admin@zerofyle.de');
            $stmtA = $db->query("SELECT `avatar` FROM `user` WHERE (username_hash = '$admUserHash' OR email_hash = '$admMailHash') AND `avatar` IS NOT NULL AND `avatar` != '' LIMIT 1");
            if ($stmtA && $rowA = $stmtA->fetch_assoc()) {
                $avatarB64 = $rowA['avatar'];
            }
        }
    }

    if (!empty($avatarB64)) {
        $avatarB64 = dbDecrypt($avatarB64);
        if (strpos($avatarB64, 'data:image') !== 0) {
            $avatarB64 = 'data:image/png;base64,' . $avatarB64;
        }

        echo json_encode([
            "status" => "success",
            "has_avatar" => true,
            "source" => "sql",
            "email" => $email,
            "avatar_base64" => $avatarB64
        ]);
        exit;
    }

    echo json_encode([
        "status" => "success",
        "has_avatar" => false,
        "email" => $email
    ]);
    exit;
}

echo json_encode(["status" => "error", "message" => "Unbekannte Aktion."]);
?>
