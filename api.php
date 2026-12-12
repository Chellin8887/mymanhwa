<?php
require_once 'config.php';
header('Content-Type: application/json');

$action = $_GET['action'] ?? '';
$user = currentUser($pdo);
$ageSql = ageFilterSQL($user, 'w');

if ($action === 'mark_mails_read') {
    if ($user) {
        $pdo->prepare("UPDATE mails SET is_read = 1 WHERE user_id = ? AND is_read = 0")->execute([$user['id']]);
    }
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'live_search') {
    $q = trim($_GET['q'] ?? '');
    $by = $_GET['by'] ?? 'title';

    if (!$user) {
        setGuestSearchFilter($by);
    }

    if ($q === '') {
        echo json_encode(['results' => []]);
        exit;
    }

    $prefix = $q . '%';

    $column = match ($by) {
        'artist' => 'u.username',
        'genre'  => 'w.genre',
        default  => 'w.title',
    };

    $stmt = $pdo->prepare("
        SELECT w.id, w.title, w.category, w.genre, w.age_rating, w.cover_image, u.username AS artist_name
        FROM works w
        JOIN users u ON w.artist_id = u.id
        WHERE w.visibility = 'public' AND $ageSql AND $column LIKE :prefix
        ORDER BY $column ASC
        LIMIT 15
    ");
    $stmt->execute([':prefix' => $prefix]);

    echo json_encode(['results' => $stmt->fetchAll()]);
    exit;
}

echo json_encode(['error' => 'Invalid action']);