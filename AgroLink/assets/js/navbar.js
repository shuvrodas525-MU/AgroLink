// =====================================================
// Navbar effect (public layout)
// Adds the class "is-scrolled" to the navbar as soon as the page
// is scrolled. style.css (Step 45) then shows the glass effect,
// the shadow and the thin lime line.
// =====================================================
(function () {
    var nav = document.getElementById('siteNav');
    if (!nav) {
        return;
    }

    function update() {
        nav.classList.toggle('is-scrolled', window.scrollY > 8);
    }

    update();
    window.addEventListener('scroll', update, { passive: true });
})();
