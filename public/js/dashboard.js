/**
 * Dashboard charts (Phase 14).
 *
 * Reads the PHP-embedded window.PharvioDashboard payload (real server data)
 * and renders Chart.js charts. No chart is drawn if Canvas API is missing
 * or the payload has no data.
 */
(function () {
    'use strict';

    if (typeof window.Chart === 'undefined') {
        return;
    }

    var payload = window.PharvioDashboard || { sales12m: { labels: [], datasets: [] }, payments: { labels: [], data: [] } };

    var PALETTE = ['#0d6efd', '#198754', '#dc3545', '#ffc107', '#0dcaf0', '#6f42c1', '#fd7e14', '#20c997'];

    function numberAxis() {
        return {
            beginAtZero: true,
            grid: { color: 'rgba(0,0,0,0.05)' }
        };
    }

    function drawTrend() {
        var el = document.getElementById('trendChart');
        if (!el) {
            return;
        }
        var trend = payload.sales12m || { labels: [], datasets: [] };
        var sales = trend.datasets.filter(function (d) { return d.label === 'Sales'; })[0];
        var expenses = trend.datasets.filter(function (d) { return d.label === 'Expenses'; })[0];
        if (!sales && !expenses) {
            return;
        }

        new Chart(el, {
            type: 'bar',
            data: {
                labels: trend.labels || [],
                datasets: [
                    { label: 'Sales', data: sales ? sales.data : [], backgroundColor: '#0d6efd' },
                    { label: 'Expenses', data: expenses ? expenses.data : [], backgroundColor: '#dc3545' }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                return ctx.dataset.label + ': \u00a2' + Number(ctx.parsed.y || 0).toLocaleString(undefined, { minimumFractionDigits: 2 });
                            }
                        }
                    }
                },
                scales: { y: numberAxis() }
            }
        });
    }

    function drawPayments() {
        var el = document.getElementById('paymentChart');
        if (!el) {
            return;
        }
        var payments = payload.payments || { labels: [], data: [] };
        if (!payments.labels.length) {
            return;
        }

        new Chart(el, {
            type: 'doughnut',
            data: {
                labels: payments.labels,
                datasets: [{
                    data: payments.data,
                    backgroundColor: PALETTE,
                    borderWidth: 2,
                    borderColor: '#ffffff'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '60%',
                plugins: {
                    legend: { position: 'bottom' },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                return ctx.label + ': \u00a2' + Number(ctx.parsed || 0).toLocaleString(undefined, { minimumFractionDigits: 2 });
                            }
                        }
                    }
                }
            }
        });
    }

    drawTrend();
    drawPayments();
})();