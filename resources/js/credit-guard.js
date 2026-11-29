const creditUrl = 'https://snada.id/';

export function initCreditGuard() {
    if (!document.body.hasAttribute('data-public-site')) return;

    let queued = false;
    let redirected = false;

    const check = () => {
        queued = false;
        if (redirected) return;

        const credit = document.querySelector('footer #site-credit');
        const link = credit?.querySelector('a');
        let valid = credit?.textContent.replace(/\s+/g, ' ').trim() === 'Website oleh snada.id'
            && link?.textContent.trim() === 'snada.id'
            && link?.href === creditUrl;

        for (let node = credit; valid && node; node = node.parentElement) {
            const style = getComputedStyle(node);
            valid = !node.hidden && style.display !== 'none'
                && style.visibility !== 'hidden' && Number(style.opacity) > 0;
        }

        if (!valid) {
            redirected = true;
            window.location.replace(creditUrl);
        }
    };

    // Gabungkan mutasi dari Alpine dan animasi agar pemeriksaan tidak berulang
    // untuk setiap perubahan kecil pada halaman.
    const scheduleCheck = () => {
        if (queued || redirected) return;
        queued = true;
        requestAnimationFrame(check);
    };

    new MutationObserver(scheduleCheck).observe(document.documentElement, {
        subtree: true,
        childList: true,
        characterData: true,
        attributes: true,
        attributeFilter: ['href', 'id', 'class', 'style', 'hidden'],
    });
    window.addEventListener('resize', scheduleCheck);
    check();
}
