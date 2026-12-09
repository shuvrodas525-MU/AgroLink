<?php
// =====================================================
// Shared footer for all pages.
// It closes the <main> tag that header.php opened.
// =====================================================
?>
</main>

<footer class="site-footer">
    <div class="container d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3">
        <div>
            <div class="footer-brand">AgroLink</div>
            <p class="footer-tagline">From Farm to Market, Directly.</p>
        </div>
        <p class="footer-copy">&copy; <?php echo date('Y'); ?> AgroLink &bull; Web Programming Project</p>
    </div>
</footer>

<!-- Bootstrap JS (needed for the mobile menu and dropdowns) -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>