<?php
session_start();

$host = 'localhost';
$dbname = 'cs_party';
$user = 'admin';
$pass = 'password';

define('ADMIN_USER', 'root');
define('ADMIN_PASS', 'cs2025');

header('Content-Type: application/json');

function respond(array $data, int $statusCode = 200): void
{
    http_response_code($statusCode);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to encode response']);
        return;
    }
    echo $json;
}

$rawInput = file_get_contents('php://input');
$request = json_decode($rawInput, true);
if (!is_array($request)) {
    $request = [];
}

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    autoInit($pdo);
} catch (Exception $e) {
    respond(['status' => 'error', 'message' => 'Database connection failed', 'detail' => $e->getMessage()], 500);
    exit;
}

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'admin_login':
        adminLogin();
        break;
    case 'login':
        userLogin($pdo);
        break;
    case 'get_state':
        getState($pdo);
        break;
    case 'unlock':
        unlockPuzzle($pdo);
        break;
    case 'discard':
        discardModule($pdo);
        break;
    case 'decrypt':
        decryptPayload($pdo);
        break;
    case 'admin_data':
        adminData($pdo);
        break;
    case 'admin_update':
        adminUpdate($pdo);
        break;
    default:
        respond(['status' => 'error', 'message' => 'Unknown action']);
}

