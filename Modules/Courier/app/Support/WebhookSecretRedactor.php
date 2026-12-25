<?php

namespace Modules\Courier\app\Support;

class WebhookSecretRedactor
{
    public const REDACTED_MARKER = '[redacted]';

    public const SECRET_HEADERS = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'x-api-key',
        'x-pathao-signature',
        'x-pathao-merchant-webhook-integration-secret',
        'x-delhivery-token',
        'x-csrf-token',
        'x-xsrf-token',
    ];

    public const SECRET_HEADER_PATTERN = '/token|secret|signature|authorization|api[-_]?key|cookie/i';

    public const SECRET_FIELDS = [
        'token',
        'api_key',
        'key',
        'secret',
        'signature',
        'password',
        'access_token',
        'api_secret',
        'client_secret',
        'webhook_token',
        'webhook_secret',
    ];

    public function redactHeaders(array $headers): array
    {
        foreach ($headers as $name => $values) {
            if ($this->isSecretHeader(name: (string) $name)) {
                $headers[$name] = $this->redactValue(value: $values);
            }
        }

        return $headers;
    }

    public function redactFields(array $fields): array
    {
        foreach ($fields as $name => $value) {
            if ($this->isSecretField(name: (string) $name)) {
                $fields[$name] = $this->redactValue(value: $value);
            } elseif (is_array($value)) {
                $fields[$name] = $this->redactFields(fields: $value);
            }
        }

        return $fields;
    }

    private function isSecretHeader(string $name): bool
    {
        return in_array($this->normalizeName(name: $name), $this->normalizeNames(names: self::SECRET_HEADERS), true)
            || preg_match(self::SECRET_HEADER_PATTERN, $name) === 1
            || $this->isSecretField(name: $name);
    }

    private function isSecretField(string $name): bool
    {
        return in_array($this->normalizeName(name: $name), $this->normalizeNames(names: self::SECRET_FIELDS), true);
    }

    private function redactValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->redactValue(value: $item), $value);
        }

        return $value === null || $value === '' ? $value : self::REDACTED_MARKER;
    }

    private function normalizeNames(array $names): array
    {
        return array_map(fn (string $name): string => $this->normalizeName(name: $name), $names);
    }

    private function normalizeName(string $name): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $name));
    }
}
