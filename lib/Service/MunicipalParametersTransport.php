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
 * Guard in front of the real (or, in tests, fake) HTTP transport for the ADN municipal
 * parameters API (parametrização), which requires the issuer's client certificate. Default OFF,
 * per environment, through the same administrator-owned system values as submission
 * (`librefinance_nfse_restricted_submission`, `librefinance_nfse_production_submission`).
 * GET only, to the fixed official base of the session's environment and the four read paths
 * nfse-php's MunicipalParametersClient uses; redirects are never followed. A session spends at
 * most TOTAL_SECONDS on its queries (connect included): a query that would start after that is
 * refused, and each wire query is bounded by the time left.
 */
final class MunicipalParametersTransport {
    public const RESTRICTED_BASE = 'https://adn.producaorestrita.nfse.gov.br/parametrizacao';
    public const PRODUCTION_BASE = 'https://adn.nfse.gov.br/parametrizacao';
    public const BASES = ['restricted' => self::RESTRICTED_BASE, 'production' => self::PRODUCTION_BASE];
    /** Overall time budget of one session (the four queries of a consultation). */
    public const TOTAL_SECONDS = 20.0;
    private const BODY_MAX = 1000000;

    private int $started = 0;
    private ?float $deadline = null;

    public function __construct(private bool $enabled = false, private ?HttpTransportInterface $inner = null,
        private bool $productionEnabled = false, private string $environment = 'restricted') {
        if (!isset(self::BASES[$environment])) {
            throw new \DomainException('environment_invalid');
        }
    }

    public function enabledFor(string $environment): bool {
        return match ($environment) {
            'restricted' => $this->enabled,
            'production' => $this->productionEnabled,
            default => false,
        };
    }

    /** Fresh per-operation instance bound to one environment. */
    public function session(string $environment): self {
        return new self($this->enabled, $this->inner, $this->productionEnabled, $environment);
    }

    public function started(): int {
        return $this->started;
    }

    public function asHttpTransport(): HttpTransportInterface {
        if (!$this->enabledFor($this->environment)) {
            throw new \DomainException($this->environment . '_submission_disabled');
        }
        return new class($this) implements HttpTransportInterface {
            public function __construct(private MunicipalParametersTransport $transport) {}
            public function request(HttpRequestData $request): HttpResponseData {
                return $this->transport->request($request);
            }
        };
    }

    public function request(HttpRequestData $r): HttpResponseData {
        if (!$this->enabledFor($this->environment)) {
            throw new NetworkException($this->environment . ' submission disabled');
        }
        $prefix = self::BASES[$this->environment] . '/';
        $rest = str_starts_with($r->url, $prefix) ? substr($r->url, strlen($prefix)) : null;
        $date = '[0-9]{4}-[0-9]{2}-[0-9]{2}';
        if (strtoupper($r->method) !== 'GET' || $rest === null
            || preg_match('#^[0-9]{7}/(?:convenio|' . $date . '/retencoes|[0-9]{2}\.[0-9]{2}\.[0-9]{2}\.[0-9]{3}/'
                . $date . '/(?:aliquota|regimes_especiais))$#D', $rest) !== 1) {
            throw new NetworkException('request not allowed');
        }
        $this->deadline ??= microtime(true) + self::TOTAL_SECONDS;
        $left = $this->deadline - microtime(true);
        if ($left <= 0.0) {
            throw new NetworkException('time budget exceeded');
        }
        $this->started++;
        $response = $this->inner !== null ? $this->inner->request($r) : $this->wire($r, $left);
        if ($response->status < 200 || ($response->status >= 300 && $response->status < 400)) {
            throw new NetworkException('non-final response status');
        }
        return $response;
    }

    /**
     * PHP streams, TLS verification on, redirects off, client certificate of the request. The
     * stream timeout bounds reads only, so the connect is bounded through default_socket_timeout,
     * set for this request and restored afterwards; both are capped by the session time left.
     */
    private function wire(HttpRequestData $r, float $left): HttpResponseData {
        $timeout = max(1.0, min((float)$r->timeoutSeconds, $left));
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
            'method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => $timeout,
            'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true, 'protocol_version' => 1.1,
        ], 'ssl' => $ssl]);
        $http_response_header = [];
        $previous = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', (string)(int)ceil($timeout));
        try {
            $body = @file_get_contents($r->url, false, $context, 0, self::BODY_MAX);
        } finally {
            if ($previous !== false) {
                ini_set('default_socket_timeout', $previous);
            }
        }
        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+([0-9]{3})#', (string)$line, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        if ($status === 0) {
            throw new NetworkException('transport failure');
        }
        return new HttpResponseData($status, is_string($body) ? $body : '');
    }
}
