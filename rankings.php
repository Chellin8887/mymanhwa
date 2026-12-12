<?php
require_once 'header.php';

$allowedTabs = ['All', 'Manhwa', 'Manga', 'Comic', 'Manhua'];
$tab = isset($_GET['category']) && in_array($_GET['category'], $allowedTabs) ? $_GET['category'] : 'All';
$ageSql = ageFilterSQL($user, 'w');

$catCondition = ($tab === 'All') ? "1=1" : "w.category = :category";
$sql = "
    SELECT w.*, u.username AS artist_name,
           COUNT(DISTINCT c.id) AS chapter_count,
           COALESCE(ROUND(AVG(r.score), 2), 0) AS avg_rating,
           COUNT(DISTINCT r.id) AS vote_count
    FROM works w
    JOIN users u ON w.artist_id = u.id
    LEFT JOIN chapters c ON c.work_id = w.id
    LEFT JOIN ratings r ON r.work_id = w.id
    WHERE w.visibility = 'public' AND $ageSql AND $catCondition
    GROUP BY w.id
    ORDER BY avg_rating DESC, vote_count DESC, w.created_at DESC
    LIMIT 100
";

$stmt = $pdo->prepare($sql);
if ($tab !== 'All') {
    $stmt->bindValue(':category', $tab);
}
$stmt->execute();
$topWorks = $stmt->fetchAll();
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
    <div>
        <h2 class="fw-bold mb-1">Top 100 Leaderboard</h2>
        <p class="small text-secondary mb-0">Highest rated series across Ereschia</p>
    </div>

    <div class="d-flex flex-wrap gap-2">
        <?php foreach ($allowedTabs as $t): ?>
            <a class="btn btn-sm px-3 py-2 rounded-pill <?= $tab === $t ? 'btn-gradient' : 'text-secondary' ?>"
               style="<?= $tab !== $t ? 'background: rgba(255,255,255,0.05); border: 1px solid var(--hairline);' : '' ?>"
               href="rankings.php?category=<?= urlencode($t) ?>">
                <?= e($t) ?>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<div class="d-flex flex-column gap-2">
    <?php if (empty($topWorks)): ?>
        <div class="panel-dark p-5 text-center text-secondary">No ranked works in <?= e($tab) ?> yet.</div>
    <?php else: ?>
        <?php foreach ($topWorks as $index => $w): ?>
            <?php
            $rank = $index + 1;
            $rankColor = $rank === 1 ? 'text-warning' : ($rank === 2 ? 'text-info' : ($rank === 3 ? 'text-primary' : 'text-secondary'));
            ?>
            <div class="scroll-item">
                <a href="work.php?id=<?= $w['id'] ?>" class="rank-row-card work-card-link d-flex align-items-center p-3 text-decoration-none text-light">
                    <div class="fw-bold fs-4 <?= $rankColor ?> text-center me-3" style="min-width: 48px;">
                        <?= $rank ?>
                    </div>
                    <img src="uploads/covers/<?= e($w['cover_image']) ?>"
                         onerror="this.src='https://via.placeholder.com/64x90/0b162e/ffffff?text=Cover'"
                         style="width: 56px; height: 80px; object-fit: cover; border-radius: 10px;" class="me-3">
                    <div class="flex-grow-1 overflow-hidden">
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <h6 class="fw-bold text-truncate mb-0"><?= e($w['title']) ?></h6>
                            <span class="pill-glass"><?= e($w['category']) ?></span>
                            <span class="pill-glass"><?= e($w['age_rating']) ?></span>
                        </div>
                        <div class="small text-secondary text-truncate">
                            <?= e($w['artist_name']) ?> &bull; <?= e($w['genre']) ?> &bull; <?= (int)$w['chapter_count'] ?> Chapters &bull; <?= e($w['status']) ?>
                        </div>
                    </div>
                    <div class="text-end ms-3">
                        <div class="fw-bold text-warning"><i class="fa-solid fa-star me-1"></i><?= number_format((float)$w['avg_rating'], 2) ?></div>
                        <div class="small text-secondary"><?= (int)$w['vote_count'] ?> votes</div>
                    </div>
                </a>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php require_once 'footer.php'; ?>