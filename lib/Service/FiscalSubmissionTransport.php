<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use LibreCodeCoop\NfsePHP\Contracts\HttpTransportInterface;
use LibreCodeCoop\NfsePHP\Dto\HttpRequestData;
use LibreCodeCoop\NfsePHP\Dto\HttpResponseData;
use LibreCodeCoop\NfsePHP\Exception\NetworkException;

/**
 * Guard in front of the real (or, in tests, fake) HTTP transport. Default OFF:
 * the administrator-owned system value `librefinance_nfse_restricted_submission`
 * must be boolean true. Only the official restricted-environment host and a
 * fixed set of paths are reachable; no user-supplied endpoint exists. It records
 * the last response so that the exact upstream evidence can be persisted.
 */
final class FiscalSubmissionTransport {
    public const CONFIG_KEY = 'librefinance_nfse_restricted_submission';
    public const RESTRICTED_BASE = 'https://sefin.producaorestrita.nfse.gov.br/SefinNacional';
    private const BODY_MAX = 1000000;

    private int $started = 0;
    private ?int $status = null;
    private ?string $body = null;
    private ?string $bodySha256 = null;

    public function __construct(private bool $enabled = false, private ?HttpTransportInterface $inner = null) {}

    public function enabled(): bool {
        return $this->enabled;
    }

    /** Load the packaged dependency only for an explicitly enabled operation. */
    public function requireRuntime(): void {
        if (!$this->enabled) {
            throw new \DomainException('restricted_submission_disabled');
        }
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (!interface_exists(HttpTransportInterface::class) && is_file($autoload)) {
            require_once $autoload;
        }
        if (!interface_exists(HttpTransportInterface::class)) {
            throw new \DomainException('library_unavailable');
        }
    }

    /** Adapt the native service only after the external contract is available. */
    public function asHttpTransport(): HttpTransportInterface {
        $this->requireRuntime();
        return new class($this) implements HttpTransportInterface {
            public function __construct(private FiscalSubmissionTransport $transport) {}
            public function request(HttpRequestData $request): HttpResponseData {
                return $this->transport->request($request);
            }
        };
    }

    /** Fresh per-operation instance with its own evidence counters. */
    public function session(): self {
        return new self($this->enabled, $this->inner);
    }

    /** Number of requests that passed the guards and were handed to the wire. */
    public function started(): int {
        return $this->started;
    }

    /** @return array{status:?int,body:?string,sha256:?string} */
    public function lastResponse(): array {
        return ['status' => $this->status, 'body' => $this->body, 'sha256' => $this->bodySha256];
    }

    public function request(HttpRequestData $request): HttpResponseData {
        if (!$this->enabled) {
            throw new NetworkException('restricted submission disabled');
        }
        $this->guard($request);
        $this->started++;
        $response = $this->inner !== null ? $this->inner->request($request) : $this->wire($request);
        $this->status = $response->status;
        $this->bodySha256 = hash('sha256', $response->body);
        $this->body = substr($response->body, 0, self::BODY_MAX);
        // Redirects are never followed and informational/redirect statuses are never a final
        // answer: the evidence above is kept, the result is ambiguous (never a receipt).
        if ($response->status < 200 || ($response->status >= 300 && $response->status < 400)) {
            throw new NetworkException('non-final response status');
        }
        return $response;
    }

    /**
     * Default wire: PHP streams with redirects disabled (a followed 307/308 would re-send the
     * signed payload and client certificate outside the allowlist), TLS peer and host name
     * verification on, and no automatic retries. Only reached with a real, enabled opt-in.
     */
    private function wire(HttpRequestData $r): HttpResponseData {
        $headers = [];
        foreach ($r->headers as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false];
        if ($r->clientCertificatePath !== null) {
            $ssl['local_cert'] = $r->clientCertificatePath;
        }
        if ($r->clientPrivateKeyPath !== null) {
            $ssl['local_pk'] = $r->clientPrivateKeyPath;
        }
        $context = stream_context_create(['http' => [
            'method' => strtoupper($r->method), 'header' => implode("\r\n", $headers),
            'content' => $r->body ?? '', 'timeout' => (float)$r->timeoutSeconds,
            'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true,
            'protocol_version' => 1.1,
        ], 'ssl' => $ssl]);
        $http_response_header = [];
        $body = @file_get_contents($r->url, false, $context, 0, self::BODY_MAX + 1);
        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+([0-9]{3})#', (string)$line, $m) === 1) {
                $status = (int)$m[1]; // the last status line wins; none can be a followed redirect
            }
        }
        if ($status === 0) {
            throw new NetworkException('transport failure');
        }
        return new HttpResponseData($status, is_string($body) ? $body : '');
    }

    private function guard(HttpRequestData $r): void {
        $prefix = self::RESTRICTED_BASE . '/';
        $method = strtoupper($r->method);
        $url = $r->url;
        if (!str_starts_with($url, $prefix) || preg_match('/[?#@\\\\\s]|\.\./', substr($url, strlen($prefix))) === 1) {
            throw new NetworkException('endpoint not allowed');
        }
        $path = '/' . substr($url, strlen($prefix));
        $ok = ($method === 'POST' && $path === '/nfse')
            || (in_array($method, ['GET', 'HEAD'], true)
                && preg_match('#^/(?:dps|nfse)/[A-Za-z0-9._%-]{1,80}$#D', $path) === 1);
        if (!$ok) {
            throw new NetworkException('request not allowed');
        }
    }
}