function autoInit(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS students (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id VARCHAR(64) UNIQUE NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS puzzles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        puzzle_code VARCHAR(128) NOT NULL,
        answer VARCHAR(128) UNIQUE NOT NULL,
        decoder_type VARCHAR(32) NOT NULL,
        decoder_name VARCHAR(128) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS student_modules (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id VARCHAR(64) NOT NULL,
        puzzle_id INT NULL,
        is_corrupted TINYINT(1) DEFAULT 0,
        custom_name VARCHAR(128) DEFAULT NULL,
        custom_logic TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS game_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id VARCHAR(64) DEFAULT NULL,
        action VARCHAR(64) NOT NULL,
        payload TEXT,
        ip_address VARCHAR(64) DEFAULT NULL,
        timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        setting_key VARCHAR(64) PRIMARY KEY,
        setting_value TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $count = (int)$pdo->query('SELECT COUNT(*) FROM puzzles')->fetchColumn();
    if ($count === 0) {
        $seed = [
            ['Neon Cipher', 'SPECTRUM', 'base64', 'Spectral Base64 Decoder'],
            ['Quantum XOR', '7E57', 'xor', 'Quantum XOR'],
            ['Mirror Gate', 'REFRACT', 'reverse', 'Reverse Mirror'],
            ['Byte Shifter', 'POLAR', 'byteshift', 'Byte Shifter +3'],
        ];
        $stmt = $pdo->prepare('INSERT INTO puzzles (puzzle_code, answer, decoder_type, decoder_name) VALUES (?, ?, ?, ?)');
        foreach ($seed as $p) {
            $stmt->execute($p);
        }
    }

    $settingsCount = (int)$pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn();
    if ($settingsCount === 0) {
        $finalFlag = 'FLAG{CSIE_CYBERPUNK_READY}';
        $cipher = buildInitialCipher($finalFlag);
        $stmt = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)');
        $stmt->execute(['initial_cipher', $cipher]);
        $stmt->execute(['final_flag', $finalFlag]);
    }
}

function adminLogin(): void
{
    global $request;

    $username = sanitizeString($request['username'] ?? '');
    $password = sanitizeString($request['password'] ?? '');

    if ($username === ADMIN_USER && $password === ADMIN_PASS) {
        $_SESSION['is_admin'] = true;
        respond(['status' => 'ok']);
    } else {
        http_response_code(401);
        respond(['status' => 'error', 'message' => 'Invalid credentials'], 401);
    }
}

function userLogin(PDO $pdo): void
{
    global $request;

    $studentId = sanitizeString($request['student_id'] ?? '');
    if ($studentId === '') {
        http_response_code(400);
        respond(['status' => 'error', 'message' => 'Missing student ID'], 400);
        return;
    }

    $stmt = $pdo->prepare('SELECT id FROM students WHERE student_id = ?');
    $stmt->execute([$studentId]);
    if (!$stmt->fetch()) {
        $insert = $pdo->prepare('INSERT INTO students (student_id) VALUES (?)');
        $insert->execute([$studentId]);
    }

    $_SESSION['student_id'] = $studentId;
    logAction($pdo, $studentId, 'login', json_encode(['student' => $studentId]));

    respond([
        'status' => 'ok',
        'student_id' => $studentId,
        'modules' => fetchModules($pdo, $studentId),
        'settings' => fetchSettings($pdo)
    ]);
}

function getState(PDO $pdo): void
{
    if (empty($_SESSION['student_id'])) {
        respond(['status' => 'guest']);
        return;
    }
    $studentId = $_SESSION['student_id'];
    respond([
        'status' => 'ok',
        'student_id' => $studentId,
        'modules' => fetchModules($pdo, $studentId),
        'settings' => fetchSettings($pdo)
    ]);
}

function unlockPuzzle(PDO $pdo): void
{
    global $request;

    if (empty($_SESSION['student_id'])) {
        http_response_code(403);
        respond(['status' => 'error', 'message' => 'Not logged in'], 403);
        return;
    }
    $studentId = $_SESSION['student_id'];
    $answer = sanitizeString($request['answer'] ?? '');
    if ($answer === '') {
        http_response_code(400);
        respond(['status' => 'error', 'message' => 'No answer provided'], 400);
        return;
    }

    $puzzles = $pdo->query('SELECT * FROM puzzles')->fetchAll();
    $matchedPuzzle = null;

    foreach ($puzzles as $puzzle) {
        $candidates = array_map('sanitizeString', array_map('trim', explode('|', $puzzle['answer'])));
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && strcasecmp($candidate, $answer) === 0) {
                $matchedPuzzle = $puzzle;
                break 2;
            }
        }
    }

    if ($matchedPuzzle) {
        $check = $pdo->prepare('SELECT id FROM student_modules WHERE student_id = ? AND custom_name = ? AND is_corrupted = 0');
        $check->execute([$studentId, $matchedPuzzle['puzzle_code']]);
        $existingId = $check->fetchColumn();
        $finalModuleId = $existingId ? (int)$existingId : null;

        if (!$existingId) {
            $insert = $pdo->prepare('INSERT INTO student_modules (student_id, puzzle_id, is_corrupted, custom_name, custom_logic) VALUES (?, ?, 0, ?, ?)');
            $insert->execute([$studentId, $matchedPuzzle['id'], $matchedPuzzle['puzzle_code'], $matchedPuzzle['decoder_type']]);
            $finalModuleId = (int)$pdo->lastInsertId();
        }

        logAction($pdo, $studentId, 'unlock_success', json_encode(['answer' => $answer]));

        respond([
            'status' => 'ok',
            'corrupted' => false,
            'module' => formatModule($pdo, (int)$finalModuleId)
        ]);
    } else {
        $corruptLogic = generateCorruptedLogic();
        $insert = $pdo->prepare('INSERT INTO student_modules (student_id, puzzle_id, is_corrupted, custom_name, custom_logic) VALUES (?, NULL, 1, ?, ?)');
        $insert->execute([$studentId, 'Corrupted Fragment', $corruptLogic]);
        $newModuleId = (int)$pdo->lastInsertId();

        logAction($pdo, $studentId, 'unlock_failure', json_encode(['answer' => $answer]));

        respond([
            'status' => 'ok',
            'corrupted' => true,
            'module' => formatModule($pdo, $newModuleId)
        ]);
    }
}

function discardModule(PDO $pdo): void
{
    global $request;

    if (empty($_SESSION['student_id'])) {
        http_response_code(403);
        respond(['status' => 'error', 'message' => 'Not logged in'], 403);
        return;
    }
    $studentId = $_SESSION['student_id'];
    $moduleId = sanitizeInt($request['module_id'] ?? 0);
    if ($moduleId <= 0) {
        http_response_code(400);
        respond(['status' => 'error', 'message' => 'Invalid module'], 400);
        return;
    }
    $del = $pdo->prepare('DELETE FROM student_modules WHERE id = ? AND student_id = ?');
    $del->execute([$moduleId, $studentId]);
    logAction($pdo, $studentId, 'discard', json_encode(['module_id' => $moduleId]));
    respond(['status' => 'ok', 'modules' => fetchModules($pdo, $studentId)]);
}

