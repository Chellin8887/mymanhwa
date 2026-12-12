<?php
require_once 'header.php';
$ageSql = ageFilterSQL($user, 'w');

// Ambil aktivitas cookie jika pengunjung tidak login
$guestHistoryWorks = [];
$guestFavWorks = [];

if (!$user) {
    $guestActivity = getGuestActivity();

    // 1. Ambil daftar karya yang pernah dibaca pengunjung (Continue Reading)
    if (!empty($guestActivity['history'])) {
        $historyIds = array_map('intval', array_keys($guestActivity['history']));
        $placeholders = implode(',', array_fill(0, count($historyIds), '?'));
        $hStmt = $pdo->prepare("
            SELECT w.*, u.username AS artist_name,
                   COUNT(DISTINCT c.id) AS chapter_count,
                   COALESCE(ROUND(AVG(r.score), 1), 0) AS avg_rating
            FROM works w
            JOIN users u ON w.artist_id = u.id
            LEFT JOIN chapters c ON c.work_id = w.id
            LEFT JOIN ratings r ON r.work_id = w.id
            WHERE w.id IN ($placeholders) AND w.visibility = 'public' AND $ageSql
            GROUP BY w.id
        ");
        $hStmt->execute($historyIds);
        $fetchedHistory = [];
        foreach ($hStmt->fetchAll() as $row) {
            $fetchedHistory[$row['id']] = $row;
        }
        // Urutkan sesuai bacaan paling baru di cookie
        foreach ($guestActivity['history'] as $wId => $meta) {
            if (isset($fetchedHistory[(int)$wId])) {
                $item = $fetchedHistory[(int)$wId];
                $item['last_chapter_id'] = $meta['chapter_id'];
                $item['last_chapter_num'] = $meta['chapter_number'];
                $guestHistoryWorks[] = $item;
            }
        }
    }

    // 2. Ambil daftar karya favorit pengunjung dari cookie
    if (!empty($guestActivity['favorites'])) {
        $favIds = array_map('intval', $guestActivity['favorites']);
        $placeholders = implode(',', array_fill(0, count($favIds), '?'));
        $fStmt = $pdo->prepare("
            SELECT w.*, u.username AS artist_name,
                   COUNT(DISTINCT c.id) AS chapter_count,
                   COALESCE(ROUND(AVG(r.score), 1), 0) AS avg_rating
            FROM works w
            JOIN users u ON w.artist_id = u.id
            LEFT JOIN chapters c ON c.work_id = w.id
            LEFT JOIN ratings r ON r.work_id = w.id
            WHERE w.id IN ($placeholders) AND w.visibility = 'public' AND $ageSql
            GROUP BY w.id
        ");
        $fStmt->execute($favIds);
        $guestFavWorks = $fStmt->fetchAll();
    }
}

// Trending: Most reads in the last 7 days
$trendingStmt = $pdo->query("
    SELECT w.*, u.username AS artist_name,
           COUNT(DISTINCT c.id) AS chapter_count,
           COUNT(cv.id) AS weekly_views,
           COALESCE(ROUND(AVG(r.score), 1), 0) AS avg_rating
    FROM works w
    JOIN users u ON w.artist_id = u.id
    LEFT JOIN chapters c ON c.work_id = w.id
    LEFT JOIN chapter_views cv ON cv.work_id = w.id AND cv.viewed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    LEFT JOIN ratings r ON r.work_id = w.id
    WHERE w.visibility = 'public' AND $ageSql
    GROUP BY w.id
    ORDER BY weekly_views DESC, w.created_at DESC
    LIMIT 8
");
$trendingWorks = $trendingStmt->fetchAll();

// Latest Releases
$latestStmt = $pdo->query("
    SELECT w.*, u.username AS artist_name,
           COUNT(DISTINCT c.id) AS chapter_count,
           COALESCE(ROUND(AVG(r.score), 1), 0) AS avg_rating
    FROM works w
    JOIN users u ON w.artist_id = u.id
    LEFT JOIN chapters c ON c.work_id = w.id
    LEFT JOIN ratings r ON r.work_id = w.id
    WHERE w.visibility = 'public' AND $ageSql
    GROUP BY w.id
    ORDER BY w.created_at DESC
");
$latestWorks = $latestStmt->fetchAll();

$spotlight = $trendingWorks[0] ?? null;

function renderPosterCard($work, $rankNumber = null, $continueChapter = null) {
    $agePill = '';
    if ($work['age_rating'] === '18+') {
        $agePill = '<span class="pill-age-18">18+</span>';
    } elseif ($work['age_rating'] === '13+') {
        $agePill = '<span class="pill-age-13">13+</span>';
    }

    $targetLink = $continueChapter
        ? "reader.php?chapter_id=" . (int)$continueChapter['chapter_id']
        : "work.php?id=" . (int)$work['id'];
    ?>
    <div class="col-6 col-sm-4 col-md-3 col-lg-3 scroll-item">
        <a href="<?= $targetLink ?>" class="work-card-link">
            <div class="poster-frame mb-2">
                <img src="uploads/covers/<?= e($work['cover_image']) ?>"
                     onerror="this.src='https://via.placeholder.com/300x450/0b162e/94a3b8?text=Ereschia'"
                     alt="<?= e($work['title']) ?>" loading="lazy">
                <div class="poster-vignette"></div>

                <div class="position-absolute top-0 start-0 end-0 d-flex justify-content-between p-2">
                    <span class="pill-glass"><?= e($work['category']) ?></span>
                    <?= $agePill ?>
                </div>

                <?php if ($rankNumber !== null): ?>
                    <span class="rank-badge-number">#<?= $rankNumber ?></span>
                <?php endif; ?>

                <?php if ($continueChapter): ?>
                    <div class="position-absolute bottom-0 start-0 p-2">
                        <span class="badge bg-primary"><i class="fa-solid fa-play me-1"></i>Ch. <?= e($continueChapter['chapter_number']) ?></span>
                    </div>
                <?php endif; ?>

                <div class="position-absolute bottom-0 end-0 p-2">
                    <span class="pill-glass"><i class="fa-solid fa-star text-warning me-1"></i><?= $work['avg_rating'] ?></span>
                </div>
            </div>

            <div class="px-1">
                <h6 class="fw-bold text-truncate mb-0" style="font-size: 0.95rem;"><?= e($work['title']) ?></h6>
                <div class="small text-secondary text-truncate">
                    <?= e($work['artist_name']) ?> &bull; <?= (int)$work['chapter_count'] ?> Ch
                </div>
            </div>
        </a>
    </div>
    <?php
}
?>

<!-- Hero Spotlight -->
<?php if ($spotlight): ?>
<section class="hero-spotlight mb-5 scroll-item">
    <div class="hero-backdrop" style="background-image: url('uploads/covers/<?= e($spotlight['cover_image']) ?>');"></div>
    <div class="hero-content d-flex flex-column flex-md-row align-items-center gap-4">
        <img src="uploads/covers/<?= e($spotlight['cover_image']) ?>"
             onerror="this.src='https://via.placeholder.com/240x360/0b162e/ffffff?text=Cover'"
             alt="<?= e($spotlight['title']) ?>" class="hero-poster">
        <div class="text-center text-md-start flex-grow-1">
            <div class="d-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill mb-3"
                 style="background: rgba(37, 99, 235, 0.25); border: 1px solid rgba(96, 165, 250, 0.35); font-size: 0.78rem; font-weight: 600;">
                <span class="text-info">#1 TRENDING THIS WEEK</span>
                <span class="text-secondary">&bull;</span>
                <span><?= (int)$spotlight['weekly_views'] ?> reads in 7d</span>
            </div>
            <h1 class="fw-bold display-6 mb-2"><?= e($spotlight['title']) ?></h1>
            <p class="text-secondary mb-3">
                By <span class="text-white fw-medium"><?= e($spotlight['artist_name']) ?></span>
                &bull; <?= e($spotlight['category']) ?>
                &bull; <?= e($spotlight['genre']) ?>
                &bull; <span class="badge bg-dark border border-secondary"><?= e($spotlight['age_rating']) ?></span>
            </p>
            <?php if (!empty($spotlight['synopsis'])): ?>
                <p class="text-light opacity-75 mb-4" style="max-width: 620px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;">
                    <?= e($spotlight['synopsis']) ?>
                </p>
            <?php endif; ?>
            <a href="work.php?id=<?= $spotlight['id'] ?>" class="btn btn-gradient px-4 py-2 work-card-link">
                Read Series <i class="fa-solid fa-arrow-right ms-2"></i>
            </a>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Continue Reading (Aktivitas Pengunjung Tanpa Akun dari Cookie) -->
<?php if (!$user && !empty($guestHistoryWorks)): ?>
<section class="mb-5">
    <div class="d-flex justify-content-between align-items-end mb-3">
        <div>
            <h4 class="fw-bold mb-0"><i class="fa-solid fa-clock-rotate-left text-info me-2"></i>Continue Reading</h4>
            <p class="small text-secondary mb-0">Recognized from your browser activity &bull; <a href="auth.php?mode=register" class="text-info text-decoration-none">Sign up</a> to sync across devices</p>
        </div>
    </div>
    <div class="row g-3 g-md-4">
        <?php foreach (array_slice($guestHistoryWorks, 0, 4) as $hw): ?>
            <?php renderPosterCard($hw, null, [
                'chapter_id'     => $hw['last_chapter_id'],
                'chapter_number' => $hw['last_chapter_num']
            ]); ?>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<!-- Guest Bookmarks (Karya yang Di-Like Pengunjung Tanpa Akun) -->
<?php if (!$user && !empty($guestFavWorks)): ?>
<section class="mb-5">
    <div class="d-flex justify-content-between align-items-end mb-3">
        <div>
            <h4 class="fw-bold mb-0"><i class="fa-solid fa-bookmark text-info me-2"></i>Saved in Browser</h4>
            <p class="small text-secondary mb-0">Your bookmarked series stored via browser cookie</p>
        </div>
    </div>
    <div class="row g-3 g-md-4">
        <?php foreach (array_slice($guestFavWorks, 0, 4) as $fw): ?>
            <?php renderPosterCard($fw); ?>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<!-- Trending This Week -->
<section class="mb-5">
    <div class="d-flex justify-content-between align-items-end mb-3">
        <div>
            <h4 class="fw-bold mb-0">Trending This Week</h4>
            <p class="small text-secondary mb-0">Most read titles over the past 7 days</p>
        </div>
        <a href="rankings.php" class="small text-decoration-none text-info fw-semibold">View Top 100 &rarr;</a>
    </div>

    <div class="row g-3 g-md-4">
        <?php if (empty($trendingWorks)): ?>
            <div class="col-12">
                <div class="panel-dark p-5 text-center text-secondary">
                    No public works published yet. Request creator access from your profile to release the first series.
                </div>
            </div>
        <?php else: ?>
            <?php foreach ($trendingWorks as $idx => $w): ?>
                <?php renderPosterCard($w, $idx + 1); ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>

<!-- Latest Releases -->
<section>
    <div class="d-flex justify-content-between align-items-end mb-3">
        <div>
            <h4 class="fw-bold mb-0">Latest Releases</h4>
            <p class="small text-secondary mb-0">
                Showing <?= allow18Plus($user) ? '3+, 13+ & 18+' : '3+ & 13+ (Enable 18+ in Profile)' ?>
            </p>
        </div>
    </div>

    <div class="row g-3 g-md-4">
        <?php if (empty($latestWorks)): ?>
            <div class="col-12"><div class="panel-dark p-4 text-center text-secondary">No releases available right now.</div></div>
        <?php else: ?>
            <?php foreach ($latestWorks as $w): ?>
                <?php renderPosterCard($w); ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>

<?php require_once 'footer.php'; ?>
