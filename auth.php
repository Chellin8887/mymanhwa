<?php
require_once 'config.php';

if (isset($_GET['logout'])) {
    $activeUser = currentUser($pdo);
    if ($activeUser) {
        syncSavedAccountProfile($activeUser);
    }
    session_destroy();
    header("Location: auth.php?logged_out=1");
    exit;
}

if (currentUser($pdo)) {
    header("Location: index.php");
    exit;
}

$activeTab = 'login';
if (isset($_GET['mode']) && in_array($_GET['mode'], ['register', 'forgot'])) {
    $activeTab = $_GET['mode'];
}

$error = '';
$info = isset($_GET['logged_out']) ? 'Signed out. Tap your saved account below to sign back in.' : '';
$devCodeNotice = '';

// Step Forgot Password: 'email' -> 'verify' -> 'reset'
$fpStep = $_SESSION['fp_step'] ?? 'email';
$fpEmail = $_SESSION['fp_email'] ?? '';

if (isset($_GET['reset_fp'])) {
    unset($_SESSION['fp_step'], $_SESSION['fp_email'], $_SESSION['fp_verified']);
    $fpStep = 'email';
    $fpEmail = '';
    $activeTab = 'forgot';
}

// 1. Hapus Saved Account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_saved_selector'])) {
    removeSavedAccountFromDevice($pdo, trim($_POST['remove_saved_selector']));
    header("Location: auth.php");
    exit;
}

// 2. 1-Click Quick Login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_login_selector'])) {
    $selector = trim($_POST['quick_login_selector']);
    $savedAccounts = getSavedAccounts();
    $matchedAccount = null;

    foreach ($savedAccounts as $acc) {
        if (($acc['selector'] ?? '') === $selector) {
            $matchedAccount = $acc;
            break;
        }
    }

    if ($matchedAccount) {
        $stmt = $pdo->prepare("
            SELECT sa.*, u.*
            FROM saved_accounts sa
            JOIN users u ON sa.user_id = u.id
            WHERE sa.selector = ? AND sa.expires_at > NOW()
            LIMIT 1
        ");
        $stmt->execute([$selector]);
        $record = $stmt->fetch();

        if ($record && password_verify($matchedAccount['validator'], $record['token_hash'])) {
            saveAccountToDevice($pdo, $record);
            $_SESSION['user_id'] = $record['user_id'];
            syncGuestActivityToUser($pdo, $record['user_id']);
            header("Location: index.php");
            exit;
        } else {
            removeSavedAccountFromDevice($pdo, $selector);
            $error = "Saved session expired. Please sign in with your password once.";
        }
    }
}

