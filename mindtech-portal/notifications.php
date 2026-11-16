<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';
require_login();

$userId = (int) $_SESSION['user_id'];
$error   = '';
$success = '';
$filter  = ($_GET['filter'] ?? ($_POST['filter'] ?? 'all')) === 'unread' ? 'unread' : 'all';
$selfUrl = BASE_URL . '/notifications.php' . ($filter === 'unread' ? '?filter=unread' : '');

$isSafeLocalUrl = static function (?string $url): bool {
    if ($url === null || $url === '') {
        return false;
    }
    $prefix = BASE_URL . '/';
    return str_starts_with($url, $prefix) && !str_starts_with($url, '//');
};

// Handle direct view via GET ?view=<id> (marks as read and redirects to destination if set)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['view'])) {
    $viewId = (int) $_GET['view'];
    $stmt = $pdo->prepare('SELECT id, link FROM notifications WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$viewId, $userId]);
    $targetNotif = $stmt->fetch();

    if ($targetNotif) {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')
            ->execute([$viewId, $userId]);

        if ($isSafeLocalUrl($targetNotif['link'] ?? null)) {
            header('Location: ' . $targetNotif['link']);
            exit;
        }
    }

    header('Location: ' . $selfUrl);
    exit;
}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $returnUrl = trim((string) ($_POST['return_url'] ?? ''));

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'mark_all_read') {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')
            ->execute([$userId]);
        $_SESSION['flash_success'] = 'All notifications marked as read.';

        if ($isSafeLocalUrl($returnUrl)) {
            header('Location: ' . $returnUrl);
            exit;
        }
        header('Location: ' . $selfUrl);
        exit;
    } elseif ($action === 'mark_read') {
        $notifId = (int) ($_POST['notification_id'] ?? 0);
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')
            ->execute([$notifId, $userId]);
        header('Location: ' . $selfUrl);
        exit;
    } elseif ($action === 'mark_unread') {
        $notifId = (int) ($_POST['notification_id'] ?? 0);
        $pdo->prepare('UPDATE notifications SET is_read = 0 WHERE id = ? AND user_id = ?')
            ->execute([$notifId, $userId]);
        header('Location: ' . $selfUrl);
        exit;
    } elseif ($action === 'delete') {
        $notifId = (int) ($_POST['notification_id'] ?? 0);
        $pdo->prepare('DELETE FROM notifications WHERE id = ? AND user_id = ?')
            ->execute([$notifId, $userId]);
        $_SESSION['flash_success'] = 'Notification removed.';
        header('Location: ' . $selfUrl);
        exit;
    } elseif ($action === 'clear_read') {
        $delStmt = $pdo->prepare('DELETE FROM notifications WHERE user_id = ? AND is_read = 1');
        $delStmt->execute([$userId]);
        $_SESSION['flash_success'] = 'Cleared ' . $delStmt->rowCount() . ' read notification(s).';
        header('Location: ' . $selfUrl);
        exit;
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

// Ensure the user has at least one seed notification if completely empty
recent_notifications($userId, 1);

// Total counts via prepared statement
$cntStmt = $pdo->prepare(
    'SELECT COUNT(*) AS total_cnt, COALESCE(SUM(is_read = 0), 0) AS unread_cnt
     FROM notifications WHERE user_id = ?'
);
$cntStmt->execute([$userId]);
$cntRow      = $cntStmt->fetch();
$totalCount  = (int) ($cntRow['total_cnt'] ?? 0);
$unreadCount = (int) ($cntRow['unread_cnt'] ?? 0);
$readCount   = $totalCount - $unreadCount;

// Fetch notifications based on filter
$sql = 'SELECT id, type, title, message, link, is_read, created_at FROM notifications WHERE user_id = ?';
if ($filter === 'unread') {
    $sql .= ' AND is_read = 0';
}
$sql .= ' ORDER BY id DESC LIMIT 100';

$stmt = $pdo->prepare($sql);
$stmt->execute([$userId]);
$notifications = $stmt->fetchAll();

$pageTitle = 'Notifications';
require __DIR__ . '/includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= e(role_home($_SESSION['role'])) ?>">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Notifications</h1>
      <p>Stay up to date with class updates, grades, attendance, and account notices.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <?php if ($unreadCount > 0): ?>
        <form method="post" class="d-inline m-0">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="mark_all_read">
          <button type="submit" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-check2-all me-1" aria-hidden="true"></i> Mark all read
          </button>
        </form>
      <?php endif; ?>
      <?php if ($readCount > 0): ?>
        <form method="post" class="d-inline m-0" onsubmit="return confirm('Clear all read notifications?');">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="clear_read">
          <button type="submit" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-trash3 me-1" aria-hidden="true"></i> Clear read
          </button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<div class="stat-strip" aria-label="Notification summary">
  <div class="stat-cell">
    <div class="stat-val"><?= number_format($totalCount) ?></div>
    <div class="stat-lbl">Total</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val text-primary"><?= number_format($unreadCount) ?></div>
    <div class="stat-lbl">Unread</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val text-secondary"><?= number_format($readCount) ?></div>
    <div class="stat-lbl">Read</div>
  </div>
</div>

<section class="records" aria-labelledby="notif-heading">
  <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span id="notif-heading">Activity feed</span>
    <ul class="nav nav-pills small mb-0">
      <li class="nav-item">
        <a class="nav-link py-1 px-3 <?= $filter === 'all' ? 'active' : '' ?>" href="<?= BASE_URL ?>/notifications.php?filter=all">
          All (<?= $totalCount ?>)
        </a>
      </li>
      <li class="nav-item">
        <a class="nav-link py-1 px-3 <?= $filter === 'unread' ? 'active' : '' ?>" href="<?= BASE_URL ?>/notifications.php?filter=unread">
          Unread (<?= $unreadCount ?>)
        </a>
      </li>
    </ul>
  </div>

  <?php if (empty($notifications)): ?>
    <div class="p-5 text-center text-secondary">
      <i class="bi bi-bell-slash fs-1 d-block mb-3 opacity-50" aria-hidden="true"></i>
      <div class="fw-semibold mb-1">
        <?= $filter === 'unread' ? 'No unread notifications' : 'No notifications yet' ?>
      </div>
      <p class="small text-secondary mb-0">
        <?= $filter === 'unread' ? 'You are all caught up! Switch to "All" to review past notifications.' : 'Notifications regarding classes, attendance, and scores will appear here.' ?>
      </p>
    </div>
  <?php else: ?>
    <div class="list-group list-group-flush">
      <?php foreach ($notifications as $n):
        $isUnread = empty($n['is_read']);
        $color = notif_color($n['type']);
        $icon  = notif_icon($n['type']);
      ?>
        <div class="list-group-item p-3 p-md-4 <?= $isUnread ? 'bg-light bg-opacity-75' : '' ?>">
          <div class="d-flex align-items-start gap-3">
            <span class="p-2 rounded bg-<?= e($color) ?> bg-opacity-10 text-<?= e($color) ?> fs-4 d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 44px; height: 44px;">
              <i class="bi <?= e($icon) ?>" aria-hidden="true"></i>
            </span>
            <div class="flex-grow-1 min-w-0">
              <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                <div class="d-flex align-items-center gap-2">
                  <h2 class="h6 mb-0 fw-bold"><?= e($n['title']) ?></h2>
                  <?php if ($isUnread): ?>
                    <span class="badge text-bg-primary">Unread</span>
                  <?php endif; ?>
                </div>
                <span class="text-secondary small text-nowrap" title="<?= e(date('F j, Y, g:i A', strtotime($n['created_at']))) ?>">
                  <?= e(time_ago($n['created_at'])) ?>
                </span>
              </div>
              <p class="text-secondary small mb-2"><?= e($n['message']) ?></p>
              <div class="d-flex flex-wrap align-items-center gap-3">
                <?php if (!empty($n['link'])): ?>
                  <a class="btn btn-primary btn-sm" href="<?= BASE_URL ?>/notifications.php?view=<?= (int) $n['id'] ?>">
                    View details <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i>
                  </a>
                <?php endif; ?>
                <form method="post" class="d-inline m-0">
                  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="filter" value="<?= e($filter) ?>">
                  <input type="hidden" name="notification_id" value="<?= (int) $n['id'] ?>">
                  <input type="hidden" name="action" value="<?= $isUnread ? 'mark_read' : 'mark_unread' ?>">
                  <button type="submit" class="btn btn-link btn-sm text-decoration-none p-0 text-secondary">
                    <i class="bi bi-<?= $isUnread ? 'check2' : 'arrow-counterclockwise' ?> me-1" aria-hidden="true"></i>
                    Mark as <?= $isUnread ? 'read' : 'unread' ?>
                  </button>
                </form>
                <form method="post" class="d-inline m-0">
                  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="filter" value="<?= e($filter) ?>">
                  <input type="hidden" name="notification_id" value="<?= (int) $n['id'] ?>">
                  <input type="hidden" name="action" value="delete">
                  <button type="submit" class="btn btn-link btn-sm text-decoration-none p-0 text-danger" title="Remove notification">
                    <i class="bi bi-trash3 me-1" aria-hidden="true"></i> Delete
                  </button>
                </form>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
