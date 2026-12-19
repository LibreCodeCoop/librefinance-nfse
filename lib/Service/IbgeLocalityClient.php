<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use OCP\Http\Client\IClientService;

/**
 * Read-only client of IBGE's public localities API (the source akaunting-nfse uses), through
 * Nextcloud's HTTP client with a short timeout. Only the fixed official base is ever requested.
 * Not final: the integration suite replaces fetch() with a fake, never the real network.
 */
class IbgeLocalityClient {
    public const BASE = 'https://servicodados.ibge.gov.br/api/v1/localidades';
    public const TIMEOUT_SECONDS = 5;

    public function __construct(private IClientService $clients) {}

    /**
     * @param string $path '/estados' or '/estados/{UF}/municipios'
     * @return mixed decoded JSON
     * @throws \RuntimeException on any transport, status or decoding failure
     */
    public function fetch(string $path): mixed {
        if (preg_match('#^/estados(?:/[A-Z]{2}/municipios)?$#D', $path) !== 1) {
            throw new \RuntimeException('path not allowed');
        }
        try {
            $response = $this->clients->newClient()->get(self::BASE . $path, [
                'timeout' => self::TIMEOUT_SECONDS, 'connect_timeout' => self::TIMEOUT_SECONDS,
                'headers' => ['Accept' => 'application/json'], 'allow_redirects' => false,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getBody();
            $body = is_resource($body) ? (string)stream_get_contents($body) : (string)$body;
        } catch (\Throwable $e) {
            throw new \RuntimeException('lookup transport failure', 0, $e);
        }
        if ($status !== 200) {
            throw new \RuntimeException('unexpected lookup status');
        }
        try {
            return json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('unreadable lookup response', 0, $e);
        }
    }
}