function decryptPayload(PDO $pdo): void
{
    global $request;

    if (empty($_SESSION['student_id'])) {
        http_response_code(403);
        respond(['status' => 'error', 'message' => 'Not logged in'], 403);
        return;
    }
    $studentId = $_SESSION['student_id'];
    $sequence = $request['decoders'] ?? $request['decodes'] ?? [];
    if (!is_array($sequence)) {
        http_response_code(400);
        respond(['status' => 'error', 'message' => 'Invalid decoder sequence'], 400);
        return;
    }

    $cipher = fetchSettings($pdo)['initial_cipher'] ?? '';
    if (empty($sequence)) {
        respond(['status' => 'ok', 'result' => $cipher]);
        return;
    }

    $result = $cipher;
    foreach ($sequence as $moduleId) {
        $module = fetchModuleById($pdo, $studentId, sanitizeInt($moduleId));
        if (!$module) {
            continue;
        }
        if ($module['is_corrupted']) {
            $result = scrambleText($result . $module['custom_logic']);
            break;
        }
        $result = applyDecoder($result, $module['decoder_type']);
    }

    logAction($pdo, $studentId, 'decrypt', json_encode(['sequence' => $sequence]));
    respond(['status' => 'ok', 'result' => $result]);
}

function adminData(PDO $pdo): void
{
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        respond(['status' => 'error', 'message' => 'Admin only'], 403);
        return;
    }

    $logs = $pdo->query('SELECT * FROM game_logs ORDER BY id DESC LIMIT 50')->fetchAll();
    $puzzles = $pdo->query('SELECT * FROM puzzles ORDER BY id ASC')->fetchAll();
    $settings = fetchSettings($pdo);

    respond(['status' => 'ok', 'logs' => $logs, 'puzzles' => $puzzles, 'settings' => $settings]);
}

function adminUpdate(PDO $pdo): void
{
    global $request;

    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        respond(['status' => 'error', 'message' => 'Admin only'], 403);
        return;
    }
    $payload = filterRequestPayload($request);

    if (!empty($payload['puzzles'])) {
        $stmt = $pdo->prepare('UPDATE puzzles SET answer = ?, decoder_name = ?, decoder_type = ?, puzzle_code = ? WHERE id = ?');
        foreach ($payload['puzzles'] as $p) {
            $stmt->execute([
                sanitizeString($p['answer'] ?? ''),
                sanitizeString($p['decoder_name'] ?? ''),
                sanitizeString($p['decoder_type'] ?? ''),
                sanitizeString($p['puzzle_code'] ?? ''),
                sanitizeInt($p['id'] ?? 0)
            ]);
        }
    }

    if (!empty($payload['settings'])) {
        if (isset($payload['settings']['final_flag'])) {
            $flag = $payload['settings']['final_flag'];
            $payload['settings']['initial_cipher'] = buildInitialCipher($flag);
        }

        $stmt = $pdo->prepare('REPLACE INTO settings (setting_key, setting_value) VALUES (?, ?)');
        foreach ($payload['settings'] as $key => $value) {
            $stmt->execute([
                sanitizeString($key),
                sanitizeString((string)$value)
            ]);
        }
    }

    respond(['status' => 'ok']);
}

