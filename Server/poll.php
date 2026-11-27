<?php
// ============================================================================
// ZeroFyle v2.4.0 - Polls & Voting Bridge (poll.php)
// MySQL Host: 10.35.47.64
// Database:   k476178_zerofyle
// Tables:     polls, poll_votes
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

// Auto-create poll tables
try {
    $conn->query("CREATE TABLE IF NOT EXISTS `polls` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `poll_id` VARCHAR(64) NOT NULL UNIQUE,
        `question` TEXT NOT NULL,
        `options` MEDIUMTEXT NOT NULL,
        `creator` VARCHAR(120) NOT NULL,
        `chat_type` VARCHAR(20) DEFAULT 'direct',
        `group_id` INT DEFAULT 0,
        `total_expected` INT DEFAULT 2,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_poll_id` (`poll_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (Throwable $e) {}

try { @$conn->query("ALTER TABLE `polls` MODIFY `question` TEXT NOT NULL"); } catch (Throwable $e) {}
try { @$conn->query("ALTER TABLE `polls` MODIFY `options` MEDIUMTEXT NOT NULL"); } catch (Throwable $e) {}

try { @$conn->query("ALTER TABLE `polls` ADD `chat_type` VARCHAR(20) DEFAULT 'direct'"); } catch (Throwable $e) {}
try { @$conn->query("ALTER TABLE `polls` ADD `group_id` INT DEFAULT 0"); } catch (Throwable $e) {}
try { @$conn->query("ALTER TABLE `polls` ADD `total_expected` INT DEFAULT 2"); } catch (Throwable $e) {}

try {
    $conn->query("CREATE TABLE IF NOT EXISTS `deleted_polls` (
        `poll_id` VARCHAR(64) PRIMARY KEY,
        `deleted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (Throwable $e) {}

try {
    $conn->query("CREATE TABLE IF NOT EXISTS `poll_votes` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `poll_id` VARCHAR(64) NOT NULL,
        `user_email` VARCHAR(120) NOT NULL,
        `option_index` INT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `unique_poll_user` (`poll_id`, `user_email`),
        INDEX `idx_poll_votes` (`poll_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (Throwable $e) {}

// Read parameters
$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);

$action = isset($_POST['action']) ? trim($_POST['action']) : (isset($jsonData['action']) ? trim($jsonData['action']) : (isset($_GET['action']) ? trim($_GET['action']) : ''));
$pollId = isset($_POST['poll_id']) ? trim($_POST['poll_id']) : (isset($jsonData['poll_id']) ? trim($jsonData['poll_id']) : (isset($_GET['poll_id']) ? trim($_GET['poll_id']) : ''));
$userEmail = isset($_POST['user_email']) ? trim($_POST['user_email']) : (isset($jsonData['user_email']) ? trim($jsonData['user_email']) : (isset($_GET['user_email']) ? trim($_GET['user_email']) : ''));
$optionIndex = isset($_POST['option_index']) ? $_POST['option_index'] : (isset($jsonData['option_index']) ? $jsonData['option_index'] : (isset($_GET['option_index']) ? $_GET['option_index'] : null));

// ----------------------------------------------------------------------------
// 1. ACTION: SAVE POLL DEFINITION
// ----------------------------------------------------------------------------
if ($action === 'save_poll' || $action === 'create') {
    $question = isset($_POST['question']) ? trim($_POST['question']) : (isset($jsonData['question']) ? trim($jsonData['question']) : (isset($_GET['question']) ? trim($_GET['question']) : ''));
    $optionsRaw = isset($_POST['options']) ? $_POST['options'] : (isset($jsonData['options']) ? $jsonData['options'] : (isset($_GET['options']) ? $_GET['options'] : null));
    $creator = isset($_POST['creator']) ? trim($_POST['creator']) : (isset($jsonData['creator']) ? trim($jsonData['creator']) : (isset($_GET['creator']) ? trim($_GET['creator']) : $userEmail));
    $chatType = isset($_POST['chat_type']) ? trim($_POST['chat_type']) : (isset($jsonData['chat_type']) ? trim($jsonData['chat_type']) : (isset($_GET['chat_type']) ? trim($_GET['chat_type']) : 'direct'));
    $groupId = isset($_POST['group_id']) ? (int)$_POST['group_id'] : (isset($jsonData['group_id']) ? (int)$jsonData['group_id'] : (isset($_GET['group_id']) ? (int)$_GET['group_id'] : 0));

    if (empty($pollId) || empty($question)) {
        echo json_encode(['status' => 'error', 'message' => 'Ungültige Abstimmungs-Parameter.']);
        $conn->close();
        exit;
    }

    $totalExpected = 2; // Standard: 2 Teilnehmer im Direkt-Chat
    if ($chatType === 'group' && $groupId > 0) {
        $stmtG = $conn->prepare("SELECT COUNT(*) FROM `group_members` WHERE `group_id` = ? AND `status` = 'accepted'");
        if ($stmtG) {
            $stmtG->bind_param("i", $groupId);
            $stmtG->execute();
            $stmtG->bind_result($gMemberCount);
            if ($stmtG->fetch() && $gMemberCount > 0) {
                $totalExpected = max(2, (int)$gMemberCount);
            }
            $stmtG->close();
        }
    }

    $optJson = is_array($optionsRaw) ? json_encode($optionsRaw, JSON_UNESCAPED_UNICODE) : (is_string($optionsRaw) ? $optionsRaw : '[]');

    $encQuestion = dbEncrypt($question);
    $encOptions = dbEncrypt($optJson);
    $creatorHash = hashLookup($creator);

    $stmt = $conn->prepare("INSERT INTO `polls` (`poll_id`, `question`, `options`, `creator`, `chat_type`, `group_id`, `total_expected`) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE `question` = VALUES(`question`), `options` = VALUES(`options`), `chat_type` = VALUES(`chat_type`), `group_id` = VALUES(`group_id`), `total_expected` = VALUES(`total_expected`)");
    if ($stmt) {
        $stmt->bind_param("sssssii", $pollId, $encQuestion, $encOptions, $creatorHash, $chatType, $groupId, $totalExpected);
        $stmt->execute();
        $stmt->close();
    }

    echo json_encode([
        'status' => 'success',
        'poll_id' => $pollId,
        'total_expected' => $totalExpected,
        'message' => 'Abstimmung gespeichert.'
    ]);
    $conn->close();
    exit;
}

// ----------------------------------------------------------------------------
// 2. ACTION: VOTE
// ----------------------------------------------------------------------------
if ($action === 'vote') {
    if (empty($pollId) || empty($userEmail) || $optionIndex === null) {
        echo json_encode(['status' => 'error', 'message' => 'Fehlende Parameter für die Stimmabgabe.']);
        $conn->close();
        exit;
    }

    $optIdx = (int)$optionIndex;
    $uHash = hashLookup($userEmail);

    // Entferne evtl. vorhandene Klartext-Stimmen für diesen Benutzer
    $conn->query("DELETE FROM `poll_votes` WHERE `poll_id` = '" . $conn->real_escape_string($pollId) . "' AND LOWER(TRIM(`user_email`)) = '" . $conn->real_escape_string(strtolower(trim($userEmail))) . "' AND `user_email` != '" . $conn->real_escape_string($uHash) . "'");

    $stmtVote = $conn->prepare("INSERT INTO `poll_votes` (`poll_id`, `user_email`, `option_index`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `option_index` = VALUES(`option_index`)");
    if ($stmtVote) {
        $stmtVote->bind_param("ssi", $pollId, $uHash, $optIdx);
        $stmtVote->execute();
        $stmtVote->close();
    }

    // Get current votes summary
    $votesMap = [];
    $totalVotes = 0;

    $stmtSummary = $conn->prepare("SELECT `option_index`, COUNT(*) as cnt FROM `poll_votes` WHERE `poll_id` = ? GROUP BY `option_index`");
    if ($stmtSummary) {
        $stmtSummary->bind_param("s", $pollId);
        $stmtSummary->execute();
        $res = $stmtSummary->get_result();
        while ($row = $res->fetch_assoc()) {
            $idx = (int)$row['option_index'];
            $cnt = (int)$row['cnt'];
            $votesMap[$idx] = $cnt;
            $totalVotes += $cnt;
        }
        $stmtSummary->close();
    }

    // Check target expected votes
    $targetExpected = 2; // Default for 1:1 chat (creator & receiver)
    $stmtPollInfo = $conn->prepare("SELECT `chat_type`, `group_id`, `total_expected` FROM `polls` WHERE `poll_id` = ? LIMIT 1");
    if ($stmtPollInfo) {
        $stmtPollInfo->bind_param("s", $pollId);
        $stmtPollInfo->execute();
        $resInfo = $stmtPollInfo->get_result();
        if ($pRow = $resInfo->fetch_assoc()) {
            $targetExpected = max(2, (int)$pRow['total_expected']);
            if ($pRow['chat_type'] === 'group' && (int)$pRow['group_id'] > 0) {
                $gId = (int)$pRow['group_id'];
                $stmtGm = $conn->prepare("SELECT COUNT(*) FROM `group_members` WHERE `group_id` = ? AND `status` = 'accepted'");
                if ($stmtGm) {
                    $stmtGm->bind_param("i", $gId);
                    $stmtGm->execute();
                    $stmtGm->bind_result($gmCount);
                    if ($stmtGm->fetch() && $gmCount > 0) {
                        $targetExpected = max(2, (int)$gmCount);
                    }
                    $stmtGm->close();
                }
            }
        }
        $stmtPollInfo->close();
    }

    // Check how many DISTINCT users voted
    $distinctVotes = 0;
    $stmtDistinct = $conn->prepare("SELECT COUNT(DISTINCT `user_email`) FROM `poll_votes` WHERE `poll_id` = ?");
    if ($stmtDistinct) {
        $stmtDistinct->bind_param("s", $pollId);
        $stmtDistinct->execute();
        $stmtDistinct->bind_result($distinctVotes);
        $stmtDistinct->fetch();
        $stmtDistinct->close();
    }

    $isDeleted = false;
    if ($distinctVotes >= $targetExpected) {
        // Everyone has voted! Purge poll and votes from database completely (Version 1)
        $conn->query("INSERT IGNORE INTO `deleted_polls` (`poll_id`) VALUES ('" . $conn->real_escape_string($pollId) . "')");
        $conn->query("DELETE FROM `poll_votes` WHERE `poll_id` = '" . $conn->real_escape_string($pollId) . "'");
        $conn->query("DELETE FROM `polls` WHERE `poll_id` = '" . $conn->real_escape_string($pollId) . "'");
        $isDeleted = true;
    }

    echo json_encode([
        'status' => 'success',
        'poll_id' => $pollId,
        'my_vote' => $optIdx,
        'total_votes' => $totalVotes,
        'votes' => (object)$votesMap,
        'is_deleted' => $isDeleted,
        'message' => $isDeleted ? 'Alle Teilnehmer haben abgestimmt. Die Abstimmung wurde vereinbarungsgemäß aus der Datenbank gelöscht.' : 'Stimme erfasst.'
    ]);
    $conn->close();
    exit;
}

// ----------------------------------------------------------------------------
// 3. ACTION: GET POLL STATS
// ----------------------------------------------------------------------------
if ($action === 'get_poll' || $action === 'get') {
    if (empty($pollId)) {
        echo json_encode(['status' => 'error', 'message' => 'Keine poll_id angegeben.']);
        $conn->close();
        exit;
    }

    // First check if poll was already completed and deleted
    $stmtDel = $conn->prepare("SELECT `poll_id` FROM `deleted_polls` WHERE `poll_id` = ? LIMIT 1");
    if ($stmtDel) {
        $stmtDel->bind_param("s", $pollId);
        $stmtDel->execute();
        $resDel = $stmtDel->get_result();
        if ($resDel && $resDel->fetch_assoc()) {
            $stmtDel->close();
            echo json_encode([
                'status' => 'success',
                'poll_id' => $pollId,
                'is_deleted' => true,
                'total_votes' => 0,
                'my_vote' => null,
                'votes' => (object)[],
                'message' => 'Abstimmung abgeschlossen & aus der Datenbank gelöscht (alle Teilnehmer haben abgestimmt).'
            ]);
            $conn->close();
            exit;
        }
        $stmtDel->close();
    }

    $votesMap = [];
    $totalVotes = 0;
    $myVote = null;

    $stmtSummary = $conn->prepare("SELECT `option_index`, COUNT(*) as cnt FROM `poll_votes` WHERE `poll_id` = ? GROUP BY `option_index`");
    if ($stmtSummary) {
        $stmtSummary->bind_param("s", $pollId);
        $stmtSummary->execute();
        $res = $stmtSummary->get_result();
        while ($row = $res->fetch_assoc()) {
            $idx = (int)$row['option_index'];
            $cnt = (int)$row['cnt'];
            $votesMap[$idx] = $cnt;
            $totalVotes += $cnt;
        }
        $stmtSummary->close();
    }

    if (!empty($userEmail)) {
        $uHash = hashLookup($userEmail);
        $stmtMy = $conn->prepare("SELECT `option_index` FROM `poll_votes` WHERE `poll_id` = ? AND (`user_email` = ? OR LOWER(TRIM(`user_email`)) = LOWER(TRIM(?))) LIMIT 1");
        if ($stmtMy) {
            $stmtMy->bind_param("sss", $pollId, $uHash, $userEmail);
            $stmtMy->execute();
            $resMy = $stmtMy->get_result();
            if ($rowMy = $resMy->fetch_assoc()) {
                $myVote = (int)$rowMy['option_index'];
            }
            $stmtMy->close();
        }
    }

    $pollQuestion = '';
    $pollOptions = [];
    $stmtP = $conn->prepare("SELECT `question`, `options` FROM `polls` WHERE `poll_id` = ? LIMIT 1");
    if ($stmtP) {
        $stmtP->bind_param("s", $pollId);
        $stmtP->execute();
        $resP = $stmtP->get_result();
        if ($pRow = $resP->fetch_assoc()) {
            $pollQuestion = dbDecrypt($pRow['question']);
            $decOpt = dbDecrypt($pRow['options']);
            $pollOptions = json_decode($decOpt, true) ?: $decOpt;
        }
        $stmtP->close();
    }

    echo json_encode([
        'status' => 'success',
        'poll_id' => $pollId,
        'question' => $pollQuestion,
        'options' => $pollOptions,
        'my_vote' => $myVote,
        'total_votes' => $totalVotes,
        'votes' => (object)$votesMap,
        'is_deleted' => false
    ]);
    $conn->close();
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unbekannte Aktion.']);
$conn->close();
?>
