<?php
declare(strict_types=1);
session_start();
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function h(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function go(string $query = ''): never {
    header('Location: index.php' . $query, true, 303);
    exit;
}
function flash(string $message, bool $error = false): void {
    $_SESSION['flash'] = [$message, $error];
}
function id(mixed $value): int {
    return is_scalar($value) ? max(0, (int)$value) : 0;
}
function field(string $key): string {
    return is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
}
function validText(string $value, int $max): bool {
    return preg_match('/\A.{1,' . $max . '}\z/us', $value) === 1;
}
function findArticle(PDO $db, int $id): array|false {
    $q = $db->prepare('SELECT * FROM articles WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch();
}
function csrf(): void {
    echo '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$configPath = dirname(__DIR__) . '/config.php';
$config = is_file($configPath) ? require $configPath : [];
try {
    $host = getenv('DB_HOST') ?: ($config['host'] ?? '127.0.0.1');
    $port = (int)(getenv('DB_PORT') ?: ($config['port'] ?? 3306));
    $name = getenv('DB_NAME') ?: ($config['database'] ?? 'mininote');
    $user = getenv('DB_USER') ?: ($config['user'] ?? 'mininote');
    $pass = getenv('DB_PASSWORD');
    $pass = $pass === false ? ($config['password'] ?? '') : $pass;
    $db = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(503);
    exit('データベースに接続できません。設定と起動状態を確認してください。');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        http_response_code(403);
        exit('不正なリクエストです。');
    }
    $action = field('action');
    $itemId = id($_POST['id'] ?? 0);
    $back = in_array($action, ['tag_save', 'tag_delete'], true) ? '?view=tags' : '';
    try {
        switch ($action) {
            case 'article_save':
                $title = field('title');
                $body = field('body');
                if (!validText($title, 200) || $body === '' || strlen($body) > 60000) {
                    throw new DomainException('タイトル（200文字以内）と本文（60KB以内）を入力してください。');
                }
                $rawTags = $_POST['tags'] ?? [];
                if (!is_array($rawTags)) {
                    throw new DomainException('タグの指定が不正です。');
                }
                $tagIds = array_values(array_unique(array_filter(array_map('id', $rawTags))));
                $db->beginTransaction();
                if ($itemId) {
                    $lock = $db->prepare('SELECT id FROM articles WHERE id = ? FOR UPDATE');
                    $lock->execute([$itemId]);
                    if (!$lock->fetch()) throw new DomainException('記事が見つかりません。');
                    $db->prepare('UPDATE articles SET title = ?, body = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([$title, $body, $itemId]);
                } else {
                    $db->prepare('INSERT INTO articles (title, body) VALUES (?, ?)')->execute([$title, $body]);
                    $itemId = (int)$db->lastInsertId();
                }
                // Replace the article's relationships atomically.
                $db->prepare('DELETE FROM article_tags WHERE article_id = ?')->execute([$itemId]);
                $insert = $db->prepare('INSERT INTO article_tags (article_id, tag_id) VALUES (?, ?)');
                foreach ($tagIds as $tagId) $insert->execute([$itemId, $tagId]);
                $db->commit();
                flash('記事を保存しました。');
                go('?view=article&id=' . $itemId);
            case 'article_delete':
                $db->prepare('DELETE FROM articles WHERE id = ?')->execute([$itemId]);
                flash('記事を削除しました。');
                go();
            case 'tag_save':
                $name = field('name');
                if (!validText($name, 80)) throw new DomainException('タグ名は1〜80文字で入力してください。');
                if ($itemId) {
                    $db->prepare('UPDATE tags SET name = ? WHERE id = ?')->execute([$name, $itemId]);
                } else {
                    $db->prepare('INSERT INTO tags (name) VALUES (?)')->execute([$name]);
                }
                flash('タグを保存しました。');
                go('?view=tags');
            case 'tag_delete':
                $db->prepare('DELETE FROM tags WHERE id = ?')->execute([$itemId]);
                flash('タグを削除しました。記事は残ります。');
                go('?view=tags');
            default:
                http_response_code(400);
                exit('不明な操作です。');
        }
    } catch (DomainException $e) {
        if ($db->inTransaction()) $db->rollBack();
        flash($e->getMessage(), true);
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log($e->getMessage());
        flash($e->getCode() === '23000' ? '同じタグ名が存在するか、指定されたタグが無効です。' : '保存に失敗しました。', true);
    }
    if ($action === 'article_save') $back = '?view=edit' . (id($_POST['id'] ?? 0) ? '&id=' . id($_POST['id']) : '');
    go($back);
}

$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : 'list';
$articleId = id($_GET['id'] ?? 0);
$filter = id($_GET['tag'] ?? 0);
$tags = $db->query('SELECT t.id, t.name, COUNT(at.article_id) AS article_count
    FROM tags t LEFT JOIN article_tags at ON at.tag_id = t.id GROUP BY t.id, t.name ORDER BY t.name')->fetchAll();
$tagMap = [];
foreach ($tags as $tag) $tagMap[(int)$tag['id']] = $tag;
$relations = [];
foreach ($db->query('SELECT article_id, tag_id FROM article_tags') as $link) {
    $relations[(int)$link['article_id']][] = (int)$link['tag_id'];
}
$article = null;
$articles = [];
if ($view === 'article' || ($view === 'edit' && $articleId)) {
    $article = findArticle($db, $articleId);
    if (!$article) { http_response_code(404); $view = 'missing'; }
} elseif ($view === 'list') {
    if ($filter && !isset($tagMap[$filter])) { http_response_code(404); $view = 'missing'; }
    else {
        $q = $db->prepare('SELECT a.* FROM articles a' .
            ($filter ? ' INNER JOIN article_tags at ON at.article_id = a.id WHERE at.tag_id = ?' : '') .
            ' ORDER BY a.updated_at DESC, a.id DESC');
        $q->execute($filter ? [$filter] : []);
        $articles = $q->fetchAll();
    }
} elseif (!in_array($view, ['edit', 'tags'], true)) {
    http_response_code(404);
    $view = 'missing';
}
$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function showTags(array $ids, array $tagMap): void {
    foreach ($ids as $tagId) {
        if (!isset($tagMap[$tagId])) continue;
        echo '<a class="chip" href="index.php?tag=' . $tagId . '">#' . h($tagMap[$tagId]['name']) . '</a>';
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MiniNote | 記事とタグ</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<header class="header"><div class="nav">
<a class="brand" href="index.php">Mini<span>Note</span></a>
<nav aria-label="メインメニュー">
<a href="index.php" <?= $view === 'list' ? 'aria-current="page"' : '' ?>>記事一覧</a>
<a href="index.php?view=tags" <?= $view === 'tags' ? 'aria-current="page"' : '' ?>>タグ管理</a>
<a class="button primary" href="index.php?view=edit">＋ 記事を書く</a>
</nav></div></header>
<main class="container">
<?php if ($notice): ?><p role="status" class="notice <?= $notice[1] ? 'error' : '' ?>"><?= h($notice[0]) ?></p><?php endif; ?>

<?php if ($view === 'list'): ?>
<section class="hero"><p class="eyebrow">YOUR KNOWLEDGE, ORGANIZED.</p>
<h1>知識を、書き残そう。</h1><p>記事を投稿し、タグで知識を整理する。</p></section>
<div class="section-head"><h2><?= $filter ? '#' . h($tagMap[$filter]['name']) : 'すべての記事' ?></h2><span class="muted"><?= count($articles) ?> 件</span></div>
<div class="chips"><a class="chip <?= !$filter ? 'active' : '' ?>" href="index.php">すべて</a>
<?php foreach ($tags as $tag): ?><a class="chip <?= $filter === (int)$tag['id'] ? 'active' : '' ?>" href="index.php?tag=<?= (int)$tag['id'] ?>">#<?= h($tag['name']) ?> <small><?= (int)$tag['article_count'] ?></small></a><?php endforeach; ?></div>
<?php if (!$articles): ?><div class="panel empty">記事がありません。<a href="index.php?view=edit">記事を書く</a></div><?php endif; ?>
<div class="article-list">
<?php foreach ($articles as $a): ?><article class="panel article-card">
<h3><a href="index.php?view=article&amp;id=<?= (int)$a['id'] ?>"><?= h($a['title']) ?></a></h3>
<p class="excerpt"><?= h($a['body']) ?></p>
<div class="card-bottom"><div class="chips"><?= showTags($relations[(int)$a['id']] ?? [], $tagMap) ?></div><time><?= h(substr($a['updated_at'], 0, 10)) ?></time></div>
</article><?php endforeach; ?></div>

<?php elseif ($view === 'article'): ?>
<a class="back" href="index.php">← 記事一覧</a>
<article class="panel detail"><div class="chips"><?= showTags($relations[$articleId] ?? [], $tagMap) ?></div>
<h1><?= h($article['title']) ?></h1><p class="muted">更新日：<?= h($article['updated_at']) ?></p>
<div class="article-body"><?= h($article['body']) ?></div>
<div class="actions"><a class="button" href="index.php?view=edit&amp;id=<?= $articleId ?>">編集</a>
<form method="post" onsubmit="return confirm('この記事を削除しますか？')"><?php csrf(); ?><input type="hidden" name="action" value="article_delete"><input type="hidden" name="id" value="<?= $articleId ?>"><button class="danger">削除</button></form></div></article>

<?php elseif ($view === 'edit'): ?>
<a class="back" href="index.php">← 記事一覧</a>
<h1><?= $articleId ? '記事を編集する' : '記事を書く' ?></h1>
<form class="panel editor" method="post"><?php csrf(); ?>
<input type="hidden" name="action" value="article_save"><input type="hidden" name="id" value="<?= $articleId ?>">
<label for="title">タイトル</label><input id="title" name="title" required maxlength="200" value="<?= h($article['title'] ?? '') ?>">
<label for="body">本文</label><textarea id="body" name="body" required rows="12"><?= h($article['body'] ?? '') ?></textarea>
<fieldset><legend>タグ（複数選択できます）</legend><div class="tag-options">
<?php foreach ($tags as $tag): ?><label class="tag-option"><input type="checkbox" name="tags[]" value="<?= (int)$tag['id'] ?>" <?= in_array((int)$tag['id'], $relations[$articleId] ?? [], true) ? 'checked' : '' ?>> #<?= h($tag['name']) ?></label><?php endforeach; ?>
<?php if (!$tags): ?><p class="muted">タグがまだありません。</p><?php endif; ?></div>
<a href="index.php?view=tags">タグを管理する</a></fieldset>
<div class="actions"><button class="primary">保存する</button><a class="button" href="index.php">キャンセル</a></div></form>

<?php elseif ($view === 'tags'): ?>
<h1>タグ管理</h1><p class="muted">1つのタグを複数の記事に付けることができます。</p>
<form class="panel tag-create" method="post"><?php csrf(); ?><input type="hidden" name="action" value="tag_save">
<label for="new-tag">新しいタグ</label><div class="actions"><input id="new-tag" name="name" required maxlength="80" placeholder="例：PHP"><button class="primary">追加</button></div></form>
<div class="panel tag-list">
<?php if (!$tags): ?><p class="muted">タグがありません。</p><?php endif; ?>
<?php foreach ($tags as $tag): ?><div class="tag-row">
<form class="tag-edit" method="post"><?php csrf(); ?><input type="hidden" name="action" value="tag_save"><input type="hidden" name="id" value="<?= (int)$tag['id'] ?>">
<input aria-label="<?= h($tag['name']) ?> の名前" name="name" required maxlength="80" value="<?= h($tag['name']) ?>"><button>更新</button></form>
<a class="count" href="index.php?tag=<?= (int)$tag['id'] ?>"><?= (int)$tag['article_count'] ?> 記事</a>
<form method="post" onsubmit="return confirm('タグと記事の関連を削除しますか？記事自体は残ります。')"><?php csrf(); ?><input type="hidden" name="action" value="tag_delete"><input type="hidden" name="id" value="<?= (int)$tag['id'] ?>"><button class="danger">削除</button></form>
</div><?php endforeach; ?></div>
<?php else: ?><h1>ページが見つかりません</h1><a href="index.php">記事一覧へ戻る</a><?php endif; ?>
</main><footer>MiniNote · 多対多リレーションシップの学習用アプリ</footer>
</body></html>
