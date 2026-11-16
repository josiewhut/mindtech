<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

if (!is_logged_in()) {
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}

// Process confirmed logout (POST from modal/page or GET with ?confirm=1)
if ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['confirm'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_check($_POST['csrf'] ?? null)) {
        header('Location: ' . BASE_URL . '/logout.php');
        exit;
    }
    audit_log('auth.logout', 'Signed out.');
    logout_user();
    header('Location: ' . BASE_URL . '/login.php?loggedout=1');
    exit;
}

// If accessed directly via GET without confirmation, display a confirmation screen
$pageTitle = 'Confirm log out';
require __DIR__ . '/includes/header.php';
?>

<div class="row justify-content-center py-4">
  <div class="col-md-6 col-lg-5">
    <section class="records p-4 p-md-5 text-center" aria-labelledby="logout-heading">
      <div class="mb-3 text-danger fs-1">
        <i class="bi bi-box-arrow-left" aria-hidden="true"></i>
      </div>
      <h1 class="h4 mb-2" id="logout-heading">Confirm log out</h1>
      <p class="text-secondary mb-4">
        Are you sure you want to log out of your account, <strong><?= e($_SESSION['name'] ?? 'User') ?></strong>?
        You will need to sign in again to access the portal.
      </p>
      <div class="d-flex justify-content-center gap-2">
        <a class="btn btn-outline-secondary" href="<?= e(role_home($_SESSION['role'])) ?>">
          Cancel
        </a>
        <form method="post" action="<?= BASE_URL ?>/logout.php" class="d-inline m-0">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <button type="submit" class="btn btn-danger">
            <i class="bi bi-box-arrow-left me-1" aria-hidden="true"></i> Log out
          </button>
        </form>
      </div>
    </section>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
