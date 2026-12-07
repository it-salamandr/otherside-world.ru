(function () {
    'use strict';

    var API = 'https://otherside-world.ru/monitor/api.php';
    var API_KEY = 'NxCx1TefKaBut9vzxYuNxCx1TefKaBut9vzxYueUf4oXlmri';
    var TOKEN_KEY = 'otherside_monitor_token_v1';
    var HEARTBEAT_MS = 15000;
    var ACTIVE_WINDOW_MS = 60000;

    function getToken() {
        var token = '';
        try { token = localStorage.getItem(TOKEN_KEY) || ''; } catch (e) {}
        if (!token) {
            var match = document.cookie.match(/(?:^|;\s*)om_visitor=([a-f0-9]{64})/);
            if (match) token = match[1];
        }
        return token;
    }

    function saveToken(token) {
        try { localStorage.setItem(TOKEN_KEY, token); } catch (e) {}
        try {
            document.cookie = 'om_visitor=' + token + '; path=/; max-age=31536000; SameSite=Lax; Secure';
        } catch (e) {}
    }

    function request(payload, useBeacon) {
        payload.token = token;
        var body = JSON.stringify(payload);

        if (useBeacon && navigator.sendBeacon) {
            try {
                var blob = new Blob([body], { type: 'text/plain;charset=UTF-8' });
                return navigator.sendBeacon(API + '?key=' + encodeURIComponent(API_KEY), blob);
            } catch (e) {}
        }

        return fetch(API, {
            method: 'POST',
            mode: 'cors',
            credentials: 'include',
            headers: {
                'Content-Type': 'text/plain;charset=UTF-8',
                'X-Monitor-Key': API_KEY
            },
            body: body,
            keepalive: !!useBeacon
        }).catch(function () {});
    }

    function parseBrowser(ua) {
        var browser = 'Unknown', os = 'Unknown', device = 'Desktop';

        if (/YaBrowser/i.test(ua)) browser = 'Yandex Browser';
        else if (/Edg\//i.test(ua)) browser = 'Microsoft Edge';
        else if (/OPR\//i.test(ua)) browser = 'Opera';
        else if (/SamsungBrowser/i.test(ua)) browser = 'Samsung Internet';
        else if (/Firefox\//i.test(ua)) browser = 'Firefox';
        else if (/CriOS|Chrome\//i.test(ua)) browser = 'Chrome';
        else if (/Safari\//i.test(ua)) browser = 'Safari';

        if (/Android/i.test(ua)) os = 'Android';
else if (/iPhone|iPad|iPod/i.test(ua)) os = 'iOS';
else if (/Windows Phone|Windows Mobile/i.test(ua)) os = 'Windows Mobile';
else if (/Windows NT 10/i.test(ua)) os = 'Windows 10/11';
else if (/Windows NT 6\.3/i.test(ua)) os = 'Windows 8.1';
else if (/Windows NT 6\.2/i.test(ua)) os = 'Windows 8';
else if (/Windows NT 6\.1/i.test(ua)) os = 'Windows 7';
else if (/Windows NT 6\.0/i.test(ua)) os = 'Windows Vista';
else if (/Windows NT 5\.1|Windows XP/i.test(ua)) os = 'Windows XP';
else if (/Windows/i.test(ua)) os = 'Windows';
else if (/CrOS/i.test(ua)) os = 'ChromeOS';
else if (/Mac OS X|Macintosh/i.test(ua)) os = 'macOS';
else if (/Ubuntu/i.test(ua)) os = 'Ubuntu';
else if (/Fedora/i.test(ua)) os = 'Fedora';
else if (/Debian/i.test(ua)) os = 'Debian';
else if (/Linux Mint/i.test(ua)) os = 'Linux Mint';
else if (/FreeBSD/i.test(ua)) os = 'FreeBSD';
else if (/OpenBSD/i.test(ua)) os = 'OpenBSD';
else if (/Linux/i.test(ua)) os = 'Linux';
else if (/Tizen/i.test(ua)) os = 'Tizen';
else if (/KaiOS/i.test(ua)) os = 'KaiOS';
else if (/webOS/i.test(ua)) os = 'webOS';

        if (/Mobi|Android|iPhone|iPod/i.test(ua)) device = 'Mobile';
        else if (/iPad|Tablet/i.test(ua)) device = 'Tablet';

        return {
            browser: browser,
            os: os,
            device: device
        };
    }

    var token = getToken();
    var visitId = 0;
    var lastInteraction = Date.now();
    var lastTick = Date.now();
    var pendingActive = 0;
    var ended = false;

    // Предыдущая страница для обычной загрузки и SPA.
    var previousUrl = document.referrer || '';

    function interaction() {
        lastInteraction = Date.now();
    }

    ['pointerdown', 'keydown', 'scroll', 'touchstart', 'mousemove'].forEach(function (name) {
        window.addEventListener(name, interaction, { passive: true });
    });

    function pageData() {
        return {
            url: String(location.href).slice(0, 4000),
            title: String(document.title || '').slice(0, 500)
        };
    }

    function sendStart() {
        var p = pageData();

        request({
            action: 'start',
            url: p.url,
            title: p.title,
            http_referer: String(previousUrl || '').slice(0, 4000)
        }).then(function (response) {
            if (!response || !response.ok) return;
            return response.json();
        }).then(function (result) {
            if (result && result.visit_id) {
                visitId = result.visit_id;
            }
        }).catch(function () {});
    }

    function heartbeat() {
        var now = Date.now();
        var elapsed = Math.max(0, Math.min(30, Math.round((now - lastTick) / 1000)));

        lastTick = now;

        if (!document.hidden && (now - lastInteraction) <= ACTIVE_WINDOW_MS) {
            pendingActive += elapsed;
        }

        if (visitId) {
            var sendSeconds = Math.min(60, pendingActive);
            pendingActive -= sendSeconds;

            var p = pageData();

            request({
                action: 'ping',
                visit_id: visitId,
                active_seconds: sendSeconds,
                url: p.url,
                title: p.title
            });
        }
    }

    function finish() {
        if (ended) return;
        ended = true;

        if (!visitId) return;

        var now = Date.now();
        var elapsed = Math.max(0, Math.min(30, Math.round((now - lastTick) / 1000)));

        if (!document.hidden && (now - lastInteraction) <= ACTIVE_WINDOW_MS) {
            pendingActive += elapsed;
        }

        var p = pageData();

        request({
            action: 'end',
            visit_id: visitId,
            active_seconds: Math.min(60, pendingActive),
            url: p.url,
            title: p.title
        }, true);
    }

    function initialize() {
        var info = parseBrowser(navigator.userAgent || '');
        var p = pageData();

        if (token) {
            sendStart();
            return;
        }

        request({
            action: 'identify',
            browser: info.browser,
            os: info.os,
            device: info.device,
            url: p.url,
            title: p.title
        }).then(function (response) {
            if (!response || !response.ok) return;
            return response.json();
        }).then(function (result) {
            if (!result || !result.token) return;

            token = result.token;
            saveToken(token);
            sendStart();
        }).catch(function () {});
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            heartbeat();
        } else {
            interaction();
        }
    });

    window.addEventListener('pagehide', finish);
    window.addEventListener('beforeunload', finish);

    initialize();

    window.setInterval(heartbeat, HEARTBEAT_MS);

    // Интерфейс для SPA.
    window.MonitorTracker = {
        pageChanged: function () {
            var oldUrl = location.href;

            finish();

            previousUrl = oldUrl;
            visitId = 0;
            pendingActive = 0;
            ended = false;
            lastTick = Date.now();
            lastInteraction = Date.now();

            sendStart();
        }
    };
})();
