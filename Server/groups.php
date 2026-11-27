<?php
// ============================================================================
// Sheychat v2 - groups.php (Gruppenverwaltung & Gruppen-Chat Backend)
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

if (!function_exists('buildInClause')) {
    function buildInClause($conn, $aliases) {
        if (empty($aliases)) return "('')";
        $escaped = array_map(function($a) use ($conn) {
            return "'" . $conn->real_escape_string($a) . "'";
        }, $aliases);
        return "(" . implode(",", $escaped) . ")";
    }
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

// 1. Ensure table chat_groups exists
$conn->query("CREATE TABLE IF NOT EXISTS `chat_groups` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `admin_email` VARCHAR(120) NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// 2. Ensure table group_members exists
$conn->query("CREATE TABLE IF NOT EXISTS `group_members` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `group_id` INT NOT NULL,
    `user_email` VARCHAR(120) NOT NULL,
    `role` VARCHAR(20) DEFAULT 'member',
    `status` VARCHAR(20) DEFAULT 'accepted',
    `joined_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_group_member` (`group_id`, `user_email`),
    INDEX `idx_user` (`user_email`),
    INDEX `idx_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Auto-Migration: Ensure status column exists in group_members
$checkCol = $conn->query("SHOW COLUMNS FROM `group_members` LIKE 'status'");
if ($checkCol && $checkCol->num_rows == 0) {
    @$conn->query("ALTER TABLE `group_members` ADD `status` VARCHAR(20) DEFAULT 'accepted'");
    @$conn->query("UPDATE `group_members` SET `status` = 'accepted' WHERE `status` IS NULL OR `status` = ''");
}

// 3. Ensure table group_messages_queue exists (Postfach-Queue / Ephemeral Message Relay)
$conn->query("CREATE TABLE IF NOT EXISTS `group_messages_queue` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `group_id` INT NOT NULL,
    `recipient_email` VARCHAR(120) NOT NULL,
    `sender_email` VARCHAR(120) NOT NULL,
    `sender_name` VARCHAR(100) NOT NULL,
    `message` TEXT NOT NULL,
    `is_system` TINYINT(1) DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_queue_recip` (`recipient_email`, `group_id`),
    INDEX `idx_queue_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Auto-Migration: Ensure preview columns exist in chat_groups
$checkColLast = $conn->query("SHOW COLUMNS FROM `chat_groups` LIKE 'last_message'");
if ($checkColLast && $checkColLast->num_rows == 0) {
    @$conn->query("ALTER TABLE `chat_groups` ADD `last_message` TEXT NULL, ADD `last_sender` VARCHAR(100) NULL, ADD `last_time` VARCHAR(20) NULL");
}

// Auto-Migration: Ensure avatar column exists in chat_groups
$checkColAvatar = $conn->query("SHOW COLUMNS FROM `chat_groups` LIKE 'avatar'");
if ($checkColAvatar && $checkColAvatar->num_rows == 0) {
    @$conn->query("ALTER TABLE `chat_groups` ADD `avatar` MEDIUMTEXT NULL");
}

// 4. Ensure legacy table group_messages exists
$conn->query("CREATE TABLE IF NOT EXISTS `group_messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `group_id` INT NOT NULL,
    `sender_email` VARCHAR(120) NOT NULL,
    `sender_name` VARCHAR(100) NOT NULL,
    `message` TEXT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_group_msg` (`group_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Safe upgrades to MEDIUMTEXT for image support
try { $conn->query("ALTER TABLE `group_messages_queue` MODIFY `message` MEDIUMTEXT NOT NULL"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE `group_messages` MODIFY `message` MEDIUMTEXT NOT NULL"); } catch (Throwable $e) {}

$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);

$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($_POST['action']) ? trim($_POST['action']) : (isset($jsonData['action']) ? trim($jsonData['action']) : ''));

// Helper: Enqueue message for each member's personal mailbox (Lösung 1: Postfach-Modell)
function enqueueGroupMessage($conn, $groupId, $senderEmail, $senderName, $message, $isSystem = 0) {
    $cleanSender = strtolower(trim($senderEmail));

    // Hole alle aktiven Mitglieder der Gruppe (status = 'accepted' ODER role = 'admin')
    $res = $conn->query("SELECT user_email FROM `group_members` WHERE `group_id` = $groupId AND (`status` = 'accepted' OR `role` = 'admin')");
    $recipients = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $recipients[] = strtolower(trim($row['user_email']));
        }
    }

    if (empty($recipients)) {
        $resAdmin = $conn->query("SELECT admin_email FROM `chat_groups` WHERE `id` = $groupId LIMIT 1");
        if ($resAdmin && $rowA = $resAdmin->fetch_assoc()) {
            $recipients[] = strtolower(trim($rowA['admin_email']));
        }
    }

    $inserted = 0;
    $encSenderName = dbEncrypt($senderName);
    $encMessage = dbEncrypt($message);
    $sndHash = hashLookup($cleanSender);
    $stmt = $conn->prepare("INSERT INTO `group_messages_queue` (`group_id`, `recipient_email`, `sender_email`, `sender_name`, `message`, `is_system`) VALUES (?, ?, ?, ?, ?, ?)");
    if ($stmt) {
        foreach ($recipients as $recip) {
            $recipHash = (strlen($recip) === 64 && ctype_xdigit($recip)) ? $recip : hashLookup($recip);
            $stmt->bind_param("issssi", $groupId, $recipHash, $sndHash, $encSenderName, $encMessage, $isSystem);
            if ($stmt->execute()) {
                $inserted++;
            }
        }
        $stmt->close();
    }

    // Update last_message preview in chat_groups - NUR für echte Chat-Nachrichten, NIEMALS für Systemmeldungen wie Rechteänderungen!
    if ($isSystem != 1) {
        $nowTime = date('H:i');
        $previewMsg = $message;
        if (strpos($previewMsg, 'IMG:') === 0) {
            $previewMsg = '📷 [Bild]';
        } elseif (strpos($previewMsg, 'AUDIO:') === 0) {
            $previewMsg = '🎙️ [Sprachnachricht]';
        } elseif (strpos($previewMsg, 'LOCATION:') === 0) {
            $previewMsg = '📍 [Standort]';
        } elseif (strpos($previewMsg, 'POLL:') === 0) {
            $previewMsg = '📊 [Abstimmung]';
        } elseif (strpos($previewMsg, 'ENC256:') === 0) {
            $previewMsg = '🔒 [Verschlüsselt]';
        } elseif (strlen($previewMsg) > 200) {
            $previewMsg = substr($previewMsg, 0, 200) . '...';
        }
        $encPreviewMsg = dbEncrypt($previewMsg);
        $stmtUpd = $conn->prepare("UPDATE `chat_groups` SET `last_message` = ?, `last_sender` = ?, `last_time` = ? WHERE `id` = ?");
        if ($stmtUpd) {
            $stmtUpd->bind_param("sssi", $encPreviewMsg, $encSenderName, $nowTime, $groupId);
            $stmtUpd->execute();
            $stmtUpd->close();
        }
    }

    return $inserted;
}

// Helper: Get user details (display_name, avatar, last_seen) from user table
function getUserDetailsFromDb($dbConn, $identifier) {
    if (empty($identifier)) return ['display_name' => '', 'avatar' => '', 'last_seen' => '', 'public_key' => '', 'email' => '', 'username' => ''];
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
                'public_key' => $pk
            ];
        }
        $stmt->close();
    }
    return ['display_name' => '', 'avatar' => '', 'last_seen' => '', 'public_key' => '', 'email' => '', 'username' => ''];
}

