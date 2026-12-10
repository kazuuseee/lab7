<?php
session_start();
date_default_timezone_set('Europe/Kyiv');

// Дані для входу адміністратора
define('ADMIN_LOGIN', 'admin');
define('ADMIN_PASSWORD', 'coffee2026');

$surveyDir = __DIR__ . '/survey';
$authError = '';
$statusMessage = '';
$errorMessage = '';

// Вихід із сесії
if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

// Обробка входу за логіном та паролем
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $loginInput = trim($_POST['login'] ?? '');
    $passwordInput = (string)($_POST['password'] ?? '');

    if ($loginInput === ADMIN_LOGIN && $passwordInput === ADMIN_PASSWORD) {
        session_regenerate_id(true);
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_user'] = $loginInput;
        $_SESSION['login_time'] = date('d.m.Y H:i:s');
        header('Location: admin.php');
        exit;
    } else {
        $authError = 'Невірний логін або пароль.';
    }
}

$isAuthenticated = !empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;

/**
 * Безпечно перевіряє ім'я файлу всередині папки survey
 */
function resolveSurveyFile(string $dir, string $filename): ?string
{
    $safeName = basename($filename);
    if ($safeName === '' || !preg_match('/^[\w\-.]+\.txt$/i', $safeName)) {
        return null;
    }
    $fullPath = $dir . DIRECTORY_SEPARATOR . $safeName;
    if (!is_file($fullPath)) {
        return null;
    }
    return $fullPath;
}

/**
 * Розбирає текстовий файл анкети на структуровані поля
 */
function parseSurveyFile(string $filePath): array
{
    $raw = (string)file_get_contents($filePath);
    $normalized = str_replace(["\r\n", "\r"], "\n", $raw);

    $data = [
        'file' => basename($filePath),
        'submitted_at' => '',
        'name' => '',
        'email' => '',
        'q1' => '',
        'q2' => '',
        'q3' => '',
        'comment' => '',
        'raw' => $normalized,
    ];

    if (preg_match('/^Дата та час заповнення:\s*(.+)$/m', $normalized, $m)) {
        $data['submitted_at'] = trim($m[1]);
    }
    if (preg_match("/^Ім'я респондента:\s*(.+)$/m", $normalized, $m)) {
        $data['name'] = trim($m[1]);
    }
    if (preg_match('/^Email респондента:\s*(.+)$/m', $normalized, $m)) {
        $data['email'] = trim($m[1]);
    }
    if (preg_match('/^1\.\s*Улюблений напій з меню:\s*(.+)$/m', $normalized, $m)) {
        $data['q1'] = trim($m[1]);
    }
    if (preg_match('/^2\.\s*Які десерти чи перекуси цікавлять:\s*(.+)$/m', $normalized, $m)) {
        $data['q2'] = trim($m[1]);
    }
    if (preg_match('/^3\.\s*Як часто плануєте відвідувати Coffee Time:\s*(.+)$/m', $normalized, $m)) {
        $data['q3'] = trim($m[1]);
    }
    if (preg_match("/^4\.\s*Побажання та відгуки:\n([\s\S]*?)\n={10,}/m", $normalized, $m)) {
        $data['comment'] = trim($m[1]);
    }

    return $data;
}

/**
 * Оновлює або видаляє текст коментаря (пункт 4) у файлі анкети
 */
function updateSurveyComment(string $filePath, string $newComment): bool
{
    $raw = (string)file_get_contents($filePath);
    $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
    $cleanComment = str_replace(["\r\n", "\r"], "\n", trim($newComment));

    if ($cleanComment === '') {
        $cleanComment = '[Коментар видалено адміністратором]';
    }

    $pattern = "/(^4\.\s*Побажання та відгуки:\n)([\s\S]*?)(\n={10,})/m";
    if (!preg_match($pattern, $normalized)) {
        return false;
    }

    $updated = preg_replace($pattern, '$1' . $cleanComment . '$3', $normalized, 1);
    if ($updated === null) {
        return false;
    }

    return file_put_contents($filePath, $updated) !== false;
}

