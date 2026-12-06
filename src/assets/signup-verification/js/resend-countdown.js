(function () {
    document.querySelectorAll('[data-resend-in]').forEach(function (button) {
        var left = parseInt(button.getAttribute('data-resend-in'), 10) || 0;
        var label = button.textContent.trim();
        if (left <= 0) {
            return;
        }
        // Rendered enabled so the page still works without JavaScript; the server refuses an early resend anyway.
        button.disabled = true;
        var tick = function () {
            if (left <= 0) {
                button.disabled = false;
                button.textContent = label;
                return;
            }
            button.textContent = label + ' (' + left + ')';
            left -= 1;
            setTimeout(tick, 1000);
        };
        tick();
    });
})();