// Helper: Get user's display name or username
function getUserDisplayName($dbConn, $email) {
    $clean = strtolower(trim($email));
    $details = getUserDetailsFromDb($dbConn, $clean);
    if (!empty($details['display_name'])) return $details['display_name'];
    if (!empty($details['username'])) return $details['username'];
    return $email;
}

// Helper: Get user's role in group ('admin', 'co_admin', 'moderator', 'user', 'besucher')
function getUserRoleInGroup($dbConn, $groupId, $userEmail) {
    if (empty($userEmail)) return 'none';
    $aliases = resolveUserAliases($dbConn, $userEmail);
    $inSql = buildInClause($dbConn, $aliases);
    $gId = intval($groupId);

    $gRes = $dbConn->query("SELECT admin_email FROM `chat_groups` WHERE id = $gId LIMIT 1");
    if ($gRes && $gRow = $gRes->fetch_assoc()) {
        $adm = strtolower(trim($gRow['admin_email']));
        if (in_array($adm, $aliases)) {
            return 'admin';
        }
    }

    $res = $dbConn->query("SELECT role FROM `group_members` WHERE `group_id` = $gId AND LOWER(TRIM(`user_email`)) IN $inSql LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        $r = strtolower(trim($row['role']));
        if ($r === 'member' || empty($r)) return 'user';
        return $r;
    }
    return 'none';
}

// Helper: Check if user is admin of group
function isUserGroupAdmin($dbConn, $groupId, $userEmail) {
    return (getUserRoleInGroup($dbConn, $groupId, $userEmail) === 'admin');
}

// Helper: Permissions
function canUserInvite($role) {
    return in_array($role, ['admin', 'co_admin', 'moderator']);
}

function canUserKick($role) {
    return in_array($role, ['admin', 'co_admin']);
}

function canUserPost($role) {
    return ($role !== 'besucher' && $role !== 'none');
}

function getRoleLabel($role) {
    $map = [
        'admin' => '👑 Admin',
        'co_admin' => '⭐ Co-Admin',
        'moderator' => '🛡️ Moderator',
        'user' => '👤 User',
        'member' => '👤 User',
        'besucher' => '👁️ Besucher'
    ];
    return isset($map[$role]) ? $map[$role] : '👤 User';
}

// ============================================================================
// ACTION: CREATE GROUP
// Ersteller ist Admin (status='accepted'). Eingeladene Kontakte erhalten status='pending'.
// ============================================================================
if ($action === 'create_group') {
    $adminEmail = isset($_REQUEST['admin_email']) ? strtolower(trim($_REQUEST['admin_email'])) : (isset($jsonData['admin_email']) ? strtolower(trim($jsonData['admin_email'])) : '');
    $groupName = isset($_REQUEST['name']) ? trim($_REQUEST['name']) : (isset($jsonData['name']) ? trim($jsonData['name']) : '');
    $membersRaw = isset($_REQUEST['members']) ? $_REQUEST['members'] : (isset($jsonData['members']) ? $jsonData['members'] : '');

    if (empty($adminEmail) || empty($groupName)) {
        echo json_encode(["status" => "error", "message" => "Gruppenname und Admin-E-Mail sind erforderlich."]);
        exit;
    }

    $adminHash = hashLookup($adminEmail);
    $encGroupName = dbEncrypt($groupName);
    $stmt = $conn->prepare("INSERT INTO `chat_groups` (`name`, `admin_email`) VALUES (?, ?)");
    if (!$stmt) {
        echo json_encode(["status" => "error", "message" => "SQL-Fehler beim Erstellen der Gruppe: " . $conn->error]);
        exit;
    }
    $stmt->bind_param("ss", $encGroupName, $adminHash);
    $stmt->execute();
    $groupId = $stmt->insert_id;
    $stmt->close();

    // Add Admin as 'admin' with status 'accepted'
    $stmtAdmin = $conn->prepare("INSERT INTO `group_members` (`group_id`, `user_email`, `role`, `status`) VALUES (?, ?, 'admin', 'accepted')");
    if ($stmtAdmin) {
        $stmtAdmin->bind_param("is", $groupId, $adminHash);
        $stmtAdmin->execute();
        $stmtAdmin->close();
    }

    // Add invited members with status 'pending' (müssen erst bestätigen)
    $membersList = [];
    if (is_array($membersRaw)) {
        $membersList = $membersRaw;
    } elseif (is_string($membersRaw) && !empty($membersRaw)) {
        $decoded = json_decode($membersRaw, true);
        if (is_array($decoded)) {
            $membersList = $decoded;
        } else {
            $membersList = explode(',', $membersRaw);
        }
    }

    $stmtMem = $conn->prepare("INSERT INTO `group_members` (`group_id`, `user_email`, `role`, `status`) VALUES (?, ?, 'member', 'pending') ON DUPLICATE KEY UPDATE `status` = 'pending'");
    foreach ($membersList as $m) {
        $cleanM = strtolower(trim($m));
        $mHash = hashLookup($cleanM);
        if (!empty($cleanM) && $cleanM !== $adminEmail && $stmtMem) {
            $stmtMem->bind_param("is", $groupId, $mHash);
            $stmtMem->execute();
        }
    }
    if ($stmtMem) $stmtMem->close();

    // System welcome message
    $adminName = getUserDisplayName($conn, $adminEmail);
    $welcomeMsg = "Gruppe \"$groupName\" wurde von $adminName erstellt.";
    enqueueGroupMessage($conn, $groupId, 'system', 'System', $welcomeMsg, 1);

    echo json_encode([
        "status" => "success",
        "group_id" => $groupId,
        "name" => $groupName,
        "admin_email" => $adminEmail
    ]);
    exit;
}