/**
 * Збирає масив усіх розібраних анкет із папки survey
 */
function loadAllSurveys(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $files = glob($dir . DIRECTORY_SEPARATOR . '*.txt');
    if ($files === false) {
        return [];
    }
    rsort($files);

    $items = [];
    foreach ($files as $file) {
        $items[] = parseSurveyFile($file);
    }
    return $items;
}

// Дії авторизованого адміністратора
if ($isAuthenticated) {
    // Експорт коментарів у .txt
    if (isset($_GET['export']) && $_GET['export'] === 'comments_txt') {
        $surveys = loadAllSurveys($surveyDir);
        $exportText = "ЕКСПОРТ КОМЕНТАРІВ ГОСТЕЙ COFFEE TIME\n";
        $exportText .= "Сформовано: " . date('d.m.Y H:i:s') . "\n";
        $exportText .= "==============================================\n\n";

        foreach ($surveys as $item) {
            $exportText .= "Файл: {$item['file']}\n";
            $exportText .= "Дата: {$item['submitted_at']}\n";
            $exportText .= "Респондент: {$item['name']} ({$item['email']})\n";
            $exportText .= "Коментар:\n{$item['comment']}\n";
            $exportText .= "----------------------------------------------\n\n";
        }

        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="coffee_time_comments_' . date('Y-m-d_H-i-s') . '.txt"');
        echo $exportText;
        exit;
    }

    // Експорт усіх відповідей у .csv
    if (isset($_GET['export']) && $_GET['export'] === 'csv') {
        $surveys = loadAllSurveys($surveyDir);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="coffee_time_surveys_' . date('Y-m-d_H-i-s') . '.csv"');
        echo "\xEF\xBB\xBF"; // UTF-8 BOM для коректного відкриття в Excel

        $out = fopen('php://output', 'w');
        fputcsv($out, ['Файл', 'Дата та час', "Ім'я", 'Email', 'Питання 1 (Напій)', 'Питання 2 (Десерти/перекуси)', 'Питання 3 (Частота)', 'Коментар'], ';');

        foreach ($surveys as $item) {
            fputcsv($out, [
                $item['file'],
                $item['submitted_at'],
                $item['name'],
                $item['email'],
                $item['q1'],
                $item['q2'],
                $item['q3'],
                $item['comment'],
            ], ';');
        }
        fclose($out);
        exit;
    }

    // Обробка POST-дій адміністратора
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_action'])) {
        $action = $_POST['admin_action'];

        if ($action === 'delete_comment') {
            $targetFile = resolveSurveyFile($surveyDir, (string)($_POST['file'] ?? ''));
            if ($targetFile !== null && updateSurveyComment($targetFile, '')) {
                $statusMessage = 'Коментар у файлі ' . htmlspecialchars(basename($targetFile)) . ' видалено.';
            } else {
                $errorMessage = 'Не вдалося видалити коментар.';
            }
        } elseif ($action === 'delete_all_comments') {
            $surveys = loadAllSurveys($surveyDir);
            $count = 0;
            foreach ($surveys as $item) {
                $fullPath = $surveyDir . DIRECTORY_SEPARATOR . $item['file'];
                if (updateSurveyComment($fullPath, '')) {
                    $count++;
                }
            }
            $statusMessage = "Оброблено анкет та очищено коментарів: {$count}.";
        } elseif ($action === 'delete_response') {
            $targetFile = resolveSurveyFile($surveyDir, (string)($_POST['file'] ?? ''));
            if ($targetFile !== null && unlink($targetFile)) {
                $statusMessage = 'Відповідь (' . htmlspecialchars(basename($targetFile)) . ') видалено.';
            } else {
                $errorMessage = 'Не вдалося видалити файл відповіді.';
            }
        }
    }
}

