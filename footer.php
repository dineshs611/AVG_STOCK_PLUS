</main>
<?php if (!empty($_SESSION['uid'])): ?>
<footer class="app-footer"><span>© <?=date('Y')?> AVG STOCK PLUS</span><span>Branch Billing &amp; Collection System</span><span>Version 1.0</span><span class="footer-motto">People&nbsp; | &nbsp;Growth&nbsp; | &nbsp;Trust</span></footer>
</div></div></div>
<?php else: ?><footer>AVG STOCK PLUS · Branch Billing &amp; Collection</footer><?php endif; ?>

<script>
/* Global table swipe support. Presentation-only; all table data/actions remain unchanged. */
(function () {
  function makeTablesSwipeable() {
    var main = document.querySelector('.app-main main');
    if (!main) return;
    var tables = main.querySelectorAll('table');
    tables.forEach(function (table) {
      if (table.closest('.avg-table-scroll')) return;
      var existing = table.closest('.scroll, .table-responsive, .table-wrap, .table-container, .table-scroll, .overflow-x-auto');
      var wrapper = existing;
      if (!wrapper) {
        wrapper = document.createElement('div');
        wrapper.className = 'avg-table-scroll';
        table.parentNode.insertBefore(wrapper, table);
        wrapper.appendChild(table);
      } else {
        wrapper.classList.add('avg-table-scroll');
      }
      var header = table.querySelector('thead tr') || table.querySelector('tr');
      var columnCount = header ? header.children.length : 0;
      if (columnCount >= 9) wrapper.classList.add('avg-table-extra-wide');
      else if (columnCount >= 5) wrapper.classList.add('avg-table-wide');
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', makeTablesSwipeable, { once: true });
  } else {
    makeTablesSwipeable();
  }
})();
</script>

</body></html>
