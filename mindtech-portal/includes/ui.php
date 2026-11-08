<?php
// Shared UI pieces. Usage: render_dashboard('Heading', 'Subtext', [[icon, title, text, urlOrReady], ...]);
// 4th element (optional): URL string to link the row, true to hide "Not yet available", or false/omitted.
function render_dashboard(string $heading, string $sub, array $rows): void { ?>
  <header class="page-head">
    <h1><?= e($heading) ?></h1>
    <p><?= e($sub) ?></p>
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
