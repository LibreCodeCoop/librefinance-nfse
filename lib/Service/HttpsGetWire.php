<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use LibreCodeCoop\NfsePHP\Dto\HttpRequestData;
use LibreCodeCoop\NfsePHP\Dto\HttpResponseData;
use LibreCodeCoop\NfsePHP\Exception\NetworkException;

/**
 * The real wire of the read-only ADN transports (municipal parameters, DF-e distribution): one GET with
 * PHP streams, TLS verification on, redirects off, the request's client certificate. The stream timeout
 * bounds reads only, so the connect is bounded through default_socket_timeout, set for this request and
 * restored afterwards; both are capped by the session time left.
 */
trait HttpsGetWire {
    private function wireGet(HttpRequestData $r, float $left, int $bodyMax): HttpResponseData {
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
            $body = @file_get_contents($r->url, false, $context, 0, $bodyMax);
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
