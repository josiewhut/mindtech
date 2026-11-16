</main>
  </div>
</div>

<?php if (is_logged_in()): ?>
  <!-- Log out confirmation modal -->
  <div class="modal fade" id="logoutModal" tabindex="-1" aria-labelledby="logoutModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title fs-5" id="logoutModalLabel">
            <i class="bi bi-box-arrow-left me-2 text-danger" aria-hidden="true"></i>Confirm log out
          </h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <p class="mb-1">Are you sure you want to log out of your account, <strong><?= e($_SESSION['name'] ?? 'User') ?></strong>?</p>
          <p class="text-secondary small mb-0">You will need to sign in again to access the portal.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <form method="post" action="<?= BASE_URL ?>/logout.php" class="d-inline m-0">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <button type="submit" class="btn btn-danger">
              <i class="bi bi-box-arrow-left me-1" aria-hidden="true"></i> Log out
            </button>
          </form>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>

<script src="<?= BOOTSTRAP_JS ?>" integrity="<?= BOOTSTRAP_JS_SRI ?>" crossorigin="anonymous"></script>
</body>
</html>