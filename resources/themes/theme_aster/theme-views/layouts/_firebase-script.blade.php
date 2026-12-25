@php($fcmCredentials = getWebConfig('fcm_credentials'))
<span id="Firebase_Configuration_Config" data-api-key="{{ $fcmCredentials['apiKey'] ?? '' }}"
      data-auth-domain="{{ $fcmCredentials['authDomain'] ?? '' }}"
      data-project-id="{{ $fcmCredentials['projectId'] ?? '' }}"
      data-storage-bucket="{{ $fcmCredentials['storageBucket'] ?? '' }}"
      data-messaging-sender-id="{{ $fcmCredentials['messagingSenderId'] ?? '' }}"
      data-app-id="{{ $fcmCredentials['appId'] ?? '' }}"
      data-measurement-id="{{ $fcmCredentials['measurementId'] ?? '' }}"
      data-csrf-token="{{ csrf_token() }}"
      data-route="{{ route('system.subscribe-to-topic') }}"
      data-default-language="{{ getSystemDefaultLanguage() }}"
      data-language-codes="{{ json_encode(getStoredLanguageCodes()) }}"
      data-active-languages="{{ json_encode(getActiveLanguageCodes()) }}"
      data-content-languages="{{ json_encode(getContentLanguages()) }}"
      data-language-iso-codes="{{ json_encode(getStoredLanguageIsoCodes()) }}"
      data-language-state-route="{{ route('system.language-state') }}"
      data-recaptcha-store="{{ route('g-recaptcha-response-store') }}"
      data-favicon="{{ $web_config['fav_icon']['path'] }}"
      data-firebase-service-worker-file="{{ dynamicAsset(path: 'firebase-messaging-sw.js') }}"
      data-firebase-service-worker-scope="{{ dynamicAsset(path: 'firebase-cloud-messaging-push-scope') }}"
      data-in-page-popup="1"
      data-close-label="{{ translate('Close') }}"
>
</span>
<link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/backend/libs/firebase/fcm-popup.css') }}">

@if(isset($fcmCredentials['apiKey']) && !empty($fcmCredentials['apiKey']))
    <script src="{{ 'https://www.gstatic.com/firebasejs/10.14.1/firebase-app-compat.js' }}" defer></script>
    <script src="{{ 'https://www.gstatic.com/firebasejs/10.14.1/firebase-auth-compat.js' }}" defer></script>
    <script src="{{ 'https://www.gstatic.com/firebasejs/10.14.1/firebase-messaging-compat.js' }}" defer></script>
    <script src="{{ dynamicAsset(path: 'public/assets/backend/libs/firebase/firebase-init.js') }}" defer></script>
    <script src="{{ dynamicAsset(path: 'public/assets/backend/libs/firebase/firebase-auth.js') }}" defer></script>
    <script src="{{ dynamicAsset(path: 'public/assets/modules/auction/js/auction-notification-listener.js') }}" defer></script>

    <script>
        (function () {
            const topics = {!! json_encode(getFCMTopicListToSubscribe()) !!};
            const startFcmSubscription = function () {
                if (typeof subscribeToNotificationTopics !== 'function') {
                    return;
                }
                try { subscribeToNotificationTopics(topics); } catch (e) { console.warn(e); }
            };
            if (document.readyState === 'complete') {
                setTimeout(startFcmSubscription, 0);
            } else {
                window.addEventListener('load', function () { setTimeout(startFcmSubscription, 0); });
            }
        })();
    </script>
    <script>
    (function () {
        document.addEventListener('submit', function (e) {
            var form = e.target.closest ? e.target.closest('form.js-logout-form') : null;
            if (!form) return;
            if (typeof clearFcmToken !== 'function') return;
            e.preventDefault();
            clearFcmToken().finally(function () {
                form.submit();
            });
        });
    })();
    </script>
@endif
<script src="{{ dynamicAsset(path: 'public/assets/backend/libs/firebase/language-sync.js') }}" defer></script>
