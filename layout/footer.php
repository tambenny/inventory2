<?php
// inventory/layout/footer.php
?>
<footer class="border-t border-slate-200 mt-8">
  <div class="max-w-7xl mx-auto px-4 md:px-6 py-8 text-sm text-slate-500">
    © <?= date('Y') ?> Lafayette Sweets
  </div>
</footer>
</div> <!-- end .min-h-screen flex flex-col -->

<script>
  window.addEventListener('load', () => {
    if (window.lucide) {
      lucide.createIcons();
    }
    const btn = document.getElementById('menuToggle');
    const drawer = document.getElementById('mobileDrawer');
    if (btn && drawer) {
      btn.addEventListener('click', () => {
        drawer.classList.toggle('hidden');
      });
    }
  });
</script>

</body>
</html>
