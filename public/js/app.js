/*
 * PHARVIO — application-wide JavaScript.
 *
 * Responsible for shared behaviour:
 *  - global Pharvio namespace (baseUrl, csrf, fetch helper)
 *  - sidebar toggling
 *  - global fetch helper that appends the CSRF token
 *  - JSON response handling ({ success, message, data })
 */

'use strict';

(function () {
    window.Pharvio = window.Pharvio || {};

    /**
     * Low-level fetch wrapper.
     * - Always sends JSON where an object body is given.
     * - Automatically attaches the CSRF token.
     * - Automatically parses JSON responses.
     */
    Pharvio.fetch = async function (url, options) {
        options = options || {};

        const headers = options.headers || {};
        headers['X-CSRF-Token'] = Pharvio.csrfToken || '';
        headers['Accept'] = 'application/json';

        if (options.body && typeof options.body === 'object' && !(options.body instanceof FormData)) {
            headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(options.body);
        }

        const response = await fetch(url, Object.assign({}, options, { headers: headers }));
        const contentType = response.headers.get('Content-Type') || '';
        let data = null;

        if (contentType.indexOf('application/json') !== -1) {
            try {
                data = await response.json();
            } catch (e) {
                data = { success: false, message: 'Invalid server response.' };
            }
        }

        if (!response.ok && !data) {
            data = { success: false, message: 'Request failed (' + response.status + ').' };
        }

        return data;
    };

    /**
     * Toast helper using a Bootstrap Toasts container.
     */
    Pharvio.toast = function (message, type) {
        type = type || 'success';
        const container = document.getElementById('toastContainer');
        if (container === null) return;

        const colors = {
            success: 'text-bg-success',
            danger: 'text-bg-danger',
            warning: 'text-bg-warning',
            info: 'text-bg-info',
        };

        const toast = document.createElement('div');
        toast.className = 'toast align-items-center border-0 ' + (colors[type] || colors.info) + ' show';
        toast.setAttribute('role', 'status');
        toast.innerHTML =
            '<div class="d-flex">' +
            '  <div class="toast-body">' + escapeHtml(message) + '</div>' +
            '  <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>' +
            '</div>';

        container.appendChild(toast);
        setTimeout(function () {
            toast.remove();
        }, 5000);
    };

    function escapeHtml(value) {
        const div = document.createElement('div');
        div.textContent = value;
        return div.innerHTML;
    }

    Pharvio.escapeHtml = escapeHtml;

    document.addEventListener('DOMContentLoaded', function () {
        // Toast container once per page.
        if (!document.getElementById('toastContainer')) {
            const container = document.createElement('div');
            container.id = 'toastContainer';
            container.className = 'toast-container position-fixed bottom-0 end-0 p-3';
            container.style.zIndex = 2000;
            document.body.appendChild(container);
        }

        // Live topbar clock
        function updateClock() {
            var el = document.getElementById('topbarClockTime');
            if (!el) return;
            var now = new Date();
            var hh = String(now.getHours()).padStart(2, '0');
            var mm = String(now.getMinutes()).padStart(2, '0');
            var dd = String(now.getDate()).padStart(2, '0');
            var mon = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][now.getMonth()];
            var yyyy = now.getFullYear();
            el.textContent = hh + ':' + mm + ' · ' + dd + ' ' + mon + ' ' + yyyy;
        }
        updateClock();
        setInterval(updateClock, 30000);

        // Close sidebar/overlay automatically after clicking a link on mobile.
        document.querySelectorAll('.pharvio-sidebar .nav-link').forEach(function (link) {
            link.addEventListener('click', function () {
                if (window.innerWidth < 992) {
                    Pharvio.toggleSidebar(false);
                }
            });
        });
    });
})();