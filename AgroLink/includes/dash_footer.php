<?php
// =====================================================
// Closes the dashboard layout opened by dash_header.php.
// A page may set $extra_scripts = ['path/to/file.js'] to load its own JavaScript.
// =====================================================
?>
        </div><!-- /.dash-inner -->
    </div><!-- /.dash-content -->
</div><!-- /.dash-wrap -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php foreach (($extra_scripts ?? []) as $script_src): ?>
    <script src="<?php echo htmlspecialchars($script_src); ?>"></script>
<?php endforeach; ?>
</body>
</html>