// ============================================================================
// ACTION: SET MEMBER ROLE (Rechte im Gruppenchat verteilen: admin, co_admin, moderator, user, besucher)
// Nur der Admin darf Rollen vergeben!
// ============================================================================
if ($action === 'set_member_role') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $adminEmail = isset($_REQUEST['admin_email']) ? strtolower(trim($_REQUEST['admin_email'])) : (isset($jsonData['admin_email']) ? strtolower(trim($jsonData['admin_email'])) : '');
    $targetEmail = isset($_REQUEST['target_email']) ? strtolower(trim($_REQUEST['target_email'])) : (isset($jsonData['target_email']) ? strtolower(trim($jsonData['target_email'])) : '');
    $newRole = isset($_REQUEST['role']) ? strtolower(trim($_REQUEST['role'])) : (isset($jsonData['role']) ? strtolower(trim($jsonData['role'])) : '');

    if ($groupId <= 0 || empty($adminEmail) || empty($targetEmail) || empty($newRole)) {
        echo json_encode(["status" => "error", "message" => "group_id, admin_email, target_email und role sind erforderlich."]);
        exit;
    }

    if (!isUserGroupAdmin($conn, $groupId, $adminEmail)) {
        echo json_encode(["status" => "error", "message" => "Nur der Gruppen-Admin kann Rollen vergeben."]);
        exit;
    }

    $validRoles = ['admin', 'co_admin', 'moderator', 'user', 'besucher'];
    if (!in_array($newRole, $validRoles)) {
        echo json_encode(["status" => "error", "message" => "Ungültige Rolle. Erlaubt: admin, co_admin, moderator, user, besucher."]);
        exit;
    }

    $targetAliases = resolveUserAliases($conn, $targetEmail);
    $targetIn = buildInClause($conn, $targetAliases);

    // Inhaber darf nicht herabgestuft werden
    $resOwner = $conn->query("SELECT admin_email FROM `chat_groups` WHERE id = $groupId LIMIT 1");
    if ($resOwner && $oRow = $resOwner->fetch_assoc()) {
        $ownerAliases = resolveUserAliases($conn, $oRow['admin_email']);
        foreach ($targetAliases as $ta) {
            if (in_array($ta, $ownerAliases) && $newRole !== 'admin') {
                echo json_encode(["status" => "error", "message" => "Der Gruppeninhaber muss Admin bleiben."]);
                exit;
            }
        }
    }

    $escapedRole = $conn->real_escape_string($newRole);
    $conn->query("UPDATE `group_members` SET `role` = '$escapedRole' WHERE `group_id` = $groupId AND LOWER(TRIM(`user_email`)) IN $targetIn");

    $adminName = getUserDisplayName($conn, $adminEmail);
    $targetName = getUserDisplayName($conn, $targetEmail);
    $roleLabel = getRoleLabel($newRole);

    $sysMsg = "$adminName hat $targetName die Rolle \"$roleLabel\" zugewiesen.";
    enqueueGroupMessage($conn, $groupId, 'system', 'System', $sysMsg, 1);

    echo json_encode([
        "status" => "success",
        "message" => "Rolle von $targetName erfolgreich auf $roleLabel geändert.",
        "group_id" => $groupId,
        "target_email" => $targetEmail,
        "role" => $newRole
    ]);
    exit;
}