// 3. Proses Forgot Password (Kirim Kode -> Verifikasi 6 Digit -> Ganti Password)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fp_action'])) {
    $activeTab = 'forgot';
    $fpAction = $_POST['fp_action'];

    if ($fpAction === 'send_code') {
        $emailInput = trim($_POST['fp_email']);
        $uStmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $uStmt->execute([$emailInput]);
        $foundUser = $uStmt->fetch();

        if (!$foundUser) {
            $error = "No account found with that email address.";
        } else {
            $sendRes = sendPasswordResetCode($pdo, $foundUser);
            $_SESSION['fp_email'] = $foundUser['email'];
            $_SESSION['fp_step'] = 'verify';
            $fpEmail = $foundUser['email'];
            $fpStep = 'verify';

            if ($sendRes['sent']) {
                $info = "A 6-digit verification code has been sent to " . e($foundUser['email']) . ".";
            } else {
                $info = "6-digit verification code generated for " . e($foundUser['email']) . ".";
                $devCodeNotice = "Localhost SMTP is not configured. Use this verification code to continue: <strong>{$sendRes['dev_code']}</strong>";
            }
        }
    } elseif ($fpAction === 'verify_code') {
        $codeInput = trim($_POST['verification_code']);
        if (empty($fpEmail)) {
            $fpStep = 'email';
            $error = "Session expired. Please enter your email again.";
        } else {
            $validRow = verifyPasswordResetCode($pdo, $fpEmail, $codeInput);
            if ($validRow) {
                $_SESSION['fp_verified'] = true;
                $_SESSION['fp_step'] = 'reset';
                $fpStep = 'reset';
                $info = "Code verified! Enter your new password below.";
            } else {
                $fpStep = 'verify';
                $error = "Invalid or expired 6-digit verification code.";
            }
        }
    } elseif ($fpAction === 'reset_password') {
        if (empty($_SESSION['fp_verified']) || empty($fpEmail)) {
            $fpStep = 'email';
            $error = "Please verify your 6-digit email code first.";
        } else {
            $newPass = $_POST['new_password'];
            $confirmPass = $_POST['confirm_password'];

            if (strlen($newPass) < 6) {
                $fpStep = 'reset';
                $error = "New password must be at least 6 characters.";
            } elseif ($newPass !== $confirmPass) {
                $fpStep = 'reset';
                $error = "Password confirmation does not match.";
            } else {
                $hashed = password_hash($newPass, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password = ? WHERE email = ?")->execute([$hashed, $fpEmail]);
                $pdo->prepare("DELETE FROM password_resets WHERE email = ?")->execute([$fpEmail]);

                unset($_SESSION['fp_step'], $_SESSION['fp_email'], $_SESSION['fp_verified']);
                $activeTab = 'login';
                $info = "Password changed successfully! You can now sign in with your new password.";
            }
        }
    }
}

// 4. Proses Login & Register Manual
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['login'])) {
        $activeTab = 'login';
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([trim($_POST['email'])]);
        $u = $stmt->fetch();

        if ($u && password_verify($_POST['password'], $u['password'])) {
            $_SESSION['user_id'] = $u['id'];
            syncGuestActivityToUser($pdo, $u['id']);
            if (isset($_POST['save_account'])) {
                saveAccountToDevice($pdo, $u);
            }
            header("Location: index.php");
            exit;
        } else {
            $error = "Invalid email or password.";
        }
    } elseif (isset($_POST['register'])) {
        $activeTab = 'register';
        $uname = trim($_POST['username']);
        $email = trim($_POST['email']);
        $rawPass = $_POST['password'];

        if (strlen($uname) < 3) {
            $error = "Username must be at least 3 characters.";
        } elseif (strlen($rawPass) < 6) {
            $error = "Password must be at least 6 characters.";
        } else {
            $pass = password_hash($rawPass, PASSWORD_DEFAULT);
            try {
                $ins = $pdo->prepare("INSERT INTO users (username, email, password) VALUES (?, ?, ?)");
                $ins->execute([$uname, $email, $pass]);
                $newId = (int)$pdo->lastInsertId();
                $_SESSION['user_id'] = $newId;
                syncGuestActivityToUser($pdo, $newId);

                if (isset($_POST['save_account'])) {
                    saveAccountToDevice($pdo, [
                        'id'       => $newId,
                        'username' => $uname,
                        'email'    => $email,
                        'avatar'   => 'default_avatar.png'
                    ]);
                }
                header("Location: index.php");
                exit;
            } catch (PDOException $e) {
                $error = "Username or email is already registered.";
            }
        }
    }
}

$savedAccountsList = getSavedAccounts();
require_once 'header.php';
?>