function fetchSettings(PDO $pdo): array
{
    $rows = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll();
    $settings = [];
    foreach ($rows as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
    return $settings;
}

function fetchModules(PDO $pdo, string $studentId): array
{
    $stmt = $pdo->prepare('SELECT sm.*, p.decoder_type, p.decoder_name, p.puzzle_code FROM student_modules sm LEFT JOIN puzzles p ON sm.puzzle_id = p.id WHERE sm.student_id = ? ORDER BY sm.id DESC');
    $stmt->execute([$studentId]);
    $modules = [];
    while ($row = $stmt->fetch()) {
        $modules[] = [
            'id' => (int)$row['id'],
            'name' => $row['custom_name'] ?? $row['puzzle_code'],
            'decoder_type' => $row['decoder_type'] ?? $row['custom_logic'],
            'decoder_name' => $row['decoder_name'] ?? 'Unknown Module',
            'is_corrupted' => (bool)$row['is_corrupted'],
            'created_at' => $row['created_at'],
            'puzzle_id' => $row['puzzle_id'] ? (int)$row['puzzle_id'] : null,
        ];
    }
    return $modules;
}

function formatModule(PDO $pdo, int $moduleId): ?array
{
    $stmt = $pdo->prepare('SELECT sm.*, p.decoder_type, p.decoder_name, p.puzzle_code FROM student_modules sm LEFT JOIN puzzles p ON sm.puzzle_id = p.id WHERE sm.id = ?');
    $stmt->execute([$moduleId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    return [
        'id' => (int)$row['id'],
        'name' => $row['custom_name'] ?? $row['puzzle_code'],
        'decoder_type' => $row['decoder_type'] ?? $row['custom_logic'],
        'decoder_name' => $row['decoder_name'] ?? 'Unknown Module',
        'is_corrupted' => (bool)$row['is_corrupted'],
        'created_at' => $row['created_at'],
        'puzzle_id' => $row['puzzle_id'] ? (int)$row['puzzle_id'] : null,
    ];
}

function fetchModuleById(PDO $pdo, string $studentId, int $moduleId): ?array
{
    $stmt = $pdo->prepare('SELECT sm.*, p.decoder_type, p.decoder_name, p.puzzle_code FROM student_modules sm LEFT JOIN puzzles p ON sm.puzzle_id = p.id WHERE sm.id = ? AND sm.student_id = ?');
    $stmt->execute([sanitizeInt($moduleId), sanitizeString($studentId)]);
    return $stmt->fetch() ?: null;
}

function logAction(PDO $pdo, ?string $studentId, string $action, string $payload = ''): void
{
    $stmt = $pdo->prepare('INSERT INTO game_logs (student_id, action, payload, ip_address) VALUES (?, ?, ?, ?)');
    $stmt->execute([
        $studentId ? sanitizeString($studentId) : null,
        sanitizeString($action),
        sanitizeString($payload),
        sanitizeString($_SERVER['REMOTE_ADDR'] ?? 'unknown')
    ]);
}

function generateCorruptedLogic(): string
{
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $noise = '';
    for ($i = 0; $i < 12; $i++) {
        $noise .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return 'CORRUPTED-' . $noise;
}

function scrambleText(string $input): string
{
    $shuffled = str_shuffle($input . random_bytes(4));
    return substr(base64_encode($shuffled), 0, 32);
}

function applyDecoder(string $input, string $type): string
{
    switch ($type) {
        case 'base64':
            $decoded = base64_decode($input, true);
            return $decoded !== false ? $decoded : $input;
        case 'xor':
            return xorCipher($input, 0x5A);
        case 'reverse':
            return strrev($input);
        case 'byteshift':
            return byteShift($input, 3);
        default:
            return $input;
    }
}

function byteShift(string $input, int $shift): string
{
    $bytes = str_split($input);
    $result = '';
    foreach ($bytes as $byte) {
        $value = ord($byte);
        $shifted = ($value + $shift) % 256;
        if ($shifted < 0) {
            $shifted += 256;
        }
        $result .= chr($shifted);
    }
    return $result;
}

function xorCipher(string $input, int $key): string
{
    $bytes = str_split($input);
    $result = '';
    foreach ($bytes as $byte) {
        $result .= chr(ord($byte) ^ $key);
    }
    return $result;
}

function buildInitialCipher(string $flag): string
{
    $cipher = byteShift($flag, -3);
    $cipher = strrev($cipher);
    $cipher = xorCipher($cipher, 0x5A);
    return base64_encode($cipher);
}

function sanitizeString(string $value): string
{
    return trim(str_replace(["\0", "\n", "\r", "\x1a"], '', $value));
}

function sanitizeInt($value): int
{
    return filter_var($value, FILTER_VALIDATE_INT) !== false ? (int)$value : 0;
}

function filterRequestPayload(array $payload): array
{
    $clean = [];
    foreach ($payload as $key => $value) {
        if (is_array($value)) {
            $clean[sanitizeString((string)$key)] = filterRequestPayload($value);
        } else {
            $clean[sanitizeString((string)$key)] = is_string($value) ? sanitizeString($value) : $value;
        }
    }
    return $clean;
}
?>
