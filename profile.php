<?php
require_once 'config.php';
$user = currentUser($pdo);

if (!$user) {
    header("Location: auth.php");
    exit;
}

$msg = '';
$pwDevNotice = '';
$profPwStep = $_SESSION['prof_pw_step'] ?? 'normal'; // 'normal' | 'verify' | 'reset'

if (isset($_GET['cancel_pw_reset'])) {
    unset($_SESSION['prof_pw_step'], $_SESSION['prof_pw_verified']);
    header("Location: profile.php");
    exit;
}

// 1. Proses Simpan Hasil Crop PFP (Base64 dari Canvas Cropper)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['cropped_avatar_data'])) {
    $dataUrl = $_POST['cropped_avatar_data'];

    if (preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,/', $dataUrl)) {
        $base64Str = substr($dataUrl, strpos($dataUrl, ',') + 1);
        $decodedData = base64_decode($base64Str);

        if ($decodedData !== false) {
            if (!is_dir('uploads/avatars')) {
                mkdir('uploads/avatars', 0755, true);
            }

            $avatarName = "avatar_" . $user['id'] . "_" . uniqid() . ".jpg";
            $targetPath = "uploads/avatars/" . $avatarName;
            $saved = false;

            if (function_exists('imagecreatefromstring')) {
                $imgResource = @imagecreatefromstring($decodedData);
                if ($imgResource !== false) {
                    $saved = imagejpeg($imgResource, $targetPath, 90);
                    imagedestroy($imgResource);
                }
            } else {
                $saved = (file_put_contents($targetPath, $decodedData) !== false);
            }

            if ($saved) {
                // Hapus file avatar lama jika bukan default
                if (!empty($user['avatar']) && $user['avatar'] !== 'default_avatar.png') {
                    $oldFile = "uploads/avatars/" . basename($user['avatar']);
                    if (file_exists($oldFile)) {
                        @unlink($oldFile);
                    }
                }

                $pdo->prepare("UPDATE users SET avatar = ? WHERE id = ?")->execute([$avatarName, $user['id']]);

                // Sinkronkan foto profil baru ke Saved Account di perangkat ini
                if (function_exists('syncSavedAccountProfile')) {
                    $user['avatar'] = $avatarName;
                    syncSavedAccountProfile($user);
                }

                header("Location: profile.php?pfp=1");
                exit;
            } else {
                $msg = "<div class='alert alert-danger border-0 rounded-3'>Failed to save cropped profile picture.</div>";
            }
        }
    } else {
        $msg = "<div class='alert alert-danger border-0 rounded-3'>Invalid image format.</div>";
    }
}

// 2. Toggle 18+ Setting
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_settings'])) {
    $allow18 = isset($_POST['show_18_plus']) ? 1 : 0;
    $pdo->prepare("UPDATE users SET show_18_plus = ? WHERE id = ?")->execute([$allow18, $user['id']]);
    header("Location: profile.php?settings=1");
    exit;
}

