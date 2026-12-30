<?php
ob_start();
require_once __DIR__ . '/includes/functions.php';
$page = $_GET['page'] ?? (user() ? 'dashboard' : 'login');
$publicPages = ['login', 'register'];
if (!in_array($page, $publicPages, true) && $page !== 'logout') require_login();
if (in_array($page, ['login', 'register']) && user()) redirect('index.php?page=dashboard');

$errors = [];
$uid = (int)(user()['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'register') {
            $name = trim($_POST['name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';
            $confirm = $_POST['confirm_password'] ?? '';
            if (mb_strlen($name) < 2 || mb_strlen($name) > 100) $errors[] = 'Name must be between 2 and 100 characters.';
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';
            if (strlen($password) < 10 || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) $errors[] = 'Password must be at least 10 characters and include uppercase, lowercase and a number.';
            if ($password !== $confirm) $errors[] = 'Passwords do not match.';
            $q = db()->prepare('SELECT id FROM users WHERE email=?');
            $q->execute([$email]);
            if ($q->fetch()) $errors[] = 'An account with this email already exists.';
            if (!$errors) {
                $q = db()->prepare('INSERT INTO users(name,email,password_hash) VALUES(?,?,?)');
                $q->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                $newId = (int)db()->lastInsertId();
                seed_categories($newId);
                session_regenerate_id(true);
                $_SESSION['user'] = ['id' => $newId, 'name' => $name, 'email' => $email, 'profile_picture' => null];
                flash('success', 'Your account is ready. Welcome to BirrWise!');
                redirect('index.php?page=dashboard');
            }
            $page = 'register';
        } elseif ($action === 'login') {
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';
            $q = db()->prepare('SELECT id,name,email,password_hash,profile_picture FROM users WHERE email=?');
            $q->execute([$email]);
            $u = $q->fetch();
            if (!$u || !password_verify($password, $u['password_hash'])) $errors[] = 'Email or password is incorrect.';
            else {
                session_regenerate_id(true);
                $_SESSION['user'] = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'profile_picture' => $u['profile_picture'] ?? null];
                flash('success', 'Welcome back.');
                redirect('index.php?page=dashboard');
            }
            $page = 'login';
        } elseif ($action === 'logout') {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
            redirect('index.php?page=login');
        } else {
            require_login();
            $uid = (int)user()['id'];
            if ($action === 'upload_profile_picture') {
                // Give a useful message for every PHP upload failure (size limits, missing file, etc.).
                $uploadError = $_FILES['profile_picture']['error'] ?? UPLOAD_ERR_NO_FILE;
                if ($uploadError !== UPLOAD_ERR_OK) {
                    $uploadMessages = [
                        UPLOAD_ERR_INI_SIZE => 'The selected image exceeds the server upload limit. Increase upload_max_filesize in php.ini.',
                        UPLOAD_ERR_FORM_SIZE => 'The selected image is larger than the allowed 3 MB.',
                        UPLOAD_ERR_PARTIAL => 'The image was only partially uploaded. Please try again.',
                        UPLOAD_ERR_NO_FILE => 'Please choose a profile picture first.',
                        UPLOAD_ERR_NO_TMP_DIR => 'The server temporary upload folder is missing.',
                        UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded file. Check folder permissions.',
                        UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the upload.'
                    ];
                    $errors[] = $uploadMessages[$uploadError] ?? 'The image could not be uploaded. Please try again.';
                } else {
                    $file = $_FILES['profile_picture'];
                    if (!is_uploaded_file($file['tmp_name'])) $errors[] = 'The uploaded file could not be verified. Please try again.';
                    if ((int)$file['size'] <= 0 || (int)$file['size'] > 3 * 1024 * 1024) $errors[] = 'The image must be larger than 0 bytes and no more than 3 MB.';
                    $imageInfo = @getimagesize($file['tmp_name']);
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime = $finfo->file($file['tmp_name']);
                    $allowedImages = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    if (!$imageInfo || !isset($allowedImages[$mime])) $errors[] = 'Upload a valid JPG, PNG, or WEBP image.';

                    if (!$errors) {
                        $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profiles';
                        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                            throw new RuntimeException('The profile upload folder could not be created. Check folder permissions.');
                        }
                        if (!is_writable($uploadDir)) {
                            throw new RuntimeException('The profile upload folder is not writable. On Windows, check folder security permissions; on Linux, grant the web server write access.');
                        }

                        $filename = 'user_' . $uid . '_' . bin2hex(random_bytes(12)) . '.' . $allowedImages[$mime];
                        $relativePath = 'assets/uploads/profiles/' . $filename;
                        $absolutePath = $uploadDir . DIRECTORY_SEPARATOR . $filename;
                        if (!move_uploaded_file($file['tmp_name'], $absolutePath)) {
                            throw new RuntimeException('PHP received the image but could not move it into assets/uploads/profiles. Check folder permissions.');
                        }

                        try {
                            $oldPicture = user()['profile_picture'] ?? null;
                            $q = db()->prepare('UPDATE users SET profile_picture=? WHERE id=?');
                            $q->execute([$relativePath, $uid]);
                            if ($q->rowCount() < 1) {
                                $check = db()->prepare('SELECT profile_picture FROM users WHERE id=?');
                                $check->execute([$uid]);
                                if ($check->fetchColumn() === false) throw new RuntimeException('The logged-in user record was not found in the users table.');
                            }
                            // Refresh the session value so the top bar and sidebar update immediately.
                            $_SESSION['user']['profile_picture'] = $relativePath;
                        } catch (Throwable $dbError) {
                            @unlink($absolutePath);
                            throw new RuntimeException('The image was uploaded, but the database could not save its path. Confirm that users.profile_picture exists and that the app is connected to the correct database. Details: ' . $dbError->getMessage(), 0, $dbError);
                        }

                        if ($oldPicture && str_starts_with($oldPicture, 'assets/uploads/profiles/')) {
                            $oldFile = __DIR__ . '/' . $oldPicture;
                            if (is_file($oldFile)) @unlink($oldFile);
                        }
                        flash('success', 'Profile picture updated successfully.');
                        redirect('index.php?page=profile');
                    }
                }
                $page = 'profile';
            } elseif ($action === 'save_transaction') {
                $id = (int)($_POST['id'] ?? 0);
                $type = $_POST['type'] ?? '';
                $categoryId = (int)($_POST['category_id'] ?? 0);
                $amount = filter_var($_POST['amount'] ?? '', FILTER_VALIDATE_FLOAT);
                $date = trim($_POST['transaction_date'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $method = trim($_POST['payment_method'] ?? 'Cash');
                $allowed = ['income', 'expense', 'deposit', 'withdrawal'];
                if (!in_array($type, $allowed, true)) $errors[] = 'Choose a valid transaction type.';
                if ($amount === false || $amount <= 0 || $amount > 9999999999.99) $errors[] = 'Enter an amount greater than zero within the supported limit.';
                if (!valid_date($date)) $errors[] = 'Choose a valid transaction date.';
                elseif ($date > date('Y-m-d')) $errors[] = 'Future-dated transactions are not allowed. Record the transaction after it occurs.';
                if (strlen($description) > 1000) $errors[] = 'Description must be 1,000 characters or fewer.';
                if (!in_array($method, ['Cash', 'Bank', 'Telebirr', 'M-Pesa', 'Card', 'Other'], true)) $errors[] = 'Choose a valid payment method.';
                $c = db()->prepare('SELECT id FROM categories WHERE id=? AND user_id=? AND type=?');
                $c->execute([$categoryId, $uid, $type]);
                if (!$c->fetch()) $errors[] = 'Choose a category that belongs to you and matches the transaction type.';
                if (!$errors && in_array($type, ['expense', 'withdrawal'], true)) {
                    $balance = current_balance($uid);
                    if ($id) {
                        $old = db()->prepare('SELECT amount,type FROM transactions WHERE id=? AND user_id=?');
                        $old->execute([$id, $uid]);
                        $oldRow = $old->fetch();
                        if ($oldRow && in_array($oldRow['type'], ['expense', 'withdrawal'], true)) $balance += (float)$oldRow['amount'];
                        elseif ($oldRow) $balance -= (float)$oldRow['amount'];
                    }
                    if ($amount > $balance) $errors[] = 'Insufficient available balance. Available balance is ' . money($balance) . '. Add income or a deposit first.';
                }
                if (!$errors) {
                    if ($id) {
                        $q = db()->prepare('UPDATE transactions SET category_id=?,type=?,amount=?,description=?,payment_method=?,transaction_date=? WHERE id=? AND user_id=?');
                        $q->execute([$categoryId, $type, $amount, $description, $method, $date, $id, $uid]);
                        flash('success', 'Transaction updated successfully.');
                    } else {
                        $q = db()->prepare('INSERT INTO transactions(user_id,category_id,type,amount,description,payment_method,transaction_date) VALUES(?,?,?,?,?,?,?)');
                        $q->execute([$uid, $categoryId, $type, $amount, $description, $method, $date]);
                        flash('success', 'Transaction saved successfully.');
                    }
                    redirect('index.php?page=transactions');
                }
                $page = 'transaction_form';
            } elseif ($action === 'delete_transaction') {
                $id = (int)($_POST['id'] ?? 0);
                $q = db()->prepare('DELETE FROM transactions WHERE id=? AND user_id=?');
                $q->execute([$id, $uid]);
                flash('success', 'Transaction deleted.');
                redirect('index.php?page=transactions');
            } elseif ($action === 'save_category') {
                $id = (int)($_POST['id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $type = $_POST['type'] ?? '';
                if (mb_strlen($name) < 2 || mb_strlen($name) > 100) $errors[] = 'Category name must be 2–100 characters.';
                if (!in_array($type, ['income', 'expense', 'deposit', 'withdrawal'], true)) $errors[] = 'Invalid category type.';
                if (!$errors) {
                    try {
                        if ($id) {
                            $q = db()->prepare('UPDATE categories SET name=?,type=? WHERE id=? AND user_id=?');
                            $q->execute([$name, $type, $id, $uid]);
                        } else {
                            $q = db()->prepare('INSERT INTO categories(user_id,name,type) VALUES(?,?,?)');
                            $q->execute([$uid, $name, $type]);
                        }
                        flash('success', 'Category saved.');
                        redirect('index.php?page=categories');
                    } catch (PDOException $ex) {
                        $errors[] = 'That category already exists for this transaction type.';
                    }
                }
                $page = 'categories';
            } elseif ($action === 'delete_category') {
                $id = (int)($_POST['id'] ?? 0);
                $q = db()->prepare('DELETE FROM categories WHERE id=? AND user_id=?');
                $q->execute([$id, $uid]);
                flash('success', 'Category deleted. Existing transactions will remain in your history.');
                redirect('index.php?page=categories');
            } elseif ($action === 'update_profile') {
                $name = trim($_POST['name'] ?? '');
                $currency = $_POST['currency'] ?? 'ETB';
                if (mb_strlen($name) < 2 || mb_strlen($name) > 100) $errors[] = 'Name must be between 2 and 100 characters.';
                if ($currency !== 'ETB') $errors[] = 'This version supports Ethiopian Birr (ETB) only.';
                if (!$errors) {
                    $q = db()->prepare('UPDATE users SET name=? WHERE id=?');
                    $q->execute([$name, $uid]);
                    $_SESSION['user']['name'] = $name;
                    flash('success', 'Profile updated.');
                    redirect('index.php?page=profile');
                }
                $page = 'profile';
            } elseif ($action === 'change_password') {
                $old = $_POST['current_password'] ?? '';
                $new = $_POST['new_password'] ?? '';
                $confirm = $_POST['confirm_password'] ?? '';
                $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
                $q->execute([$uid]);
                $hash = $q->fetchColumn();
                if (!password_verify($old, (string)$hash)) $errors[] = 'Current password is incorrect.';
                if (strlen($new) < 10 || !preg_match('/[A-Z]/', $new) || !preg_match('/[a-z]/', $new) || !preg_match('/[0-9]/', $new)) $errors[] = 'New password must be at least 10 characters and include uppercase, lowercase and a number.';
                if ($new !== $confirm) $errors[] = 'New passwords do not match.';
                if (!$errors) {
                    $q = db()->prepare('UPDATE users SET password_hash=? WHERE id=?');
                    $q->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
                    session_regenerate_id(true);
                    flash('success', 'Password changed successfully.');
                    redirect('index.php?page=profile');
                }
                $page = 'profile';
            }
        }
    } catch (Throwable $ex) {
        error_log((string)$ex);
        // In this local XAMPP project, show the specific upload/database cause instead of hiding it.
        if (($_POST['action'] ?? '') === 'upload_profile_picture') {
            $errors[] = 'Profile picture upload failed: ' . $ex->getMessage();
            $page = 'profile';
        } else {
            $errors[] = 'Something went wrong while processing your request. Please try again.';
        }
    }
}

$flash = get_flash();
function active_nav(string $p, string $current): string
{
    return $p === $current ? 'active' : '';
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#102a22">
    <title><?= e(ucfirst(str_replace('_', ' ', $page))) ?> · BirrWise</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>

<body class="<?= user() ? 'app-body' : 'auth-body' ?>">
    <?php if (user()): ?>
        <div class="app-shell">
            <aside class="sidebar" id="sidebar">
                <a class="brand" href="index.php?page=dashboard"><span class="brand-mark">B</span><span>BirrWise<small>PERSONAL FINANCE</small></span></a>
                <div class="side-label">WORKSPACE</div>
                <nav class="nav">
                    <a class="<?= active_nav('dashboard', $page) ?>" href="index.php?page=dashboard"><span>⌂</span> Overview</a>
                    <a class="<?= active_nav('transactions', $page) ?>" href="index.php?page=transactions"><span>⇄</span> Transactions</a>
                    <a class="<?= active_nav('transaction_form', $page) ?>" href="index.php?page=transaction_form"><span>＋</span> Add transaction</a>
                    <a class="<?= active_nav('categories', $page) ?>" href="index.php?page=categories"><span>▦</span> Categories</a>
                    <a class="<?= active_nav('reports', $page) ?>" href="index.php?page=reports"><span>▥</span> Reports</a>
                </nav>
                <div class="side-label">PREFERENCES</div>
                <nav class="nav">
                    <a class="<?= active_nav('profile', $page) ?>" href="index.php?page=profile"><span>◎</span> Profile & security</a>
                </nav>
                <div class="sidebar-bottom">
                    <div class="mini-user">
                        <div class="avatar"><?php if (!empty(user()['profile_picture'])): ?><img src="<?= e(user()['profile_picture']) ?>?v=<?= @filemtime(__DIR__ . '/' . user()['profile_picture']) ?: time() ?>" alt="Profile picture"><?php else: ?><?= e(strtoupper(substr(user()['name'], 0, 1))) ?><?php endif; ?></div>
                        <div><b><?= e(user()['name']) ?></b><small><?= e(user()['email']) ?></small></div>
                    </div>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="logout-btn">↗ Sign out</button></form>
                </div>
            </aside>
            <main class="main">
                <header class="topbar"><button class="mobile-menu" id="menuToggle" aria-label="Toggle menu">☰</button>
                    <div><span class="eyebrow">YOUR MONEY, IN FOCUS</span><strong><?= e(ucfirst(str_replace('_', ' ', $page))) ?></strong></div>
                    <div class="top-actions"><span class="currency-pill">ETB · Ethiopian Birr</span><button class="theme-toggle" id="themeToggle" aria-label="Toggle theme">◐</button>
                        <div class="avatar small"><?php if (!empty(user()['profile_picture'])): ?><img src="<?= e(user()['profile_picture']) ?>?v=<?= @filemtime(__DIR__ . '/' . user()['profile_picture']) ?: time() ?>" alt="Profile picture"><?php else: ?><?= e(strtoupper(substr(user()['name'], 0, 1))) ?><?php endif; ?></div>
                    </div>
                </header>
                <div class="content">
                    <?php if ($flash): ?><div class="alert <?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?>
                    <?php if ($errors): ?><div class="alert danger"><b>Please review the following:</b>
                            <ul><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
                        </div><?php endif; ?>
                    <?php
                    if ($page === 'dashboard'):
                        $bal = current_balance($uid);
                        $q = db()->prepare("SELECT type,COALESCE(SUM(amount),0) total FROM transactions WHERE user_id=? AND YEAR(transaction_date)=YEAR(CURDATE()) AND MONTH(transaction_date)=MONTH(CURDATE()) GROUP BY type");
                        $q->execute([$uid]);
                        $tot = array_column($q->fetchAll(), 'total', 'type');
                        $recent = db()->prepare("SELECT t.*,c.name category FROM transactions t LEFT JOIN categories c ON c.id=t.category_id AND c.user_id=t.user_id WHERE t.user_id=? ORDER BY transaction_date DESC,t.id DESC LIMIT 6");
                        $recent->execute([$uid]);
                        $rows = $recent->fetchAll();
                        $chart = db()->prepare("SELECT DATE_FORMAT(transaction_date,'%b') month, SUM(CASE WHEN type IN ('income','deposit') THEN amount ELSE 0 END) inflow, SUM(CASE WHEN type IN ('expense','withdrawal') THEN amount ELSE 0 END) outflow FROM transactions WHERE user_id=? AND transaction_date>=DATE_SUB(CURDATE(),INTERVAL 5 MONTH) GROUP BY YEAR(transaction_date),MONTH(transaction_date),DATE_FORMAT(transaction_date,'%b') ORDER BY MIN(transaction_date)");
                        $chart->execute([$uid]);
                        $chartRows = $chart->fetchAll();
                    ?>
                        <div class="welcome-row">
                            <div>
                                <div class="eyebrow"><?= e(strtoupper(date('l'))) ?> · YOUR FINANCIAL SNAPSHOT</div>
                                <h1>Good to see you, <?= e(user()['name']) ?> <span class="wave">✦</span></h1>
                                <p>Here’s what’s happening with your money today.</p>
                            </div><a class="btn primary" href="index.php?page=transaction_form">＋ Add transaction</a>
                        </div>
                        <div class="stats-grid">
                            <div class="stat-card balance-card">
                                <div class="stat-top"><span>Available balance</span><span class="stat-icon">◈</span></div>
                                <div class="stat-value"><?= money($bal) ?></div>
                                <div class="stat-foot">All-time net cash position</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-top"><span>Income this month</span><span class="stat-icon green">↗</span></div>
                                <div class="stat-value"><?= money($tot['income'] ?? 0) ?></div>
                                <div class="stat-foot">Money received</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-top"><span>Expenses this month</span><span class="stat-icon red">↘</span></div>
                                <div class="stat-value"><?= money($tot['expense'] ?? 0) ?></div>
                                <div class="stat-foot">Money spent</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-top"><span>Deposits this month</span><span class="stat-icon blue">＋</span></div>
                                <div class="stat-value"><?= money($tot['deposit'] ?? 0) ?></div>
                                <div class="stat-foot">Funds added / deposited</div>
                            </div>
                        </div>
                        <div class="dashboard-grid">
                            <section class="panel chart-panel">
                                <div class="panel-head">
                                    <div>
                                        <h2>Cash flow</h2>
                                        <p>Income and expenses over recent months</p>
                                    </div><span class="tag">6 MONTHS</span>
                                </div>
                                <div class="chart-wrap"><canvas id="cashflowChart"></canvas></div>
                            </section>
                            <section class="panel insight-panel">
                                <div class="panel-head">
                                    <div>
                                        <h2>Money snapshot</h2>
                                        <p>This month at a glance</p>
                                    </div><span class="spark">✧</span>
                                </div>
                                <div class="snapshot-line"><span>Income</span><b class="positive"><?= money($tot['income'] ?? 0) ?></b></div>
                                <div class="snapshot-line"><span>Expenses</span><b class="negative"><?= money($tot['expense'] ?? 0) ?></b></div>
                                <div class="snapshot-line"><span>Deposits</span><b><?= money($tot['deposit'] ?? 0) ?></b></div>
                                <div class="snapshot-line"><span>Withdrawals</span><b><?= money($tot['withdrawal'] ?? 0) ?></b></div>
                                <div class="snapshot-note">Deposits and withdrawals are tracked separately from income and expenses to keep your reports accurate.</div>
                            </section>
                        </div>
                        <section class="panel">
                            <div class="panel-head">
                                <div>
                                    <h2>Recent activity</h2>
                                    <p>Your latest recorded transactions</p>
                                </div><a class="text-link" href="index.php?page=transactions">View all →</a>
                            </div>
                            <?php if (!$rows): ?><div class="empty-state">
                                    <div class="empty-icon">◷</div>
                                    <h3>Your story starts here</h3>
                                    <p>Add your first income or expense to see your financial activity.</p><a class="btn primary" href="index.php?page=transaction_form">Add your first transaction</a>
                                </div>
                            <?php else: ?><div class="table-wrap">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>TRANSACTION</th>
                                                <th>DATE</th>
                                                <th>TYPE</th>
                                                <th>AMOUNT</th>
                                            </tr>
                                        </thead>
                                        <tbody><?php foreach ($rows as $r): ?><tr>
                                                    <td>
                                                        <div class="transaction-name"><span class="tx-icon"><?= in_array($r['type'], ['income', 'deposit']) ? '↗' : '↘' ?></span>
                                                            <div><b><?= e($r['category'] ?? 'Uncategorized') ?></b><small><?= e($r['description'] ?: $r['payment_method']) ?></small></div>
                                                        </div>
                                                    </td>
                                                    <td><?= e($r['transaction_date']) ?></td>
                                                    <td><span class="type-pill <?= e($r['type']) ?>"><?= e(ucfirst($r['type'])) ?></span></td>
                                                    <td class="amount <?= in_array($r['type'], ['income', 'deposit']) ? 'positive' : 'negative' ?>"><?= in_array($r['type'], ['income', 'deposit']) ? '+' : '−' ?> <?= money($r['amount']) ?></td>
                                                </tr><?php endforeach; ?></tbody>
                                    </table>
                                </div><?php endif; ?>
                        </section>
                        <script>
                            const flowData = <?= json_encode($chartRows, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
                            document.addEventListener('DOMContentLoaded', () => {
                                const c = document.getElementById('cashflowChart');
                                if (c) new Chart(c, {
                                    type: 'bar',
                                    data: {
                                        labels: flowData.map(x => x.month),
                                        datasets: [{
                                            label: 'Inflow',
                                            data: flowData.map(x => x.inflow),
                                            backgroundColor: '#23966b',
                                            borderRadius: 6
                                        }, {
                                            label: 'Outflow',
                                            data: flowData.map(x => x.outflow),
                                            backgroundColor: '#e58a72',
                                            borderRadius: 6
                                        }]
                                    },
                                    options: {
                                        responsive: true,
                                        maintainAspectRatio: false,
                                        plugins: {
                                            legend: {
                                                position: 'bottom',
                                                labels: {
                                                    usePointStyle: true,
                                                    boxWidth: 7
                                                }
                                            }
                                        },
                                        scales: {
                                            x: {
                                                grid: {
                                                    display: false
                                                }
                                            },
                                            y: {
                                                beginAtZero: true,
                                                grid: {
                                                    color: 'rgba(120,140,130,.12)'
                                                }
                                            }
                                        }
                                    }
                                });
                            });
                        </script>
                    <?php
                    elseif ($page === 'transactions'):
                        $type = $_GET['type'] ?? '';
                        $search = trim($_GET['q'] ?? '');
                        $from = $_GET['from'] ?? '';
                        $to = $_GET['to'] ?? '';
                        $where = ['t.user_id=?'];
                        $params = [$uid];
                        if (in_array($type, ['income', 'expense', 'deposit', 'withdrawal'], true)) {
                            $where[] = 't.type=?';
                            $params[] = $type;
                        }
                        if ($search !== '') {
                            $where[] = '(t.description LIKE ? OR c.name LIKE ?)';
                            $params[] = '%' . $search . '%';
                            $params[] = '%' . $search . '%';
                        }
                        if (valid_date($from)) {
                            $where[] = 't.transaction_date>=?';
                            $params[] = $from;
                        }
                        if (valid_date($to)) {
                            $where[] = 't.transaction_date<=?';
                            $params[] = $to;
                        }
                        $sqlWhere = implode(' AND ', $where);
                        $count = db()->prepare("SELECT COUNT(*) FROM transactions t LEFT JOIN categories c ON c.id=t.category_id WHERE $sqlWhere");
                        $count->execute($params);
                        $total = (int)$count->fetchColumn();
                        $per = 12;
                        $pages = max(1, (int)ceil($total / $per));
                        $pg = max(1, min($pages, (int)($_GET['p'] ?? 1)));
                        $off = ($pg - 1) * $per;
                        $q = db()->prepare("SELECT t.*,c.name category FROM transactions t LEFT JOIN categories c ON c.id=t.category_id WHERE $sqlWhere ORDER BY transaction_date DESC,t.id DESC LIMIT $per OFFSET $off");
                        $q->execute($params);
                        $rows = $q->fetchAll();
                    ?>
                        <div class="page-heading">
                            <div>
                                <h1>Transactions</h1>
                                <p>Every inflow and outflow, in one clear timeline.</p>
                            </div><a class="btn primary" href="index.php?page=transaction_form">＋ Add transaction</a>
                        </div>
                        <section class="panel">
                            <form class="filter-form" method="get"><input type="hidden" name="page" value="transactions"><input name="q" placeholder="Search description or category…" value="<?= e($search) ?>"><select name="type">
                                    <option value="">All types</option><?php foreach (['income', 'expense', 'deposit', 'withdrawal'] as $t): ?><option value="<?= $t ?>" <?= $type === $t ? 'selected' : '' ?>><?= ucfirst($t) ?></option><?php endforeach; ?>
                                </select><input type="date" name="from" value="<?= e($from) ?>" aria-label="From date"><input type="date" name="to" value="<?= e($to) ?>" aria-label="To date"><button class="btn secondary">Filter</button><a class="btn ghost" href="index.php?page=transactions">Reset</a></form>
                            <?php if (!$rows): ?><div class="empty-state">
                                    <div class="empty-icon">⌕</div>
                                    <h3>No transactions found</h3>
                                    <p>Try changing your filters or add a transaction.</p>
                                </div><?php else: ?><div class="table-wrap">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>DETAILS</th>
                                                <th>DATE</th>
                                                <th>PAYMENT</th>
                                                <th>TYPE</th>
                                                <th>AMOUNT</th>
                                                <th>ACTIONS</th>
                                            </tr>
                                        </thead>
                                        <tbody><?php foreach ($rows as $r): ?><tr>
                                                    <td>
                                                        <div class="transaction-name"><span class="tx-icon"><?= in_array($r['type'], ['income', 'deposit']) ? '↗' : '↘' ?></span>
                                                            <div><b><?= e($r['category'] ?? 'Uncategorized') ?></b><small><?= e($r['description'] ?: 'No description') ?></small></div>
                                                        </div>
                                                    </td>
                                                    <td><?= e($r['transaction_date']) ?></td>
                                                    <td><?= e($r['payment_method']) ?></td>
                                                    <td><span class="type-pill <?= e($r['type']) ?>"><?= e(ucfirst($r['type'])) ?></span></td>
                                                    <td class="amount <?= in_array($r['type'], ['income', 'deposit']) ? 'positive' : 'negative' ?>"><?= in_array($r['type'], ['income', 'deposit']) ? '+' : '−' ?> <?= money($r['amount']) ?></td>
                                                    <td>
                                                        <div class="actions"><a class="icon-btn" title="Edit" href="index.php?page=transaction_form&id=<?= $r['id'] ?>">✎</a>
                                                            <form method="post" onsubmit="return confirm('Delete this transaction? This cannot be undone.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete_transaction"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="icon-btn danger-text" title="Delete">×</button></form>
                                                        </div>
                                                    </td>
                                                </tr><?php endforeach; ?></tbody>
                                    </table>
                                </div>
                                <div class="pagination"><span>Showing <?= min($total, $off + 1) ?>–<?= min($total, $off + $per) ?> of <?= $total ?></span>
                                    <div><?php if ($pg > 1): ?><a href="<?= e(page_url(['p' => $pg - 1])) ?>">← Previous</a><?php endif; ?> <b><?= $pg ?> / <?= $pages ?></b> <?php if ($pg < $pages): ?><a href="<?= e(page_url(['p' => $pg + 1])) ?>">Next →</a><?php endif; ?></div>
                                </div><?php endif; ?>
                        </section>
                    <?php
                    elseif ($page === 'transaction_form'):
                        $id = (int)($_GET['id'] ?? 0);
                        $row = ['id' => 0, 'type' => 'expense', 'category_id' => '', 'amount' => '', 'description' => '', 'payment_method' => 'Cash', 'transaction_date' => date('Y-m-d')];
                        if ($id) {
                            $q = db()->prepare('SELECT * FROM transactions WHERE id=? AND user_id=?');
                            $q->execute([$id, $uid]);
                            $found = $q->fetch();
                            if ($found) $row = $found;
                            else {
                                flash('warning', 'Transaction not found.');
                                redirect('index.php?page=transactions');
                            }
                        }
                        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_transaction') $row = array_merge($row, $_POST);
                    ?>
                        <div class="page-heading">
                            <div>
                                <h1><?= $id ? 'Edit transaction' : 'Add a transaction' ?></h1>
                                <p>Capture the details now, so your records stay useful later.</p>
                            </div><a class="btn ghost" href="index.php?page=transactions">← Back</a>
                        </div>
                        <div class="form-layout">
                            <section class="panel form-panel">
                                <form method="post" class="app-form" id="transactionForm" novalidate><?= csrf_field() ?><input type="hidden" name="action" value="save_transaction"><input type="hidden" name="id" value="<?= $id ?>">
                                    <label>Transaction type</label>
                                    <div class="type-selector"><?php foreach (['expense' => '− Expense', 'income' => '+ Income', 'deposit' => '⇧ Deposit', 'withdrawal' => '⇩ Withdrawal'] as $v => $label): ?><label class="type-option"><input type="radio" name="type" value="<?= $v ?>" <?= $row['type'] === $v ? 'checked' : '' ?>><span><?= $label ?></span></label><?php endforeach; ?></div>
                                    <div class="form-grid">
                                        <div class="field full"><label for="amount">Amount <span class="required">*</span></label>
                                            <div class="amount-input"><span>ETB</span><input id="amount" name="amount" type="number" min="0.01" max="9999999999.99" step="0.01" placeholder="0.00" value="<?= e((string)$row['amount']) ?>" required></div><small>Enter a positive amount in Ethiopian Birr.</small>
                                        </div>
                                        <div class="field"><label for="category_id">Category <span class="required">*</span></label><select id="category_id" name="category_id" required>
                                                <option value="">Choose category</option><?php foreach (categories($uid) as $c): ?><option data-type="<?= e($c['type']) ?>" value="<?= $c['id'] ?>" <?= $row['category_id'] == $c['id'] ? 'selected' : '' ?>><?= e(ucfirst($c['type']) . ' · ' . $c['name']) ?></option><?php endforeach; ?>
                                            </select></div>
                                        <div class="field"><label for="transaction_date">Date <span class="required">*</span></label><input id="transaction_date" name="transaction_date" type="date" max="<?= date('Y-m-d') ?>" value="<?= e((string)$row['transaction_date']) ?>" required></div>
                                        <div class="field"><label for="payment_method">Payment method</label><select id="payment_method" name="payment_method"><?php foreach (['Cash', 'Bank', 'Telebirr', 'M-Pesa', 'Card', 'Other'] as $m): ?><option <?= $row['payment_method'] === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?></select></div>
                                        <div class="field full"><label for="description">Reason / source / notes</label><textarea id="description" name="description" rows="3" maxlength="1000" placeholder="e.g. Monthly salary from employer, lunch with friends, savings deposit…"><?= e((string)$row['description']) ?></textarea><small>Be specific. This information appears in your reports.</small></div>
                                    </div>
                                    <div class="form-actions"><a class="btn ghost" href="index.php?page=transactions">Cancel</a><button class="btn primary" type="submit"><?= $id ? 'Save changes' : 'Save transaction' ?></button></div>
                                </form>
                            </section>
                            <aside class="panel guidance">
                                <div class="guidance-icon">✦</div>
                                <h3>Keep your records meaningful</h3>
                                <p>A useful description makes it easier to understand where money came from or why it was spent.</p>
                                <ul>
                                    <li>Record the real transaction date.</li>
                                    <li>Choose the matching transaction type.</li>
                                    <li>Use the correct payment method.</li>
                                    <li>Expenses and withdrawals cannot exceed your available balance.</li>
                                </ul>
                                <div class="balance-hint">Available balance <b><?= money(current_balance($uid)) ?></b></div>
                            </aside>
                        </div>
                        <script>
                            document.addEventListener('DOMContentLoaded', () => {
                                const radios = [...document.querySelectorAll('[name=type]')],
                                    cat = document.getElementById('category_id');

                                function sync() {
                                    const t = radios.find(x => x.checked)?.value;
                                    [...cat.options].forEach(o => {
                                        if (o.value) o.hidden = o.dataset.type !== t
                                    });
                                    if (cat.selectedOptions[0]?.hidden) cat.value = '';
                                }
                                radios.forEach(r => r.addEventListener('change', sync));
                                sync();
                            });
                        </script>
                    <?php
                    elseif ($page === 'categories'):
                        $cats = categories($uid);
                        $editCat = null;
                        if (isset($_GET['edit'])) {
                            $cq = db()->prepare('SELECT * FROM categories WHERE id=? AND user_id=?');
                            $cq->execute([(int)$_GET['edit'], $uid]);
                            $editCat = $cq->fetch() ?: null;
                        }
                    ?>
                        <div class="page-heading">
                            <div>
                                <h1>Categories</h1>
                                <p>Organize money by the purpose it serves.</p>
                            </div>
                        </div>
                        <div class="category-layout">
                            <section class="panel">
                                <div class="panel-head">
                                    <div>
                                        <h2>Your categories</h2>
                                        <p>Keep income and spending clearly separated.</p>
                                    </div>
                                </div><?php foreach (['income' => 'Income', 'expense' => 'Expense', 'deposit' => 'Deposit', 'withdrawal' => 'Withdrawal'] as $t => $label): ?><div class="category-group">
                                        <h3><?= $label ?></h3>
                                        <div class="category-chips"><?php foreach ($cats as $c): if ($c['type'] === $t): ?><div class="category-chip"><span><?= e($c['name']) ?></span><a class="category-edit" href="index.php?page=categories&edit=<?= $c['id'] ?>" aria-label="Edit category">✎</a>
                                                        <form method="post" onsubmit="return confirm('Delete this category? Existing transactions will be retained.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete_category"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button aria-label="Delete category">×</button></form>
                                                    </div><?php endif;
                                                                    endforeach; ?></div>
                                    </div><?php endforeach; ?>
                            </section>
                            <section class="panel">
                                <div class="panel-head">
                                    <div>
                                        <h2><?= $editCat ? 'Edit category' : 'Add category' ?></h2>
                                        <p>Create a label that fits your life.</p>
                                    </div>
                                </div>
                                <form method="post" class="app-form"><?= csrf_field() ?><input type="hidden" name="action" value="save_category"><input type="hidden" name="id" value="<?= e((string)($editCat['id'] ?? 0)) ?>">
                                    <div class="field"><label>Category name</label><input name="name" required minlength="2" maxlength="100" placeholder="e.g. Books and supplies" value="<?= e($editCat['name'] ?? '') ?>"></div>
                                    <div class="field"><label>Category type</label><select name="type"><?php foreach (['expense', 'income', 'deposit', 'withdrawal'] as $t): ?><option value="<?= $t ?>" <?= ($editCat['type'] ?? 'expense') === $t ? 'selected' : '' ?>><?= ucfirst($t) ?></option><?php endforeach; ?></select></div><button class="btn primary full-btn"><?= $editCat ? 'Save category' : 'Create category' ?></button><?php if ($editCat): ?><a class="btn ghost full-btn" href="index.php?page=categories">Cancel edit</a><?php endif; ?>
                                </form>
                            </section>
                        </div>
                    <?php
                    elseif ($page === 'reports'):
                        $period = $_GET['period'] ?? 'monthly';
                        $from = $_GET['from'] ?? '';
                        $to = $_GET['to'] ?? '';
                        [$period, $from, $to] = period_dates($period, $from, $to);
                        $q = db()->prepare("SELECT type,COALESCE(SUM(amount),0) total FROM transactions WHERE user_id=? AND transaction_date BETWEEN ? AND ? GROUP BY type");
                        $q->execute([$uid, $from, $to]);
                        $totals = array_column($q->fetchAll(), 'total', 'type');
                        $q = db()->prepare("SELECT t.*,c.name category FROM transactions t LEFT JOIN categories c ON c.id=t.category_id AND c.user_id=t.user_id WHERE t.user_id=? AND t.transaction_date BETWEEN ? AND ? ORDER BY t.transaction_date DESC,t.id DESC");
                        $q->execute([$uid, $from, $to]);
                        $rows = $q->fetchAll();
                        $income = (float)($totals['income'] ?? 0);
                        $expense = (float)($totals['expense'] ?? 0);
                        $deposits = (float)($totals['deposit'] ?? 0);
                        $withdrawals = (float)($totals['withdrawal'] ?? 0);
                        if (($_GET['export'] ?? '') === 'csv') {
                            ob_clean();
                            header('Content-Type: text/csv; charset=utf-8');
                            header('Content-Disposition: attachment; filename="birrwise-report-' . $from . '-to-' . $to . '.csv"');
                            $out = fopen('php://output', 'w');
                            fwrite($out, "\xEF\xBB\xBF");
                            fputcsv($out, ['Date', 'Type', 'Category', 'Reason / Source', 'Payment method', 'Amount (ETB)']);
                            foreach ($rows as $r) fputcsv($out, [$r['transaction_date'], $r['type'], $r['category'], $r['description'], $r['payment_method'], $r['amount']]);
                            fclose($out);
                            exit;
                        }
                    ?>
                        <div class="page-heading">
                            <div>
                                <h1>Financial reports</h1>
                                <p>Understand every birr coming in and going out.</p>
                            </div><a class="btn secondary" href="<?= e(page_url(['export' => 'csv'])) ?>">↓ Export CSV</a>
                        </div>
                        <section class="panel report-filter">
                            <form method="get" class="filter-form"><input type="hidden" name="page" value="reports"><select name="period" id="periodSelect"><?php foreach (['daily' => 'Today', 'weekly' => 'This week', 'monthly' => 'This month', 'yearly' => 'This year', 'custom' => 'Custom range'] as $v => $l): ?><option value="<?= $v ?>" <?= $period === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
                                <div id="customDates" class="date-range"><input type="date" name="from" value="<?= e($from) ?>" aria-label="Start date"><span>to</span><input type="date" name="to" value="<?= e($to) ?>" aria-label="End date"></div><button class="btn primary">Generate report</button>
                            </form>
                            <div class="report-range">Showing <b><?= e(date('d M Y', strtotime($from))) ?></b> to <b><?= e(date('d M Y', strtotime($to))) ?></b></div>
                        </section>
                        <div class="report-stats">
                            <div class="report-stat"><span>Income</span><b class="positive"><?= money($income) ?></b><small>Earned / received</small></div>
                            <div class="report-stat"><span>Expenses</span><b class="negative"><?= money($expense) ?></b><small>Spent</small></div>
                            <div class="report-stat"><span>Deposits</span><b><?= money($deposits) ?></b><small>Funds deposited</small></div>
                            <div class="report-stat"><span>Withdrawals</span><b><?= money($withdrawals) ?></b><small>Funds withdrawn</small></div>
                        </div>
                        <section class="panel">
                            <div class="panel-head">
                                <div>
                                    <h2>Transaction detail</h2>
                                    <p>Every entry, including its reason or source.</p>
                                </div><span class="tag"><?= count($rows) ?> RECORDS</span>
                            </div><?php if (!$rows): ?><div class="empty-state">
                                    <div class="empty-icon">▤</div>
                                    <h3>No activity in this period</h3>
                                    <p>Try another date range or record a transaction.</p>
                                </div><?php else: ?><div class="table-wrap">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>DATE</th>
                                                <th>TYPE</th>
                                                <th>CATEGORY</th>
                                                <th>REASON / SOURCE</th>
                                                <th>PAYMENT</th>
                                                <th>AMOUNT</th>
                                            </tr>
                                        </thead>
                                        <tbody><?php foreach ($rows as $r): ?><tr>
                                                    <td><?= e($r['transaction_date']) ?></td>
                                                    <td><span class="type-pill <?= e($r['type']) ?>"><?= e(ucfirst($r['type'])) ?></span></td>
                                                    <td><?= e($r['category'] ?? 'Uncategorized') ?></td>
                                                    <td class="reason-cell"><?= e($r['description'] ?: 'Not provided') ?></td>
                                                    <td><?= e($r['payment_method']) ?></td>
                                                    <td class="amount <?= in_array($r['type'], ['income', 'deposit']) ? 'positive' : 'negative' ?>"><?= in_array($r['type'], ['income', 'deposit']) ? '+' : '−' ?> <?= money($r['amount']) ?></td>
                                                </tr><?php endforeach; ?></tbody>
                                    </table>
                                </div><?php endif; ?><div class="report-total"><span>Net cash movement in selected period</span><b><?= money($income + $deposits - $expense - $withdrawals) ?></b></div>
                        </section>
                        <script>
                            document.addEventListener('DOMContentLoaded', () => {
                                const p = document.getElementById('periodSelect'),
                                    d = document.getElementById('customDates');

                                function sync() {
                                    d.style.display = p.value === 'custom' ? 'flex' : 'none'
                                }
                                p.addEventListener('change', sync);
                                sync();
                            });
                        </script>
                    <?php
                    elseif ($page === 'profile'):
                        $q = db()->prepare('SELECT name,email,created_at,profile_picture FROM users WHERE id=?');
                        $q->execute([$uid]);
                        $profile = $q->fetch();
                    ?>
                        <div class="page-heading">
                            <div>
                                <h1>Profile & security</h1>
                                <p>Manage your account and protect your financial information.</p>
                            </div>
                        </div>
                        <div class="profile-grid">
                            <section class="panel">
                                <div class="panel-head">
                                    <div>
                                        <h2>Personal details</h2>
                                        <p>Your account information.</p>
                                    </div>
                                </div>
                                <div class="profile-picture-editor">
                                    <div class="profile-picture-preview">
                                        <?php if (!empty($profile['profile_picture'])): ?><img src="<?= e($profile['profile_picture']) ?>?v=<?= @filemtime(__DIR__ . '/' . $profile['profile_picture']) ?: time() ?>" alt="Your profile picture"><?php else: ?><span><?= e(strtoupper(substr($profile['name'], 0, 1))) ?></span><?php endif; ?>
                                    </div>
                                    <div class="profile-picture-copy"><b>Profile picture</b><small>JPG, PNG or WEBP · Maximum 3 MB</small>
                                        <form method="post" enctype="multipart/form-data" class="picture-upload-form"><?= csrf_field() ?><input type="hidden" name="action" value="upload_profile_picture"><input type="file" name="profile_picture" accept="image/jpeg,image/png,image/webp" required><button class="btn secondary" type="submit">Upload picture</button></form>
                                    </div>
                                </div>
                                <form method="post" class="app-form"><?= csrf_field() ?><input type="hidden" name="action" value="update_profile">
                                    <div class="field"><label>Full name</label><input name="name" required minlength="2" maxlength="100" value="<?= e($profile['name']) ?>"></div>
                                    <div class="field"><label>Email address</label><input value="<?= e($profile['email']) ?>" disabled><small>Email editing is not enabled in this version.</small></div>
                                    <div class="field"><label>Display currency</label><input value="ETB — Ethiopian Birr" disabled></div><button class="btn primary">Save profile</button>
                                </form>
                                <div class="account-meta">Member since <?= e(date('d M Y', strtotime($profile['created_at']))) ?></div>
                            </section>
                            <section class="panel">
                                <div class="panel-head">
                                    <div>
                                        <h2>Change password</h2>
                                        <p>Use a strong, unique password.</p>
                                    </div>
                                </div>
                                <form method="post" class="app-form"><?= csrf_field() ?><input type="hidden" name="action" value="change_password">
                                    <div class="field"><label>Current password</label><input type="password" name="current_password" required autocomplete="current-password"></div>
                                    <div class="field"><label>New password</label><input type="password" name="new_password" minlength="10" required autocomplete="new-password"><small>At least 10 characters, including uppercase, lowercase and a number.</small></div>
                                    <div class="field"><label>Confirm new password</label><input type="password" name="confirm_password" required autocomplete="new-password"></div><button class="btn primary">Update password</button>
                                </form>
                                <div class="security-note">🔒 Your password is stored using PHP's secure password hashing.</div>
                            </section>
                        </div>
                    <?php
                    else:
                        http_response_code(404);
                        echo '<section class="panel empty-state"><h2>Page not found</h2><a href="index.php?page=dashboard">Return to dashboard</a></section>';
                    endif;
                    ?>
                </div>
                <footer class="app-footer">BirrWise · Personal finance, made clearer <span>All amounts in Ethiopian Birr (ETB)</span></footer>
            </main>
        </div>
    <?php else: ?>
        <div class="auth-wrap">
            <div class="auth-brand"><a class="brand" href="index.php"><span class="brand-mark">B</span><span>BirrWise<small>PERSONAL FINANCE</small></span></a></div>
            <div class="auth-card">
                <div class="auth-visual">
                    <div class="visual-orb"></div><span class="visual-label">A CLEARER VIEW OF YOUR MONEY</span>
                    <h2>Make every birr<br>count.</h2>
                    <p>A calmer, clearer way to understand your money, build healthy habits and stay in control.</p>
                    <div class="visual-bottom"><span>✦ Thoughtful money management</span><span>ETB · Ethiopia</span></div>
                </div>
                <div class="auth-form">
                    <div class="mobile-brand"><span class="brand-mark">B</span> BirrWise</div><?php if ($flash): ?><div class="alert <?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?><?php if ($errors): ?><div class="alert danger"><?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?></div><?php endif; ?>
                    <?php if ($page === 'register'): ?><span class="eyebrow">GET STARTED</span>
                        <h1>Create your account</h1>
                        <p class="auth-sub">Your personal finance space starts here.</p>
                        <form method="post" class="app-form" novalidate><?= csrf_field() ?><input type="hidden" name="action" value="register">
                            <div class="field"><label>Full name</label><input name="name" required minlength="2" maxlength="100" placeholder="Your name" value="<?= e($_POST['name'] ?? '') ?>"></div>
                            <div class="field"><label>Email address</label><input type="email" name="email" required autocomplete="email" placeholder="you@example.com" value="<?= e($_POST['email'] ?? '') ?>"></div>
                            <div class="field"><label>Password</label><input type="password" name="password" required minlength="10" autocomplete="new-password" placeholder="At least 10 characters"><small>Include uppercase, lowercase and a number.</small></div>
                            <div class="field"><label>Confirm password</label><input type="password" name="confirm_password" required autocomplete="new-password" placeholder="Repeat your password"></div><button class="btn primary full-btn">Create account →</button>
                        </form>
                        <p class="auth-switch">Already have an account? <a href="index.php?page=login">Sign in</a></p>
                    <?php else: ?><span class="eyebrow">WELCOME BACK</span>
                        <h1>Sign in to BirrWise</h1>
                        <p class="auth-sub">Pick up where you left off.</p>
                        <form method="post" class="app-form" novalidate><?= csrf_field() ?><input type="hidden" name="action" value="login">
                            <div class="field"><label>Email address</label><input type="email" name="email" required autocomplete="username" placeholder="you@example.com" value="<?= e($_POST['email'] ?? '') ?>"></div>
                            <div class="field"><label>Password</label><input type="password" name="password" required autocomplete="current-password" placeholder="Your password"></div><button class="btn primary full-btn">Sign in →</button>
                        </form>
                        <p class="auth-switch">New to BirrWise? <a href="index.php?page=register">Create an account</a></p><?php endif; ?><div class="auth-foot">Private by design · Your records belong to you</div>
                </div>
            </div>
        </div>
    <?php endif; ?>
    <script src="assets/js/app.js"></script>
</body>

</html>