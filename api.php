<?php
session_start();

// Database credentials - fill in before deployment
$host = 'localhost';
$dbname = 'cs_party';
$user = 'admin';
$pass = 'password';

// Admin credentials
const ADMIN_USER = 'root';
const ADMIN_PASS = 'cs2025';

header('Content-Type: application/json');

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    autoInit($pdo);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database connection failed', 'detail' => $e->getMessage()]);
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
        echo json_encode(['status' => 'error', 'message' => 'Unknown action']);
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

    // 1. 初始化謎題 (Puzzles)
    $count = (int)$pdo->query('SELECT COUNT(*) FROM puzzles')->fetchColumn();
    if ($count === 0) {
        // 這裡定義了四個解碼器，我們假設正確的解題順序是：
        // Base64 (最外層) -> Hex -> Reverse -> Caesar (最內層，解開就是 Flag)
        $seed = [
            ['Neon Cipher', 'SPECTRUM', 'base64', 'Spectral Base64 Decoder'],
            ['Hex Relay', '7E57', 'hex', 'Hexadecimal Relay'],
            ['Mirror Gate', 'REFRACT', 'reverse', 'Reverse Mirror'],
            ['Shift Core', 'POLAR', 'caesar', 'Caesar Shift +3'],
        ];
        $stmt = $pdo->prepare('INSERT INTO puzzles (puzzle_code, answer, decoder_type, decoder_name) VALUES (?, ?, ?, ?)');
        foreach ($seed as $p) {
            $stmt->execute($p);
        }
    }

    // 2. 初始化設定 (Settings) - 這裡是修改重點！
    $settingsCount = (int)$pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn();
    if ($settingsCount === 0) {
        $finalFlag = 'FLAG{CSIE_CYBERPUNK_READY}'; // 這是最終目標

        // --- 動態生成 Initial Cipher (加密過程) ---
        // 我們要模擬把 Flag 包在層層加密裡
        // 解題順序若是: Base64 -> Hex -> Reverse -> Caesar
        // 那加密順序就是反過來: Caesar Encode -> Reverse -> Hex Encode -> Base64 Encode

        $cipher = $finalFlag;

        // Layer 1: Caesar Encode (解密是 +3，所以加密要 -3，或者 +3 視你的邏輯而定)
        // 假設解碼器是 "Caesar Shift +3" (代表每個字元被 -3 了，要 +3 加回來? 或是 +3 位移?)
        // 為了簡單，假設解碼器會執行 caesarShift($str, 3)。
        // 那我們加密時就要執行 caesarShift($str, -3)。
        $cipher = caesarShift($cipher, -3);

        // Layer 2: Reverse (反轉)
        $cipher = strrev($cipher);

        // Layer 3: Hex Encode (轉成 16 進制)
        $cipher = bin2hex($cipher);

        // Layer 4: Base64 Encode (轉成 Base64)
        $cipher = base64_encode($cipher);

        // 寫入資料庫
        $stmt = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)');
        $stmt->execute(['initial_cipher', $cipher]); // 存入算出來的亂碼
        $stmt->execute(['final_flag', $finalFlag]);
    }
}
function adminLogin(): void
{
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';

    if ($username === ADMIN_USER && $password === ADMIN_PASS) {
        $_SESSION['is_admin'] = true;
        echo json_encode(['status' => 'ok']);
    } else {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Invalid credentials']);
    }
}

function userLogin(PDO $pdo): void
{
    $studentId = trim($_POST['student_id'] ?? '');
    if ($studentId === '') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Missing student ID']);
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

    echo json_encode(['status' => 'ok', 'student_id' => $studentId, 'modules' => fetchModules($pdo, $studentId), 'settings' => fetchSettings($pdo)]);
}

function getState(PDO $pdo): void
{
    if (empty($_SESSION['student_id'])) {
        echo json_encode(['status' => 'guest']);
        return;
    }
    $studentId = $_SESSION['student_id'];
    echo json_encode([
        'status' => 'ok',
        'student_id' => $studentId,
        'modules' => fetchModules($pdo, $studentId),
        'settings' => fetchSettings($pdo)
    ]);
}

