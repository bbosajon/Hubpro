<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Mail\TestEmailSender;
use App\Support\PublicUrlGuard;
use App\Traits\ConnectionTestCheckTrait;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

class MailService
{
    use ConnectionTestCheckTrait;

    public const CHECK_HOST = 'host';

    public const CHECK_SECURE_CONNECTION = 'secure_connection';

    public const CHECK_LOGIN = 'login';

    public const ALLOWED_SMTP_PORTS = [25, 465, 587, 2525];

    private const IMPLICIT_TLS_PORT = 465;

    private const ENCRYPTION_VALUES = ['tls', 'ssl', 'starttls'];

    private const AUTHENTICATION_FAILURE_CODES = [504, 530, 534, 535];

    /** @return array{sent: bool, error: ?string} */
    public function sendTestMail(string $email): array
    {
        try {
            Mail::to($email)->send(new TestEmailSender);

            return ['sent' => true, 'error' => null];
        } catch (Exception $exception) {
            Log::error('Test email could not be sent', ['exception' => $exception]);

            return ['sent' => false, 'error' => translate('The test email could not be sent')];
        }
    }

    public function sendContactReply(string $email, string $companyName, string $subject, string $body, ?string $language = null): bool
    {
        return useContentLanguage($language, function () use ($email, $companyName, $subject, $body): bool {
            try {
                Mail::send('email-templates.customer-message', ['body' => $body], function ($message) use ($email, $companyName, $subject): void {
                    $message->to($email, $companyName)->subject($subject);
                });

                return true;
            } catch (Throwable) {
                return false;
            }
        });
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testSmtpConnection(string $host, int $port, string $encryption, string $username, string $password): array
    {
        $isEncryptionExpected = in_array(strtolower(trim($encryption)), self::ENCRYPTION_VALUES, true) || $port === self::IMPLICIT_TLS_PORT;

        if (! in_array($port, self::ALLOWED_SMTP_PORTS, true)) {
            return $this->smtpTestResult(reason: ConnectionTestOutcome::REASON_PORT_NOT_ALLOWED, failedCheck: self::CHECK_HOST);
        }

        $addresses = PublicUrlGuard::vettedHostAddresses(host: $host);

        if ($addresses === []) {
            return $this->smtpTestResult(reason: ConnectionTestOutcome::REASON_HOST_NOT_ALLOWED, failedCheck: self::CHECK_HOST);
        }

        $transport = $this->createSmtpTransport(host: trim($host), address: $addresses[0], port: $port);
        $transport->setUsername($username);
        $transport->setPassword($password);
        $transport->setRequireTls($isEncryptionExpected);

        try {
            $transport->start();
            $transport->stop();
        } catch (TransportExceptionInterface $exception) {
            $reason = $this->smtpFailureReason(exception: $exception);

            return $this->smtpTestResult(reason: $reason, failedCheck: $this->smtpFailedCheck(reason: $reason));
        }

        return $this->smtpTestResult(reason: null, failedCheck: null, isEncrypted: $isEncryptionExpected);
    }

    protected function createSmtpTransport(string $host, string $address, int $port): EsmtpTransport
    {
        $transport = new EsmtpTransport(host: $address, port: $port, tls: $port === self::IMPLICIT_TLS_PORT ? true : null);
        $stream = $transport->getStream();

        if ($stream instanceof SocketStream) {
            $stream->setTimeout(ConnectionTestOutcome::REQUEST_TIMEOUT_SECONDS);
            $stream->setStreamOptions(['ssl' => ['peer_name' => $host]]);
        }

        return $transport;
    }

    private function smtpFailureReason(TransportExceptionInterface $exception): string
    {
        $message = strtolower($exception->getMessage());

        if (in_array((int) $exception->getCode(), self::AUTHENTICATION_FAILURE_CODES, true) || str_contains($message, 'failed to authenticate')) {
            return ConnectionTestOutcome::REASON_INVALID_CREDENTIALS;
        }

        if (str_contains($message, 'ssl') || str_contains($message, 'tls') || str_contains($message, 'certificate') || str_contains($message, 'crypto') || str_contains($message, 'closed unexpectedly')) {
            return ConnectionTestOutcome::REASON_ENCRYPTION_FAILED;
        }

        if (str_contains($message, 'timed out')) {
            return ConnectionTestOutcome::REASON_TIMEOUT;
        }

        if (str_contains($message, 'could not be established')) {
            return ConnectionTestOutcome::REASON_HOST_UNREACHABLE;
        }

        return ConnectionTestOutcome::REASON_UNKNOWN;
    }

    private function smtpFailedCheck(string $reason): string
    {
        return match ($reason) {
            ConnectionTestOutcome::REASON_INVALID_CREDENTIALS => self::CHECK_LOGIN,
            ConnectionTestOutcome::REASON_ENCRYPTION_FAILED => self::CHECK_SECURE_CONNECTION,
            ConnectionTestOutcome::REASON_UNKNOWN => self::CHECK_LOGIN,
            default => self::CHECK_HOST,
        };
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function smtpTestResult(?string $reason, ?string $failedCheck, bool $isEncrypted = true): array
    {
        $result = $this->orderedConnectionTestResult(
            checkOrder: [self::CHECK_HOST, self::CHECK_SECURE_CONNECTION, self::CHECK_LOGIN],
            reason: $reason,
            failedCheck: $failedCheck,
        );

        if ($reason === null && ! $isEncrypted) {
            $result['checks'][self::CHECK_SECURE_CONNECTION] = ConnectionTestOutcome::STATE_WARNING;
        }

        return $result;
    }
}
