/**
 * Reports module (Phase 14).
 *
 * 1. Renders the report chart from the PHP-embedded payload window.PharvioReport.
 * 2. Toggles the custom date-range inputs when the period preset changes.
 */
(function () {
    'use strict';

    var PALETTE = ['#0d6efd', '#198754', '#dc3545', '#ffc107', '#0dcaf0', '#6f42c1', '#fd7e14', '#20c997'];

    // ----------------------------------------------------------- chart
    function drawChart() {
        if (typeof window.Chart === 'undefined') {
            return;
        }
        var payload = window.PharvioReport || { chart: null };
        var chart = payload.chart;
        if (!chart || !chart.labels || !chart.labels.length) {
            return;
        }

        var el = document.getElementById('reportChart');
        if (!el) {
            return;
        }

        var datasets = chart.datasets.map(function (ds, index) {
            var color = ds.color
                ? ds.color
                : PALETTE[index % PALETTE.length];
            return {
                label: ds.label,
                data: ds.data,
                backgroundColor: chart.type === 'line' ? color : color,
                borderColor: color,
                borderWidth: chart.type === 'line' ? 2 : 1
            };
        });

        new Chart(el, {
            type: chart.type === 'line' ? 'line' : (chart.type === 'doughnut' ? 'doughnut' : 'bar'),
            data: {
                labels: chart.labels,
                datasets: datasets
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: chart.type === 'doughnut' ? '60%' : undefined,
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                var value = ctx.type === 'doughnut' ? (ctx.parsed || 0) : (ctx.parsed && ctx.parsed.y != null ? ctx.parsed.y : 0);
                                var isMoney = /Sales|Sales|Profit|Expenses|Total|Gross|Revenue|Net|Paid|Balance|Purchased|Outstanding/.test(ctx.dataset.label || '');
                                if (isMoney) {
                                    return ctx.dataset.label + ': \u00a2' + Number(value).toLocaleString(undefined, { minimumFractionDigits: 2 });
                                }
                                return ctx.dataset.label + ': ' + Number(value).toLocaleString();
                            }
                        }
                    }
                },
                scales: chart.type === 'doughnut' ? {} : {
                    y: {
                        beginAtZero: true,
                        grid: { color: 'rgba(0,0,0,0.05)' }
                    }
                }
            }
        });
    }

    // ------------------------------------------------------- date filter
    function bindFilter() {
        var select = document.getElementById('reportPeriod');
        var form = document.getElementById('reportFilterForm');
        if (!select || !form) {
            return;
        }

        var dateInputs = form.querySelectorAll('.report-date-input');

        function sync() {
            var custom = select.value === 'custom';
            dateInputs.forEach(function (wrapper) {
                wrapper.style.display = custom ? '' : 'none';
                var input = wrapper.querySelector('input');
                if (input) {
                    input.required = custom;
                    input.disabled = !custom;
                }
            });
        }

        select.addEventListener('change', sync);
        sync();

        form.addEventListener('submit', function (e) {
            if (select.value === 'custom') {
                var from = document.getElementById('reportFrom');
                var to = document.getElementById('reportTo');
                if (!from.value || !to.value) {
                    e.preventDefault();
                    window.alert('Please choose both a start and end date for a custom range.');
                }
            }
        });
    }

    drawChart();
    bindFilter();
})();