// ============================================================================
// ACTION: LIST GROUPS (für spezifischen Nutzer)
// Liefert:
// 1. "groups": Alle Gruppen, bei denen der Nutzer akzeptiert ist (status='accepted' oder role='admin')
// 2. "invites": Alle Einladungen, bei denen der Nutzer status='pending' hat
// ============================================================================
if ($action === 'list_groups') {
    $userEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');

    if (empty($userEmail)) {
        echo json_encode(["status" => "error", "message" => "user_email erforderlich."]);
        exit;
    }

    // Verify user exists in user table
    $uHash = (strlen($userEmail) === 64 && ctype_xdigit($userEmail)) ? $userEmail : hashLookup($userEmail);
    $chkUser = $conn->prepare("SELECT id FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
    if ($chkUser) {
        $chkUser->bind_param("ssss", $uHash, $uHash, $userEmail, $userEmail);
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

    $userAliases = resolveUserAliases($conn, $userEmail);
    $inSql = buildInClause($conn, $userAliases);

    // 1. Akzeptierte Gruppen
    $sqlGroups = "
        SELECT DISTINCT g.id, g.name, g.admin_email, g.created_at, g.avatar, gm.role, gm.status
        FROM `chat_groups` g
        INNER JOIN `group_members` gm ON g.id = gm.group_id
        WHERE LOWER(TRIM(gm.user_email)) IN $inSql AND (gm.status = 'accepted' OR gm.role = 'admin' OR gm.status IS NULL)
        ORDER BY g.id DESC
    ";

    $groups = [];
    $totalGroupUnread = 0;
    $res = $conn->query($sqlGroups);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $gId = (int)$row['id'];
            $myRole = strtolower(trim($row['role']));
            $isAdmin = in_array(strtolower(trim($row['admin_email'])), $userAliases);
            if ($isAdmin) {
                $myRole = 'admin';
            } elseif ($myRole === 'member' || empty($myRole)) {
                $myRole = 'user';
            }

            // Fetch member details
            $resMembers = $conn->query("
                SELECT gm.user_email, gm.role, gm.status
                FROM `group_members` gm
                WHERE gm.group_id = $gId
            ");

            $members = [];
            $acceptedCount = 0;
            if ($resMembers) {
                while ($mRow = $resMembers->fetch_assoc()) {
                    $mDetails = getUserDetailsFromDb($conn, $mRow['user_email']);
                    $trueMail = !empty($mDetails['email']) ? $mDetails['email'] : $mRow['user_email'];
                    $dName = !empty($mDetails['display_name']) ? $mDetails['display_name'] : (!empty($mDetails['username']) ? $mDetails['username'] : $trueMail);
                    $mRole = strtolower(trim($mRow['role']));
                    if (in_array(strtolower(trim($mRow['user_email'])), resolveUserAliases($conn, $row['admin_email']))) {
                        $mRole = 'admin';
                    } elseif ($mRole === 'member' || empty($mRole)) {
                        $mRole = 'user';
                    }
                    $mStatus = !empty($mRow['status']) ? $mRow['status'] : ($mRole === 'admin' ? 'accepted' : 'pending');
                    if ($mStatus === 'accepted') {
                        $acceptedCount++;
                    }
                    $members[] = [
                        "email" => $trueMail,
                        "display_name" => $dName,
                        "role" => $mRole,
                        "status" => $mStatus
                    ];
                }
            }

            // Fetch last message preview
            $resGInfo = $conn->query("SELECT last_message, last_sender, last_time FROM `chat_groups` WHERE id = $gId LIMIT 1");
            $lastMsg = "";
            $lastTime = "";
            if ($resGInfo && $gRow = $resGInfo->fetch_assoc()) {
                if (!empty($gRow['last_message'])) {
                    $decLastMsg = dbDecrypt($gRow['last_message']);
                    $decLastSender = !empty($gRow['last_sender']) ? dbDecrypt($gRow['last_sender']) : "";
                    $lastMsg = (!empty($decLastSender) ? $decLastSender . ": " : "") . $decLastMsg;
                    $lastTime = !empty($gRow['last_time']) ? $gRow['last_time'] : "";
                }
            }

            $adminDetails = getUserDetailsFromDb($conn, $row['admin_email']);
            $adminTrueMail = !empty($adminDetails['email']) ? $adminDetails['email'] : $row['admin_email'];

            // Zähle ungelesene Nachrichten in dieser Gruppe für den aktuellen Nutzer
            $resUnread = $conn->query("
                SELECT COUNT(*) as unread_cnt 
                FROM `group_messages_queue` 
                WHERE `group_id` = $gId 
                  AND LOWER(TRIM(`recipient_email`)) IN $inSql 
                  AND LOWER(TRIM(`sender_email`)) NOT IN $inSql
            ");
            $unreadCnt = ($resUnread && $uRow = $resUnread->fetch_assoc()) ? (int)$uRow['unread_cnt'] : 0;
            $totalGroupUnread += $unreadCnt;

            $groups[] = [
                "id" => $gId,
                "name" => dbDecrypt($row['name']),
                "admin_email" => $adminTrueMail,
                "admin_name" => getUserDisplayName($conn, $row['admin_email']),
                "avatar" => !empty($row['avatar']) ? $row['avatar'] : "",
                "is_admin" => $isAdmin,
                "user_role" => $myRole,
                "can_post" => canUserPost($myRole),
                "can_invite" => canUserInvite($myRole),
                "can_kick" => canUserKick($myRole),
                "can_manage" => ($myRole === 'admin'),
                "created_at" => $row['created_at'],
                "member_count" => $acceptedCount > 0 ? $acceptedCount : count($members),
                "total_members" => count($members),
                "members" => $members,
                "last_message" => $lastMsg,
                "last_time" => $lastTime,
                "unread_count" => $unreadCnt
            ];
        }
    }

    // 2. Offene Gruppeneinladungen (status = 'pending')
    $sqlInv = "
        SELECT DISTINCT g.id, g.name, g.admin_email, g.created_at, gm.joined_at
        FROM `chat_groups` g
        INNER JOIN `group_members` gm ON g.id = gm.group_id
        WHERE LOWER(TRIM(gm.user_email)) IN $inSql AND gm.status = 'pending' AND gm.role != 'admin'
        ORDER BY gm.id DESC
    ";

    $invites = [];
    $resInv = $conn->query($sqlInv);
    if ($resInv) {
        while ($iRow = $resInv->fetch_assoc()) {
            $gId = (int)$iRow['id'];
            $adminName = getUserDisplayName($conn, $iRow['admin_email']);
            $adminDetails = getUserDetailsFromDb($conn, $iRow['admin_email']);
            $adminTrueMail = !empty($adminDetails['email']) ? $adminDetails['email'] : $iRow['admin_email'];
            
            // Get member count for invited group
            $resCnt = $conn->query("SELECT COUNT(*) as cnt FROM `group_members` WHERE group_id = $gId AND (status = 'accepted' OR role = 'admin')");
            $c = ($resCnt && $cR = $resCnt->fetch_assoc()) ? (int)$cR['cnt'] : 1;

            $invites[] = [
                "id" => $gId,
                "group_id" => $gId,
                "name" => dbDecrypt($iRow['name']),
                "admin_email" => $adminTrueMail,
                "admin_name" => $adminName,
                "created_at" => $iRow['created_at'],
                "invited_at" => $iRow['joined_at'],
                "member_count" => $c
            ];
        }
    }

    echo json_encode([
        "status" => "success",
        "groups" => $groups,
        "invites" => $invites,
        "total_unread_messages" => $totalGroupUnread
    ]);
    exit;
}

// ============================================================================
// ACTION: ACCEPT GROUP INVITE
// ============================================================================
if ($action === 'accept_group_invite') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $userEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');

    if ($groupId <= 0 || empty($userEmail)) {
        echo json_encode(["status" => "error", "message" => "group_id und user_email erforderlich."]);
        exit;
    }

    $userAliases = resolveUserAliases($conn, $userEmail);
    $inSql = buildInClause($conn, $userAliases);
    $uHash = (strlen($userEmail) === 64 && ctype_xdigit($userEmail)) ? $userEmail : hashLookup($userEmail);

    // 1. Update any existing member row for this user in this group to 'accepted'
    $conn->query("UPDATE `group_members` SET `status` = 'accepted' WHERE `group_id` = $groupId AND LOWER(TRIM(`user_email`)) IN $inSql");

    // 2. Check if user row exists
    $chk = $conn->query("SELECT `role`, `status` FROM `group_members` WHERE `group_id` = $groupId AND LOWER(TRIM(`user_email`)) IN $inSql LIMIT 1");
    if (!$chk || $chk->num_rows === 0) {
        $conn->query("INSERT INTO `group_members` (`group_id`, `user_email`, `role`, `status`) VALUES ($groupId, '" . $conn->real_escape_string($uHash) . "', 'member', 'accepted') ON DUPLICATE KEY UPDATE `status` = 'accepted'");
    }

    $userName = getUserDisplayName($conn, $userEmail);
    $joinMsg = "$userName ist der Gruppe beigetreten.";
    enqueueGroupMessage($conn, $groupId, 'system', 'System', $joinMsg, 1);

    echo json_encode(["status" => "success", "message" => "Einladung erfolgreich angenommen.", "group_id" => $groupId]);
    exit;
}

// ============================================================================
// ACTION: REJECT GROUP INVITE
// ============================================================================
if ($action === 'reject_group_invite') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $userEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');

    if ($groupId <= 0 || empty($userEmail)) {
        echo json_encode(["status" => "error", "message" => "group_id und user_email erforderlich."]);
        exit;
    }

    $userAliases = resolveUserAliases($conn, $userEmail);
    $inSql = buildInClause($conn, $userAliases);

    $conn->query("DELETE FROM `group_members` WHERE `group_id` = $groupId AND LOWER(TRIM(`user_email`)) IN $inSql AND `status` = 'pending'");

    echo json_encode(["status" => "success", "message" => "Einladung abgelehnt.", "group_id" => $groupId]);
    exit;
}

