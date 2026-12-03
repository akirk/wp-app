(() => {
    function initialize() {
        document.querySelectorAll('[data-reporting-profile]').forEach(root => {
            const enabled = root.querySelector('[data-profile-enabled]');
            const fields = root.querySelector('[data-profile-fields]');
            const link = root.querySelector('[data-profile-link-choice]');
            function update() {
                fields.disabled = !enabled.checked;
                const linked = enabled.checked && link.checked;
                root.querySelector('[data-profile-name]').hidden = linked;
                root.querySelector('[data-profile-link]').hidden = !linked;
                root.querySelector('[data-profile-site]').hidden = !linked;
                root.querySelector('[data-profile-no-site]').hidden = linked;
            }
            enabled.addEventListener('change', update);
            link.addEventListener('change', update);
            update();
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize);
    else initialize();
})();
