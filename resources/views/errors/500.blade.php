<!DOCTYPE html>
<html lang="en" dir="ltr">

<head>
    <meta charset="utf-8">
    <title>Something went wrong</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <style>
        :root {
            --error-primary: #1455AC;
            --error-primary-soft: #dbe7f7;
            --error-tint: #eef4fb;
            --error-title: #1f2a37;
            --error-text: #5b6777;
            --error-border: #d9e0ea;
            --error-spark: #f5a524;
            --error-surface: #ffffff;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 32px 16px;
            background: var(--error-surface);
            color: var(--error-text);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, "Noto Sans", sans-serif;
            font-size: 16px;
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
        }

        .error-content {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 24px;
            width: 100%;
            max-width: 480px;
            text-align: center;
        }

        .error-illustration {
            display: block;
            width: 100%;
            max-width: 340px;
            height: auto;
        }

        .error-code {
            display: inline-block;
            margin-bottom: 14px;
            padding: 4px 12px;
            border-radius: 999px;
            background: var(--error-primary-soft);
            color: var(--error-primary);
            font-size: 13px;
            font-weight: 600;
        }

        .error-title {
            margin: 0 0 12px;
            color: var(--error-title);
            font-size: 28px;
            font-weight: 700;
            line-height: 1.2;
        }

        .error-description {
            margin: 0 0 28px;
        }

        .error-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 12px;
        }

        .error-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 44px;
            padding: 10px 24px;
            border: 1px solid var(--error-primary);
            border-radius: 10px;
            background: var(--error-primary);
            color: #ffffff;
            font-weight: 600;
            text-decoration: none;
            transition: opacity .2s ease;
        }

        .error-button:hover {
            opacity: .9;
        }

        .error-button:focus-visible {
            outline: 3px solid var(--error-primary);
            outline-offset: 2px;
        }

        .error-button svg {
            width: 18px;
            height: 18px;
        }

        .error-button-secondary {
            border-color: var(--error-border);
            background: var(--error-surface);
            color: var(--error-title);
        }

        .error-sparks {
            animation: error-spark-flicker 1.6s ease-in-out infinite;
        }

        @keyframes error-spark-flicker {
            0%,
            100% {
                opacity: 1;
            }

            50% {
                opacity: .25;
            }
        }

        @media (min-width: 900px) {
            .error-content {
                flex-direction: row-reverse;
                justify-content: space-between;
                gap: 64px;
                max-width: 960px;
                text-align: left;
            }

            .error-illustration {
                flex: 0 0 460px;
                max-width: 460px;
            }

            .error-title {
                font-size: 40px;
            }

            .error-description {
                font-size: 18px;
            }

            .error-actions {
                justify-content: flex-start;
            }
        }

        @media (max-width: 575px) {
            .error-title {
                font-size: 24px;
            }

            .error-actions {
                width: 100%;
            }

            .error-button {
                width: 100%;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .error-button {
                transition: none;
            }

            .error-sparks {
                animation: none;
            }
        }
    </style>
</head>

<body>

<main class="error-content">
    <svg class="error-illustration" viewBox="0 0 480 390" role="img" aria-label="A shop with its power cord unplugged">
        <circle cx="240" cy="180" r="165" fill="var(--error-tint)"/>
        <path d="M44 66a14 14 0 0 1 27-5 11 11 0 0 1 13 11 10 10 0 0 1-3 19H46a13 13 0 0 1-2-25z" fill="var(--error-tint)"/>
        <path d="M398 52a12 12 0 0 1 23-4 9 9 0 0 1 11 9 8 8 0 0 1-2 16h-30a11 11 0 0 1-2-21z" fill="var(--error-tint)"/>

        <rect x="134" y="150" width="212" height="172" fill="#ffffff" stroke="var(--error-border)" stroke-width="2"/>

        <g transform="rotate(-5 240 88)">
            <path d="M190 112v-10M290 112v-10" stroke="var(--error-title)" stroke-width="3" stroke-linecap="round"/>
            <rect x="168" y="62" width="144" height="42" rx="8" fill="var(--error-title)"/>
            <text x="240" y="93" fill="#ffffff" font-size="28" font-weight="700" text-anchor="middle" letter-spacing="2">500</text>
        </g>

        <path d="M120 112h40v44a20 20 0 0 1-40 0z" fill="var(--error-primary)"/>
        <path d="M160 112h40v44a20 20 0 0 1-40 0z" fill="var(--error-primary-soft)"/>
        <path d="M200 112h40v44a20 20 0 0 1-40 0z" fill="var(--error-primary)"/>
        <path d="M240 112h40v44a20 20 0 0 1-40 0z" fill="var(--error-primary-soft)"/>
        <path d="M280 112h40v44a20 20 0 0 1-40 0z" fill="var(--error-primary)"/>
        <path d="M320 112h40v44a20 20 0 0 1-40 0z" fill="var(--error-primary-soft)"/>

        <rect x="154" y="206" width="70" height="116" rx="4" fill="var(--error-primary-soft)"/>
        <rect x="164" y="218" width="50" height="46" rx="3" fill="#ffffff"/>
        <circle cx="212" cy="282" r="4" fill="var(--error-primary)"/>

        <rect x="244" y="206" width="84" height="66" rx="4" fill="var(--error-tint)" stroke="var(--error-border)" stroke-width="2"/>
        <path d="M258 258l24-38M276 258l24-38" stroke="#ffffff" stroke-width="6" stroke-linecap="round"/>

        <rect x="48" y="320" width="422" height="4" rx="2" fill="var(--error-border)"/>

        <rect x="451" y="290" width="5" height="32" fill="var(--error-border)"/>
        <rect x="432" y="262" width="26" height="40" rx="5" fill="var(--error-title)"/>
        <path d="M134 300C92 300 66 354 118 354h82M280 354h120c36 0 45-22 45-52" fill="none" stroke="var(--error-title)" stroke-width="4" stroke-linecap="round"/>

        <rect x="198" y="342" width="24" height="24" rx="5" fill="var(--error-title)"/>
        <rect x="222" y="347" width="11" height="4" rx="1" fill="var(--error-title)"/>
        <rect x="222" y="357" width="11" height="4" rx="1" fill="var(--error-title)"/>
        <rect x="258" y="342" width="24" height="24" rx="5" fill="var(--error-primary)"/>
        <rect x="258" y="347" width="8" height="4" fill="#ffffff"/>
        <rect x="258" y="357" width="8" height="4" fill="#ffffff"/>

        <g class="error-sparks" stroke="var(--error-spark)" stroke-width="3" stroke-linecap="round">
            <path d="M246 336v-12M234 340l-7-9M258 340l7-9"/>
        </g>
    </svg>

    <div>
        <span class="error-code">Error 500</span>

        <h1 class="error-title">Something went wrong</h1>

        <p class="error-description">
            We are sorry, we could not complete your request. Please try again in a few minutes.
        </p>

        <div class="error-actions">
            @if (request()->isMethodSafe())
                <a class="error-button" href="">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 12a9 9 0 1 1-2.64-6.36"/>
                        <path d="M21 3v6h-6"/>
                    </svg>
                    Reload now
                </a>
            @endif

            <a class="error-button error-button-secondary" href="{{ url('/') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M3 11l9-8 9 8"/>
                    <path d="M5 10v10h14V10"/>
                    <path d="M10 20v-6h4v6"/>
                </svg>
                Home
            </a>
        </div>
    </div>
</main>

</body>

</html>