// ============================================================================
// ACTION: INVITE MEMBER (nachträglich in bestehende Gruppe einladen)
// Erlaubt für: Admin, Co-Admin, Moderator
// ============================================================================
if ($action === 'invite_member') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $adminEmail = isset($_REQUEST['admin_email']) ? strtolower(trim($_REQUEST['admin_email'])) : (isset($jsonData['admin_email']) ? strtolower(trim($jsonData['admin_email'])) : '');
    $membersRaw = isset($_REQUEST['members']) ? $_REQUEST['members'] : (isset($jsonData['members']) ? $jsonData['members'] : (isset($_REQUEST['target_email']) ? $_REQUEST['target_email'] : ''));

    if ($groupId <= 0 || empty($adminEmail) || empty($membersRaw)) {
        echo json_encode(["status" => "error", "message" => "group_id, admin_email und members erforderlich."]);
        exit;
    }

    // Darf eingeladen werden von Admin, Co-Admin oder Moderator
    $callerRole = getUserRoleInGroup($conn, $groupId, $adminEmail);
    if (!canUserInvite($callerRole)) {
        echo json_encode(["status" => "error", "message" => "Nur Admins, Co-Admins und Moderatoren können neue Mitglieder einladen."]);
        exit;
    }

    $membersList = [];
    if (is_array($membersRaw)) {
        $membersList = $membersRaw;
    } elseif (is_string($membersRaw)) {
        $decoded = json_decode($membersRaw, true);
        if (is_array($decoded)) {
            $membersList = $decoded;
        } else {
            $membersList = explode(',', $membersRaw);
        }
    }

    $adminAliases = resolveUserAliases($conn, $adminEmail);
    $adminName = getUserDisplayName($conn, $adminEmail);
    $invitedCount = 0;

    $stmtMem = $conn->prepare("INSERT INTO `group_members` (`group_id`, `user_email`, `role`, `status`) VALUES (?, ?, 'member', 'pending') ON DUPLICATE KEY UPDATE `status` = IF(`status` = 'accepted', 'accepted', 'pending')");

    foreach ($membersList as $m) {
        $cleanM = strtolower(trim($m));
        if (!empty($cleanM) && !in_array($cleanM, $adminAliases)) {
            $mHash = (strlen($cleanM) === 64 && ctype_xdigit($cleanM)) ? $cleanM : hashLookup($cleanM);
            if ($stmtMem) {
                $stmtMem->bind_param("is", $groupId, $mHash);
                $stmtMem->execute();
            }
            $invitedCount++;
        }
    }

    if ($stmtMem) $stmtMem->close();

    echo json_encode([
        "status" => "success",
        "message" => "$invitedCount Einladung(en) versendet.",
        "group_id" => $groupId
    ]);
    exit;
}

// ============================================================================
// ACTION: REMOVE MEMBER (Mitglied entfernen)
// Erlaubt für:
// - Admin: darf alle entfernen (außer sich selbst / Inhaber)
// - Co-Admin: darf User und Besucher entfernen (aber keine Admins oder Co-Admins)
// ============================================================================
if ($action === 'remove_member') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $adminEmail = isset($_REQUEST['admin_email']) ? strtolower(trim($_REQUEST['admin_email'])) : (isset($jsonData['admin_email']) ? strtolower(trim($jsonData['admin_email'])) : '');
    $targetEmail = isset($_REQUEST['target_email']) ? strtolower(trim($_REQUEST['target_email'])) : (isset($jsonData['target_email']) ? strtolower(trim($jsonData['target_email'])) : '');

    if ($groupId <= 0 || empty($adminEmail) || empty($targetEmail)) {
        echo json_encode(["status" => "error", "message" => "group_id, admin_email und target_email erforderlich."]);
        exit;
    }

    $callerRole = getUserRoleInGroup($conn, $groupId, $adminEmail);
    if (!canUserKick($callerRole)) {
        echo json_encode(["status" => "error", "message" => "Nur Admins und Co-Admins können Mitglieder entfernen."]);
        exit;
    }

    $adminAliases = resolveUserAliases($conn, $adminEmail);
    $targetAliases = resolveUserAliases($conn, $targetEmail);
    $targetIn = buildInClause($conn, $targetAliases);

    foreach ($targetAliases as $ta) {
        if (in_array($ta, $adminAliases)) {
            echo json_encode(["status" => "error", "message" => "Du kannst dich nicht selbst entfernen. Nutze 'Gruppe verlassen'."]);
            exit;
        }
    }

    $targetRole = getUserRoleInGroup($conn, $groupId, $targetEmail);
    if ($callerRole === 'co_admin' && ($targetRole === 'admin' || $targetRole === 'co_admin')) {
        echo json_encode(["status" => "error", "message" => "Co-Admins können nur User und Besucher entfernen."]);
        exit;
    }

    $resOwner = $conn->query("SELECT admin_email FROM `chat_groups` WHERE id = $groupId LIMIT 1");
    if ($resOwner && $oRow = $resOwner->fetch_assoc()) {
        $ownerAliases = resolveUserAliases($conn, $oRow['admin_email']);
        foreach ($targetAliases as $ta) {
            if (in_array($ta, $ownerAliases)) {
                echo json_encode(["status" => "error", "message" => "Der Gruppeninhaber kann nicht entfernt werden."]);
                exit;
            }
        }
    }

    $targetName = getUserDisplayName($conn, $targetEmail);
    $adminName = getUserDisplayName($conn, $adminEmail);

    $conn->query("DELETE FROM `group_members` WHERE `group_id` = $groupId AND LOWER(TRIM(`user_email`)) IN $targetIn");
    $conn->query("DELETE FROM `group_messages_queue` WHERE `group_id` = $groupId AND LOWER(TRIM(`recipient_email`)) IN $targetIn");

    // Systemnachricht in der Gruppe
    $removeMsg = "$targetName wurde von $adminName aus der Gruppe entfernt.";
    enqueueGroupMessage($conn, $groupId, 'system', 'System', $removeMsg, 1);

    echo json_encode([
        "status" => "success",
        "message" => "$targetName wurde aus der Gruppe entfernt.",
        "group_id" => $groupId
    ]);
    exit;
}

// ============================================================================
// ACTION: RENAME GROUP (Gruppennamen ändern, NUR der Admin!)
// ============================================================================
if ($action === 'rename_group') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $adminEmail = isset($_REQUEST['admin_email']) ? strtolower(trim($_REQUEST['admin_email'])) : (isset($jsonData['admin_email']) ? strtolower(trim($jsonData['admin_email'])) : '');
    $newName = isset($_REQUEST['name']) ? trim($_REQUEST['name']) : (isset($jsonData['name']) ? trim($jsonData['name']) : '');

    if ($groupId <= 0 || empty($adminEmail) || empty($newName)) {
        echo json_encode(["status" => "error", "message" => "group_id, admin_email und name erforderlich."]);
        exit;
    }

    // Nur der Admin darf umbenennen
    if (!isUserGroupAdmin($conn, $groupId, $adminEmail)) {
        echo json_encode(["status" => "error", "message" => "Nur der Gruppen-Admin kann die Gruppe umbenennen."]);
        exit;
    }

    $encNewName = dbEncrypt($newName);
    $stmt = $conn->prepare("UPDATE `chat_groups` SET `name` = ? WHERE `id` = ?");
    if ($stmt) {
        $stmt->bind_param("si", $encNewName, $groupId);
        $stmt->execute();
        $stmt->close();

        // Systemnachricht
        $adminName = getUserDisplayName($conn, $adminEmail);
        $renameMsg = "$adminName hat den Gruppennamen zu \"$newName\" geändert.";
        enqueueGroupMessage($conn, $groupId, 'system', 'System', $renameMsg, 1);

        echo json_encode([
            "status" => "success",
            "group_id" => $groupId,
            "new_name" => $newName,
            "message" => "Gruppenname erfolgreich geändert."
        ]);
        exit;
    } else {
        echo json_encode(["status" => "error", "message" => "SQL-Fehler: " . $conn->error]);
        exit;
    }
}