<div class="auth-wrapper">
    <div class="auth-card">
        <div class="text-center mb-4">
            <h3 class="fw-bold mb-1" id="authHeading">
                <?= $activeTab === 'register' ? 'Create Account' : ($activeTab === 'forgot' ? 'Reset Password' : 'Welcome Back') ?>
            </h3>
            <p class="small text-secondary mb-0" id="authSubheading">
                <?= $activeTab === 'register'
                    ? 'Join Ereschia to read, rate, and publish series'
                    : ($activeTab === 'forgot' ? 'Recover your account via 6-digit email verification' : 'Sign in to continue reading on Ereschia') ?>
            </p>
        </div>

        <!-- Switcher Tab Sign In / Sign Up -->
        <div class="auth-tabs" id="authMainTabs" style="<?= $activeTab === 'forgot' ? 'display:none;' : '' ?>">
            <button type="button" class="auth-tab-btn <?= $activeTab === 'login' ? 'active' : '' ?>" id="tabLoginBtn" onclick="switchAuthTab('login')">
                Sign In
            </button>
            <button type="button" class="auth-tab-btn <?= $activeTab === 'register' ? 'active' : '' ?>" id="tabRegisterBtn" onclick="switchAuthTab('register')">
                Sign Up
            </button>
        </div>

        <?php if ($info): ?>
            <div class="alert alert-info py-2 px-3 small rounded-3 border-0 mb-3">
                <i class="fa-solid fa-circle-info me-1"></i><?= $info ?>
            </div>
        <?php endif; ?>

        <?php if ($devCodeNotice): ?>
            <div class="alert alert-warning py-2 px-3 small rounded-3 border-0 mb-3">
                <i class="fa-solid fa-key me-1"></i><?= $devCodeNotice ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger py-2 px-3 small rounded-3 border-0 mb-3">
                <i class="fa-solid fa-circle-exclamation me-1"></i><?= e($error) ?>
            </div>
        <?php endif; ?>

        <!-- Saved Accounts -->
        <?php if (!empty($savedAccountsList)): ?>
            <div id="savedAccountsSection" class="<?= $activeTab === 'login' ? '' : 'd-none' ?> mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="small fw-semibold text-secondary">Saved Accounts</span>
                    <span class="small text-muted" style="font-size: 0.74rem;">1-Click Sign In</span>
                </div>

                <div class="d-flex flex-column gap-2">
                    <?php foreach ($savedAccountsList as $acc): ?>
                        <div class="saved-account-item">
                            <form method="POST" class="flex-grow-1 m-0" style="min-width: 0;">
                                <input type="hidden" name="quick_login_selector" value="<?= e($acc['selector']) ?>">
                                <button type="submit" class="saved-account-trigger w-100">
                                    <img src="uploads/avatars/<?= e($acc['avatar']) ?>"
                                         onerror="this.src='https://via.placeholder.com/42/1d4ed8/ffffff?text=U'"
                                         class="rounded-circle flex-shrink-0" width="42" height="42"
                                         style="object-fit: cover; border: 1.5px solid rgba(59, 130, 246, 0.6);">
                                    <div class="overflow-hidden flex-grow-1">
                                        <div class="fw-bold text-truncate" style="font-size: 0.94rem;"><?= e($acc['username']) ?></div>
                                        <div class="small text-secondary text-truncate" style="font-size: 0.78rem;"><?= e($acc['email']) ?></div>
                                    </div>
                                    <i class="fa-solid fa-arrow-right-to-bracket text-info small"></i>
                                </button>
                            </form>

                            <form method="POST" class="m-0">
                                <input type="hidden" name="remove_saved_selector" value="<?= e($acc['selector']) ?>">
                                <button type="submit" class="saved-account-remove" title="Remove saved account">
                                    <i class="fa-solid fa-xmark"></i>
                                </button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="auth-divider">or sign in with another account</div>
            </div>
        <?php endif; ?>

        <!-- Form Login -->
        <form method="POST" id="loginForm" class="<?= $activeTab === 'login' ? '' : 'd-none' ?>">
            <div class="mb-3">
                <label class="form-label small text-secondary">Email Address</label>
                <input type="email" name="email" class="form-control input-ereschia" placeholder="name@example.com" required>
            </div>
            <div class="mb-2">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <label class="form-label small text-secondary mb-0">Password</label>
                    <a href="javascript:void(0)" onclick="switchAuthTab('forgot')" class="small text-info text-decoration-none">Forgot password?</a>
                </div>
                <div class="position-relative">
                    <input type="password" name="password" id="loginPassword" class="form-control input-ereschia pe-5" placeholder="Enter your password" required>
                    <button type="button" class="btn btn-link text-secondary position-absolute top-50 end-0 translate-middle-y text-decoration-none" onclick="togglePass('loginPassword', this)">
                        <i class="fa-regular fa-eye"></i>
                    </button>
                </div>
            </div>
            <div class="form-check mb-4 mt-3">
                <input class="form-check-input" type="checkbox" name="save_account" id="saveAccountLogin" checked>
                <label class="form-check-label small text-secondary" for="saveAccountLogin">
                    Save account on this device for 1-click sign in
                </label>
            </div>
            <button type="submit" name="login" class="btn btn-gradient w-100 py-2">Sign In</button>
            <p class="text-center small text-secondary mt-3 mb-0">
                Don't have an account? <a href="javascript:void(0)" onclick="switchAuthTab('register')" class="text-info text-decoration-none fw-semibold">Sign Up</a>
            </p>
        </form>

        <!-- Form Daftar -->
        <form method="POST" id="registerForm" class="<?= $activeTab === 'register' ? '' : 'd-none' ?>">
            <div class="mb-3">
                <label class="form-label small text-secondary">Username</label>
                <input type="text" name="username" class="form-control input-ereschia" placeholder="Choose a username" minlength="3" required>
            </div>
            <div class="mb-3">
                <label class="form-label small text-secondary">Email Address</label>
                <input type="email" name="email" class="form-control input-ereschia" placeholder="name@example.com" required>
            </div>
            <div class="mb-3">
                <label class="form-label small text-secondary">Password</label>
                <div class="position-relative">
                    <input type="password" name="password" id="regPassword" class="form-control input-ereschia pe-5" placeholder="Min. 6 characters" minlength="6" required>
                    <button type="button" class="btn btn-link text-secondary position-absolute top-50 end-0 translate-middle-y text-decoration-none" onclick="togglePass('regPassword', this)">
                        <i class="fa-regular fa-eye"></i>
                    </button>
                </div>
            </div>
            <div class="form-check mb-4">
                <input class="form-check-input" type="checkbox" name="save_account" id="saveAccountReg" checked>
                <label class="form-check-label small text-secondary" for="saveAccountReg">
                    Save account on this device after registration
                </label>
            </div>
            <button type="submit" name="register" class="btn btn-gradient w-100 py-2">Create Account</button>
            <p class="text-center small text-secondary mt-3 mb-0">
                Already have an account? <a href="javascript:void(0)" onclick="switchAuthTab('login')" class="text-info text-decoration-none fw-semibold">Sign In</a>
            </p>
        </form>

        <!-- Form Forgot Password (3 Langkah: Email -> 6-Digit Code -> New Password) -->
        <div id="forgotSection" class="<?= $activeTab === 'forgot' ? '' : 'd-none' ?>">
            <?php if ($fpStep === 'email'): ?>
                <form method="POST">
                    <input type="hidden" name="fp_action" value="send_code">
                    <div class="mb-4">
                        <label class="form-label small text-secondary">Registered Email Address</label>
                        <input type="email" name="fp_email" class="form-control input-ereschia" placeholder="Enter your account email" required>
                    </div>
                    <button type="submit" class="btn btn-gradient w-100 py-2">Send 6-Digit Code</button>
                </form>

            <?php elseif ($fpStep === 'verify'): ?>
                <form method="POST" class="mb-2">
                    <input type="hidden" name="fp_action" value="verify_code">
                    <div class="mb-3">
                        <label class="form-label small text-secondary d-block text-center">
                            Enter 6-Digit Code sent to <strong class="text-white"><?= e($fpEmail) ?></strong>
                        </label>
                        <input type="text" name="verification_code" maxlength="6" pattern="[0-9]{6}" inputmode="numeric"
                               class="form-control input-ereschia otp-code-input" placeholder="000000" required autofocus>
                    </div>
                    <button type="submit" class="btn btn-gradient w-100 py-2">Verify Code</button>
                </form>
                <div class="d-flex justify-content-between align-items-center mt-2">
                    <form method="POST" class="m-0">
                        <input type="hidden" name="fp_action" value="send_code">
                        <input type="hidden" name="fp_email" value="<?= e($fpEmail) ?>">
                        <button type="submit" class="btn btn-link btn-sm text-info p-0 text-decoration-none">Resend code</button>
                    </form>
                    <a href="auth.php?reset_fp=1" class="small text-secondary text-decoration-none">Change email</a>
                </div>

            <?php elseif ($fpStep === 'reset'): ?>
                <form method="POST">
                    <input type="hidden" name="fp_action" value="reset_password">
                    <div class="mb-3">
                        <label class="form-label small text-secondary">New Password</label>
                        <div class="position-relative">
                            <input type="password" name="new_password" id="fpNewPass" class="form-control input-ereschia pe-5" placeholder="Min. 6 characters" minlength="6" required>
                            <button type="button" class="btn btn-link text-secondary position-absolute top-50 end-0 translate-middle-y text-decoration-none" onclick="togglePass('fpNewPass', this)">
                                <i class="fa-regular fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <div class="mb-4">
                        <label class="form-label small text-secondary">Confirm New Password</label>
                        <input type="password" name="confirm_password" class="form-control input-ereschia" placeholder="Repeat new password" minlength="6" required>
                    </div>
                    <button type="submit" class="btn btn-gradient w-100 py-2">Save New Password</button>
                </form>
            <?php endif; ?>

            <p class="text-center small text-secondary mt-3 mb-0">
                <a href="javascript:void(0)" onclick="switchAuthTab('login')" class="text-info text-decoration-none fw-semibold">
                    <i class="fa-solid fa-arrow-left me-1"></i>Back to Sign In
                </a>
            </p>
        </div>
    </div>
