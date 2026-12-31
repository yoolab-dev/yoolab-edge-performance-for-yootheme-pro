/* Edge Performance theme labels (MIT). YOOtheme's theme.js gives UIkit the theme's labels (the aria-label of a slideshow's
 * arrows, of the menu button and so on) when UIkit starts, which is one frame after UIkit's own script ran. Deferred,
 * theme.js can run later than that, and UIkit then keeps its own English labels. This listener is there before any
 * deferred script and hands UIkit the same labels: window.yootheme.theme.i18n, component name → labels (YOOtheme Pro
 * 5.0, an internal). Twice does no harm. Without that data or without UIkit it does nothing. */
document.addEventListener('uikit:init', function () {
    try {
        var page = /** @type {any} */ (window), labels = page.yootheme.theme.i18n;
        for (var name in labels) page.UIkit.mixin({ i18n: labels[name] }, name);
    } catch (e) {}
});