// ============================================================================
// ACTION: SET GROUP AVATAR (Gruppenbild setzen, NUR der Admin!)
// ============================================================================
if ($action === 'set_group_avatar') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $adminEmail = isset($_REQUEST['admin_email']) ? strtolower(trim($_REQUEST['admin_email'])) : (isset($jsonData['admin_email']) ? strtolower(trim($jsonData['admin_email'])) : '');
    $avatarData = isset($_POST['avatar']) ? trim($_POST['avatar']) : (isset($jsonData['avatar']) ? trim($jsonData['avatar']) : (isset($_REQUEST['avatar']) ? trim($_REQUEST['avatar']) : ''));

    if ($groupId <= 0 || empty($adminEmail)) {
        echo json_encode(["status" => "error", "message" => "group_id und admin_email erforderlich."]);
        exit;
    }

    // Nur der Admin darf das Gruppenbild ändern
    if (!isUserGroupAdmin($conn, $groupId, $adminEmail)) {
        echo json_encode(["status" => "error", "message" => "Nur der Gruppen-Admin kann das Gruppenbild ändern."]);
        exit;
    }

    $stmt = $conn->prepare("UPDATE `chat_groups` SET `avatar` = ? WHERE `id` = ?");
    if ($stmt) {
        $stmt->bind_param("si", $avatarData, $groupId);
        $stmt->execute();
        $stmt->close();

        // Systemnachricht in die Gruppe
        $adminName = getUserDisplayName($conn, $adminEmail);
        $actMsg = empty($avatarData) ? "$adminName hat das Gruppenbild entfernt." : "$adminName hat das Gruppenbild aktualisiert.";
        enqueueGroupMessage($conn, $groupId, 'system', 'System', $actMsg, 1);

        echo json_encode([
            "status" => "success",
            "group_id" => $groupId,
            "message" => "Gruppenbild erfolgreich aktualisiert."
        ]);
        exit;
    } else {
        echo json_encode(["status" => "error", "message" => "SQL-Fehler: " . $conn->error]);
        exit;
    }
}

// ============================================================================
// ACTION: LEAVE OR DELETE GROUP
// Benutzeranforderung:
// "nur wenn der admin die gruppe verlaesst wird die gruppe geloescht"
// ============================================================================
if ($action === 'leave_group' || $action === 'delete_group') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $userEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');

    if ($groupId <= 0 || empty($userEmail)) {
        echo json_encode(["status" => "error", "message" => "group_id und user_email erforderlich."]);
        exit;
    }

    $isAdmin = isUserGroupAdmin($conn, $groupId, $userEmail);

    if ($isAdmin || $action === 'delete_group') {
        // NUR WENN DER ADMIN DIE GRUPPE VERLÄSST: Gruppe komplett löschen!
        $conn->query("DELETE FROM `group_messages_queue` WHERE `group_id` = $groupId");
        $conn->query("DELETE FROM `group_messages` WHERE `group_id` = $groupId");
        $conn->query("DELETE FROM `group_members` WHERE `group_id` = $groupId");
        $conn->query("DELETE FROM `chat_groups` WHERE `id` = $groupId");

        echo json_encode([
            "status" => "success",
            "action" => "group_deleted",
            "message" => "Da du der Admin warst, wurde die Gruppe vollständig aufgelöst und gelöscht."
        ]);
        exit;
    } else {
        // NORMALER KONTAKT / MITGLIED VERLÄSST DIE GRUPPE:
        // Nur dieses Mitglied entfernen, Gruppe bleibt für alle anderen bestehen!
        $userAliases = resolveUserAliases($conn, $userEmail);
        $userIn = buildInClause($conn, $userAliases);

        $conn->query("DELETE FROM `group_members` WHERE `group_id` = $groupId AND LOWER(TRIM(`user_email`)) IN $userIn");

        // Systemnachricht im Chat hinterlegen
        $userName = getUserDisplayName($conn, $userEmail);
        $leaveMsg = "$userName hat die Gruppe verlassen.";
        enqueueGroupMessage($conn, $groupId, 'system', 'System', $leaveMsg, 1);

        // Ausstehende Nachrichten für den ausgetretenen Nutzer löschen
        $conn->query("DELETE FROM `group_messages_queue` WHERE `group_id` = $groupId AND LOWER(TRIM(`recipient_email`)) IN $userIn");

        echo json_encode([
            "status" => "success",
            "action" => "member_left",
            "message" => "Du hast die Gruppe verlassen."
        ]);
        exit;
    }
}

