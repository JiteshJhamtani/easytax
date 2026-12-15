<script>
(() => {
    const canvases = [...document.querySelectorAll('canvas[data-dashboard-chart]')];
    if (!canvases.length) return;

    let observer;
    async function drawCharts() {
        observer?.disconnect();
        try {
            await import(@js(asset('vendor/chart.js/chart-4.4.7.umd.js')));
            if (!canvases[0].isConnected || Chart.getChart(canvases[0])) return;
            {{ $slot }}
        } catch (error) {
            console.error('Unable to display dashboard charts', error);
        }
    }

    document.addEventListener('livewire:navigating', () => {
        observer?.disconnect();
        canvases.forEach(canvas => window.Chart?.getChart(canvas)?.destroy());
    }, { once: true });

    if ('IntersectionObserver' in window) {
        observer = new IntersectionObserver(entries => {
            if (entries.some(entry => entry.isIntersecting)) drawCharts();
        }, { rootMargin: '200px' });
        canvases.forEach(canvas => observer.observe(canvas));
    } else {
        drawCharts();
    }
})();
</script>
