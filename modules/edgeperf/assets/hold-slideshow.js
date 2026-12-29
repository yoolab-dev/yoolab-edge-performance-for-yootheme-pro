/* Edge Performance slideshow hold (MIT). Until a held slideshow's first image has loaded: autoplay does not
 * advance, and the images of the other slides stay native-lazy (loading="LAZY", see HoldSlideshow.php). Ends
 * early on a failed image, a visitor's click, key or drag, and after 15 s. */
(function () {
    /** @param {Element} root */
    function hold(root) {
        var list = /** @type {Element} */ (root.querySelector('.uk-slideshow-items'));
        var img = /** @type {HTMLImageElement} */ (list && list.querySelector('img'));
        if (!img) return;
        var held = true;

        /** @param {boolean} byVisitor */
        function release(byVisitor) {
            if (!held) return;
            held = false;
            var slides = list.children;
            var box = root.getBoundingClientRect();
            var inView = box.width > 0 && box.bottom > 0 && box.top < window.innerHeight;
            for (var i = 0; i < slides.length; i++) {
                // Out of view, UIkit has not asked for the neighbours yet: it finds them again by loading="lazy".
                var next = inView && (i === 1 || i === slides.length - 1);
                slides[i].querySelectorAll('[loading="LAZY"]').forEach(function (/** @type {Element} */ el) {
                    if (next) el.removeAttribute('loading'); else el.setAttribute('loading', 'lazy');
                });
            }
            // A full interval for the first slide, counted from the moment its image is there.
            var kit = /** @type {any} */ (window).UIkit;
            var show = !byVisitor && kit && kit.getComponent && kit.getComponent(root, 'slideshow');
            if (show && show.autoplay && show.startAutoplay && !document.hidden) show.startAutoplay();
        }
        function done() { release(false); }
        // A lazy-load plugin may show a placeholder first, inline or a file; the real URL waits in data-src or alike.
        function loaded() {
            // The placeholder's event can arrive after the swap (Firefox): the real image is still on its way.
            if (!img.complete) return;
            var src = img.getAttribute('src'), shown = img.currentSrc || img.src, data = img.dataset;
            var waiting = /^data:/.test(shown)
                ? Object.keys(data).some(function (k) { return /src/i.test(k); })
                : shown === img.src && [data.src, data.lazySrc].some(function (url) { return url && url !== src; });
            if (!waiting) done();
        }
        function visitor() { release(true); }

        // UIkit asks before it leaves a slide; a drag does not wait for the answer.
        root.addEventListener('beforeitemhide', function (/** @type {any} */ e) {
            if (!held || e.target.parentNode !== list) return;
            if (e.detail && e.detail[0] && e.detail[0].dragging) visitor(); else e.preventDefault();
        });
        document.addEventListener('click', visitor, true);
        root.addEventListener('keydown', visitor, true);
        img.addEventListener('load', loaded);
        img.addEventListener('error', done);
        setTimeout(done, 15000);
        if (img.complete) loaded();
    }
    document.querySelectorAll('[data-edgeperf-hold]').forEach(hold);
})();
