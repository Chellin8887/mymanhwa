<?php
require_once 'config.php';
$user = currentUser($pdo);

// Pastikan hanya Admin yang bisa mengakses halaman ini
if (!$user || $user['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}

// =========================================================================
// SEMUA PROSES POST DIJALANKAN SEBELUM header.php AGAR REDIRECT TIDAK ERROR
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. Proses Approve / Reject Pengajuan Creator
    if (isset($_POST['handle_request'])) {
        $reqId = (int)$_POST['req_id'];
        $decision = $_POST['decision'] ?? '';

        $reqStmt = $pdo->prepare("SELECT * FROM creator_requests WHERE id = ?");
        $reqStmt->execute([$reqId]);
        $req = $reqStmt->fetch();

        if ($req && in_array($decision, ['approve', 'reject'])) {
            if ($decision === 'approve') {
                $pdo->prepare("UPDATE creator_requests SET status = 'approved' WHERE id = ?")->execute([$reqId]);
                $pdo->prepare("UPDATE users SET role = 'creator' WHERE id = ? AND role = 'user'")->execute([$req['user_id']]);
                $pdo->prepare("INSERT INTO mails (user_id, subject, message) VALUES (?, ?, ?)")->execute([
                    $req['user_id'],
                    'Creator Request Approved',
                    'Congratulations! Your request to become a creator has been approved by the Admin. You can now release new series from your Profile page.'
                ]);
            } else {
                $pdo->prepare("UPDATE creator_requests SET status = 'rejected' WHERE id = ?")->execute([$reqId]);
                $pdo->prepare("INSERT INTO mails (user_id, subject, message) VALUES (?, ?, ?)")->execute([
                    $req['user_id'],
                    'Creator Request Update',
                    'Thank you for your interest. Your creator publishing request was not approved at this time. You may submit a new request later with more details.'
                ]);
            }
        }

        header("Location: admin.php?status=req_done");
        exit;
    }

    // 2. Proses Ubah Role User (User / Creator / Admin)
    if (isset($_POST['update_user_role'])) {
        $targetUserId = (int)$_POST['target_user_id'];
        $newRole = $_POST['new_role'] ?? 'user';

        if ($targetUserId !== (int)$user['id'] && in_array($newRole, ['user', 'creator', 'admin'])) {
            $pdo->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$newRole, $targetUserId]);
        }

        header("Location: admin.php?status=role_done");
        exit;
    }

    // 3. Proses Moderasi Karya (Age Rating & Visibility)
    if (isset($_POST['update_work_admin'])) {
        $workId = (int)$_POST['work_id'];
        $ageRating = in_array($_POST['age_rating'], ['3+', '13+', '18+']) ? $_POST['age_rating'] : '13+';
        $visibility = in_array($_POST['visibility'], ['public', 'private']) ? $_POST['visibility'] : 'private';

        $pdo->prepare("UPDATE works SET age_rating = ?, visibility = ? WHERE id = ?")
            ->execute([$ageRating, $visibility, $workId]);

        header("Location: admin.php?status=work_updated");
        exit;
    }

    // 4. Proses Hapus Karya
    if (isset($_POST['delete_work'])) {
        $workId = (int)$_POST['work_id'];

        $wStmt = $pdo->prepare("SELECT cover_image FROM works WHERE id = ?");
        $wStmt->execute([$workId]);
        $cover = $wStmt->fetchColumn();

        if ($cover && file_exists("uploads/covers/" . basename($cover))) {
            @unlink("uploads/covers/" . basename($cover));
        }

        // Bersihkan data terkait karya sebelum menghapus karya
        $chIdsStmt = $pdo->prepare("SELECT id FROM chapters WHERE work_id = ?");
        $chIdsStmt->execute([$workId]);
        $chIds = $chIdsStmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($chIds)) {
            $placeholders = implode(',', array_fill(0, count($chIds), '?'));
            $pagesStmt = $pdo->prepare("SELECT image_path FROM chapter_pages WHERE chapter_id IN ($placeholders)");
            $pagesStmt->execute($chIds);
            foreach ($pagesStmt->fetchAll(PDO::FETCH_COLUMN) as $imgPath) {
                if ($imgPath && file_exists("uploads/chapters/" . basename($imgPath))) {
                    @unlink("uploads/chapters/" . basename($imgPath));
                }
            }
            $pdo->prepare("DELETE FROM chapter_pages WHERE chapter_id IN ($placeholders)")->execute($chIds);
            $pdo->prepare("DELETE FROM comments WHERE chapter_id IN ($placeholders)")->execute($chIds);
        }

        $pdo->prepare("DELETE FROM chapters WHERE work_id = ?")->execute([$workId]);
        $pdo->prepare("DELETE FROM favorites WHERE work_id = ?")->execute([$workId]);
        $pdo->prepare("DELETE FROM ratings WHERE work_id = ?")->execute([$workId]);
        $pdo->prepare("DELETE FROM chapter_views WHERE work_id = ?")->execute([$workId]);
        $pdo->prepare("DELETE FROM works WHERE id = ?")->execute([$workId]);

        header("Location: admin.php?status=work_deleted");
        exit;
    }

    // 5. Kirim Website Mail ke User Tertentu atau Semua User
    if (isset($_POST['send_admin_mail'])) {
        $recipient = $_POST['recipient_id'] ?? '';
        $subject = trim($_POST['mail_subject'] ?? '');
        $message = trim($_POST['mail_message'] ?? '');

        if (!empty($subject) && !empty($message)) {
            $insMail = $pdo->prepare("INSERT INTO mails (user_id, subject, message) VALUES (?, ?, ?)");
            if ($recipient === 'all') {
                $allUsers = $pdo->query("SELECT id FROM users")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($allUsers as $uid) {
                    $insMail->execute([$uid, $subject, $message]);
                }
            } else {
                $insMail->execute([(int)$recipient, $subject, $message]);
            }
        }

        header("Location: admin.php?status=mail_sent");
        exit;
    }
}

