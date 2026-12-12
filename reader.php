<?php
require_once 'config.php';
$user = currentUser($pdo);

$chapterId = isset($_GET['chapter_id']) ? (int)$_GET['chapter_id'] : 0;
$stmt = $pdo->prepare("
    SELECT c.*, w.title AS work_title, w.id AS work_id, w.age_rating, w.visibility, w.artist_id
    FROM chapters c
    JOIN works w ON c.work_id = w.id
    WHERE c.id = ?
");
$stmt->execute([$chapterId]);
$chapter = $stmt->fetch();

if ($chapter) {
    // Rekam aktivitas baca ke cookie pengunjung (sebelum HTML dikirim)
    if (!$user) {
        recordGuestRead($chapter['work_id'], $chapterId, $chapter['chapter_number']);
    }

    // Catat view menggunakan identitas unik (User ID atau Guest Cookie ID)
    $viewerIdentifier = $user ? ('user_' . $user['id']) : initGuestCookie();
    $pdo->prepare("INSERT INTO chapter_views (work_id, chapter_id, viewer_ip) VALUES (?, ?, ?)")
        ->execute([$chapter['work_id'], $chapterId, $viewerIdentifier]);

    // Proses komentar jika user login
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $user && !empty(trim($_POST['comment_text']))) {
        $cStmt = $pdo->prepare("INSERT INTO comments (chapter_id, user_id, comment_text) VALUES (?, ?, ?)");
        $cStmt->execute([$chapterId, $user['id'], trim($_POST['comment_text'])]);
        header("Location: reader.php?chapter_id=$chapterId#comments");
        exit;
    }
}

require_once 'header.php';

if (!$chapter) {
    echo "<div class='alert alert-danger border-0 rounded-3'>Chapter not found.</div>";
    require_once 'footer.php';
    exit;
}

$isOwner = $user && ((int)$user['id'] === (int)$chapter['artist_id']);
$isAdmin = $user && ($user['role'] === 'admin');
$canManage = $isOwner || $isAdmin;

if ($chapter['visibility'] === 'private' && !$canManage) {
    echo "<div class='alert alert-warning border-0 rounded-3'>This series is currently set to Private.</div>";
    require_once 'footer.php';
    exit;
}

if ($chapter['age_rating'] === '18+' && !allow18Plus($user) && !$canManage) {
    echo "<div class='alert alert-danger border-0 rounded-3'>This series is rated 18+. Sign in and enable 18+ content in Profile Settings to read.</div>";
    require_once 'footer.php';
    exit;
}

// Ambil halaman gambar chapter
$pagesStmt = $pdo->prepare("SELECT * FROM chapter_pages WHERE chapter_id = ? ORDER BY page_order ASC");
$pagesStmt->execute([$chapterId]);
$pages = $pagesStmt->fetchAll();

// Chapter sebelumnya & selanjutnya
$prevStmt = $pdo->prepare("SELECT id FROM chapters WHERE work_id = ? AND chapter_number < ? ORDER BY chapter_number DESC LIMIT 1");
$prevStmt->execute([$chapter['work_id'], $chapter['chapter_number']]);
$prevChapter = $prevStmt->fetch();

$nextStmt = $pdo->prepare("SELECT id FROM chapters WHERE work_id = ? AND chapter_number > ? ORDER BY chapter_number ASC LIMIT 1");
$nextStmt->execute([$chapter['work_id'], $chapter['chapter_number']]);
$nextChapter = $nextStmt->fetch();

// Ambil komentar chapter
$commentsStmt = $pdo->prepare("
    SELECT cm.*, u.username, u.avatar
    FROM comments cm
    JOIN users u ON cm.user_id = u.id
    WHERE cm.chapter_id = ?
    ORDER BY cm.created_at DESC
");
$commentsStmt->execute([$chapterId]);
$comments = $commentsStmt->fetchAll();

function renderChapterNav($workId, $prevChapter, $nextChapter) {
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 panel-dark p-3 my-3">
        <?php if ($prevChapter): ?>
            <a href="reader.php?chapter_id=<?= $prevChapter['id'] ?>" class="btn btn-gradient"><i class="fa-solid fa-arrow-left me-1"></i>Previous Chapter</a>
        <?php else: ?>
            <button class="btn btn-outline-secondary" disabled><i class="fa-solid fa-arrow-left me-1"></i>First Chapter</button>
        <?php endif; ?>

        <a href="work.php?id=<?= $workId ?>" class="btn btn-outline-light" style="border-color: var(--hairline);"><i class="fa-solid fa-book me-1"></i>Series Details</a>

        <?php if ($nextChapter): ?>
            <a href="reader.php?chapter_id=<?= $nextChapter['id'] ?>" class="btn btn-gradient">Next Chapter<i class="fa-solid fa-arrow-right ms-1"></i></a>
        <?php else: ?>
            <button class="btn btn-outline-secondary" disabled>Latest Chapter<i class="fa-solid fa-arrow-right ms-1"></i></button>
        <?php endif; ?>
    </div>
    <?php
}
?>

<div class="text-center mb-3">
    <h4 class="fw-bold text-info mb-1"><?= e($chapter['work_title']) ?></h4>
    <p class="text-light mb-0">Chapter <?= e($chapter['chapter_number']) ?> <?= $chapter['title'] ? '- ' . e($chapter['title']) : '' ?></p>
</div>

<!-- Navigasi di Gambar Pertama -->
<?php renderChapterNav($chapter['work_id'], $prevChapter, $nextChapter); ?>

<div class="bg-black rounded-4 shadow-lg py-2 overflow-hidden">
    <?php foreach ($pages as $index => $p): ?>
        <img src="uploads/chapters/<?= e($p['image_path']) ?>" alt="Page <?= $index + 1 ?>" class="reader-page-img" loading="lazy">
    <?php endforeach; ?>
</div>

<!-- Navigasi di Gambar Terakhir -->
<?php renderChapterNav($chapter['work_id'], $prevChapter, $nextChapter); ?>

<!-- Komentar Chapter -->
<div id="comments" class="panel-dark p-4 mt-4">
    <h5 class="fw-bold mb-3">Chapter Comments (<?= count($comments) ?>)</h5>
    <?php if ($user): ?>
        <form method="POST" class="mb-4">
            <textarea name="comment_text" rows="3" class="form-control input-ereschia mb-2" placeholder="Write your comment on this chapter..." required></textarea>
            <button type="submit" class="btn btn-gradient btn-sm px-4 py-2">Post Comment</button>
        </form>
    <?php else: ?>
        <div class="alert alert-dark border border-secondary border-opacity-25 py-2 small">
            Please <a href="auth.php" class="text-info fw-semibold text-decoration-none">Sign In</a> to post a comment. Your reading progress is saved automatically on this browser.
        </div>
    <?php endif; ?>

    <?php foreach ($comments as $cm): ?>
        <div class="d-flex gap-3 border-bottom border-secondary border-opacity-25 pb-3 mb-3">
            <img src="uploads/avatars/<?= e($cm['avatar']) ?>" onerror="this.src='https://via.placeholder.com/40/1d4ed8/ffffff?text=U'" class="rounded-circle" width="42" height="42" style="object-fit:cover;">
            <div>
                <div class="fw-bold text-info"><?= e($cm['username']) ?> <small class="text-secondary fw-normal ms-2"><?= date('M d, Y H:i', strtotime($cm['created_at'])) ?></small></div>
                <p class="mb-0 text-light opacity-75"><?= nl2br(e($cm['comment_text'])) ?></p>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php require_once 'footer.php'; ?>