$surveysList = $isAuthenticated ? loadAllSurveys($surveyDir) : [];
?>
<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="UTF-8">
    <title>Coffee Time — Панель адміністратора</title>
    <link rel="stylesheet" href="styles.css">
    <style>
        .admin-toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            justify-content: space-between;
            background-color: #f9f7f3;
            border: 1px solid #e2ddd9;
            border-radius: 6px;
            padding: 14px 18px;
            margin-bottom: 24px;
        }

        .toolbar-group {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
        }

        .btn {
            display: inline-block;
            background-color: #4a3b32;
            color: #fff;
            border: none;
            padding: 9px 16px;
            border-radius: 6px;
            font-size: 0.95rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: background-color 0.2s ease, transform 0.1s ease;
        }

        .btn:hover {
            background-color: #2c231d;
            color: #fff;
            text-decoration: none;
        }

        .btn-secondary {
            background-color: #f1ede9;
            color: #4a3b32;
            border: 1px solid #d8c9bd;
        }

        .btn-secondary:hover {
            background-color: #e2ddd9;
            color: #2c231d;
        }

        .btn-danger {
            background-color: #991b1b;
            color: #fff;
        }

        .btn-danger:hover {
            background-color: #7f1d1d;
            color: #fff;
        }

        .btn-sm {
            padding: 6px 12px;
            font-size: 0.85rem;
        }

        .login-form .form-group {
            margin-bottom: 18px;
        }

        .login-form label {
            display: block;
            font-weight: 600;
            color: #4a3b32;
            margin-bottom: 6px;
        }

        .login-form input[type="text"],
        .login-form input[type="password"] {
            width: 100%;
            box-sizing: border-box;
            padding: 10px 14px;
            border: 1px solid #e2ddd9;
            border-radius: 6px;
            background-color: #f9f7f3;
            color: #333;
            font-family: inherit;
            font-size: 1rem;
        }

        .response-card {
            border: 1px solid #e2ddd9;
            border-left: 4px solid #4a3b32;
            border-radius: 6px;
            padding: 18px 20px;
            margin-bottom: 20px;
            background-color: #fcfbfa;
        }

        .response-header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 8px;
            border-bottom: 1px solid #f1ede9;
            padding-bottom: 10px;
            margin-bottom: 12px;
        }

        .response-meta {
            color: #666;
            font-size: 0.9rem;
        }

        .comment-box {
            background-color: #f1ede9;
            padding: 12px 14px;
            border-radius: 6px;
            margin: 12px 0;
            white-space: pre-line;
        }

        .card-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 12px;
        }

        .notice-ok {
            background-color: #f1ede9;
            border-left: 4px solid #4a3b32;
            padding: 14px 18px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .notice-err {
            background-color: #fdf2f2;
            border-left: 4px solid #b91c1c;
            color: #991b1b;
            padding: 14px 18px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .inline-form {
            display: inline;
        }
    </style>
</head>
<body>

    <header class="header">
        <h1 class="site-title">☕ Coffee Time</h1>
        <p class="site-desc">Адміністрування відповідей опитування</p>
    </header>

    <nav class="top-nav">
        <ul class="nav-menu">
            <li><a href="index.html" class="nav-link">Головна</a></li>
            <li><a href="about.html" class="nav-link">Про нас</a></li>
            <li><a href="menu.html" class="nav-link">Меню</a></li>
            <li><a href="contacts.html" class="nav-link">Контакти</a></li>
            <li><a href="survey.php" class="nav-link">Опитування</a></li>
            <li><a href="admin.php" class="nav-link">Адмін-панель</a></li>
        </ul>
    </nav>

    <div class="layout-main">

        <main class="content">
            <?php if (!$isAuthenticated): ?>
                <h2 class="section-title">Вхід для адміністратора</h2>
                <p>Для перегляду відповідей користувачів, експорту та видалення коментарів увійдіть у систему.</p>

                <?php if ($authError !== ''): ?>
                    <div class="notice-err"><?= htmlspecialchars($authError) ?></div>
                <?php endif; ?>

                <form action="admin.php" method="POST" class="login-form">
                    <input type="hidden" name="action" value="login">
                    <div class="form-group">
                        <label for="login">Логін</label>
                        <input type="text" id="login" name="login" required autocomplete="username">
                    </div>
                    <div class="form-group">
                        <label for="password">Пароль</label>
                        <input type="password" id="password" name="password" required autocomplete="current-password">
                    </div>
                    <button type="submit" class="btn">Увійти</button>
                </form>
            <?php else: ?>
                <div class="response-header">
                    <div>
                        <h2 class="section-title" style="margin-bottom: 4px;">Усі відповіді на анкету (<?= count($surveysList) ?>)</h2>
                        <div class="response-meta">
                            Сесія: <strong><?= htmlspecialchars((string)($_SESSION['admin_user'] ?? 'admin')) ?></strong>
                            · Вхід виконано: <?= htmlspecialchars((string)($_SESSION['login_time'] ?? '')) ?>
                        </div>
                    </div>
                    <div>
                        <a href="admin.php?logout=1" class="btn btn-secondary btn-sm">Вийти</a>
                    </div>
                </div>

                <?php if ($statusMessage !== ''): ?>
                    <div class="notice-ok"><?= $statusMessage ?></div>
                <?php endif; ?>

                <?php if ($errorMessage !== ''): ?>
                    <div class="notice-err"><?= htmlspecialchars($errorMessage) ?></div>
                <?php endif; ?>

                <div class="admin-toolbar">
                    <div class="toolbar-group">
                        <a href="admin.php?export=comments_txt" class="btn btn-sm">Експорт коментарів (.txt)</a>
                        <a href="admin.php?export=csv" class="btn btn-secondary btn-sm">Експорт усіх відповідей (.csv)</a>
                    </div>
                    <div class="toolbar-group">
                        <?php if (!empty($surveysList)): ?>
                            <form action="admin.php" method="POST" class="inline-form" onsubmit="return confirm('Видалити всі коментарі у всіх анкетах?');">
                                <input type="hidden" name="admin_action" value="delete_all_comments">
                                <button type="submit" class="btn btn-danger btn-sm">Очистити всі коментарі</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (empty($surveysList)): ?>
                    <p>У папці <code>survey/</code> поки що немає збережених відповідей.</p>
                <?php else: ?>
                    <?php foreach ($surveysList as $item): ?>
                        <article class="response-card">
                            <div class="response-header">
                                <div>
                                    <strong><?= htmlspecialchars($item['name']) ?></strong>
                                    (<span><?= htmlspecialchars($item['email']) ?></span>)
                                </div>
                                <div class="response-meta">
                                    <?= htmlspecialchars($item['submitted_at']) ?> · <code><?= htmlspecialchars($item['file']) ?></code>
                                </div>
                            </div>

                            <p><strong>1. Улюблений напій:</strong> <?= htmlspecialchars($item['q1']) ?></p>
                            <p><strong>2. Десерти та перекуси:</strong> <?= htmlspecialchars($item['q2']) ?></p>
                            <p><strong>3. Частота відвідувань:</strong> <?= htmlspecialchars($item['q3']) ?></p>

                            <div class="comment-box">
                                <strong>4. Коментар / побажання:</strong><br>
                                <?= htmlspecialchars($item['comment']) ?>
                            </div>

                            <div class="card-actions">
                                <form action="admin.php" method="POST" class="inline-form" onsubmit="return confirm('Видалити коментар у цій анкеті?');">
                                    <input type="hidden" name="admin_action" value="delete_comment">
                                    <input type="hidden" name="file" value="<?= htmlspecialchars($item['file']) ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">Видалити коментар</button>
                                </form>

                                <form action="admin.php" method="POST" class="inline-form" onsubmit="return confirm('Повністю видалити файл цієї анкети?');">
                                    <input type="hidden" name="admin_action" value="delete_response">
                                    <input type="hidden" name="file" value="<?= htmlspecialchars($item['file']) ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Видалити анкету</button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>
        </main>

    </div>

    <footer class="footer">
        <p>© 2026 Coffee Time</p>
        <p>Панель керування опитуванням</p>
    </footer>

</body>
</html>