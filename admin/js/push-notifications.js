(function () {
    'use strict';

    if (typeof growthaiPush === 'undefined') return;

    var config = growthaiPush;
    var pollInterval = 30000; // 30 seconds
    var lastCount = -1;

    function init() {
        // Request notification permission on first load
        if ('Notification' in window && Notification.permission === 'default') {
            Notification.requestPermission();
        }

        // Start polling
        poll();
        setInterval(poll, pollInterval);
    }

    function poll() {
        var formData = new FormData();
        formData.append('action', 'growthai_check_unread');
        formData.append('nonce', config.nonce);

        fetch(config.ajaxUrl, { method: 'POST', body: formData })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res.success) return;
                var data = res.data;

                // Update menu badge
                updateBadge(data.count);

                // Show notification only when count increases (new event)
                if (data.notification && data.count > 0 && data.count > lastCount && lastCount !== -1) {
                    showNotification(data.notification.title, data.notification.body);
                }
                lastCount = data.count;
            })
            .catch(function () {});
    }

    function updateBadge(count) {
        var badge = document.querySelector('#adminmenu .toplevel_page_growthai-chat .awaiting-mod');
        if (count > 0) {
            if (badge) {
                badge.textContent = count;
            } else {
                var menuLink = document.querySelector('#adminmenu .toplevel_page_growthai-chat > a .wp-menu-name');
                if (menuLink) {
                    var span = document.createElement('span');
                    span.className = 'awaiting-mod';
                    span.textContent = count;
                    menuLink.appendChild(span);
                }
            }
        } else if (badge) {
            badge.remove();
        }
    }

    function showNotification(title, body) {
        // Play sound
        playNotificationSound();

        // Browser notification
        if ('Notification' in window && Notification.permission === 'granted') {
            var notif = new Notification('Global AI Chat — ' + title, {
                body: body,
                icon: config.pluginUrl + 'admin/img/logo-globalai.png',
                tag: 'growthai-' + Date.now(),
            });

            notif.onclick = function () {
                window.focus();
                window.location.href = config.ajaxUrl.replace('admin-ajax.php', 'admin.php?page=global-ai-chat-conversations');
                notif.close();
            };
        }
    }

    function playNotificationSound() {
        try {
            var ctx = new (window.AudioContext || window.webkitAudioContext)();
            [523.25, 659.25].forEach(function (freq, i) {
                var osc = ctx.createOscillator();
                var gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.value = freq;
                gain.gain.value = 0.3;
                gain.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.15 + i * 0.15);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(ctx.currentTime + i * 0.15);
                osc.stop(ctx.currentTime + 0.3 + i * 0.15);
            });
        } catch (e) {}
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
