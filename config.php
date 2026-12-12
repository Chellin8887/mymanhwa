<?php
session_start();

$host = 'localhost';
$dbname = 'ereschia_db';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

function currentUser($pdo) {
    if (!isset($_SESSION['user_id'])) return null;
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch();
}

function allow18Plus($user) {
    return ($user && (int)$user['show_18_plus'] === 1);
}

function ageFilterSQL($user, $alias = 'w') {
    if (allow18Plus($user)) {
        return "1=1";
    }
    return "$alias.age_rating IN ('3+', '13+')";
}

function unreadMailCount($pdo, $userId) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM mails WHERE user_id = ? AND is_read = 0");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function e($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

/* --- Sistem Cookie Aktivitas Pengunjung Tanpa Akun (Guest Cookie) --- */

function initGuestCookie() {
    if (empty($_COOKIE['ereschia_guest_id'])) {
        $guestId = 'guest_' . bin2hex(random_bytes(16));
        if (!headers_sent()) {
            setcookie('ereschia_guest_id', $guestId, [
                'expires'  => time() + (86400 * 180), // Bertahan 180 hari
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
        }
        $_COOKIE['ereschia_guest_id'] = $guestId;
    }
    return $_COOKIE['ereschia_guest_id'];
}

// Jalankan inisialisasi cookie sejak awal sebelum HTML dikirim
initGuestCookie();

function getGuestActivity() {
    $default = [
        'history'   => [],
        'favorites' => [],
        'search_by' => 'title'
    ];

    if (empty($_COOKIE['ereschia_guest_activity'])) {
        return $default;
    }

    $decoded = json_decode($_COOKIE['ereschia_guest_activity'], true);
    if (!is_array($decoded)) {
        return $default;
    }

    return [
        'history'   => isset($decoded['history']) && is_array($decoded['history']) ? $decoded['history'] : [],
        'favorites' => isset($decoded['favorites']) && is_array($decoded['favorites']) ? $decoded['favorites'] : [],
        'search_by' => in_array($decoded['search_by'] ?? '', ['title', 'artist', 'genre']) ? $decoded['search_by'] : 'title'
    ];
}

function saveGuestActivity(array $data) {
    $encoded = json_encode($data);
    if (!headers_sent()) {
        setcookie('ereschia_guest_activity', $encoded, [
            'expires'  => time() + (86400 * 180),
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    $_COOKIE['ereschia_guest_activity'] = $encoded;
}

function recordGuestRead($workId, $chapterId, $chapterNumber) {
    $activity = getGuestActivity();
    $key = (string)(int)$workId;

    // Pindahkan karya yang baru dibaca ke urutan paling atas
    unset($activity['history'][$key]);
    $activity['history'] = [$key => [
        'work_id'        => (int)$workId,
        'chapter_id'     => (int)$chapterId,
        'chapter_number' => (float)$chapterNumber,
        'read_at'        => time()
    ]] + $activity['history'];

    // Simpan maksimal 20 riwayat bacaan terakhir di cookie
    $activity['history'] = array_slice($activity['history'], 0, 20, true);
    saveGuestActivity($activity);
}

function isGuestFavorite($workId) {
    $activity = getGuestActivity();
    return in_array((int)$workId, array_map('intval', $activity['favorites']), true);
}

function toggleGuestFavorite($workId) {
    $activity = getGuestActivity();
    $wId = (int)$workId;
    $favs = array_map('intval', $activity['favorites']);

    if (in_array($wId, $favs, true)) {
        $favs = array_values(array_diff($favs, [$wId]));
    } else {
        array_unshift($favs, $wId);
        $favs = array_slice(array_unique($favs), 0, 40);
    }

    $activity['favorites'] = $favs;
    saveGuestActivity($activity);
}

function setGuestSearchFilter($by) {
    if (!in_array($by, ['title', 'artist', 'genre'])) return;
    $activity = getGuestActivity();
    $activity['search_by'] = $by;
    saveGuestActivity($activity);
}

function syncGuestActivityToUser($pdo, $userId) {
    $activity = getGuestActivity();
    if (!empty($activity['favorites'])) {
        $stmt = $pdo->prepare("INSERT IGNORE INTO favorites (work_id, user_id) VALUES (?, ?)");
        foreach ($activity['favorites'] as $wId) {
            $stmt->execute([(int)$wId, (int)$userId]);
        }
    }
}

/* --- Sistem Save Account (Multi-Account Cookie + Token DB) --- */

function getSavedAccounts() {
    if (empty($_COOKIE['ereschia_saved_accounts'])) {
        return [];
    }
    $decoded = json_decode($_COOKIE['ereschia_saved_accounts'], true);
    return is_array($decoded) ? $decoded : [];
}

function writeSavedAccountsCookie(array $accounts) {
    if (!headers_sent()) {
        setcookie('ereschia_saved_accounts', json_encode(array_values($accounts)), [
            'expires'  => time() + (86400 * 30),
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
}

function saveAccountToDevice($pdo, array $user) {
    $accounts = getSavedAccounts();

    foreach ($accounts as $idx => $acc) {
        if ((int)$acc['user_id'] === (int)$user['id']) {
            if (!empty($acc['selector'])) {
                $pdo->prepare("DELETE FROM saved_accounts WHERE selector = ?")->execute([$acc['selector']]);
            }
            unset($accounts[$idx]);
        }
    }

    $selector  = bin2hex(random_bytes(8));
    $validator = bin2hex(random_bytes(32));
    $tokenHash = password_hash($validator, PASSWORD_DEFAULT);
    $expiresAt = date('Y-m-d H:i:s', time() + (86400 * 30));

    $stmt = $pdo->prepare("INSERT INTO saved_accounts (user_id, selector, token_hash, expires_at) VALUES (?, ?, ?, ?)");
    $stmt->execute([$user['id'], $selector, $tokenHash, $expiresAt]);

    array_unshift($accounts, [
        'user_id'   => (int)$user['id'],
        'username'  => $user['username'],
        'email'     => $user['email'],
        'avatar'    => $user['avatar'],
        'selector'  => $selector,
        'validator' => $validator
    ]);

    $accounts = array_slice($accounts, 0, 5);
    writeSavedAccountsCookie($accounts);
}

function removeSavedAccountFromDevice($pdo, $selector) {
    $accounts = getSavedAccounts();
    foreach ($accounts as $idx => $acc) {
        if (($acc['selector'] ?? '') === $selector) {
            unset($accounts[$idx]);
        }
    }
    $pdo->prepare("DELETE FROM saved_accounts WHERE selector = ?")->execute([$selector]);
    writeSavedAccountsCookie($accounts);
}

function syncSavedAccountProfile(array $user) {
    $accounts = getSavedAccounts();
    $changed = false;
    foreach ($accounts as &$acc) {
        if ((int)$acc['user_id'] === (int)$user['id']) {
            $acc['username'] = $user['username'];
            $acc['email']    = $user['email'];
            $acc['avatar']   = $user['avatar'];
            $changed = true;
        }
    }
    if ($changed) {
        writeSavedAccountsCookie($accounts);
    }
}

/* --- Sistem Kode Verifikasi 6 Digit (Change & Forgot Password) --- */

function sendPasswordResetCode($pdo, array $user) {
    // Hapus kode lama milik user ini
    $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")->execute([$user['id']]);

    // Generate kode 6 digit acak (100000 - 999999)
    $code = (string)random_int(100000, 999999);
    $codeHash = password_hash($code, PASSWORD_DEFAULT);
    $expiresAt = date('Y-m-d H:i:s', time() + 600); // Berlaku 10 menit

    $stmt = $pdo->prepare("INSERT INTO password_resets (user_id, email, code_hash, expires_at) VALUES (?, ?, ?, ?)");
    $stmt->execute([$user['id'], $user['email'], $codeHash, $expiresAt]);

    $subject = "Ereschia - Password Verification Code";
    $message = "Hello {$user['username']},\n\n"
             . "Your 6-digit password verification code is: {$code}\n\n"
             . "This code will expire in 10 minutes. If you did not request this, please ignore this email.\n\n"
             . "- Ereschia Team";
    $headers = "From: no-reply@ereschia.com\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n";

    $mailSent = @mail($user['email'], $subject, $message, $headers);

    return [
        'sent'     => $mailSent,
        'dev_code' => $code // Fallback jika SMTP localhost (XAMPP/Laragon) belum dikonfigurasi
    ];
}

function verifyPasswordResetCode($pdo, $email, $inputCode) {
    $stmt = $pdo->prepare("
        SELECT * FROM password_resets
        WHERE email = ? AND expires_at > NOW()
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([trim($email)]);
    $row = $stmt->fetch();

    if ($row && password_verify(trim($inputCode), $row['code_hash'])) {
        return $row;
    }
    return false;
}
?>