<?php
require_once 'config.php';
$user = currentUser($pdo);
$unreadMails = $user ? unreadMailCount($pdo, $user['id']) : 0;
$currentPage = basename($_SERVER['PHP_SELF']);
$savedSearchBy = !$user ? getGuestActivity()['search_by'] : 'title';

$userMails = [];
if ($user) {
    $mStmt = $pdo->prepare("SELECT * FROM mails WHERE user_id = ? ORDER BY created_at DESC LIMIT 20");
    $mStmt->execute([$user['id']]);
    $userMails = $mStmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mymanhwa &mdash; Read & Publish Manga, Manhwa, Manhua & Comics</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark navbar-ereschia sticky-top py-2">
    <div class="container">
        <a class="navbar-brand brand-logo" href="index.php">MYMANHWA</a>
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navMain">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="navMain">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0 gap-1 ms-lg-3">
                <li class="nav-item">
                    <a class="nav-link nav-link-clean <?= $currentPage === 'index.php' ? 'active' : '' ?>" href="index.php">Discover</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link nav-link-clean <?= $currentPage === 'rankings.php' ? 'active' : '' ?>" href="rankings.php">Top 100</a>
                </li>
                <?php if ($user && $user['role'] === 'admin'): ?>
                    <li class="nav-item">
                        <a class="nav-link nav-link-clean text-warning <?= $currentPage === 'admin.php' ? 'active' : '' ?>" href="admin.php">Admin</a>
                    </li>
                <?php endif; ?>
            </ul>

            <!-- Live Search -->
            <div id="searchContainer" class="position-relative me-lg-3 my-2 my-lg-0" style="min-width: 295px;">
                <div class="input-group input-group-sm search-pill align-items-center">
                    <select id="liveSearchBy" class="form-select" style="max-width: 92px;">
                        <option value="title" <?= $savedSearchBy === 'title' ? 'selected' : '' ?>>Title</option>
                        <option value="artist" <?= $savedSearchBy === 'artist' ? 'selected' : '' ?>>Artist</option>
                        <option value="genre" <?= $savedSearchBy === 'genre' ? 'selected' : '' ?>>Genre</option>
                    </select>
                    <span class="text-secondary opacity-50">|</span>
                    <input type="text" id="liveSearchInput" class="form-control" placeholder="Search (e.g. A)..." autocomplete="off">
                    <span class="px-2 text-secondary"><i class="fa-solid fa-magnifying-glass"></i></span>
                </div>
                <div id="liveSearchResults"></div>
            </div>

            <!-- Account Controls -->
            <div class="d-flex align-items-center gap-2">
                <?php if ($user): ?>
                    <!-- Website Mail Popout -->
                    <div class="mail-popout-wrapper">
                        <button type="button" id="mailPopoutBtn" class="social-btn position-relative" title="Website Mail">
                            <i class="fa-regular fa-envelope"></i>
                            <?php if ($unreadMails > 0): ?>
                                <span id="mailUnreadBadge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-primary" style="font-size:0.65rem;"><?= $unreadMails ?></span>
                            <?php endif; ?>
                        </button>

                        <div id="mailPopoutPanel" class="mail-popout-panel">
                            <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom border-secondary border-opacity-25">
                                <span class="fw-bold small"><i class="fa-solid fa-inbox text-info me-2"></i>Website Mail</span>
                                <span class="badge bg-dark border border-secondary text-secondary" style="font-size:0.7rem;"><?= count($userMails) ?> messages</span>
                            </div>

                            <div class="mail-popout-body">
                                <?php if (empty($userMails)): ?>
                                    <div class="p-4 text-center text-secondary small">
                                        <i class="fa-regular fa-envelope-open fs-4 d-block mb-2 opacity-50"></i>
                                        No mail notifications yet.
                                    </div>
                                <?php else: ?>
                                    <?php foreach ($userMails as $m): ?>
                                        <div class="mail-item <?= (int)$m['is_read'] === 0 ? 'unread' : '' ?>">
                                            <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                                <div class="d-flex align-items-center gap-2 overflow-hidden">
                                                    <?php if ((int)$m['is_read'] === 0): ?>
                                                        <span class="mail-unread-dot"></span>
                                                    <?php endif; ?>
                                                    <strong class="small text-info text-truncate"><?= e($m['subject']) ?></strong>
                                                </div>
                                                <small class="text-muted flex-shrink-0" style="font-size:0.7rem;"><?= date('M d, H:i', strtotime($m['created_at'])) ?></small>
                                            </div>
                                            <p class="small text-light opacity-75 mb-0" style="font-size:0.8rem; line-height:1.45;">
                                                <?= nl2br(e($m['message'])) ?>
                                            </p>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <a href="profile.php" class="d-flex align-items-center gap-2 text-decoration-none text-light px-2 py-1 rounded-pill" style="background: rgba(255,255,255,0.06); border: 1px solid var(--hairline);">
                        <img src="uploads/avatars/<?= e($user['avatar']) ?>" onerror="this.src='https://via.placeholder.com/32/1d4ed8/ffffff?text=U'" class="rounded-circle" width="28" height="28" style="object-fit:cover;">
                        <span class="small fw-semibold pe-1"><?= e($user['username']) ?></span>
                    </a>
                    <a href="auth.php?logout=1" class="social-btn text-danger" title="Sign Out"><i class="fa-solid fa-arrow-right-from-bracket"></i></a>
                <?php else: ?>
                    <a href="auth.php?mode=login" class="nav-link-clean text-decoration-none">Sign In</a>
                    <a href="auth.php?mode=register" class="btn btn-gradient btn-sm px-3 py-2">Sign Up</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>
<main class="container py-4 pb-5 flex-grow-1">