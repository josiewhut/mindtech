<?php
// Shared UI pieces. Usage: render_dashboard('Heading', 'Subtext', [[icon, title, text, urlOrReady], ...]);
// 4th element (optional): URL string to link the row, true to hide "Not yet available", or false/omitted.
function render_dashboard(string $heading, string $sub, array $rows, string $actionHtml = ''): void { ?>
  <header class="page-head">
    <h1><?= e($heading) ?></h1>
    <p><?= e($sub) ?></p>
    <?php if ($actionHtml !== ''): ?>
    <div class="dash-action"><?= $actionHtml ?></div>
    <?php endif; ?>
  </header>
  <section class="records" aria-label="Sections">
    <div class="records-title">Sections</div>
    <?php foreach ($rows as $r):
      $target = $r[3] ?? false;
      $isUrl  = is_string($target) && $target !== '';
    ?>
      <div class="record-row<?= $isUrl ? ' record-row-link' : '' ?>">
        <i class="bi <?= e($r[0]) ?> record-icon" aria-hidden="true"></i>
        <div class="record-text">
          <h2>
            <?php if ($isUrl): ?>
              <a class="text-reset text-decoration-none" href="<?= e($target) ?>"><?= e($r[1]) ?></a>
            <?php else: ?>
              <?= e($r[1]) ?>
            <?php endif; ?>
          </h2>
          <p><?= e($r[2]) ?></p>
        </div>
        <?php if ($isUrl): ?>
          <a class="btn btn-outline-primary btn-sm" href="<?= e($target) ?>">Open</a>
        <?php elseif (empty($target)): ?>
          <span class="status">Not yet available</span>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </section>
<?php }

function render_notification_dropdown(): void {
    if (!is_logged_in()) {
        return;
    }
    $userId = (int) $_SESSION['user_id'];
    // Fetch recent notifications first so any first-visit welcome seed is counted in unreadCount
    $recentNotifs = recent_notifications($userId, 6);
    $unreadCount  = unread_notification_count($userId);
    $currentUri   = $_SERVER['REQUEST_URI'] ?? '';
    ?>
    <div class="dropdown notif-dropdown">
      <button type="button" class="btn notif-btn position-relative" id="notifDropdown" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notifications" title="Notifications">
        <i class="bi bi-bell<?= $unreadCount > 0 ? '-fill text-primary' : '' ?> fs-5" aria-hidden="true"></i>
        <?php if ($unreadCount > 0): ?>
          <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger notif-badge">
            <?= $unreadCount > 99 ? '99+' : $unreadCount ?>
            <span class="visually-hidden">unread notifications</span>
          </span>
        <?php endif; ?>
      </button>
      <div class="dropdown-menu dropdown-menu-end notif-menu shadow p-0" aria-labelledby="notifDropdown">
        <div class="p-3 border-bottom d-flex justify-content-between align-items-center bg-light rounded-top">
          <span class="fw-bold mb-0">Notifications</span>
          <?php if ($unreadCount > 0): ?>
            <form method="post" action="<?= BASE_URL ?>/notifications.php" class="m-0">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="mark_all_read">
              <input type="hidden" name="return_url" value="<?= e($currentUri) ?>">
              <button type="submit" class="btn btn-link btn-sm p-0 text-decoration-none small text-primary fw-semibold">
                Mark all read
              </button>
            </form>
          <?php endif; ?>
        </div>
        <div class="notif-list" style="max-height: 360px; overflow-y: auto;">
          <?php if (empty($recentNotifs)): ?>
            <div class="p-4 text-center text-secondary small">
              <i class="bi bi-bell-slash d-block fs-3 mb-2 opacity-50" aria-hidden="true"></i>
              No notifications yet
            </div>
          <?php else: ?>
            <?php foreach ($recentNotifs as $n):
              $viewUrl = BASE_URL . '/notifications.php?view=' . (int) $n['id'];
              $isUnread = empty($n['is_read']);
            ?>
              <a class="dropdown-item notif-item py-2 px-3 <?= $isUnread ? 'notif-unread' : '' ?>" href="<?= e($viewUrl) ?>">
                <div class="d-flex align-items-start gap-2">
                  <span class="notif-icon mt-1 text-<?= notif_color($n['type']) ?>">
                    <i class="bi <?= notif_icon($n['type']) ?>" aria-hidden="true"></i>
                  </span>
                  <div class="flex-grow-1 min-w-0">
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                      <span class="fw-semibold text-truncate small text-dark"><?= e($n['title']) ?></span>
                      <span class="text-secondary smaller text-nowrap"><?= e(time_ago($n['created_at'])) ?></span>
                    </div>
                    <div class="small text-secondary text-truncate-2"><?= e($n['message']) ?></div>
                  </div>
                  <?php if ($isUnread): ?>
                    <span class="notif-dot bg-primary rounded-circle mt-2" title="Unread"></span>
                  <?php endif; ?>
                </div>
              </a>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
        <div class="p-2 border-top text-center bg-light rounded-bottom">
          <a class="btn btn-link btn-sm text-decoration-none small fw-semibold text-dark" href="<?= BASE_URL ?>/notifications.php">
            View all notifications <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i>
          </a>
        </div>
      </div>
    </div>
    <?php
}