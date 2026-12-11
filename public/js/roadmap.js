document.addEventListener('DOMContentLoaded', () => {
    const roadmap = document.getElementById('product-roadmap');
    if (!roadmap) return;

    const buttons = Array.from(roadmap.querySelectorAll('[data-feature-id]'));
    const counters = Array.from(roadmap.querySelectorAll('[data-count-for]'));
    const message = roadmap.querySelector('.roadmap-message');
    let pending = false;
    let voted = roadmap.dataset.voted === 'yes';
    const updateButtons = () => buttons.forEach(button => { button.disabled = pending || voted; });
    updateButtons();

    buttons.forEach(button => button.addEventListener('click', async () => {
        if (pending || voted) return;
        pending = true;
        updateButtons();
        try {
            const response = await fetch(roadmap.dataset.voteUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': roadmap.dataset.csrfToken },
                body: JSON.stringify({ feature_id: button.dataset.featureId })
            });
            const data = await response.json();
            if ((response.ok || response.status === 409) && data.voted === true) {
                voted = true;
                roadmap.dataset.voted = 'yes';
                counters.forEach(counter => {
                    const value = data.totals?.[counter.dataset.countFor];
                    if (Number.isInteger(value)) counter.textContent = String(value);
                });
                message.textContent = roadmap.dataset.thanks;
            } else {
                throw new Error('Vote failed');
            }
        } catch (error) {
            message.textContent = roadmap.dataset.error;
        } finally {
            pending = false;
            updateButtons();
        }
    }));
    window.addEventListener('pageshow', event => { if (event.persisted) window.location.reload(); });
});