// 3. Proses Change Password (Via Password Lama atau Kode 6 Digit Email)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pw_action'])) {
    $pwAct = $_POST['pw_action'];

    if ($pwAct === 'change_normal') {
        $currentPw = $_POST['current_password'];
        $newPw = $_POST['new_password'];
        $confirmPw = $_POST['confirm_password'];

        if (!password_verify($currentPw, $user['password'])) {
            $msg = "<div class='alert alert-danger border-0 rounded-3'>Current password is incorrect.</div>";
        } elseif (strlen($newPw) < 6) {
            $msg = "<div class='alert alert-danger border-0 rounded-3'>New password must be at least 6 characters.</div>";
        } elseif ($newPw !== $confirmPw) {
            $msg = "<div class='alert alert-danger border-0 rounded-3'>New password confirmation does not match.</div>";
        } else {
            $hashed = password_hash($newPw, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hashed, $user['id']]);
            $msg = "<div class='alert alert-success border-0 rounded-3'><i class='fa-solid fa-circle-check me-2'></i>Password updated successfully!</div>";
        }
    } elseif ($pwAct === 'send_email_code') {
        $sendRes = sendPasswordResetCode($pdo, $user);
        $_SESSION['prof_pw_step'] = 'verify';
        $profPwStep = 'verify';

        if ($sendRes['sent']) {
            $msg = "<div class='alert alert-info border-0 rounded-3'>A 6-digit verification code has been sent to <strong>" . e($user['email']) . "</strong>.</div>";
        } else {
            $msg = "<div class='alert alert-info border-0 rounded-3'>Verification code generated for <strong>" . e($user['email']) . "</strong>.</div>";
            $pwDevNotice = "Localhost SMTP is not configured. Use this 6-digit code: <strong>{$sendRes['dev_code']}</strong>";
        }
    } elseif ($pwAct === 'verify_email_code') {
        $codeIn = trim($_POST['verification_code']);
        if (verifyPasswordResetCode($pdo, $user['email'], $codeIn)) {
            $_SESSION['prof_pw_verified'] = true;
            $_SESSION['prof_pw_step'] = 'reset';
            $profPwStep = 'reset';
            $msg = "<div class='alert alert-success border-0 rounded-3'>Email verified! Please set your new password below.</div>";
        } else {
            $profPwStep = 'verify';
            $msg = "<div class='alert alert-danger border-0 rounded-3'>Invalid or expired 6-digit code.</div>";
        }
    } elseif ($pwAct === 'save_verified_pw') {
        if (empty($_SESSION['prof_pw_verified'])) {
            $profPwStep = 'normal';
            $msg = "<div class='alert alert-danger border-0 rounded-3'>Please verify your 6-digit code first.</div>";
        } else {
            $newPw = $_POST['new_password'];
            $confirmPw = $_POST['confirm_password'];
            if (strlen($newPw) < 6) {
                $profPwStep = 'reset';
                $msg = "<div class='alert alert-danger border-0 rounded-3'>New password must be at least 6 characters.</div>";
            } elseif ($newPw !== $confirmPw) {
                $profPwStep = 'reset';
                $msg = "<div class='alert alert-danger border-0 rounded-3'>Password confirmation does not match.</div>";
            } else {
                $hashed = password_hash($newPw, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hashed, $user['id']]);
                $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")->execute([$user['id']]);
                unset($_SESSION['prof_pw_step'], $_SESSION['prof_pw_verified']);
                $profPwStep = 'normal';
                $msg = "<div class='alert alert-success border-0 rounded-3'><i class='fa-solid fa-circle-check me-2'></i>Password changed successfully!</div>";
            }
        }
    }
}

// 4. Submit Creator Permission Request to Admin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_creator'])) {
    $note = trim($_POST['portfolio_note']);
    $pdo->prepare("INSERT INTO creator_requests (user_id, portfolio_note) VALUES (?, ?)")->execute([$user['id'], $note]);
    $msg = "<div class='alert alert-success border-0 rounded-3'>Your publishing request has been sent to the Admin! Check your Website Mail for updates.</div>";
}

// 5. Create New Work (Only Creator or Admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_work']) && in_array($user['role'], ['creator', 'admin'])) {
    $title = trim($_POST['title']);
    $category = $_POST['category'];
    $genre = trim($_POST['genre']);
    $ageRating = $_POST['age_rating'];
    $synopsis = trim($_POST['synopsis']);

    if (!empty($title) && !empty($genre) && isset($_FILES['cover']) && $_FILES['cover']['error'] === UPLOAD_ERR_OK) {
        if (!is_dir('uploads/covers')) {
            mkdir('uploads/covers', 0755, true);
        }
        $ext = pathinfo($_FILES['cover']['name'], PATHINFO_EXTENSION);
        $coverName = "cover_" . uniqid() . "." . $ext;
        move_uploaded_file($_FILES['cover']['tmp_name'], "uploads/covers/$coverName");

        // Default visibility is 'private'
        $ins = $pdo->prepare("INSERT INTO works (artist_id, title, category, genre, age_rating, visibility, cover_image, synopsis) VALUES (?, ?, ?, ?, ?, 'private', ?, ?)");
        $ins->execute([$user['id'], $title, $category, $genre, $ageRating, $coverName, $synopsis]);
        $msg = "<div class='alert alert-success border-0 rounded-3'>Work created as Private! Open your work page to add chapters and publish it.</div>";
    }
}

// 6. Mark Mail as Read
if (isset($_GET['tab']) && $_GET['tab'] === 'mail') {
    $pdo->prepare("UPDATE mails SET is_read = 1 WHERE user_id = ?")->execute([$user['id']]);
}

require_once 'header.php';

