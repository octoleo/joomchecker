<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Tests;

use Octoleo\JoomChecker\Transport\Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TransportTest extends TestCase
{
    private array $original = [];

    protected function setUp(): void
    {
        foreach (['TOKEN', 'AUTH_HEADER', 'AUTH_SCHEME', 'TRUSTED_HOSTS', 'PRIVATE_HOSTS', 'CA_FILE',
            'REPORT_TOKEN', 'REPORT_HEADER', 'REPORT_SCHEME', 'MAIL_FROM', 'MAILER_DSN'] as $name) {
            $key = 'JOOMCHECKER_' . $name;
            $this->original[$key] = [getenv($key), $_SERVER[$key] ?? null];
            putenv($key);
            unset($_SERVER[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $key => [$env, $server]) {
            putenv($env === false ? $key : "$key=$env");
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
        }
    }

    public static function unsafeDestinations(): iterable
    {
        foreach (['http://example.org', 'file:///tmp/package.zip', 'https://user:pass@example.com',
            'https://127.0.0.1', 'https://[::1]', 'https://[::ffff:127.0.0.1]', 'https://[64:ff9b::7f00:1]',
            'https://169.254.169.254', 'https://10.3.2.1', 'https://127.1', 'https://0x7f000001'] as $url) {
            yield $url => [$url];
        }
    }

    #[DataProvider('unsafeDestinations')]
    public function testUntrustedDestinationIsRejected(string $url): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^Expected an HTTPS|^Refusing non-public|^Invalid HTTPS hostname/');
        (new Transport())->post($url, '{}');
    }

    public function testAuthenticationRequiresExactAuthority(): void
    {
        putenv('JOOMCHECKER_TOKEN=test');
        putenv('JOOMCHECKER_TRUSTED_HOSTS=one.example,one.example:8080');
        $this->expectExceptionMessage('JOOMCHECKER_TRUSTED_HOSTS');
        (new Transport())->download('https://one.example:8443/', 'file_get_contents');
    }

    public function testRejectsInjectedHeaders(): void
    {
        putenv("JOOMCHECKER_REPORT_TOKEN=test\r\nX-Other: test");
        $this->expectExceptionMessage('Invalid HTTPS authentication');
        (new Transport())->post('https://example.org/', '{}');
    }

    public function testCustomHeaderDownloadAndSeparateWebhookCredential(): void
    {
        $requests = $this->serve('https', function (string $host): void {
            putenv("JOOMCHECKER_TRUSTED_HOSTS=$host");
            putenv('JOOMCHECKER_AUTH_HEADER=X-Api-Key');
            putenv('JOOMCHECKER_TOKEN=download-secret');
            putenv('JOOMCHECKER_REPORT_TOKEN=webhook-secret');
            $transport = new Transport();
            [$path, $content] = $transport->download("https://$host/start", static fn ($p) => [$p, file_get_contents($p)]);
            self::assertSame("PK\x03\x04", $content);
            self::assertFileDoesNotExist($path);
            $transport->post("https://$host/webhook", '{"status":"passed"}');
        });
        self::assertSame(2, substr_count($requests, 'X-Api-Key: download-secret'));
        self::assertSame(1, substr_count($requests, 'Authorization: Bearer webhook-secret'));
        self::assertStringContainsString('POST /webhook', $requests);
        self::assertStringContainsString('Content-Type: application/json', $requests);
        self::assertStringEndsWith('{"status":"passed"}', $requests);
    }

    public function testWebhookRedirectFails(): void
    {
        $this->expectExceptionMessage('HTTP 302');
        $this->serve('https', static fn ($host) => (new Transport())->post("https://$host/start", '{}'));
    }

    public function testSmtpReport(): void
    {
        $requests = $this->serve('smtps', static function (string $host): void {
            putenv("JOOMCHECKER_MAILER_DSN=smtps://$host");
            putenv('JOOMCHECKER_MAIL_FROM=ci@example.org');
            (new Transport())->email('quality@example.org', '{"result":"ok"}');
        });
        self::assertStringContainsString('RCPT TO:<quality@example.org>', $requests);
        self::assertStringContainsString('joomchecker.json', $requests);
        self::assertStringContainsString(base64_encode('{"result":"ok"}'), $requests);
    }

    public function testSmtpServerWithoutStartTlsDoesNotReceiveMail(): void
    {
        $requests = $this->serve('plain', static function (string $host): void {
            putenv("JOOMCHECKER_MAILER_DSN=smtp://$host");
            putenv('JOOMCHECKER_MAIL_FROM=ci@example.org');
            try {
                (new Transport())->email('quality@example.org', '{}');
                self::fail('Expected TLS failure.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Email delivery failed', $e->getMessage());
            }
        });
        self::assertStringContainsString('EHLO', $requests);
        self::assertStringNotContainsString('MAIL FROM', $requests);
    }

    private function serve(string $mode, callable $test): string
    {
        $dir = sys_get_temp_dir() . '/jc-tls-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        try {
            file_put_contents("$dir/openssl.cnf", "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=IP:127.0.0.1\n");
            $options = ['config' => "$dir/openssl.cnf", 'x509_extensions' => 'ext', 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
            $key = openssl_pkey_new($options);
            $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options);
            $cert = openssl_csr_sign($csr, null, $key, 1, $options);
            openssl_x509_export_to_file($cert, "$dir/cert.pem");
            openssl_pkey_export_to_file($key, "$dir/key.pem", null, $options);
            putenv("JOOMCHECKER_CA_FILE=$dir/cert.pem");

            $process = proc_open([PHP_BINARY, __DIR__ . '/TransportServer.php', $dir, $mode], [1 => ['pipe', 'w']], $pipes);
            try {
                $host = trim((string) fgets($pipes[1]));
                self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', $host);
                putenv("JOOMCHECKER_PRIVATE_HOSTS=$host");
                $test($host);

                return file_get_contents("$dir/requests");
            } finally {
                proc_terminate($process);
                fclose($pipes[1]);
                proc_close($process);
            }
        } finally {
            array_map('unlink', glob($dir . '/*'));
            rmdir($dir);
        }
    }
}
