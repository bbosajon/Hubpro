"use strict";

(function () {
    const params = new URLSearchParams(window.location.hash.slice(1));
    const kind = params.get('kind');
    const key = params.get('key') || '';
    const nonce = params.get('nonce') || '';
    const mapSettleDelay = 4000;

    history.replaceState(null, '', window.location.pathname);

    function send(ok, token) {
        window.parent.postMessage({connectionProbe: nonce, ok: ok, token: token || ''}, window.location.origin);
    }

    function loadScript(source, onLoad) {
        const script = document.createElement('script');
        script.src = source;
        script.onerror = function () {
            send(false);
        };

        if (onLoad) {
            script.onload = onLoad;
        }

        document.body.appendChild(script);
    }

    if (key === '' || nonce === '') {
        send(false);

        return;
    }

    if (kind === 'maps') {
        window.gm_authFailure = function () {
            send(false);
        };
        window.connectionProbeReady = function () {
            try {
                new google.maps.Map(document.getElementById('connection-probe-target'), {center: {lat: 0, lng: 0}, zoom: 1});
                setTimeout(function () {
                    send(true);
                }, mapSettleDelay);
            } catch (error) {
                send(false);
            }
        };
        loadScript('https://maps.googleapis.com/maps/api/js?callback=connectionProbeReady&key=' + encodeURIComponent(key));

        return;
    }

    if (kind === 'recaptcha') {
        loadScript('https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent(key), function () {
            grecaptcha.ready(function () {
                try {
                    grecaptcha.execute(key, {action: 'connection_test'}).then(function (token) {
                        send(!!token, token);
                    }, function () {
                        send(false);
                    });
                } catch (error) {
                    send(false);
                }
            });
        });

        return;
    }

    send(false);
})();
