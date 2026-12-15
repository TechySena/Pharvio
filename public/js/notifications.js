/*
 * PHARVIO — Notifications: bell dropdown, badge counter, mark-read actions.
 */
'use strict';

(function () {
    document.addEventListener('DOMContentLoaded', function () {
        if (!window.Pharvio || !window.Pharvio.fetch) return;

        // --- Bell dropdown ---
        const badge = document.getElementById('notifBadge');
        const badgeDrop = document.getElementById('notifBadgeDropdown');
        const list = document.getElementById('notifDropdownList');
        const btnMarkAll = document.getElementById('btnDropdownMarkAll');
        const markAllPage = document.getElementById('btnMarkAllRead');

        // Mark all read on the /notifications page
        if (markAllPage) {
            markAllPage.addEventListener('click', function () {
                markAllRead(this);
            });
        }

        // Page-level single mark-read buttons
        document.querySelectorAll('button.mark-read').forEach(function (btn) {
            btn.addEventListener('click', function () {
                markRead(this, parseInt(this.dataset.id, 10));
            });
        });

        // Load initial counts
        fetchNotifications();

        // Reload every 60 seconds
        setInterval(fetchNotifications, 60000);

        async function fetchNotifications() {
            const data = await Pharvio.fetch(Pharvio.baseUrl + '/api/notifications');
            if (!data || !data.success || !Array.isArray(data.data)) return;
            const items = data.data;
            const count = items.filter(function (n) { return n.is_read === '0'; }).length;

            // Update badge numbers
            if (badge) {
                badge.textContent = count;
                badge.classList.toggle('d-none', count === 0);
            }
            if (badgeDrop) {
                badgeDrop.textContent = count;
                badgeDrop.classList.toggle('d-none', count === 0);
            }

            // Populate dropdown list (max 5)
            if (list) {
                list.innerHTML = '';
                if (items.length === 0) {
                    list.innerHTML = '<li class="list-group-item text-center text-muted small py-3">No notifications</li>';
                    return;
                }
                const icons = {
                    info: 'bi-info-circle text-primary',
                    warning: 'bi-exclamation-triangle text-warning',
                    danger: 'bi-exclamation-octagon text-danger',
                    success: 'bi-check-circle text-success'
                };
                items.slice(0, 5).forEach(function (n) {
                    var li = document.createElement('li');
                    li.className = 'list-group-item d-flex align-items-start gap-2' + (n.is_read === '0' ? ' list-group-item-primary' : '');
                    li.innerHTML =
                        '<i class="bi ' + (icons[n.type] || icons.info) + ' mt-1"></i>' +
                        '<div class="flex-grow-1">' +
                            '<div class="fw-semibold small">' + Pharvio.escapeHtml(n.title) + '</div>' +
                            '<div class="text-muted" style="font-size:0.78rem">' + Pharvio.escapeHtml(n.message) + '</div>' +
                            '<div class="text-muted" style="font-size:0.7rem">' + Pharvio.escapeHtml(n.created_at) + '</div>' +
                        '</div>';
                    if (n.is_read === '0') {
                        var btn = document.createElement('button');
                        btn.className = 'btn btn-link btn-sm p-0 text-nowrap align-self-start';
                        btn.textContent = 'Read';
                        btn.dataset.id = n.id;
                        btn.addEventListener('click', function () {
                            markRead(this, parseInt(this.dataset.id, 10));
                        });
                        li.appendChild(btn);
                    }
                    list.appendChild(li);
                });
            }
        }

        // Mark all read in dropdown
        if (btnMarkAll) {
            btnMarkAll.addEventListener('click', function () {
                markAllRead(this);
            });
        }

        // Mark single read (from dropdown or page)
        async function markRead(btn, id) {
            var res = await Pharvio.fetch(Pharvio.baseUrl + '/api/notifications/' + id + '/read', { method: 'POST' });
            if (res && res.success) {
                btn.closest('li').classList.remove('list-group-item-primary');
                btn.remove();
                fetchNotifications();
            }
        }

        // Mark all read
        async function markAllRead(btn) {
            var res = await Pharvio.fetch(Pharvio.baseUrl + '/api/notifications/read-all', { method: 'POST' });
            if (res && res.success) {
                fetchNotifications();
                // If on the /notifications page, strip visual highlight
                document.querySelectorAll('.list-group-item-primary').forEach(function (el) {
                    el.classList.remove('list-group-item-primary');
                });
                document.querySelectorAll('.mark-read').forEach(function (el) { el.remove(); });
            }
        }
    });
})();