    <style>
        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 100 900;
            font-display: swap;
            src: url({{dynamicAsset('public/assets/front-end/fonts/Inter/UcC73FwrK3iLTeHuS_fvQtMwCp50KnMa2JL7SUc.woff2')}}) format('woff2');
            unicode-range: U+0460-052F, U+1C80-1C88, U+20B4, U+2DE0-2DFF, U+A640-A69F, U+FE2E-FE2F;
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 100 900;
            font-display: swap;
            src: url({{dynamicAsset('public/assets/front-end/fonts/Inter/UcC73FwrK3iLTeHuS_fvQtMwCp50KnMa0ZL7SUc.woff')}}) format('woff2');
            unicode-range: U+0301, U+0400-045F, U+0490-0491, U+04B0-04B1, U+2116;
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 100 900;
            font-display: swap;
            src: url({{dynamicAsset('public/assets/front-end/fonts/Inter/UcC73FwrK3iLTeHuS_fvQtMwCp50KnMa2ZL7SUc.woff')}}) format('woff2');
            unicode-range: U+1F00-1FFF;
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 100 900;
            font-display: swap;
            src: url({{dynamicAsset('public/assets/front-end/fonts/Inter/UcC73FwrK3iLTeHuS_fvQtMwCp50KnMa1pL7SUc.woff')}}) format('woff2');
            unicode-range: U+0370-0377, U+037A-037F, U+0384-038A, U+038C, U+038E-03A1, U+03A3-03FF;
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 100 900;
            font-display: swap;
            src: url({{dynamicAsset('public/assets/front-end/fonts/Inter/UcC73FwrK3iLTeHuS_fvQtMwCp50KnMa2pL7SUc.woff')}}) format('woff2');
            unicode-range: U+0102-0103, U+0110-0111, U+0128-0129, U+0168-0169, U+01A0-01A1, U+01AF-01B0, U+0300-0301, U+0303-0304, U+0308-0309, U+0323, U+0329, U+1EA0-1EF9, U+20AB;
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 100 900;
            font-display: swap;
            src: url({{dynamicAsset('public/assets/front-end/fonts/Inter/UcC73FwrK3iLTeHuS_fvQtMwCp50KnMa25L7SUc.woff')}}) format('woff2');
            unicode-range: U+0100-02AF, U+0304, U+0308, U+0329, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C0, U+2113, U+2C60-2C7F, U+A720-A7FF;
        }

        @font-face {
            font-family: 'Inter';
            font-style: normal;
            font-weight: 100 900;
            font-display: swap;
            src: url({{dynamicAsset('public/assets/front-end/fonts/Inter/UcC73FwrK3iLTeHuS_fvQtMwCp50KnMa1ZL7.woff')}}) format('woff2');
            unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+2074, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD;
        }

        * {
            margin: 0;
            padding: 0;
            line-height: 1.6;
            font-family: "Inter", sans-serif;
            color: #7F8185;
        }

        .ltr {
            direction: ltr;
        }

        .rtl {
            direction: rtl;
        }

        body {
            font-size: 9px !important;
            font-family: "Inter", sans-serif;
            font-optical-sizing: auto;
            font-weight: < style weight >;
            font-style: normal;
            font-variation-settings: "slnt" 0;
            color: #7F8185;
        }

        .main-content {
            padding: 0 20px 20px;
            width: 595px;
            margin: 0 auto;

        }

        .footer {
            position: fixed;
            bottom: 0;
            left: 0;
            width: 100%;
            background-color: #FAFAFA;
            text-align: center;
            padding: 10px;
        }

        .invoice-end-note {
            position: fixed;
            bottom: 0;
        }

        img {
            max-width: 100%;
        }

        .logo {
            margin-bottom: 5px;
            object-fit: contain;
            width: 80px;
            height: auto;
        }

        .text-center {
            text-align: center;
        }

        .text-left {
            text-align: {{$direction === "rtl" ? 'right' : 'left'}}   !important;
        }

        .text-right {
            text-align: {{$direction === "rtl" ? 'left' : 'right'}}   !important;
        }

        table th.text-right {
            text-align: {{$direction === "rtl" ? 'left' : 'right'}}   !important;
        }

        .ml-auto {
            margin- {{ $direction === "rtl" ? 'left' : 'right' }}: auto !important;
        }

        .text-dark, h1, h2, h3, h4, h5, h6, .table thead th {
            color: #303030 !important;
        }

        .text-body {
            color: #7F8185 !important;
        }

        h1 {
            font-weight: 700 !important;
        }

        h2, h3, h4, h5, h6 {
            font-weight: 600 !important;
        }

        strong, .fw-bold {
            font-weight: {{ in_array($lang, ['bn', 'bd'], true) ? '700' : 'bold' }};
        }

        .table thead th, .fw-semibold {
            font-weight: 600 !important;
        }

        .fw-medium {
            font-weight: 500 !important;
        }

        .fw-normal {
            font-weight: 400 !important;
        }

        .fs-20 {
            font-size: 20px !important;
        }

        h4, .fs-11 {
            font-size: 11px !important;
        }

        h5, .table thead th, .fs-10 {
            font-size: 10px !important;
        }

        .fs-9 {
            font-size: 9px !important;
        }

        h6, p, td {
            font-size: 9px !important;
        }

        .text-nowrap {
            white-space: nowrap;
        }

        .border-dashed-top {
            border-top: 1px dashed #D7DAE0;
            display: block;
            width: 100%;
            margin-left: 8px;
            margin-right: 8px;
        }

        .border {
            border: 1px solid #D7DAE0;
        }

        .border-bottom {
            border-bottom: 1px solid #D7DAE0;
        }

        .border-left {
            border-left: 1px solid #D7DAE0;
        }

        .border-right {
            border-right: 1px solid #D7DAE0;
        }

        .rounded {
            border-radius: 5px !important;
        }

        .m-0 {
            margin: 0;
        }

        .m-1 {
            margin: 4px;
        }

        .m-2 {
            margin: 8px;
        }

        .m-3 {
            margin: 16px;
        }

        .m-4 {
            margin: 24px;
        }

        .mt-0 {
            margin-top: 0;
        }

        .mt-1 {
            margin-top: 4px;
        }

        .mt-2 {
            margin-top: 8px;
        }

        .mt-3 {
            margin-top: 16px;
        }

        .mt-4 {
            margin-top: 24px;
        }

        .mb-0 {
            margin-bottom: 0;
        }

        .mb-1 {
            margin-bottom: 4px;
        }

        .mb-2 {
            margin-bottom: 8px;
        }

        .mb-3 {
            margin-bottom: 16px;
        }

        .mb-4 {
            margin-bottom: 24px;
        }

        .mb-30 {
            margin-bottom: 30px;
        }

        .p-0 {
            padding: 0;
        }

        .p-1 {
            padding: 4px;
        }

        .p-2 {
            padding: 8px;
        }

        .p-3 {
            padding: 16px;
        }

        .p-4 {
            padding: 24px;
        }

        .pt-0 {
            padding-top: 0;
        }

        .pt-1 {
            padding-top: 4px;
        }

        .pt-2 {
            padding-top: 8px;
        }

        .pt-3 {
            padding-top: 16px;
        }

        .pt-4 {
            padding-top: 24px;
        }

        .pb-0 {
            padding-bottom: 0;
        }

        .pb-1 {
            padding-bottom: 4px;
        }

        .pb-2 {
            padding-bottom: 8px;
        }

        .pb-3 {
            padding-bottom: 16px;
        }

        .pb-4 {
            padding-bottom: 24px;
        }

        .px-0 {
            padding-left: 0;
            padding-right: 0;
        }

        .px-1 {
            padding-left: 4px;
            padding-right: 4px;
        }

        .px-2 {
            padding-left: 8px;
            padding-right: 8px;
        }

        .px-3 {
            padding-left: 16px;
            padding-right: 16px;
        }

        .w-100 {
            width: 100% !important;
        }

        .table {
            width: 100%;
            border-collapse: collapse;
            table-layout: auto;
        }

        .table thead th {
            background-color: #F9FAFC;
        }

        .vertical-align-top {
            vertical-align: top
        }

        .text-success {
            color: #04BB7B !important;
        }

        .text-danger {
            color: #FF4040 !important;
        }

        .note {
            background-color: rgba(60, 118, 241, 0.05);
            color: #303030;
            padding: 5px;
            border-radius: 5px;
        }

        td, th {
            white-space: normal;
            word-break: break-word;
        }


        @media print {
            body {
                font-size: 9px !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .table {
                width: 100%;
                border-collapse: collapse;
                table-layout: fixed;
            }

            tr {
                page-break-inside: avoid;
                break-inside: avoid;
            }

            thead {
                display: table-header-group;
            }

            tbody {
                display: table-row-group;
            }

            td,
            th {
                white-space: normal;
                word-wrap: break-word;
                font-size: 9px !important;
                line-height: 1.4 !important;
            }

            table th {
                font-size: 10px !important;
            }

            table td {
                font-size: 9px !important;
            }

            .invoice-end-note {
                page-break-inside: avoid;
                break-inside: avoid;
            }

        }
    </style>