// ============================================================================
// ACTION: SEND GROUP MESSAGE
// Prüft, ob Sender Mitglied ist UND die Einladung angenommen hat (status='accepted')
// ============================================================================
if ($action === 'send_message') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $senderEmail = isset($_REQUEST['sender_email']) ? strtolower(trim($_REQUEST['sender_email'])) : (isset($jsonData['sender_email']) ? strtolower(trim($jsonData['sender_email'])) : '');
    $senderName = isset($_REQUEST['sender_name']) ? trim($_REQUEST['sender_name']) : (isset($jsonData['sender_name']) ? trim($jsonData['sender_name']) : '');
    $msgText = isset($_REQUEST['message']) ? trim($_REQUEST['message']) : (isset($jsonData['message']) ? trim($jsonData['message']) : '');

    if ($groupId <= 0 || empty($senderEmail) || empty($msgText)) {
        echo json_encode(["status" => "error", "message" => "group_id, sender_email und message sind erforderlich."]);
        exit;
    }

    // Prüfe ob Gruppe noch existiert
    $resGroup = $conn->query("SELECT id, admin_email FROM `chat_groups` WHERE id = $groupId LIMIT 1");
    if (!$resGroup || $resGroup->num_rows === 0) {
        echo json_encode(["status" => "error", "error_code" => "group_deleted", "message" => "Die Gruppe existiert nicht mehr."]);
        exit;
    }
    $gInfo = $resGroup->fetch_assoc();

    // Prüfe ob Sender Mitglied der Gruppe ist und ob die Einladung bestätigt wurde
    $senderAliases = resolveUserAliases($conn, $senderEmail);
    $senderIn = buildInClause($conn, $senderAliases);
    $isAdmin = false;
    $ownerAliases = resolveUserAliases($conn, $gInfo['admin_email']);
    foreach ($senderAliases as $sa) {
        if (in_array($sa, $ownerAliases)) {
            $isAdmin = true;
            break;
        }
    }

    $cRes = $conn->query("SELECT role, status FROM `group_members` WHERE `group_id` = $groupId AND LOWER(TRIM(`user_email`)) IN $senderIn LIMIT 1");
    if ((!$cRes || $cRes->num_rows === 0) && !$isAdmin) {
        echo json_encode(["status" => "error", "message" => "Du bist kein Mitglied dieser Gruppe."]);
        exit;
    }

    $senderRole = $isAdmin ? 'admin' : 'user';
    if ($cRes && $mRow = $cRes->fetch_assoc()) {
        $senderRole = strtolower(trim($mRow['role']));
        if ($senderRole === 'member' || empty($senderRole)) $senderRole = 'user';
        if ($isAdmin) $senderRole = 'admin';

        if (!$isAdmin && $mRow['status'] === 'pending') {
            echo json_encode(["status" => "error", "message" => "Du musst die Einladung erst bestätigen, um Nachrichten zu schreiben."]);
            exit;
        }

        if ($senderRole === 'besucher') {
            echo json_encode(["status" => "error", "message" => "Besucher haben nur Lesezugriff und können keine Nachrichten senden."]);
            exit;
        }
    }

    if (empty($senderName)) {
        $senderName = getUserDisplayName($conn, $senderEmail);
    }

    $enqueuedCount = enqueueGroupMessage($conn, $groupId, $senderEmail, $senderName, $msgText, 0);

    echo json_encode([
        "status" => "success",
        "message_id" => time(),
        "group_id" => $groupId,
        "sender_email" => $senderEmail,
        "sender_name" => $senderName,
        "time" => date("H:i"),
        "enqueued_count" => $enqueuedCount
    ]);
    exit;
}

// ============================================================================
// ACTION: GET GROUP MESSAGES
// ============================================================================
if ($action === 'get_messages') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $userEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');
    $lastId = isset($_REQUEST['last_id']) ? intval($_REQUEST['last_id']) : 0;

    if ($groupId <= 0 || empty($userEmail)) {
        echo json_encode(["status" => "error", "message" => "group_id und user_email erforderlich."]);
        exit;
    }

    // Verify user exists in user table
    $uHash = (strlen($userEmail) === 64 && ctype_xdigit($userEmail)) ? $userEmail : hashLookup($userEmail);
    $chkUser = $conn->prepare("SELECT id FROM `user` WHERE email_hash = ? OR username_hash = ? OR LOWER(TRIM(email)) = ? OR LOWER(TRIM(username)) = ? LIMIT 1");
    if ($chkUser) {
        $chkUser->bind_param("ssss", $uHash, $uHash, $userEmail, $userEmail);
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

    // Prüfe ob Gruppe noch existiert
    $resGroup = $conn->query("SELECT id, name, admin_email FROM `chat_groups` WHERE id = $groupId LIMIT 1");
    if (!$resGroup || $resGroup->num_rows === 0) {
        echo json_encode([
            "status" => "group_deleted",
            "message" => "Die Gruppe wurde aufgelöst oder existiert nicht mehr."
        ]);
        exit;
    }
    $gInfo = $resGroup->fetch_assoc();

    $userAliases = resolveUserAliases($conn, $userEmail);
    $userIn = buildInClause($conn, $userAliases);
    $isAdmin = false;
    $ownerAliases = resolveUserAliases($conn, $gInfo['admin_email']);
    foreach ($userAliases as $ua) {
        if (in_array($ua, $ownerAliases)) {
            $isAdmin = true;
            break;
        }
    }

    $mRes = $conn->query("SELECT role, status FROM `group_members` WHERE `group_id` = $groupId AND LOWER(TRIM(`user_email`)) IN $userIn LIMIT 1");
    if ((!$mRes || $mRes->num_rows === 0) && !$isAdmin) {
        echo json_encode([
            "status" => "group_deleted",
            "message" => "Du bist kein Mitglied dieser Gruppe mehr."
        ]);
        exit;
    }

    $callerRole = $isAdmin ? 'admin' : 'user';
    if ($mRes && $mRow = $mRes->fetch_assoc()) {
        $callerRole = strtolower(trim($mRow['role']));
        if ($callerRole === 'member' || empty($callerRole)) $callerRole = 'user';
        if ($isAdmin) $callerRole = 'admin';

        if (!$isAdmin && $mRow['status'] === 'pending') {
            echo json_encode([
                "status" => "pending_invite",
                "message" => "Du hast die Einladung zu dieser Gruppe noch nicht angenommen."
            ]);
            exit;
        }
    }

    // Fetch queued messages for this user in this group (Postfach-Modell)
    $sqlMsg = "
        SELECT id, sender_email, sender_name, message, is_system, DATE_FORMAT(created_at, '%H:%i') as time
        FROM `group_messages_queue`
        WHERE `group_id` = $groupId AND LOWER(TRIM(`recipient_email`)) IN $userIn
        ORDER BY id ASC
    ";
    $resMsg = $conn->query($sqlMsg);

    $messages = [];
    $delIds = [];
    if ($resMsg) {
        while ($row = $resMsg->fetch_assoc()) {
            $isMe = in_array(strtolower(trim($row['sender_email'])), $userAliases);
            $isSys = ($row['is_system'] == 1 || $row['sender_email'] === 'system');
            $decSender = dbDecrypt($row['sender_name']);
            $decText = dbDecrypt($row['message']);
            $messages[] = [
                "id" => (int)$row['id'],
                "sender_email" => $row['sender_email'],
                "sender_name" => $decSender,
                "message" => $decText,
                "text" => $decText,
                "time" => $row['time'],
                "is_me" => $isMe,
                "is_system" => $isSys
            ];
            $delIds[] = (int)$row['id'];
        }
    }

    // SOFORT NACH ABHOLUNG: Lösche die empfangenen Nachrichten aus dem Postfach dieses Nutzers!
    if (!empty($delIds)) {
        $idList = implode(',', $delIds);
        $conn->query("DELETE FROM `group_messages_queue` WHERE `id` IN ($idList) AND LOWER(TRIM(`recipient_email`)) IN $userIn");
    }

    // Wenn alle Nachrichten der Gruppe abgeholt wurden, System-Meldungen aus chat_groups rückstandslos bereinigen
    $chkRemaining = $conn->query("SELECT COUNT(*) as cnt FROM `group_messages_queue` WHERE `group_id` = $groupId");
    if ($chkRemaining && $rRow = $chkRemaining->fetch_assoc()) {
        if ((int)$rRow['cnt'] === 0) {
            $conn->query("UPDATE `chat_groups` SET `last_message` = NULL, `last_sender` = NULL, `last_time` = NULL WHERE `id` = $groupId AND `last_sender` = 'System'");
        }
    }

    // Housekeeping: Automatische Bereinigung von Nachrichten, die nach 14 Tagen immer noch nicht abgeholt wurden
    $conn->query("DELETE FROM `group_messages_queue` WHERE `created_at` < NOW() - INTERVAL 14 DAY");

    // Fetch member list with details
    $resMembers = $conn->query("
        SELECT gm.user_email, gm.role, gm.status
        FROM `group_members` gm
        WHERE gm.group_id = $groupId
    ");

    $members = [];
    $acceptedCnt = 0;
    if ($resMembers) {
        while ($mRow = $resMembers->fetch_assoc()) {
            $mDetails = getUserDetailsFromDb($conn, $mRow['user_email']);
            $trueMail = !empty($mDetails['email']) ? $mDetails['email'] : $mRow['user_email'];
            $dName = !empty($mDetails['display_name']) ? $mDetails['display_name'] : (!empty($mDetails['username']) ? $mDetails['username'] : $trueMail);
            $mRole = strtolower(trim($mRow['role']));
            if (strtolower(trim($gInfo['admin_email'])) === strtolower(trim($mRow['user_email'])) || strtolower(trim($gInfo['admin_email'])) === hashLookup($trueMail)) {
                $mRole = 'admin';
            } elseif ($mRole === 'member' || empty($mRole)) {
                $mRole = 'user';
            }
            $mStatus = !empty($mRow['status']) ? $mRow['status'] : ($mRole === 'admin' ? 'accepted' : 'pending');
            if ($mStatus === 'accepted') $acceptedCnt++;
            $members[] = [
                "email" => $trueMail,
                "display_name" => $dName,
                "role" => $mRole,
                "status" => $mStatus
            ];
        }
    }

    $adminDetails = getUserDetailsFromDb($conn, $gInfo['admin_email']);
    $adminTrueMail = !empty($adminDetails['email']) ? $adminDetails['email'] : $gInfo['admin_email'];

    echo json_encode([
        "status" => "success",
        "group_id" => $groupId,
        "group_name" => dbDecrypt($gInfo['name']),
        "admin_email" => $adminTrueMail,
        "is_admin" => $isAdmin,
        "user_role" => $callerRole,
        "can_post" => canUserPost($callerRole),
        "can_invite" => canUserInvite($callerRole),
        "can_kick" => canUserKick($callerRole),
        "can_manage" => ($callerRole === 'admin'),
        "member_count" => $acceptedCnt > 0 ? $acceptedCnt : count($members),
        "total_members" => count($members),
        "members" => $members,
        "messages" => $messages
    ]);
    exit;
}

// ============================================================================
// ACTION: CLEAR GROUP MESSAGES (Verlauf leeren, nur Gruppen-Admin)
// ============================================================================
if ($action === 'clear_group_messages') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $userEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');

    if ($groupId <= 0 || empty($userEmail)) {
        echo json_encode(["status" => "error", "message" => "group_id und user_email erforderlich."]);
        exit;
    }

    if (!isUserGroupAdmin($conn, $groupId, $userEmail)) {
        echo json_encode(["status" => "error", "message" => "Nur der Gruppen-Admin kann den Chatverlauf der Gruppe auf dem Server löschen."]);
        exit;
    }

    $conn->query("DELETE FROM `group_messages_queue` WHERE `group_id` = $groupId");
    $conn->query("DELETE FROM `group_messages` WHERE `group_id` = $groupId");
    $conn->query("UPDATE `chat_groups` SET `last_message` = NULL, `last_sender` = NULL, `last_time` = NULL WHERE `id` = $groupId");

    $adminName = getUserDisplayName($conn, $userEmail);
    $sysMsg = "$adminName hat den Chatverlauf der Gruppe geleert.";
    enqueueGroupMessage($conn, $groupId, 'system', 'System', $sysMsg, 1);

    echo json_encode([
        "status" => "success",
        "message" => "Gruppen-Chatverlauf erfolgreich gelöscht.",
        "group_id" => $groupId
    ]);
    exit;
}