require_once 'header.php';

// Ambil Data Statistik & Daftar Manajemen
$pendingRequests = $pdo->query("
    SELECT cr.*, u.username, u.email, u.avatar
    FROM creator_requests cr
    JOIN users u ON cr.user_id = u.id
    WHERE cr.status = 'pending'
    ORDER BY cr.created_at ASC
")->fetchAll();

$allUsers = $pdo->query("SELECT id, username, email, role, avatar, created_at FROM users ORDER BY created_at DESC")->fetchAll();

$allWorks = $pdo->query("
    SELECT w.*, u.username AS artist_name, COUNT(c.id) AS chapter_count
    FROM works w
    JOIN users u ON w.artist_id = u.id
    LEFT JOIN chapters c ON c.work_id = w.id
    GROUP BY w.id
    ORDER BY w.created_at DESC
")->fetchAll();
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4">
    <div>
        <h3 class="fw-bold mb-1"><i class="fa-solid fa-shield-halved text-warning me-2"></i>Admin Control Panel</h3>
        <p class="small text-secondary mb-0">Manage creator requests, series moderation, user roles, and website mail</p>
    </div>
    <div class="d-flex gap-2 mt-2 mt-md-0">
        <span class="pill-glass"><?= count($allUsers) ?> Users</span>
        <span class="pill-glass"><?= count($allWorks) ?> Series</span>
        <span class="pill-glass text-warning"><?= count($pendingRequests) ?> Pending Requests</span>
    </div>
</div>

<?php if (isset($_GET['status'])): ?>
    <?php
    $alerts = [
        'req_done'     => 'Creator request processed and notification sent to user mail.',
        'role_done'    => 'User role updated successfully.',
        'work_updated' => 'Series age rating & visibility updated.',
        'work_deleted' => 'Series and its chapter files have been deleted.',
        'mail_sent'    => 'Website mail delivered successfully.'
    ];
    $alertText = $alerts[$_GET['status']] ?? 'Changes saved.';
    ?>
    <div class="alert alert-success border-0 rounded-3 mb-4">
        <i class="fa-solid fa-circle-check me-2"></i><?= e($alertText) ?>
    </div>
<?php endif; ?>

<div class="row g-4">
    <!-- 1. Pending Creator Requests -->
    <div class="col-lg-7">
        <div class="panel-dark p-4 h-100">
            <h5 class="fw-bold text-info mb-3">
                <i class="fa-solid fa-user-pen me-2"></i>Creator Publishing Requests (<?= count($pendingRequests) ?>)
            </h5>

            <?php if (empty($pendingRequests)): ?>
                <p class="text-secondary small mb-0">No pending creator requests right now.</p>
            <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <?php foreach ($pendingRequests as $req): ?>
                        <div class="rank-row-card p-3">
                            <div class="d-flex justify-content-between align-items-start gap-3 mb-2">
                                <div class="d-flex align-items-center gap-2">
                                    <img src="uploads/avatars/<?= e($req['avatar']) ?>"
                                         onerror="this.src='https://via.placeholder.com/40/1d4ed8/ffffff?text=U'"
                                         class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                    <div>
                                        <div class="fw-bold"><?= e($req['username']) ?></div>
                                        <div class="small text-secondary"><?= e($req['email']) ?></div>
                                    </div>
                                </div>
                                <small class="text-muted"><?= date('M d, Y H:i', strtotime($req['created_at'])) ?></small>
                            </div>

                            <p class="small text-light opacity-75 bg-dark bg-opacity-50 p-2 rounded-3 mb-3">
                                <?= nl2br(e($req['portfolio_note'])) ?>
                            </p>

                            <form method="POST" class="d-flex gap-2">
                                <input type="hidden" name="req_id" value="<?= (int)$req['id'] ?>">
                                <button type="submit" name="handle_request" value="1" onclick="this.form.decision.value='approve'" class="btn btn-success btn-sm px-3">
                                    <i class="fa-solid fa-check me-1"></i>Approve
                                </button>
                                <button type="submit" name="handle_request" value="1" onclick="this.form.decision.value='reject'" class="btn btn-outline-danger btn-sm px-3">
                                    <i class="fa-solid fa-xmark me-1"></i>Reject
                                </button>
                                <input type="hidden" name="decision" value="approve">
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 2. Send Website Mail -->
    <div class="col-lg-5">
        <div class="panel-dark p-4 h-100">
            <h5 class="fw-bold text-info mb-3"><i class="fa-solid fa-paper-plane me-2"></i>Send Website Mail</h5>
            <form method="POST">
                <div class="mb-3">
                    <label class="form-label small text-secondary">Recipient</label>
                    <select name="recipient_id" class="form-select input-ereschia" required>
                        <option value="all">All Registered Users (Broadcast)</option>
                        <?php foreach ($allUsers as $uItem): ?>
                            <option value="<?= (int)$uItem['id'] ?>">
                                <?= e($uItem['username']) ?> (<?= e($uItem['email']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label small text-secondary">Subject</label>
                    <input type="text" name="mail_subject" class="form-control input-ereschia" placeholder="e.g. Platform Announcement" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small text-secondary">Message</label>
                    <textarea name="mail_message" rows="3" class="form-control input-ereschia" placeholder="Write message to appear in user's mail popout..." required></textarea>
                </div>
                <button type="submit" name="send_admin_mail" class="btn btn-gradient w-100 py-2">Send Mail</button>
            </form>
        </div>
    </div>

    <!-- 3. Series Moderation -->
    <div class="col-12">
        <div class="panel-dark p-4">
            <h5 class="fw-bold mb-3"><i class="fa-solid fa-book-open text-info me-2"></i>Series Moderation (<?= count($allWorks) ?>)</h5>
            <?php if (empty($allWorks)): ?>
                <p class="text-secondary small mb-0">No series published yet.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-dark table-hover align-middle mb-0" style="--bs-table-bg: transparent;">
                        <thead>
                            <tr class="text-secondary small">
                                <th>Series</th>
                                <th>Artist</th>
                                <th>Format &amp; Ch</th>
                                <th>Age Rating</th>
                                <th>Visibility</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allWorks as $w): ?>
                                <tr>
                                    <td>
                                        <a href="work.php?id=<?= (int)$w['id'] ?>" class="text-decoration-none text-light fw-bold d-flex align-items-center gap-2">
                                            <img src="uploads/covers/<?= e($w['cover_image']) ?>"
                                                 onerror="this.src='https://via.placeholder.com/40x56/0b162e/94a3b8?text=W'"
                                                 style="width: 38px; height: 52px; object-fit: cover; border-radius: 6px;">
                                            <span><?= e($w['title']) ?></span>
                                        </a>
                                    </td>
                                    <td class="small text-secondary"><?= e($w['artist_name']) ?></td>
                                    <td class="small"><?= e($w['category']) ?> &bull; <?= (int)$w['chapter_count'] ?> Ch</td>
                                    <td colspan="2">
                                        <form method="POST" class="d-flex flex-wrap align-items-center gap-2 m-0">
                                            <input type="hidden" name="work_id" value="<?= (int)$w['id'] ?>">
                                            <select name="age_rating" class="form-select form-select-sm input-ereschia" style="width: 82px;">
                                                <option value="3+" <?= $w['age_rating'] === '3+' ? 'selected' : '' ?>>3+</option>
                                                <option value="13+" <?= $w['age_rating'] === '13+' ? 'selected' : '' ?>>13+</option>
                                                <option value="18+" <?= $w['age_rating'] === '18+' ? 'selected' : '' ?>>18+</option>
                                            </select>
                                            <select name="visibility" class="form-select form-select-sm input-ereschia" style="width: 105px;">
                                                <option value="public" <?= $w['visibility'] === 'public' ? 'selected' : '' ?>>Public</option>
                                                <option value="private" <?= $w['visibility'] === 'private' ? 'selected' : '' ?>>Private</option>
                                            </select>
                                            <button type="submit" name="update_work_admin" class="btn btn-sm btn-outline-info">Save</button>
                                        </form>
                                    </td>
                                    <td class="text-end">
                                        <form method="POST" class="m-0 d-inline" onsubmit="return confirm('Delete this series and all its chapters permanently?');">
                                            <input type="hidden" name="work_id" value="<?= (int)$w['id'] ?>">
                                            <button type="submit" name="delete_work" class="btn btn-sm btn-outline-danger" title="Delete Series">
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 4. User Roles Management -->
    <div class="col-12">
        <div class="panel-dark p-4">
            <h5 class="fw-bold mb-3"><i class="fa-solid fa-users text-info me-2"></i>Registered Users (<?= count($allUsers) ?>)</h5>
            <div class="table-responsive">
                <table class="table table-dark table-hover align-middle mb-0" style="--bs-table-bg: transparent;">
                    <thead>
                        <tr class="text-secondary small">
                            <th>User</th>
                            <th>Email</th>
                            <th>Joined</th>
                            <th>Role</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allUsers as $uItem): ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <img src="uploads/avatars/<?= e($uItem['avatar']) ?>"
                                             onerror="this.src='https://via.placeholder.com/32/1d4ed8/ffffff?text=U'"
                                             class="rounded-circle" width="32" height="32" style="object-fit: cover;">
                                        <span class="fw-semibold"><?= e($uItem['username']) ?></span>
                                    </div>
                                </td>
                                <td class="small text-secondary"><?= e($uItem['email']) ?></td>
                                <td class="small text-secondary"><?= date('M d, Y', strtotime($uItem['created_at'])) ?></td>
                                <td>
                                    <?php if ((int)$uItem['id'] === (int)$user['id']): ?>
                                        <span class="badge bg-warning text-dark">ADMIN (You)</span>
                                    <?php else: ?>
                                        <form method="POST" class="d-flex align-items-center gap-2 m-0">
                                            <input type="hidden" name="target_user_id" value="<?= (int)$uItem['id'] ?>">
                                            <select name="new_role" class="form-select form-select-sm input-ereschia" style="width: 115px;">
                                                <option value="user" <?= $uItem['role'] === 'user' ? 'selected' : '' ?>>User</option>
                                                <option value="creator" <?= $uItem['role'] === 'creator' ? 'selected' : '' ?>>Creator</option>
                                                <option value="admin" <?= $uItem['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                                            </select>
                                            <button type="submit" name="update_user_role" class="btn btn-sm btn-outline-light" style="border-color: var(--hairline);">Apply</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once 'footer.php'; ?>