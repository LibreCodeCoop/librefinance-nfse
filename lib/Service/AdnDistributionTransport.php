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
 * Guard in front of the real (or, in tests, fake) HTTP transport for the ADN contributor distribution API
 * (`/contribuintes`, DF-e by NSU), which requires the issuer's client certificate. Read-only: GET only, to
 * the fixed official base of the session's environment and the two read paths nfse-php's AdnClient uses
 * (`DFe/{NSU}?lote=…[&cnpjConsulta=…]`, `NFSe/{chave}/Eventos`); redirects are never followed. Default OFF,
 * per environment, through the same administrator-owned system values as the municipal parameters
 * (`librefinance_nfse_restricted_submission`, `librefinance_nfse_production_submission`): a production read
 * needs the production opt-in only, like every other read-only lookup. A session spends at most
 * TOTAL_SECONDS on its queries; each wire query is bounded by the time left.
 */
final class AdnDistributionTransport {
    use HttpsGetWire;

    public const RESTRICTED_BASE = 'https://adn.producaorestrita.nfse.gov.br/contribuintes';
    public const PRODUCTION_BASE = 'https://adn.nfse.gov.br/contribuintes';
    public const BASES = ['restricted' => self::RESTRICTED_BASE, 'production' => self::PRODUCTION_BASE];
    /** Overall time budget of one synchronization (all its pages). */
    public const TOTAL_SECONDS = 120.0;
    /** A batch holds up to 50 gzip+base64 documents (a real NFS-e is a few KiB compressed). */
    private const BODY_MAX = 10000000;
    /** Every document of a batch must inflate within this bound before the parser sees it (gzip bomb guard). */
    public const DOCUMENT_INFLATED_MAX = AdnSyncService::XML_MAX * 4;
    /** Stable code of a refused (oversized or undecodable) distribution payload; an upstream failure (502). */
    public const TOO_LARGE = 'adn_response_too_large';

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
            public function __construct(private AdnDistributionTransport $transport) {}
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
        if (strtoupper($r->method) !== 'GET' || $rest === null
            || preg_match('#^(?:DFe/[0-9]{1,19}\?lote=(?:true|false)(?:&cnpjConsulta=[A-Z0-9]{12}[0-9]{2})?'
                . '|NFSe/' . AccessKey::SHAPE . '/Eventos)$#D', $rest) !== 1) {
            throw new NetworkException('request not allowed');
        }
        $this->deadline ??= microtime(true) + self::TOTAL_SECONDS;
        $left = $this->deadline - microtime(true);
        if ($left <= 0.0) {
            throw new NetworkException('time budget exceeded');
        }
        $this->started++;
        $response = $this->inner !== null ? $this->inner->request($r) : $this->wireGet($r, $left, self::BODY_MAX + 1);
        if ($response->status < 200 || ($response->status >= 300 && $response->status < 400)) {
            throw new NetworkException('non-final response status');
        }
        self::guardDocuments($response->body);
        return $response;
    }

    /**
     * nfse-php inflates each LoteDFe[*].ArquivoXml with no output bound: check every one here first (base64,
     * then gzip inflated up to DOCUMENT_INFLATED_MAX), and refuse the whole response otherwise. A body that is
     * not JSON is left to the library (it reports it as an invalid response).
     */
    private static function guardDocuments(string $body): void {
        if (strlen($body) > self::BODY_MAX) {
            throw new NetworkException(self::TOO_LARGE);
        }
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        $documents = is_array($decoded) && is_array($decoded['LoteDFe'] ?? null) ? $decoded['LoteDFe'] : [];
        foreach ($documents as $document) {
            $encoded = is_array($document) ? ($document['ArquivoXml'] ?? null) : null;
            if (!is_string($encoded) || $encoded === '') {
                continue;
            }
            $binary = base64_decode($encoded, true);
            $xml = $binary === false ? false : @gzdecode($binary, self::DOCUMENT_INFLATED_MAX);
            if ($xml === false || strlen($xml) > self::DOCUMENT_INFLATED_MAX) {
                throw new NetworkException(self::TOO_LARGE);
            }
        }
    }
}