// Ambil Data Karya Favorit User
$favWorks = $pdo->prepare("
    SELECT w.*, u.username AS artist_name, COUNT(c.id) AS chapter_count
    FROM favorites f
    JOIN works w ON f.work_id = w.id
    JOIN users u ON w.artist_id = u.id
    LEFT JOIN chapters c ON c.work_id = w.id
    WHERE f.user_id = ?
    GROUP BY w.id
");
$favWorks->execute([$user['id']]);
$favorites = $favWorks->fetchAll();

// Ambil Data Karya Milik User
$myWorksStmt = $pdo->prepare("
    SELECT w.*, COUNT(c.id) AS chapter_count
    FROM works w
    LEFT JOIN chapters c ON c.work_id = w.id
    WHERE w.artist_id = ?
    GROUP BY w.id
    ORDER BY w.created_at DESC
");
$myWorksStmt->execute([$user['id']]);
$myWorks = $myWorksStmt->fetchAll();

// Ambil Data Mail User
$mailsStmt = $pdo->prepare("SELECT * FROM mails WHERE user_id = ? ORDER BY created_at DESC");
$mailsStmt->execute([$user['id']]);
$mails = $mailsStmt->fetchAll();

// Cek Status Pengajuan Creator Terakhir
$reqCheck = $pdo->prepare("SELECT status FROM creator_requests WHERE user_id = ? ORDER BY id DESC LIMIT 1");
$reqCheck->execute([$user['id']]);
$lastReqStatus = $reqCheck->fetchColumn();
?>

<!-- Cropper.js CSS -->
<link href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min.css" rel="stylesheet">

<?= $msg ?>
<?php if (isset($_GET['pfp'])) echo "<div class='alert alert-success border-0 rounded-3'><i class='fa-solid fa-circle-check me-2'></i>Profile picture cropped and updated!</div>"; ?>
<?php if (isset($_GET['settings'])) echo "<div class='alert alert-success border-0 rounded-3'><i class='fa-solid fa-circle-check me-2'></i>Content preferences saved!</div>"; ?>

<div class="row g-4">
    <!-- Left Profile Column -->
    <div class="col-lg-4">
        <!-- Profile Picture & Identity -->
        <div class="panel-dark p-4 text-center mb-4">
            <label for="avatarFileInput" class="avatar-edit-wrapper" title="Click to change & crop profile picture">
                <img src="uploads/avatars/<?= e($user['avatar']) ?>"
                     onerror="this.src='https://via.placeholder.com/120/1d4ed8/ffffff?text=User'"
                     class="rounded-circle mb-2" width="116" height="116"
                     style="object-fit: cover; border: 2px solid rgba(59, 130, 246, 0.5);">
                <span class="avatar-edit-badge"><i class="fa-solid fa-camera"></i></span>
            </label>

            <h4 class="fw-bold mb-1"><?= e($user['username']) ?></h4>
            <p class="small text-secondary mb-2"><?= e($user['email']) ?></p>
            <span class="pill-glass text-uppercase mb-3 d-inline-block"><?= e($user['role']) ?></span>

            <!-- Input File Tersembunyi yang Memicu Modal Crop -->
            <input type="file" id="avatarFileInput" accept="image/jpeg,image/png,image/webp" class="d-none">
            <div class="mt-2">
                <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3"
                        style="border-color: var(--hairline);"
                        onclick="document.getElementById('avatarFileInput').click();">
                    <i class="fa-solid fa-crop-simple me-1 text-info"></i> Change & Crop PFP
                </button>
            </div>
        </div>

        <!-- Content Settings (18+ Toggle) -->
        <div class="panel-dark p-4 mb-4">
            <h6 class="fw-bold mb-3">Content Preferences</h6>
            <form method="POST">
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="toggle18" name="show_18_plus" <?= (int)$user['show_18_plus'] === 1 ? 'checked' : '' ?>>
                    <label class="form-check-label small text-secondary" for="toggle18">
                        Enable 18+ Works (Default shows 3+ & 13+ only)
                    </label>
                </div>
                <button type="submit" name="save_settings" class="btn btn-gradient btn-sm w-100 py-2">Save Preferences</button>
            </form>
        </div>

        <!-- Change Password Card -->
        <div class="panel-dark p-4 mb-4">
            <h6 class="fw-bold mb-3">Change Password</h6>

            <?php if (!empty($pwDevNotice)): ?>
                <div class="alert alert-warning py-2 px-3 small rounded-3 border-0 mb-3">
                    <i class="fa-solid fa-key me-1"></i><?= $pwDevNotice ?>
                </div>
            <?php endif; ?>

            <?php if ($profPwStep === 'normal'): ?>
                <form method="POST">
                    <input type="hidden" name="pw_action" value="change_normal">
                    <div class="mb-2">
                        <input type="password" name="current_password" class="form-control input-ereschia" placeholder="Current password" required>
                    </div>
                    <div class="mb-2">
                        <input type="password" name="new_password" class="form-control input-ereschia" placeholder="New password (min. 6 chars)" minlength="6" required>
                    </div>
                    <div class="mb-3">
                        <input type="password" name="confirm_password" class="form-control input-ereschia" placeholder="Confirm new password" minlength="6" required>
                    </div>
                    <button type="submit" class="btn btn-gradient btn-sm w-100 py-2">Update Password</button>
                </form>

                <hr class="border-secondary border-opacity-25 my-3">
                <form method="POST" class="text-center">
                    <input type="hidden" name="pw_action" value="send_email_code">
                    <p class="small text-secondary mb-2">Forgot your current password?</p>
                    <button type="submit" class="btn btn-outline-info btn-sm w-100 rounded-3">
                        <i class="fa-regular fa-envelope me-1"></i> Send 6-Digit Code to Email
                    </button>
                </form>

            <?php elseif ($profPwStep === 'verify'): ?>
                <p class="small text-secondary mb-2">
                    Enter the 6-digit code sent to <strong class="text-white"><?= e($user['email']) ?></strong>:
                </p>
                <form method="POST" class="mb-2">
                    <input type="hidden" name="pw_action" value="verify_email_code">
                    <input type="text" name="verification_code" maxlength="6" pattern="[0-9]{6}" inputmode="numeric"
                           class="form-control input-ereschia otp-code-input mb-3" placeholder="000000" required autofocus>
                    <button type="submit" class="btn btn-gradient btn-sm w-100 py-2">Verify 6-Digit Code</button>
                </form>
                <div class="d-flex justify-content-between align-items-center mt-2">
                    <form method="POST" class="m-0">
                        <input type="hidden" name="pw_action" value="send_email_code">
                        <button type="submit" class="btn btn-link btn-sm text-info p-0 text-decoration-none">Resend code</button>
                    </form>
                    <a href="profile.php?cancel_pw_reset=1" class="small text-secondary text-decoration-none">Cancel</a>
                </div>

            <?php elseif ($profPwStep === 'reset'): ?>
                <form method="POST">
                    <input type="hidden" name="pw_action" value="save_verified_pw">
                    <div class="mb-2">
                        <input type="password" name="new_password" class="form-control input-ereschia" placeholder="New password (min. 6 chars)" minlength="6" required>
                    </div>
                    <div class="mb-3">
                        <input type="password" name="confirm_password" class="form-control input-ereschia" placeholder="Confirm new password" minlength="6" required>
                    </div>
                    <button type="submit" class="btn btn-gradient btn-sm w-100 py-2">Save New Password</button>
                </form>
            <?php endif; ?>
        </div>

        <!-- Creator Request Box -->
        <?php if ($user['role'] === 'user'): ?>
        <div class="panel-dark p-4">
            <h6 class="fw-bold text-info mb-2">Become a Creator</h6>
            <p class="small text-secondary">Request publishing access from the Admin to release Manga, Manhwa, Manhua, or Comics. Approval status will arrive in your Website Mail.</p>
            <?php if ($lastReqStatus === 'pending'): ?>
                <div class="alert alert-warning small mb-0 border-0 rounded-3">Your request is currently under Admin review.</div>
            <?php else: ?>
                <form method="POST">
                    <textarea name="portfolio_note" rows="2" class="form-control input-ereschia mb-2" placeholder="Describe the series you plan to release..." required></textarea>
                    <button type="submit" name="request_creator" class="btn btn-gradient btn-sm w-100 py-2">Submit Request</button>
                </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Right Content Column -->
    <div class="col-lg-8">
        <!-- Release New Work Form (Creators & Admins) -->
        <?php if (in_array($user['role'], ['creator', 'admin'])): ?>
        <div class="panel-dark p-4 mb-4">
            <h5 class="fw-bold mb-3">Release New Series</h5>
            <form method="POST" enctype="multipart/form-data" class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small text-secondary">Title *</label>
                    <input type="text" name="title" class="form-control input-ereschia" placeholder="Series title" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-secondary">Format *</label>
                    <select name="category" class="form-select input-ereschia">
                        <option value="Manga">Manga</option>
                        <option value="Manhwa">Manhwa</option>
                        <option value="Manhua">Manhua</option>
                        <option value="Comic">Comic</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-secondary">Age Rating *</label>
                    <select name="age_rating" class="form-select input-ereschia">
                        <option value="3+">3+</option>
                        <option value="13+">13+</option>
                        <option value="18+">18+</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small text-secondary">Genre *</label>
                    <input type="text" name="genre" class="form-control input-ereschia" placeholder="e.g. Action, Fantasy, Drama" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label small text-secondary">Cover Image *</label>
                    <input type="file" name="cover" accept="image/*" class="form-control input-ereschia" required>
                </div>
                <div class="col-12">
                    <textarea name="synopsis" rows="2" class="form-control input-ereschia" placeholder="Short synopsis..."></textarea>
                </div>
                <div class="col-12">
                    <button type="submit" name="create_work" class="btn btn-gradient px-4 py-2">Create Series (Starts Private)</button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- Website Mail Archive -->
        <div class="panel-dark p-4 mb-4">
            <h5 class="fw-bold mb-3">Website Mail</h5>
            <?php if (empty($mails)): ?>
                <p class="text-secondary small mb-0">No notifications in your inbox.</p>
            <?php else: ?>
                <?php foreach ($mails as $m): ?>
                    <div class="border-bottom border-secondary border-opacity-25 pb-3 mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong class="text-info"><?= e($m['subject']) ?></strong>
                            <small class="text-secondary"><?= date('M d, Y H:i', strtotime($m['created_at'])) ?></small>
                        </div>
                        <p class="small mb-0 text-light opacity-75"><?= nl2br(e($m['message'])) ?></p>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- My Released Works -->
        <?php if (!empty($myWorks)): ?>
        <div class="panel-dark p-4 mb-4">
            <h5 class="fw-bold mb-3">My Released Works</h5>
            <div class="row g-3">
                <?php foreach ($myWorks as $mw): ?>
                    <div class="col-md-6">
                        <a href="work.php?id=<?= $mw['id'] ?>" class="rank-row-card work-card-link d-flex p-2 text-decoration-none text-light align-items-center">
                            <img src="uploads/covers/<?= e($mw['cover_image']) ?>" style="width:54px;height:76px;object-fit:cover;border-radius:8px;" class="me-3">
                            <div class="overflow-hidden">
                                <div class="fw-bold text-truncate"><?= e($mw['title']) ?></div>
                                <div class="small text-secondary"><?= e($mw['category']) ?> &bull; <?= e($mw['age_rating']) ?> &bull; <?= (int)$mw['chapter_count'] ?> Ch</div>
                                <span class="pill-glass mt-1 d-inline-block"><?= strtoupper(e($mw['visibility'])) ?></span>
                            </div>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Liked & Favorited Works -->
        <div class="panel-dark p-4">
            <h5 class="fw-bold mb-3">Liked & Favorited Works</h5>
            <?php if (empty($favorites)): ?>
                <p class="text-secondary small mb-0">You haven't liked or favorited any works yet.</p>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($favorites as $fw): ?>
                        <div class="col-md-6">
                            <a href="work.php?id=<?= $fw['id'] ?>" class="rank-row-card work-card-link d-flex p-2 text-decoration-none text-light align-items-center">
                                <img src="uploads/covers/<?= e($fw['cover_image']) ?>" style="width:54px;height:76px;object-fit:cover;border-radius:8px;" class="me-3">
                                <div class="overflow-hidden">
                                    <div class="fw-bold text-truncate"><?= e($fw['title']) ?></div>
                                    <div class="small text-secondary text-truncate">By <?= e($fw['artist_name']) ?> &bull; <?= (int)$fw['chapter_count'] ?> Ch</div>
                                </div>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Modal Interaktif Crop Foto Profil -->
<div class="modal fade" id="cropAvatarModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content" style="background: #0b101d; border: 1px solid rgba(255,255,255,0.12); border-radius: 20px;">
            <div class="modal-header border-bottom border-secondary border-opacity-25">
                <h5 class="modal-title fw-bold">Adjust & Crop Profile Picture</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-4 align-items-center">
                    <div class="col-md-8">
                        <div class="crop-stage-container cropper-circle-guide">
                            <img id="cropTargetImage" src="" alt="Crop Preview">
                        </div>
                        <!-- Kontrol Zoom & Rotate -->
                        <div class="d-flex justify-content-center flex-wrap gap-2 mt-3">
                            <button type="button" class="btn btn-sm btn-outline-light" style="border-color: var(--hairline);" onclick="cropperZoom(0.1)" title="Zoom In">
                                <i class="fa-solid fa-magnifying-glass-plus"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-light" style="border-color: var(--hairline);" onclick="cropperZoom(-0.1)" title="Zoom Out">
                                <i class="fa-solid fa-magnifying-glass-minus"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-light" style="border-color: var(--hairline);" onclick="cropperRotate(-90)" title="Rotate Left">
                                <i class="fa-solid fa-rotate-left"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-light" style="border-color: var(--hairline);" onclick="cropperRotate(90)" title="Rotate Right">
                                <i class="fa-solid fa-rotate-right"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-light" style="border-color: var(--hairline);" onclick="cropperReset()" title="Reset">
                                Reset
                            </button>
                        </div>
                    </div>

                    <div class="col-md-4 text-center">
                        <p class="small text-secondary mb-2">Live Avatar Preview</p>
                        <div class="pfp-preview-circle mb-2" id="pfpLivePreview"></div>
                        <p class="small text-muted mb-0">Drag or pinch to reposition</p>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-top border-secondary border-opacity-25">
                <button type="button" class="btn btn-outline-secondary rounded-3" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-gradient px-4" id="saveCroppedPfpBtn">
                    <i class="fa-solid fa-check me-1"></i> Save Profile Picture
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Form Tersembunyi untuk Mengirim Hasil Crop -->
<form method="POST" id="croppedPfpForm" class="d-none">
    <input type="hidden" name="cropped_avatar_data" id="croppedAvatarData">
</form>

<!-- Cropper.js Script -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const fileInput = document.getElementById('avatarFileInput');
    const modalEl = document.getElementById('cropAvatarModal');
    const targetImg = document.getElementById('cropTargetImage');
    const saveBtn = document.getElementById('saveCroppedPfpBtn');
    const hiddenDataInput = document.getElementById('croppedAvatarData');
    const hiddenForm = document.getElementById('croppedPfpForm');

    let cropperInstance = null;
    const cropModal = new bootstrap.Modal(modalEl);

    fileInput.addEventListener('change', (e) => {
        const file = e.target.files[0];
        if (!file) return;

        if (!file.type.startsWith('image/')) {
            alert('Please select a valid image file (JPG, PNG, or WEBP).');
            fileInput.value = '';
            return;
        }

        const reader = new FileReader();
        reader.onload = (event) => {
            targetImg.src = event.target.result;
            cropModal.show();
        };
        reader.readAsDataURL(file);
    });

    modalEl.addEventListener('shown.bs.modal', () => {
        if (cropperInstance) {
            cropperInstance.destroy();
        }
        cropperInstance = new Cropper(targetImg, {
            aspectRatio: 1,
            viewMode: 1,
            dragMode: 'move',
            autoCropArea: 0.85,
            restore: false,
            guides: false,
            center: true,
            highlight: false,
            cropBoxMovable: true,
            cropBoxResizable: true,
            toggleDragModeOnDblclick: false,
            preview: '#pfpLivePreview'
        });
    });

    modalEl.addEventListener('hidden.bs.modal', () => {
        if (cropperInstance) {
            cropperInstance.destroy();
            cropperInstance = null;
        }
        fileInput.value = '';
    });

    saveBtn.addEventListener('click', () => {
        if (!cropperInstance) return;

        saveBtn.disabled = true;
        saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Saving...';

        const canvas = cropperInstance.getCroppedCanvas({
            width: 400,
            height: 400,
            imageSmoothingEnabled: true,
            imageSmoothingQuality: 'high'
        });

        hiddenDataInput.value = canvas.toDataURL('image/jpeg', 0.92);
        hiddenForm.submit();
    });

    window.cropperZoom = (ratio) => {
        if (cropperInstance) cropperInstance.zoom(ratio);
    };
    window.cropperRotate = (deg) => {
        if (cropperInstance) cropperInstance.rotate(deg);
    };
    window.cropperReset = () => {
        if (cropperInstance) cropperInstance.reset();
    };
});
</script>

<?php require_once 'footer.php'; ?>