function unlockPuzzle(PDO $pdo): void
{
    if (empty($_SESSION['student_id'])) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Not logged in']);
        return;
    }
    $studentId = $_SESSION['student_id'];
    $answer = trim($_POST['answer'] ?? '');
    if ($answer === '') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'No answer provided']);
        return;
    }

    $stmt = $pdo->prepare('SELECT * FROM puzzles WHERE LOWER(answer) = LOWER(?)');
    $stmt->execute([$answer]);
    $puzzle = $stmt->fetch();

    if ($puzzle) {
        // --- 答對的情況 ---
        $check = $pdo->prepare('SELECT id FROM student_modules WHERE student_id = ? AND puzzle_id = ?');
        $check->execute([$studentId, $puzzle['id']]);
        
        $existingId = $check->fetchColumn();
        $finalModuleId = 0;

        if (!$existingId) {
            $insert = $pdo->prepare('INSERT INTO student_modules (student_id, puzzle_id, is_corrupted, custom_name, custom_logic) VALUES (?, ?, 0, ?, ?)');
            $insert->execute([$studentId, $puzzle['id'], $puzzle['puzzle_code'], $puzzle['decoder_type']]);
            $finalModuleId = $pdo->lastInsertId(); // [修正] 立刻抓取 ID
        } else {
            $finalModuleId = $existingId;
        }

        logAction($pdo, $studentId, 'unlock_success', json_encode(['answer' => $answer]));
        
        echo json_encode([
            'status' => 'ok', 
            'corrupted' => false, 
            'module' => formatModule($pdo, $finalModuleId)
        ]);

    } else {
        // --- 答錯的情況 (獲得壞模組) ---
        $corruptLogic = generateCorruptedLogic();
        $insert = $pdo->prepare('INSERT INTO student_modules (student_id, puzzle_id, is_corrupted, custom_name, custom_logic) VALUES (?, NULL, 1, ?, ?)');
        $insert->execute([$studentId, 'Corrupted Fragment', $corruptLogic]);
        
        $newModuleId = $pdo->lastInsertId(); // [修正] 在寫 Log 前，立刻把這個壞模組的 ID 存下來
        
        logAction($pdo, $studentId, 'unlock_failure', json_encode(['answer' => $answer]));
        
        echo json_encode([
            'status' => 'ok', 
            'corrupted' => true, 
            'module' => formatModule($pdo, $newModuleId) // 使用剛存下來的正確 ID
        ]);
    }
}
function discardModule(PDO $pdo): void
{
    if (empty($_SESSION['student_id'])) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Not logged in']);
        return;
    }
    $studentId = $_SESSION['student_id'];
    $moduleId = (int)($_POST['module_id'] ?? 0);
    if ($moduleId <= 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid module']);
        return;
    }
    $del = $pdo->prepare('DELETE FROM student_modules WHERE id = ? AND student_id = ?');
    $del->execute([$moduleId, $studentId]);
    logAction($pdo, $studentId, 'discard', json_encode(['module_id' => $moduleId]));
    echo json_encode(['status' => 'ok', 'modules' => fetchModules($pdo, $studentId)]);
}

function decryptPayload(PDO $pdo): void
{
    if (empty($_SESSION['student_id'])) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Not logged in']);
        return;
    }
    $studentId = $_SESSION['student_id'];
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    $sequence = $data['decoders'] ?? [];

    $cipher = fetchSettings($pdo)['initial_cipher'] ?? '';
    if (empty($sequence)) {
        echo json_encode(['status' => 'ok', 'result' => $cipher]);
        return;
    }

    $result = $cipher;
    foreach ($sequence as $moduleId) {
        $module = fetchModuleById($pdo, $studentId, (int)$moduleId);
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
    echo json_encode(['status' => 'ok', 'result' => $result]);
}

