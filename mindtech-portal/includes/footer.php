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
<script>
document.addEventListener('DOMContentLoaded', function () {
  // --- Universal Table Search ---
  document.querySelectorAll('.table-search-input').forEach(function (input) {
    var targetSelector = input.dataset.table || input.dataset.target;
    var container = targetSelector ? document.querySelector(targetSelector) : (input.closest('.records, .modal-body, .card') || document);
    var table = (container && container.tagName === 'TABLE') ? container : (container ? container.querySelector('table') : null);
    if (!table) return;

    var tbody = table.querySelector('tbody');
    if (!tbody) return;

    var countBadge = input.closest('.panel-toolbar, .table-search-toolbar, .records')?.querySelector('.table-search-count');

    function getRows() {
      return Array.from(tbody.querySelectorAll('tr')).filter(function (r) {
        return !r.classList.contains('no-search-results');
      });
    }

    function updateCount(visibleCount, query) {
      if (!countBadge) return;
      var totalCount = getRows().length;
      var label = countBadge.dataset.label || 'students';
      if (!query) {
        countBadge.textContent = 'Showing ' + totalCount + ' ' + (totalCount === 1 ? label.replace(/s$/, '') : label);
      } else if (visibleCount === 0) {
        countBadge.textContent = 'No matching ' + label;
      } else {
        countBadge.textContent = 'Showing ' + visibleCount + ' of ' + totalCount + ' ' + label;
      }
    }

    updateCount(getRows().length, '');

    input.addEventListener('input', function () {
      var query = this.value.trim().toLowerCase();
      var visible = 0;
      var rows = getRows();

      rows.forEach(function (row) {
        var text = (row.dataset.search || row.textContent).toLowerCase();
        var match = (query === '' || text.indexOf(query) !== -1);
        row.style.display = match ? '' : 'none';
        if (match) visible++;
      });

      var noResultRow = tbody.querySelector('.no-search-results');
      if (visible === 0 && query !== '') {
        if (!noResultRow) {
          noResultRow = document.createElement('tr');
          noResultRow.className = 'no-search-results';
          var thCount = table.querySelectorAll('thead th').length || 4;
          var td = document.createElement('td');
          td.colSpan = thCount;
          td.className = 'py-4 text-secondary text-center';
          noResultRow.appendChild(td);
          tbody.appendChild(noResultRow);
        }
        noResultRow.style.display = '';
        noResultRow.querySelector('td').innerHTML = '<i class="bi bi-search me-1" aria-hidden="true"></i> No results matching "<strong>' +
          query.replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</strong>"';
      } else if (noResultRow) {
        noResultRow.style.display = 'none';
      }

      updateCount(visible, query);
    });
  });

  // --- Universal Table Sort ---
  var statusWeights = { 'present': 1, 'late': 2, 'excused': 3, 'absent': 4, 'unmarked': 5, '': 6 };

  document.querySelectorAll('.table-sort-select').forEach(function (select) {
    var targetSelector = select.dataset.table || select.dataset.target;
    var container = targetSelector ? document.querySelector(targetSelector) : (select.closest('.records, .modal-body, .card') || document);
    var table = (container && container.tagName === 'TABLE') ? container : (container ? container.querySelector('table') : null);
    if (!table) return;

    var tbody = table.querySelector('tbody');
    if (!tbody) return;

    select.addEventListener('change', function () {
      var val = this.value;
      var parts = val.split('-');
      var field = parts[0];
      var dir = parts[1] || 'asc';

      var rows = Array.from(tbody.querySelectorAll('tr')).filter(function (r) {
        return !r.classList.contains('no-search-results');
      });

      // Synchronize live input values if score or status has changed on page
      if (field === 'score') {
        rows.forEach(function (r) {
          var inp = r.querySelector('input[type="number"]');
          if (inp) {
            var num = parseFloat(inp.value);
            r.dataset.score = isNaN(num) ? -1 : num;
            r.dataset.status = isNaN(num) ? 0 : 1;
          }
        });
      } else if (field === 'status' && rows.some(function (r) { return r.querySelector('.att-radio'); })) {
        rows.forEach(function (r) {
          var chk = r.querySelector('.att-radio:checked');
          var sVal = chk ? chk.value : (r.dataset.status || '');
          r.dataset.statusWeight = statusWeights[sVal.toLowerCase()] ?? 99;
        });
      }

      rows.sort(function (a, b) {
        var aVal, bVal;
        if (field === 'status' && a.dataset.statusWeight !== undefined) {
          aVal = parseFloat(a.dataset.statusWeight);
          bVal = parseFloat(b.dataset.statusWeight);
        } else {
          aVal = a.dataset[field];
          bVal = b.dataset[field];
        }

        var isNumeric = (field === 'grade' || field === 'att' || field === 'score' || field === 'size' || field === 'date' || field === 'time' || field === 'status');

        var cmp = 0;
        if (isNumeric) {
          var aNum = parseFloat(aVal);
          var bNum = parseFloat(bVal);
          if (isNaN(aNum)) aNum = -1;
          if (isNaN(bNum)) bNum = -1;
          cmp = aNum - bNum;
        } else {
          if (aVal === undefined) aVal = a.textContent.trim();
          if (bVal === undefined) bVal = b.textContent.trim();
          cmp = String(aVal).localeCompare(String(bVal), undefined, { numeric: true, sensitivity: 'base' });
        }

        return dir === 'desc' ? -cmp : cmp;
      });

      // Re-append sorted rows in new order
      rows.forEach(function (row) {
        tbody.appendChild(row);
      });

      // Ensure no-result placeholder stays at the bottom if present
      var noResultRow = tbody.querySelector('.no-search-results');
      if (noResultRow) {
        tbody.appendChild(noResultRow);
      }
    });
  });
});
</script>
</body>
</html>