<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Transport;

use RuntimeException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;
use Throwable;

final class Transport
{
    private const MAX_PACKAGE_BYTES = 128 * 1024 * 1024;
    private const MAX_RESPONSE_BYTES = 1024 * 1024;

    /** The temporary archive exists only for the lifetime of the callback. */
    public function download(#[\SensitiveParameter] string $url, callable $consume): mixed
    {
        $dir = sys_get_temp_dir() . '/joomchecker-' . bin2hex(random_bytes(16));
        if (!@mkdir($dir, 0700)) {
            throw new RuntimeException('Could not create download directory.');
        }
        $path = $dir . '/package.zip';
        try {
            $output = @fopen($path, 'xb');
            if (!$output) {
                throw new RuntimeException('Could not create download file.');
            }
            try {
                $this->request($url, null, $output);
            } finally {
                fclose($output);
            }

            return $consume($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($dir);
        }
    }

    public function post(#[\SensitiveParameter] string $url, string $json): void
    {
        $this->request($url, $json, null);
    }

    /** @param resource|null $output */
    private function request(#[\SensitiveParameter] string $url, ?string $json, $output): void
    {
        $report = $json !== null;
        $endpoint = new Endpoint($url);
        $auth = $this->authorization($report);
        if (!$report && $auth && !$endpoint->listed($this->env('TRUSTED_HOSTS'))) {
            throw new RuntimeException('Set JOOMCHECKER_TRUSTED_HOSTS to authorize the package host.');
        }
        $private = $endpoint->listed($this->env('PRIVATE_HOSTS'));

        for ($hop = 0; ; ++$hop) {
            $curl = curl_init();
            $received = 0;
            $oversized = false;
            $options = [
                CURLOPT_URL => $url,
                CURLOPT_PROXY => '', // A proxy could resolve a different address.
                CURLOPT_RESOLVE => $endpoint->resolve($private),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_USERAGENT => 'JoomChecker',
                CURLOPT_HTTPHEADER => $report
                    ? [...$auth, 'Content-Type: application/json', 'Expect:']
                    : $auth,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use ($output, &$received, &$oversized): int {
                    $store = $output && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200;
                    $received += strlen($bytes);
                    if ($received > ($store ? self::MAX_PACKAGE_BYTES : self::MAX_RESPONSE_BYTES)) {
                        $oversized = true;
                        return 0;
                    }

                    return $store ? (int) fwrite($output, $bytes) : strlen($bytes);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $options[CURLOPT_PROTOCOLS_STR] = 'https';
            } else {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            if ($caFile = $this->env('CA_FILE')) {
                $options[CURLOPT_CAINFO] = $caFile;
            }
            if ($report) {
                $options[CURLOPT_POSTFIELDS] = $json;
            }
            if (!curl_setopt_array($curl, $options) || curl_exec($curl) === false) {
                throw new RuntimeException($oversized
                    ? 'HTTPS response exceeded the size limit.'
                    : 'HTTPS transfer failed. ' . curl_strerror(curl_errno($curl)));
            }
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($report ? ($status >= 200 && $status < 300) : $status === 200) {
                return;
            }

            // Follow ordinary download redirects. Reports never move to another URL.
            $next = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            if ($report || $hop >= 5 || !$next || !in_array($status, [301, 302, 303, 307, 308], true)) {
                throw new RuntimeException("Unexpected HTTPS response (HTTP $status).");
            }
            $url = $next;
            $previous = $endpoint;
            $endpoint = new Endpoint($url);
            if ($endpoint->authority !== $previous->authority) {
                $auth = [];
                $private = false;
            }
        }
    }

    private function authorization(bool $report): array
    {
        $prefix = $report ? 'REPORT' : 'AUTH';
        $token = $this->env($report ? 'REPORT_TOKEN' : 'TOKEN');
        if ($token === '') {
            return [];
        }

        $header = $this->env($prefix . '_HEADER') ?: 'Authorization';
        $scheme = $this->env($prefix . '_SCHEME', strtolower($header) === 'authorization' ? 'Bearer' : '');
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9-]*$/D', $header)
            || preg_match('/^(?:proxy-.*|host|content-.*|transfer-encoding|connection|expect|te|trailer|upgrade)$/iD', $header)
            || ($scheme !== '' && !preg_match('/^[a-zA-Z][a-zA-Z0-9.-]*$/D', $scheme))
            || preg_match('/[\x00-\x1f\x7f]/', $token)) {
            throw new RuntimeException('Invalid HTTPS authentication header, scheme or token.');
        }

        return [$header . ': ' . ($scheme !== '' ? $scheme . ' ' : '') . $token];
    }

    public function email(string $to, string $json): void
    {
        $dsn = $this->env('MAILER_DSN');
        $from = $this->env('MAIL_FROM');
        if (!$dsn || !$from) {
            throw new RuntimeException('Email delivery needs JOOMCHECKER_MAILER_DSN and JOOMCHECKER_MAIL_FROM.');
        }
        if (!preg_match('~^smtps?://[^/?#\s]+/?$~D', $dsn)) {
            throw new RuntimeException('Use an smtp:// or smtps:// DSN without path or query options.');
        }

        try {
            $config = Dsn::fromString($dsn);
            $implicit = $config->getScheme() === 'smtps';
            $mailer = new EsmtpTransport($config->getHost(), $config->getPort($implicit ? 465 : 587), $implicit);
            $mailer->setRequireTls(true);
            $mailer->setUsername($config->getUser() ?? '');
            $mailer->setPassword($config->getPassword() ?? '');
            $ssl = [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ];
            if ($caFile = $this->env('CA_FILE')) {
                $ssl['cafile'] = $caFile;
            }
            $mailer->getStream()->setTimeout(30)->setStreamOptions(['ssl' => $ssl]);

            $message = (new Email())->from($from)->to(...array_map('trim', explode(',', $to)))
                ->subject('JoomChecker report')
                ->text('The JoomChecker JSON report is attached.')
                ->attach($json, 'joomchecker.json', 'application/json');
            $mailer->send($message);
        } catch (Throwable) {
            // SMTP exceptions can include credentials and server-supplied text.
            throw new RuntimeException('Email delivery failed. Check SMTP, TLS and address settings.');
        }
    }

    private function env(string $name, string $default = ''): string
    {
        $key = 'JOOMCHECKER_' . $name;
        $value = getenv($key);

        return $value === false ? ($_SERVER[$key] ?? $default) : $value;
    }
}
