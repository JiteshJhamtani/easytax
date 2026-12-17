<x-dashboard-charts>
    const realMonths = {!! json_encode($monthlyApplications->pluck('month') ?? []) !!};
    const realTotals = {!! json_encode($monthlyApplications->pluck('total') ?? []) !!};

    const completedCount = {{ $stats->completed_applications ?? 0 }};
    const pendingCount   = {{ $stats->pending_applications ?? 0 }};
    const failedCount    = {{ $stats->failed ?? 0 }};

    // ==========================================
    // 📊 DRAWING THE CHARTS WITH REAL DATA
    // ==========================================

    // ── 1. VELOCITY LINE CHART ──
    const velocityCtx = document.getElementById('velocityChart').getContext('2d');

    let gradient = velocityCtx.createLinearGradient(0, 0, 0, 400);
    gradient.addColorStop(0, 'rgba(30, 156, 93, 0.4)');
    gradient.addColorStop(1, 'rgba(30, 156, 93, 0.0)');

    new Chart(velocityCtx, {
        type: 'line',
        data: {
            labels: realMonths,
            datasets: [{
                label: 'Applications',
                data: realTotals,
                borderColor: '#1E9C5D',
                backgroundColor: gradient,
                borderWidth: 3,
                tension: 0.4,
                fill: true,
                pointBackgroundColor: '#ffffff',
                pointBorderColor: '#1E9C5D',
                pointBorderWidth: 2,
                pointRadius: 4,
                pointHoverRadius: 6,
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                y: { beginAtZero: true, grid: { borderDash: [5, 5], color: '#e8ecf0' }, border: {display: false} },
                x: { grid: { display: false }, border: {display: false} }
            }
        }
    });

    // ── 2. STATUS DOUGHNUT CHART ──
    const statusCtx = document.getElementById('statusChart').getContext('2d');
    new Chart(statusCtx, {
        type: 'doughnut',
        data: {
            labels: ['Completed', 'In Progress', 'Failed'],
            datasets: [{
                data: [completedCount, pendingCount, failedCount],
                backgroundColor: ['#1E9C5D', '#F59E0B', '#EF4444'],
                borderWidth: 0,
                hoverOffset: 4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '75%',
            plugins: {
                legend: { position: 'bottom', labels: { usePointStyle: true, padding: 20, font: { family: "'Plus Jakarta Sans', sans-serif" } } }
            }
        }
    });
</x-dashboard-charts>


<script>
(() => {
    const milestones = document.getElementById('gift-milestones-heading')?.closest('section');
    if (!milestones || !HTMLElement.prototype.showPopover) return;

    let timer;
    const listeners = new AbortController();
    const options = { signal: listeners.signal };
    const triggerSelector = 'button[popovertarget]';
    const previewSelector = '[data-gift-preview]';

    function openPreview(trigger) {
        clearTimeout(timer);
        if (!trigger.popoverTargetElement.matches(':popover-open')) {
            trigger.popoverTargetElement.showPopover({ source: trigger });
        }
    }

    function closePreview() {
        clearTimeout(timer);
        milestones.querySelector(previewSelector + ':popover-open')?.hidePopover();
    }

    milestones.addEventListener('pointerover', event => {
        if (event.pointerType !== 'mouse') return;

        const trigger = event.target.closest(triggerSelector);
        if (trigger) openPreview(trigger);
        if (event.target.closest(previewSelector)) clearTimeout(timer);
    }, options);

    milestones.addEventListener('pointerout', event => {
        if (event.pointerType !== 'mouse') return;

        const part = event.target.closest(triggerSelector + ', ' + previewSelector);
        if (!part || part.contains(event.relatedTarget) || part.matches(':focus-visible')) return;

        clearTimeout(timer);
        timer = setTimeout(closePreview, 180);
    }, options);

    milestones.addEventListener('focusin', event => {
        if (event.target.matches(triggerSelector + ':focus-visible')) openPreview(event.target);
        if (event.target.closest(previewSelector)) clearTimeout(timer);
    }, options);

    milestones.addEventListener('focusout', event => {
        const preview = milestones.querySelector(previewSelector + ':popover-open');
        const next = event.relatedTarget;
        if (!preview || preview.contains(next) || next?.getAttribute('popovertarget') === preview.id) return;
        closePreview();
    }, options);

    milestones.addEventListener('toggle', event => {
        const preview = event.target;
        if (!preview.matches(previewSelector) || event.newState !== 'open') return;

        const trigger = preview.previousElementSibling;
        const anchor = trigger.getBoundingClientRect();
        const gap = 8;
        const above = anchor.top - gap;
        const below = window.innerHeight - anchor.bottom - gap;
        const naturalHeight = preview.scrollHeight;
        const placeAbove = above >= naturalHeight + gap || above > below;
        const available = (placeAbove ? above : below) - gap;

        preview.style.maxHeight = Math.max(0, available) + 'px';
        const { width, height } = preview.getBoundingClientRect();
        const centered = anchor.left + (anchor.width - width) / 2;
        preview.style.left = Math.max(gap, Math.min(centered, window.innerWidth - width - gap)) + 'px';
        preview.style.top = (placeAbove ? anchor.top - height - gap : anchor.bottom + gap) + 'px';

        const image = preview.querySelector('img[data-src]');
        if (image && !image.hasAttribute('src')) image.src = image.dataset.src;
    }, { ...options, capture: true });

    window.addEventListener('resize', closePreview, options);
    window.addEventListener('scroll', closePreview, options);
    milestones.addEventListener('scroll', event => {
        if (event.target.matches('ol')) closePreview();
    }, { ...options, capture: true });
    document.addEventListener('livewire:navigating', () => {
        closePreview();
        listeners.abort();
    }, { ...options, once: true });
})();
</script>