// ============================================================================
// ACTION: RESTORE GROUP MESSAGES (Verlauf aus Backup wiederherstellen, nur Admin)
// ============================================================================
if ($action === 'restore_group_messages') {
    $groupId = isset($_REQUEST['group_id']) ? intval($_REQUEST['group_id']) : (isset($jsonData['group_id']) ? intval($jsonData['group_id']) : 0);
    $userEmail = isset($_REQUEST['user_email']) ? strtolower(trim($_REQUEST['user_email'])) : (isset($jsonData['user_email']) ? strtolower(trim($jsonData['user_email'])) : '');
    $messagesRaw = isset($_REQUEST['messages']) ? $_REQUEST['messages'] : (isset($jsonData['messages']) ? $jsonData['messages'] : null);

    if ($groupId <= 0 || empty($userEmail) || empty($messagesRaw)) {
        echo json_encode(["status" => "error", "message" => "group_id, user_email und messages erforderlich."]);
        exit;
    }

    if (!isUserGroupAdmin($conn, $groupId, $userEmail)) {
        echo json_encode(["status" => "error", "message" => "Nur der Gruppen-Admin kann Backups in die Gruppe importieren."]);
        exit;
    }

    $msgs = is_array($messagesRaw) ? $messagesRaw : json_decode($messagesRaw, true);
    if (!is_array($msgs)) {
        echo json_encode(["status" => "error", "message" => "Ungültiges Nachrichten-Format."]);
        exit;
    }

    $inserted = 0;
    foreach ($msgs as $m) {
        $text = isset($m['text']) ? trim($m['text']) : (isset($m['message']) ? trim($m['message']) : (isset($m['content']) ? trim($m['content']) : ''));
        if (empty($text)) continue;

        $senderEmail = isset($m['sender_email']) ? strtolower(trim($m['sender_email'])) : (isset($m['sender']) && strpos($m['sender'], '@') !== false ? strtolower(trim($m['sender'])) : $userEmail);
        $senderName = isset($m['sender_name']) ? trim($m['sender_name']) : (isset($m['sender']) ? trim($m['sender']) : getUserDisplayName($conn, $senderEmail));

        enqueueGroupMessage($conn, $groupId, $senderEmail, $senderName, $text, 0);
        $inserted++;
    }

    $adminName = getUserDisplayName($conn, $userEmail);
    $sysMsg = "$adminName hat ein Chat-Backup wiederhergestellt ($inserted Nachrichten importiert).";
    enqueueGroupMessage($conn, $groupId, 'system', 'System', $sysMsg, 1);

    echo json_encode([
        "status" => "success",
        "message" => "$inserted Nachrichten erfolgreich wiederhergestellt.",
        "imported_count" => $inserted,
        "group_id" => $groupId
    ]);
    exit;
}

echo json_encode(["status" => "error", "message" => "Ungültige Aktion."]);
$conn->close();
?>