function adminData(PDO $pdo): void
{
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Admin only']);
        return;
    }

    $logs = $pdo->query('SELECT * FROM game_logs ORDER BY id DESC LIMIT 50')->fetchAll();
    $puzzles = $pdo->query('SELECT * FROM puzzles ORDER BY id ASC')->fetchAll();
    $settings = fetchSettings($pdo);

    echo json_encode(['status' => 'ok', 'logs' => $logs, 'puzzles' => $puzzles, 'settings' => $settings]);
}

function adminUpdate(PDO $pdo): void
{
    if (empty($_SESSION['is_admin'])) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Admin only']);
        return;
    }
    $payload = json_decode(file_get_contents('php://input'), true) ?? [];

    // 更新題目
    if (!empty($payload['puzzles'])) {
        $stmt = $pdo->prepare('UPDATE puzzles SET answer = ?, decoder_name = ?, decoder_type = ?, puzzle_code = ? WHERE id = ?');
        foreach ($payload['puzzles'] as $p) {
            $stmt->execute([
                $p['answer'] ?? '',
                $p['decoder_name'] ?? '',
                $p['decoder_type'] ?? '',
                $p['puzzle_code'] ?? '',
                $p['id']
            ]);
        }
    }

    // 更新設定 (包含自動計算 Cipher 邏輯)
    if (!empty($payload['settings'])) {
        // [新增] 如果這次更新包含 final_flag，我們就自動重新計算 initial_cipher
        if (isset($payload['settings']['final_flag'])) {
            $flag = $payload['settings']['final_flag'];

            // 執行加密邏輯 (反向操作): Caesar(-3) -> Reverse -> Hex -> Base64
            // 這裡會用到下方修正後的 caesarShift
            $cipher = caesarShift($flag, -3);
            $cipher = strrev($cipher);
            $cipher = bin2hex($cipher);
            $cipher = base64_encode($cipher);

            // 強制將算好的 Cipher 寫入設定
            $payload['settings']['initial_cipher'] = $cipher;
        }

        $stmt = $pdo->prepare('REPLACE INTO settings (setting_key, setting_value) VALUES (?, ?)');
        foreach ($payload['settings'] as $key => $value) {
            $stmt->execute([$key, $value]);
        }
    }

    echo json_encode(['status' => 'ok']);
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
    $stmt->execute([$moduleId, $studentId]);
    return $stmt->fetch() ?: null;
}

function getExistingModuleId(PDO $pdo, string $studentId, int $puzzleId): int
{
    $stmt = $pdo->prepare('SELECT id FROM student_modules WHERE student_id = ? AND puzzle_id = ? LIMIT 1');
    $stmt->execute([$studentId, $puzzleId]);
    return (int)($stmt->fetchColumn() ?: 0);
}

function logAction(PDO $pdo, ?string $studentId, string $action, string $payload = ''): void
{
    $stmt = $pdo->prepare('INSERT INTO game_logs (student_id, action, payload, ip_address) VALUES (?, ?, ?, ?)');
    $stmt->execute([$studentId, $action, $payload, $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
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
        case 'hex':
            $decoded = hex2bin(preg_replace('/[^0-9a-f]/i', '', $input));
            return $decoded !== false ? $decoded : $input;
        case 'reverse':
            return strrev($input);
        case 'caesar':
            return caesarShift($input, 3);
        default:
            return $input;
    }
}

function caesarShift(string $input, int $shift): string
{
    $result = '';
    // 確保 shift 結果為正數 (數學上的模運算)
    $shift = $shift % 26; 
    
    foreach (str_split($input) as $char) {
        if (ctype_alpha($char)) {
            $base = ctype_upper($char) ? ord('A') : ord('a');
            // ((x + shift) % 26 + 26) % 26 這是處理負數 mod 的標準公式
            $result .= chr(($base + ((ord($char) - $base + $shift) % 26 + 26) % 26));
        } else {
            $result .= $char;
        }
    }
    return $result;
}
?>
