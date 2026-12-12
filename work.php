<?php
require_once 'config.php';
$user = currentUser($pdo);

$workId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$msg = '';

// Deteksi jika total ukuran file upload melebihi batas post_max_size di php.ini
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && !empty($_SERVER['CONTENT_LENGTH'])) {
    $msg = "<div class='alert alert-danger border-0 rounded-3'>Total file size exceeds server limit (<code>post_max_size</code> in <code>php.ini</code>). Try uploading fewer or smaller images per batch.</div>";
}

$stmt = $pdo->prepare("
    SELECT w.*, u.username AS artist_name,
           COALESCE(ROUND(AVG(r.score), 2), 0) AS avg_rating,
           COUNT(DISTINCT r.id) AS total_votes
    FROM works w
    JOIN users u ON w.artist_id = u.id
    LEFT JOIN ratings r ON r.work_id = w.id
    WHERE w.id = ?
    GROUP BY w.id
");
$stmt->execute([$workId]);
$work = $stmt->fetch();

$isOwner = $work && $user && ((int)$user['id'] === (int)$work['artist_id']);
$isAdmin = $work && $user && ($user['role'] === 'admin');
$canManage = $isOwner || $isAdmin;

// =========================================================================
// SEMUA PROSES POST DIJALANKAN SEBELUM header.php AGAR REDIRECT TIDAK ERROR
// =========================================================================
if ($work && $_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. Proses Like / Favorite (User Login maupun Guest Cookie)
    if (isset($_POST['toggle_fav'])) {
        if ($user) {
            $checkFav = $pdo->prepare("SELECT id FROM favorites WHERE work_id = ? AND user_id = ?");
            $checkFav->execute([$workId, $user['id']]);
            if ($checkFav->fetch()) {
                $pdo->prepare("DELETE FROM favorites WHERE work_id = ? AND user_id = ?")->execute([$workId, $user['id']]);
            } else {
                $pdo->prepare("INSERT INTO favorites (work_id, user_id) VALUES (?, ?)")->execute([$workId, $user['id']]);
            }
        } else {
            toggleGuestFavorite($workId);
        }
        header("Location: work.php?id=$workId");
        exit;
    }

    // 2. Proses Rating Karya (Aman tanpa bergantung pada UNIQUE index)
    if (isset($_POST['rate_score'])) {
        if (!$user) {
            header("Location: auth.php");
            exit;
        }
        $score = max(1, min(10, (int)$_POST['rate_score']));
        $checkRate = $pdo->prepare("SELECT id FROM ratings WHERE work_id = ? AND user_id = ?");
        $checkRate->execute([$workId, $user['id']]);
        $existingRateId = $checkRate->fetchColumn();

        if ($existingRateId) {
            $pdo->prepare("UPDATE ratings SET score = ? WHERE id = ?")->execute([$score, $existingRateId]);
        } else {
            $pdo->prepare("INSERT INTO ratings (work_id, user_id, score) VALUES (?, ?, ?)")->execute([$workId, $user['id'], $score]);
        }

        header("Location: work.php?id=$workId&rated=1");
        exit;
    }

    // 3. Proses Save Settings Karya (Status, Visibility, Age Rating)
    if (isset($_POST['update_work']) && $canManage) {
        $status = (isset($_POST['status']) && in_array($_POST['status'], ['Ongoing', 'End']))
            ? $_POST['status']
            : $work['status'];

        $visibility = (isset($_POST['visibility']) && in_array($_POST['visibility'], ['private', 'public']))
            ? $_POST['visibility']
            : $work['visibility'];

        $ageRating = ($isAdmin && isset($_POST['age_rating']) && in_array($_POST['age_rating'], ['3+', '13+', '18+']))
            ? $_POST['age_rating']
            : $work['age_rating'];

        $upd = $pdo->prepare("UPDATE works SET status = ?, visibility = ?, age_rating = ? WHERE id = ?");
        $upd->execute([$status, $visibility, $ageRating, $workId]);

        header("Location: work.php?id=$workId&updated=1");
        exit;
    }

    // 4. Proses Upload Multi-Foto Chapter
    if (isset($_POST['upload_chapter']) && $canManage) {
        $chNum = (float)($_POST['chapter_number'] ?? 0);
        $chTitle = trim($_POST['chapter_title'] ?? '');
        $files = $_FILES['pages'] ?? null;

        $validIndices = [];
        if ($files && isset($files['name']) && is_array($files['name'])) {
            for ($i = 0; $i < count($files['name']); $i++) {
                if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $validIndices[] = $i;
                }
            }
        }

        $totalFiles = count($validIndices);
        if ($totalFiles < 1 || $totalFiles > 200) {
            $msg = "<div class='alert alert-danger border-0 rounded-3'>Please select between 1 and 200 valid images. Currently received: $totalFiles image(s).</div>";
        } else {
            if (!is_dir('uploads/chapters')) {
                mkdir('uploads/chapters', 0755, true);
            }

            $insCh = $pdo->prepare("INSERT INTO chapters (work_id, chapter_number, title) VALUES (?, ?, ?)");
            $insCh->execute([$workId, $chNum, $chTitle]);
            $chapterId = (int)$pdo->lastInsertId();

            $insPage = $pdo->prepare("INSERT INTO chapter_pages (chapter_id, page_order, image_path) VALUES (?, ?, ?)");
            $order = 1;
            foreach ($validIndices as $idx) {
                $ext = strtolower(pathinfo($files['name'][$idx], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'])) {
                    $ext = 'jpg';
                }
                $newName = "ch_{$chapterId}_{$order}_" . uniqid() . "." . $ext;
                if (move_uploaded_file($files['tmp_name'][$idx], "uploads/chapters/$newName")) {
                    $insPage->execute([$chapterId, $order, $newName]);
                    $order++;
                }
            }

            $uploadedCount = $order - 1;
            header("Location: work.php?id=$workId&ch_uploaded=$uploadedCount&ch_num=$chNum");
            exit;
        }
    }
}

require_once 'header.php';

if (!$work) {
    echo "<div class='alert alert-danger border-0 rounded-3'>Work not found.</div>";
    require_once 'footer.php';
    exit;
}

if ($work['visibility'] === 'private' && !$canManage) {
    echo "<div class='alert alert-warning border-0 rounded-3'>This work is currently set to Private by the creator.</div>";
    require_once 'footer.php';
    exit;
}

if ($work['age_rating'] === '18+' && !allow18Plus($user) && !$canManage) {
    echo "<div class='alert alert-danger border-0 rounded-3'>This work is rated 18+. Enable 18+ content in Profile Settings to view it.</div>";
    require_once 'footer.php';
    exit;
}

$chaptersStmt = $pdo->prepare("SELECT * FROM chapters WHERE work_id = ? ORDER BY chapter_number ASC");
$chaptersStmt->execute([$workId]);
$chapters = $chaptersStmt->fetchAll();

// Cek Status Favorit, Rating & Riwayat Baca
$isFav = false;
$userRating = 0;
$guestLastRead = null;

if ($user) {
    $f = $pdo->prepare("SELECT id FROM favorites WHERE work_id = ? AND user_id = ?");
    $f->execute([$workId, $user['id']]);
    $isFav = (bool)$f->fetch();

    $ur = $pdo->prepare("SELECT score FROM ratings WHERE work_id = ? AND user_id = ?");
    $ur->execute([$workId, $user['id']]);
    $userRating = (int)$ur->fetchColumn();
} else {
    $isFav = isGuestFavorite($workId);
    $guestActivity = getGuestActivity();
    $guestLastRead = $guestActivity['history'][(string)$workId] ?? null;
}
?>

<?= $msg ?>
<?php if (isset($_GET['updated'])): ?>
    <div class="alert alert-success border-0 rounded-3"><i class="fa-solid fa-circle-check me-2"></i>Work settings updated!</div>
<?php endif; ?>
<?php if (isset($_GET['rated'])): ?>
    <div class="alert alert-success border-0 rounded-3"><i class="fa-solid fa-star me-2 text-warning"></i>Your rating has been saved!</div>
<?php endif; ?>
<?php if (isset($_GET['ch_uploaded'])): ?>
    <div class="alert alert-success border-0 rounded-3"><i class="fa-solid fa-circle-check me-2"></i>Chapter <?= e($_GET['ch_num'] ?? '') ?> published with <?= (int)$_GET['ch_uploaded'] ?> pages!</div>
<?php endif; ?>

<div class="panel-dark p-4 mb-4">
    <div class="row g-4">
        <div class="col-md-4 col-lg-3 text-center">
            <img src="uploads/covers/<?= e($work['cover_image']) ?>"
                 onerror="this.src='https://via.placeholder.com/300x450/0b162e/94a3b8?text=Ereschia'"
                 class="img-fluid rounded-4 shadow" style="max-height: 360px; object-fit: cover; border: 1px solid var(--hairline);">
        </div>
        <div class="col-md-8 col-lg-9">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="pill-glass"><?= e($work['category']) ?></span>
                <span class="pill-age-18"><?= e($work['age_rating']) ?></span>
                <span class="badge <?= $work['status'] === 'Ongoing' ? 'bg-success' : 'bg-secondary' ?>"><?= e($work['status']) ?></span>
                <span class="pill-glass"><?= strtoupper(e($work['visibility'])) ?></span>
            </div>
            <h2 class="fw-bold mb-1"><?= e($work['title']) ?></h2>
            <p class="text-secondary mb-2">Artist: <strong class="text-white"><?= e($work['artist_name']) ?></strong> &bull; Genre: <strong class="text-white"><?= e($work['genre']) ?></strong></p>
            <p class="text-light opacity-75"><?= nl2br(e($work['synopsis'])) ?></p>

            <div class="d-flex flex-wrap align-items-center gap-3 my-3">
                <div class="fs-5 text-warning fw-bold">
                    <i class="fa-solid fa-star me-1"></i><?= $work['avg_rating'] ?> / 10 <small class="text-secondary fs-6">(<?= $work['total_votes'] ?> votes)</small>
                </div>
                <span class="text-secondary"><i class="fa-solid fa-layer-group text-info me-1"></i><?= count($chapters) ?> Chapters</span>
            </div>

            <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
                <?php if ($guestLastRead): ?>
                    <a href="reader.php?chapter_id=<?= (int)$guestLastRead['chapter_id'] ?>" class="btn btn-gradient px-3">
                        <i class="fa-solid fa-play me-1"></i> Continue Ch. <?= e($guestLastRead['chapter_number']) ?>
                    </a>
                <?php elseif (!empty($chapters)): ?>
                    <a href="reader.php?chapter_id=<?= (int)$chapters[0]['id'] ?>" class="btn btn-gradient px-3">
                        Read First Chapter
                    </a>
                <?php endif; ?>

                <form method="POST" class="d-inline">
                    <button type="submit" name="toggle_fav" class="btn <?= $isFav ? 'btn-danger' : 'btn-outline-danger' ?>">
                        <i class="fa-solid fa-heart me-1"></i><?= $isFav ? ($user ? 'Favorited' : 'Saved in Browser') : ($user ? 'Like / Favorite' : 'Bookmark (Guest)') ?>
                    </button>
                </form>

                <?php if ($user): ?>
                    <form method="POST" class="d-flex align-items-center gap-2">
                        <select name="rate_score" class="form-select form-select-sm input-ereschia" style="width: 130px;">
                            <?php for ($s = 10; $s >= 1; $s--): ?>
                                <option value="<?= $s ?>" <?= ($userRating > 0 ? $userRating === $s : $s === 10) ? 'selected' : '' ?>>
                                    <?= $s ?> <?= $s === 1 ? 'Star' : 'Stars' ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                        <button type="submit" class="btn btn-warning btn-sm fw-bold px-3">
                            <?= $userRating > 0 ? 'Update Rate' : 'Rate' ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($canManage): ?>
<div class="panel-dark p-4 mb-4">
    <h5 class="fw-bold text-info mb-3">Creator / Admin Management</h5>

    <!-- Form Save Settings -->
    <form method="POST" class="row g-3 align-items-end mb-4">
        <div class="col-md-3">
            <label class="form-label small text-secondary">Publication Status</label>
            <select name="status" class="form-select input-ereschia">
                <option value="Ongoing" <?= $work['status'] === 'Ongoing' ? 'selected' : '' ?>>Ongoing</option>
                <option value="End" <?= $work['status'] === 'End' ? 'selected' : '' ?>>End</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small text-secondary">Visibility (Default: Private)</label>
            <select name="visibility" class="form-select input-ereschia">
                <option value="private" <?= $work['visibility'] === 'private' ? 'selected' : '' ?>>Private</option>
                <option value="public" <?= $work['visibility'] === 'public' ? 'selected' : '' ?>>Public</option>
            </select>
        </div>
        <?php if ($isAdmin): ?>
        <div class="col-md-3">
            <label class="form-label small text-warning">Admin: Age Recommendation</label>
            <select name="age_rating" class="form-select input-ereschia text-warning">
                <option value="3+" <?= $work['age_rating'] === '3+' ? 'selected' : '' ?>>3+</option>
                <option value="13+" <?= $work['age_rating'] === '13+' ? 'selected' : '' ?>>13+</option>
                <option value="18+" <?= $work['age_rating'] === '18+' ? 'selected' : '' ?>>18+</option>
            </select>
        </div>
        <?php endif; ?>
        <div class="col-md-3">
            <button type="submit" name="update_work" class="btn btn-gradient w-100 py-2">Save Settings</button>
        </div>
    </form>

    <hr class="border-secondary border-opacity-25">

    <!-- Form Add New Chapter dengan Multi-Image Accumulator -->
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 class="fw-bold text-light mb-0">Add New Chapter (Up to 200 Images)</h6>
        <span class="badge bg-primary" id="selectedPagesBadge">0 images queued</span>
    </div>
    <p class="small text-secondary mb-3">
        You can select multiple photos at once (hold <code>Ctrl</code> / <code>Shift</code>) or click <strong>Add Photos</strong> multiple times to keep appending pages.
    </p>

    <form method="POST" enctype="multipart/form-data" id="chapterUploadForm" class="row g-3">
        <div class="col-md-3">
            <label class="form-label small text-secondary">Chapter Number *</label>
            <input type="number" step="0.1" name="chapter_number" class="form-control input-ereschia" placeholder="e.g. 1 or 1.5" required>
        </div>
        <div class="col-md-5">
            <label class="form-label small text-secondary">Chapter Title (Optional)</label>
            <input type="text" name="chapter_title" class="form-control input-ereschia" placeholder="e.g. The Awakening">
        </div>
        <div class="col-md-4 d-flex align-items-end gap-2">
            <!-- Picker untuk memilih foto berulang kali tanpa menimpa foto sebelumnya -->
            <input type="file" id="chapterPhotoPicker" accept="image/*" multiple class="d-none">
            <!-- Input asli yang dikirim ke PHP -->
            <input type="file" name="pages[]" id="chapterPagesInput" accept="image/*" multiple class="d-none">

            <button type="button" class="btn btn-outline-info flex-grow-1 py-2" onclick="document.getElementById('chapterPhotoPicker').click()">
                <i class="fa-solid fa-images me-1"></i> Add Photos
            </button>
            <button type="button" class="btn btn-outline-secondary py-2 d-none" id="clearPhotosBtn" onclick="clearChapterPhotos()" title="Clear all selected photos">
                <i class="fa-solid fa-trash"></i>
            </button>
        </div>

        <!-- Area Dropzone & Preview Urutan Halaman -->
        <div class="col-12">
            <div id="chapterDropzone"
                 class="p-3 rounded-4 text-center"
                 style="border: 1.5px dashed rgba(96, 165, 250, 0.45); background: rgba(6, 8, 14, 0.55); cursor: pointer;"
                 onclick="if(event.target.id === 'chapterDropzone' || event.target.id === 'dropzoneHint') document.getElementById('chapterPhotoPicker').click()">
                <div id="dropzoneHint" class="small text-secondary py-2">
                    <i class="fa-solid fa-cloud-arrow-up fs-4 text-info d-block mb-1"></i>
                    Click <strong>Add Photos</strong> or drag &amp; drop multiple chapter pages here
                </div>
                <div id="chapterPreviewGrid" class="row g-2 text-start"></div>
            </div>
        </div>

        <div class="col-12">
            <button type="submit" name="upload_chapter" id="submitChapterBtn" class="btn btn-gradient px-4 py-2">
                <i class="fa-solid fa-upload me-1"></i> Upload Chapter
            </button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="panel-dark p-4">
    <h4 class="fw-bold mb-3">Chapters</h4>
    <?php if (empty($chapters)): ?>
        <p class="text-secondary mb-0">No chapters uploaded yet.</p>
    <?php else: ?>
        <div class="d-flex flex-column gap-2">
            <?php foreach ($chapters as $ch): ?>
                <?php $isLastReadCh = ($guestLastRead && (int)$guestLastRead['chapter_id'] === (int)$ch['id']); ?>
                <a href="reader.php?chapter_id=<?= $ch['id'] ?>" class="rank-row-card p-3 text-decoration-none text-light d-flex justify-content-between align-items-center">
                    <span>
                        <strong>Chapter <?= e($ch['chapter_number']) ?></strong>
                        <?= $ch['title'] ? '- ' . e($ch['title']) : '' ?>
                        <?php if ($isLastReadCh): ?>
                            <span class="badge bg-primary ms-2">Last Read</span>
                        <?php endif; ?>
                    </span>
                    <span class="small text-secondary"><?= date('M d, Y', strtotime($ch['created_at'])) ?> <i class="fa-solid fa-chevron-right ms-2 text-info"></i></span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($canManage): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const picker = document.getElementById('chapterPhotoPicker');
    const finalInput = document.getElementById('chapterPagesInput');
    const previewGrid = document.getElementById('chapterPreviewGrid');
    const dropzone = document.getElementById('chapterDropzone');
    const hint = document.getElementById('dropzoneHint');
    const badge = document.getElementById('selectedPagesBadge');
    const clearBtn = document.getElementById('clearPhotosBtn');
    const uploadForm = document.getElementById('chapterUploadForm');

    const dt = new DataTransfer();

    function syncAndRender() {
        finalInput.files = dt.files;
        const count = dt.files.length;
        badge.textContent = count + (count === 1 ? ' image queued' : ' images queued');
        hint.classList.toggle('d-none', count > 0);
        clearBtn.classList.toggle('d-none', count === 0);

        previewGrid.innerHTML = '';
        Array.from(dt.files).forEach((file, idx) => {
            const url = URL.createObjectURL(file);
            const col = document.createElement('div');
            col.className = 'col-4 col-sm-3 col-md-2';
            col.innerHTML = `
                <div class="position-relative rounded-3 overflow-hidden border border-secondary border-opacity-25 bg-black">
                    <img src="${url}" style="width:100%; height:110px; object-fit:cover; display:block;">
                    <span class="badge bg-dark bg-opacity-75 position-absolute top-0 start-0 m-1" style="font-size:0.68rem;">#${idx + 1}</span>
                    <button type="button" class="btn btn-danger btn-sm position-absolute top-0 end-0 m-1 py-0 px-1"
                            style="font-size:0.7rem; line-height:1.2;" onclick="removeChapterPhoto(${idx})" title="Remove page">
                        &times;
                    </button>
                    <div class="px-1 py-1 text-truncate small text-secondary" style="font-size:0.68rem;">${file.name}</div>
                </div>
            `;
            previewGrid.appendChild(col);
        });
    }

    function appendFiles(fileList) {
        Array.from(fileList).forEach(file => {
            if (!file.type.startsWith('image/')) return;
            if (dt.files.length >= 200) return;
            dt.items.add(file);
        });
        syncAndRender();
    }

    picker.addEventListener('change', (e) => {
        appendFiles(e.target.files);
        picker.value = ''; // Reset picker agar bisa menambah foto lagi berulang kali
    });

    dropzone.addEventListener('dragover', (e) => {
        e.preventDefault();
        dropzone.style.borderColor = '#3b82f6';
        dropzone.style.background = 'rgba(37, 99, 235, 0.12)';
    });

    dropzone.addEventListener('dragleave', () => {
        dropzone.style.borderColor = 'rgba(96, 165, 250, 0.45)';
        dropzone.style.background = 'rgba(6, 8, 14, 0.55)';
    });

    dropzone.addEventListener('drop', (e) => {
        e.preventDefault();
        dropzone.style.borderColor = 'rgba(96, 165, 250, 0.45)';
        dropzone.style.background = 'rgba(6, 8, 14, 0.55)';
        if (e.dataTransfer && e.dataTransfer.files) {
            appendFiles(e.dataTransfer.files);
        }
    });

    uploadForm.addEventListener('submit', (e) => {
        if (dt.files.length === 0) {
            e.preventDefault();
            alert('Please add at least 1 chapter image before uploading.');
        }
    });

    window.removeChapterPhoto = (indexToRemove) => {
        const kept = Array.from(dt.files).filter((_, i) => i !== indexToRemove);
        dt.items.clear();
        kept.forEach(f => dt.items.add(f));
        syncAndRender();
    };

    window.clearChapterPhotos = () => {
        dt.items.clear();
        syncAndRender();
    };
});
</script>
<?php endif; ?>

<?php require_once 'footer.php'; ?>