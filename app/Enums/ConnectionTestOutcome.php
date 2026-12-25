<?php

namespace App\Enums;

enum ConnectionTestOutcome
{
    const REASON_INVALID_CREDENTIALS = 'invalid_credentials';

    const REASON_INVALID_FORMAT = 'invalid_format';

    const REASON_HOST_NOT_ALLOWED = 'host_not_allowed';

    const REASON_PORT_NOT_ALLOWED = 'port_not_allowed';

    const REASON_HOST_UNREACHABLE = 'host_unreachable';

    const REASON_TIMEOUT = 'timeout';

    const REASON_ENCRYPTION_FAILED = 'encryption_failed';

    const REASON_PERMISSION_DENIED = 'permission_denied';

    const REASON_API_DISABLED = 'api_disabled';

    const REASON_KEY_RESTRICTED = 'key_restricted';

    const REASON_NOT_FOUND = 'not_found';

    const REASON_REGION_MISMATCH = 'region_mismatch';

    const REASON_QUOTA_EXCEEDED = 'quota_exceeded';

    const REASON_PROVIDER_UNAVAILABLE = 'provider_unavailable';

    const REASON_MODE_MISMATCH = 'mode_mismatch';

    const REASON_KEY_FILE_MISSING = 'key_file_missing';

    const REASON_SITE_KEY_REJECTED = 'site_key_rejected';

    const REASON_KEY_PAIR_MISMATCH = 'key_pair_mismatch';

    const REASON_UNKNOWN = 'unknown';

    const STATE_PASSED = 'passed';

    const STATE_FAILED = 'failed';

    const STATE_WARNING = 'warning';

    const STATE_NOT_CHECKED = 'not_checked';

    const CONNECT_TIMEOUT_SECONDS = 3;

    const REQUEST_TIMEOUT_SECONDS = 10;
}
