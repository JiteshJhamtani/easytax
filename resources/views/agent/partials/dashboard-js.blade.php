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
    const controller = new AbortController();
    const options = { signal: controller.signal };
    let visibleTip;

    function hideTip() {
        visibleTip?.classList.remove('visible');
        visibleTip = null;
    }

    for (const anchor of document.querySelectorAll('.tooltip-anchor')) {
        const tip = anchor.querySelector('.gm-tooltip');
        if (!tip) continue;
        document.body.appendChild(tip);

        function showTip() {
            hideTip();
            const image = tip.querySelector('img[data-src]');
            if (image) {
                image.src = image.dataset.src;
                image.removeAttribute('data-src');
            }

            const rect = anchor.getBoundingClientRect();
            const left = Math.max(10, Math.min(rect.left + rect.width / 2 - 110, window.innerWidth - 230));
            const arrow = (rect.left + rect.width / 2 - left) / 220 * 100;
            tip.style.setProperty('--arrow-x', Math.max(8, Math.min(92, arrow)) + '%');
            tip.style.left = left + 'px';
            tip.style.top = (rect.top - tip.offsetHeight - 12) + 'px';
            tip.classList.add('visible');
            visibleTip = tip;
        }

        anchor.addEventListener('pointerenter', event => {
            if (event.pointerType === 'mouse') showTip();
        });
        anchor.addEventListener('focus', showTip);
        anchor.addEventListener('click', showTip);
        anchor.addEventListener('pointerleave', event => {
            if (event.pointerType === 'mouse') hideTip();
        });
        anchor.addEventListener('blur', hideTip);
        controller.signal.addEventListener('abort', () => tip.remove(), { once: true });
    }
    window.addEventListener('scroll', hideTip, { capture: true, signal: controller.signal });
    document.addEventListener('pointerdown', event => {
        if (!event.target.closest('.tooltip-anchor')) hideTip();
    }, options);
    document.addEventListener('livewire:navigating', () => controller.abort(), { once: true });
})();
</script>
