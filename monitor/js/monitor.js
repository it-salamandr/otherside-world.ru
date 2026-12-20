(function () {
    'use strict';

    var API = 'https://otherside-world.ru/monitor/api.php';
    var ERROR_API = 'https://otherside-world.ru/monitor/detection_error.php';
    var API_KEY = 'NxCx1TefKaBut9vzxYuNxCx1TefKaBut9vzxYueUf4oXlmri';

    var TOKEN_KEY = 'otherside_monitor_token_v1';
    var ERROR_QUEUE_LIMIT = 300;
    var HEARTBEAT_MS = 15000;
    var ACTIVE_WINDOW_MS = 60000;

    var token = getToken();
    var visitorId = 0;
    var visitId = 0;

    var errorQueue = [];
    var flushingErrors = false;
    var initializing = false;
    var startingVisit = false;

    var nativeFetch = window.fetch ? window.fetch.bind(window) : null;

    var lastInteraction = Date.now();
    var lastTick = Date.now();
    var pendingActive = 0;
    var ended = false;
    var previousUrl = document.referrer || '';

    function getCookie(name) {
        var match = document.cookie.match(
            new RegExp('(?:^|;\\s*)' + name + '=([^;]*)')
        );

        return match ? decodeURIComponent(match[1]) : '';
    }

    function getToken() {
        var value = getCookie('om_visitor');

        if (!/^[a-f0-9]{64}$/i.test(value)) {
            try {
                value = localStorage.getItem(TOKEN_KEY) || '';
            } catch (e) {
                value = '';
            }
        }

        if (!/^[a-f0-9]{64}$/i.test(value)) {
            var bytes = new Uint8Array(32);

            if (window.crypto && window.crypto.getRandomValues) {
                window.crypto.getRandomValues(bytes);
                value = Array.from(bytes).map(function (b) {
                    return b.toString(16).padStart(2, '0');
                }).join('');
            } else {
                value = '';

                for (var i = 0; i < 64; i++) {
                    value += Math.floor(Math.random() * 16).toString(16);
                }
            }
        }

        return value.toLowerCase();
    }

    function setCookie(name, value, maxAge) {
        try {
            document.cookie =
                name + '=' + encodeURIComponent(value) +
                '; path=/; max-age=' + maxAge +
                '; SameSite=Lax; Secure';
        } catch (e) {}
    }

    function saveToken(value) {
        token = value;

        try {
            localStorage.setItem(TOKEN_KEY, value);
        } catch (e) {}

        setCookie('om_visitor', value, 31536000);
    }

    function saveIdentifiers() {
        if (visitorId > 0) {
            setCookie('om_visitor_id', visitorId, 31536000);
        }

        if (visitId > 0) {
            setCookie('om_visit_id', visitId, 31536000);
        } else {
            setCookie('om_visit_id', '', 0);
        }

        flushErrors();
    }

    function request(payload, useBeacon) {
        payload.token = token || '';

        var body = JSON.stringify(payload);

        if (useBeacon && navigator.sendBeacon) {
            try {
                return Promise.resolve(
                    navigator.sendBeacon(
                        API + '?key=' + encodeURIComponent(API_KEY),
                        new Blob([body], {
                            type: 'text/plain;charset=UTF-8'
                        })
                    )
                );
            } catch (e) {}
        }

        if (!nativeFetch) {
            return Promise.resolve(null);
        }

        return nativeFetch(API, {
            method: 'POST',
            mode: 'cors',
            credentials: 'include',
            headers: {
                'Content-Type': 'text/plain;charset=UTF-8',
                'X-Monitor-Key': API_KEY
            },
            body: body,
            keepalive: !!useBeacon
        }).catch(function () {
            return null;
        });
    }

    function parseBrowser(ua) {
        var browser = 'Unknown';
        var os = 'Unknown';
        var device = 'Desktop';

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

        if (/Mobi|Android|iPhone|iPod/i.test(ua)) {
            device = 'Mobile';
        } else if (/iPad|Tablet/i.test(ua)) {
            device = 'Tablet';
        }

        return {
            browser: browser,
            os: os,
            device: device
        };
    }

    function pageData() {
        return {
            url: String(location.href.split('#')[0]).slice(0, 4000),
            title: String(document.title || '').slice(0, 500)
        };
    }

    function interaction() {
        lastInteraction = Date.now();
    }

    [
        'pointerdown',
        'keydown',
        'scroll',
        'touchstart',
        'mousemove'
    ].forEach(function (name) {
        window.addEventListener(name, interaction, { passive: true });
    });

    function isMonitorUrl(url) {
        url = String(url || '');

        return url.indexOf('/monitor/api.php') !== -1 ||
            url.indexOf('/monitor/detection_error.php') !== -1;
    }

    /*
     * ОЧЕРЕДЬ ОШИБОК
     */

    function recordError(type, message, details) {
        details = details || {};

        var item = {
            source: 'javascript',
            type: String(type || 'Error').slice(0, 100),
            message: String(message || '').slice(0, 12000),

            url: String(location.href).slice(0, 4000),
            request_url: String(details.request_url || '').slice(0, 4000),

            method: String(details.method || '').slice(0, 20),
            status: Number(details.status || 0),

            file: String(details.file || '').slice(0, 2000),
            line: Number(details.line || 0),
            column: Number(details.column || 0),

            stack: String(details.stack || '').slice(0, 20000),
            details: details,

            incident_date: new Date().toISOString()
        };

        if (errorQueue.length >= ERROR_QUEUE_LIMIT) {
            errorQueue.shift();
        }

        errorQueue.push(item);
        flushErrors();
    }

    function flushErrors() {
        if (
            flushingErrors ||
            !errorQueue.length ||
            !visitorId ||
            !visitId ||
            !navigator.onLine
        ) {
            return;
        }

        var batch = errorQueue.slice(0, 100);

        var payload = JSON.stringify({
            visitor_id: visitorId,
            visit_id: visitId,
            errors: batch
        });

        flushingErrors = true;

        if (navigator.sendBeacon && document.visibilityState === 'hidden') {
            var accepted = false;

            try {
                accepted = navigator.sendBeacon(
                    ERROR_API + '?key=' + encodeURIComponent(API_KEY),
                    new Blob([payload], {
                        type: 'text/plain;charset=UTF-8'
                    })
                );
            } catch (e) {}

            if (accepted) {
                errorQueue.splice(0, batch.length);
            }

            flushingErrors = false;
            return;
        }

        if (!nativeFetch) {
            flushingErrors = false;
            return;
        }

        nativeFetch(ERROR_API, {
            method: 'POST',
            mode: 'cors',
            headers: {
                'Content-Type': 'text/plain;charset=UTF-8',
                'X-Detection-Key': API_KEY
            },
            body: payload,
            keepalive: true
        }).then(function (response) {
            if (response.ok) {
                errorQueue.splice(0, batch.length);
            }
        }).catch(function () {
            // Ошибку самого сборщика не записываем.
        }).then(function () {
            flushingErrors = false;

            if (errorQueue.length && navigator.onLine) {
                flushErrors();
            }
        });
    }

    window.addEventListener('online', function () {
        if (!visitorId || !visitId) {
            initialize();
        } else {
            flushErrors();
        }
    });

    /*
     * JAVASCRIPT ERRORS
     */

    window.addEventListener('error', function (event) {
        if (event && event.target && event.target !== window) {
            var target = event.target;
            var resource = target.src || target.href || '';

            if (isMonitorUrl(resource)) return;

            recordError(
                'ResourceError',
                'Не удалось загрузить ресурс: ' + resource,
                {
                    tag: target.tagName || '',
                    request_url: resource
                }
            );

            return;
        }

        recordError(
            'JavaScriptError',
            event.message || 'JavaScript error',
            {
                file: event.filename || '',
                line: event.lineno || 0,
                column: event.colno || 0,
                stack: event.error && event.error.stack || ''
            }
        );
    }, true);

    window.addEventListener('unhandledrejection', function (event) {
        var reason = event.reason;

        recordError(
            'UnhandledRejection',
            reason && reason.message ? reason.message : String(reason),
            {
                stack: reason && reason.stack ? reason.stack : ''
            }
        );
    });

    /*
     * FETCH: HTTP-ОШИБКИ И СЕТЕВЫЕ ОТКАЗЫ
     */

    if (nativeFetch) {
        window.fetch = function (input, init) {
            var url = typeof input === 'string'
                ? input
                : (input && input.url) || '';

            var method = (init && init.method) ||
                (input && input.method) ||
                'GET';

            var promise = nativeFetch(input, init);

            if (isMonitorUrl(url)) {
                return promise;
            }

            return promise.then(function (response) {
                if (response.status >= 300) {
                    recordError(
                        'HttpError',
                        'HTTP ' + response.status + ' ' + response.statusText,
                        {
                            method: method,
                            status: response.status,
                            request_url: url,
                            response_url: response.url || ''
                        }
                    );
                }

                return response;
            }).catch(function (error) {
                recordError(
                    'NetworkError',
                    error && error.message || 'Fetch failed',
                    {
                        method: method,
                        request_url: url,
                        stack: error && error.stack || ''
                    }
                );

                throw error;
            });
        };
    }

    /*
     * XMLHttpRequest / AJAX
     */

    if (window.XMLHttpRequest) {
        var xhrOpen = XMLHttpRequest.prototype.open;
        var xhrSend = XMLHttpRequest.prototype.send;

        XMLHttpRequest.prototype.open = function (method, url) {
            this.__monitorMethod = method;
            this.__monitorUrl = url;

            return xhrOpen.apply(this, arguments);
        };

        XMLHttpRequest.prototype.send = function () {
            var xhr = this;

            if (!isMonitorUrl(xhr.__monitorUrl)) {
                xhr.addEventListener('loadend', function () {
                    if (xhr.status === 0 || xhr.status >= 300) {
                        recordError(
                            xhr.status ? 'HttpError' : 'NetworkError',
                            xhr.status
                                ? 'HTTP ' + xhr.status + ' ' + xhr.statusText
                                : 'XHR network error',
                            {
                                method: xhr.__monitorMethod || 'GET',
                                status: xhr.status,
                                request_url: xhr.__monitorUrl || ''
                            }
                        );
                    }
                });
            }

            return xhrSend.apply(this, arguments);
        };
    }

    /*
     * СОЗДАНИЕ ВИЗИТА
     */

    function sendStart() {
        if (!token || startingVisit || !navigator.onLine) return;

        startingVisit = true;

        var p = pageData();

        request({
            action: 'start',
            url: p.url,
            title: p.title,
            http_referer: String(previousUrl || '').slice(0, 4000)
        }).then(function (response) {
            if (!response || !response.ok) return null;
            return response.json();
        }).then(function (result) {
            if (!result || !result.visit_id) return;

            visitorId = Number(result.visitor_id || visitorId);
            visitId = Number(result.visit_id);

            ended = false;
            saveIdentifiers();
        }).catch(function () {
            // Ошибки собственного API не отправляем в сборщик.
        }).then(function () {
            startingVisit = false;
        });
    }

    /*
     * ИДЕНТИФИКАЦИЯ И ПРОВЕРКА PHP-ВИЗИТА
     */

    function identifyAndStart() {
        var info = parseBrowser(navigator.userAgent || '');
        var p = pageData();

        request({
            action: 'identify',
            browser: info.browser,
            os: info.os,
            device: info.device,
            url: p.url,
            title: p.title
        }).then(function (response) {
            if (!response || !response.ok) return null;
            return response.json();
        }).then(function (result) {
            if (!result || !result.token || !result.visitor_id) return;

            saveToken(result.token);

            visitorId = Number(result.visitor_id);
            visitId = 0;

            saveIdentifiers();
            sendStart();
        }).catch(function () {
            // Ошибки собственного API не отправляем в сборщик.
        }).then(function () {
            initializing = false;
        });
    }

    function initialize() {
        if (initializing || !navigator.onLine) return;

        initializing = true;

        var phpVisitorId = Number(getCookie('om_visitor_id') || 0);
        var phpVisitId = Number(getCookie('om_visit_id') || 0);

        /*
         * Если PHP init создал визит, проверяем его на сервере.
         * Не доверяем старым cookies без проверки URL.
         */
        if (token && phpVisitorId > 0 && phpVisitId > 0) {
            var p = pageData();

            request({
                action: 'resume',
                visit_id: phpVisitId,
                url: p.url,
                title: p.title
            }).then(function (response) {
                if (!response || !response.ok) return null;
                return response.json();
            }).then(function (result) {
                if (
                    result &&
                    result.ok &&
                    Number(result.visitor_id) === phpVisitorId &&
                    Number(result.visit_id) === phpVisitId
                ) {
                    visitorId = phpVisitorId;
                    visitId = phpVisitId;
                    ended = false;

                    saveIdentifiers();
                    return;
                }

                identifyAndStart();
            }).catch(function () {
                identifyAndStart();
            });

            return;
        }

        identifyAndStart();
    }

    /*
     * HEARTBEAT
     */

    function heartbeat() {
        var now = Date.now();

        var elapsed = Math.max(
            0,
            Math.min(30, Math.round((now - lastTick) / 1000))
        );

        lastTick = now;

        if (!document.hidden && (now - lastInteraction) <= ACTIVE_WINDOW_MS) {
            pendingActive += elapsed;
        }

        if (!visitId || ended) return;

        flushErrors();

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

    /*
     * ЗАВЕРШЕНИЕ ВИЗИТА
     */

    function finish() {
        if (ended) return;

        ended = true;

        if (!visitId) return;

        var now = Date.now();

        var elapsed = Math.max(
            0,
            Math.min(30, Math.round((now - lastTick) / 1000))
        );

        if (!document.hidden && (now - lastInteraction) <= ACTIVE_WINDOW_MS) {
            pendingActive += elapsed;
        }

        flushErrors();

        var p = pageData();

        request({
            action: 'end',
            visit_id: visitId,
            active_seconds: Math.min(60, pendingActive),
            url: p.url,
            title: p.title
        }, true);

        pendingActive = 0;
    }

    /*
     * СОБЫТИЯ СТРАНИЦЫ
     */

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            heartbeat();
        } else {
            interaction();
            flushErrors();
        }
    });

    window.addEventListener('pagehide', finish);
    window.addEventListener('beforeunload', finish);

    /*
     * ЗАПУСК
     */

    initialize();

    window.setInterval(heartbeat, HEARTBEAT_MS);

    /*
     * ИНТЕРФЕЙС ДЛЯ SPA
     */

    window.MonitorTracker = {
        pageChanged: function () {
            var oldUrl = location.href;

            finish();

            previousUrl = oldUrl;

            visitId = 0;
            pendingActive = 0;
            ended = false;
            startingVisit = false;

            lastTick = Date.now();
            lastInteraction = Date.now();

            saveIdentifiers();

            if (visitorId && token) {
                sendStart();
            } else {
                initialize();
            }
        },

        error: function (message, details) {
            recordError('CustomError', message, details || {});
        },

        flushErrors: flushErrors,

        getIds: function () {
            return {
                visitor_id: visitorId,
                visit_id: visitId
            };
        }
    };

})();