</div>

<script>
function switchAuthTab(mode) {
    const isRegister = mode === 'register';
    const isForgot = mode === 'forgot';
    const isLogin = mode === 'login';

    document.getElementById('loginForm').classList.toggle('d-none', !isLogin);
    document.getElementById('registerForm').classList.toggle('d-none', !isRegister);
    document.getElementById('forgotSection').classList.toggle('d-none', !isForgot);

    document.getElementById('authMainTabs').style.display = isForgot ? 'none' : 'grid';
    document.getElementById('tabLoginBtn').classList.toggle('active', isLogin);
    document.getElementById('tabRegisterBtn').classList.toggle('active', isRegister);

    const savedSection = document.getElementById('savedAccountsSection');
    if (savedSection) {
        savedSection.classList.toggle('d-none', !isLogin);
    }

    if (isRegister) {
        document.getElementById('authHeading').textContent = 'Create Account';
        document.getElementById('authSubheading').textContent = 'Join Ereschia to read, rate, and publish series';
    } else if (isForgot) {
        document.getElementById('authHeading').textContent = 'Reset Password';
        document.getElementById('authSubheading').textContent = 'Recover your account via 6-digit email verification';
    } else {
        document.getElementById('authHeading').textContent = 'Welcome Back';
        document.getElementById('authSubheading').textContent = 'Sign in to continue reading on Ereschia';
    }

    const url = new URL(window.location);
    url.searchParams.set('mode', mode);
    url.searchParams.delete('logged_out');
    window.history.replaceState({}, '', url);
}

function togglePass(inputId, btn) {
    const input = document.getElementById(inputId);
    const icon = btn.querySelector('i');
    if (input.type === 'password') {
        input.type = 'text';
        icon.classList.replace('fa-eye', 'fa-eye-slash');
    } else {
        input.type = 'password';
        icon.classList.replace('fa-eye-slash', 'fa-eye');
    }
}
</script>

<?php require_once 'footer.php'; ?>