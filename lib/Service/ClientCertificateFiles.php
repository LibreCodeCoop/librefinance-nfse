<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use LibreCodeCoop\NfsePHP\Config\CertConfig;

/**
 * Short-lived 0600 PEM files of the issuer's client certificate in a private 0700 directory, overwritten
 * and removed before returning (the pinned nfse-php read clients take file paths). Shared by the
 * municipal parameters consultation and the ADN DF-e distribution.
 */
final class ClientCertificateFiles {
    /**
     * @template T
     * @param callable(CertConfig):T $operation
     * @return T
     */
    public static function with(FiscalCredentialMaterial $m, string $cnpj, string $prefix, callable $operation): mixed {
        $parts = [];
        if (!@openssl_pkcs12_read($m->container(), $parts, $m->password()) || !isset($parts['cert'], $parts['pkey'])) {
            throw new FiscalCredentialException('credential_container_or_password_invalid');
        }
        $old = umask(0077);
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(12));
        $files = [];
        try {
            if (!@mkdir($dir, 0700)) {
                throw new FiscalCredentialException('credential_workspace_unavailable');
            }
            foreach (['transport-cert.pem' => (string)$parts['cert'], 'transport-key.pem' => (string)$parts['pkey']] as $name => $data) {
                $files[$name] = $dir . '/' . $name;
                if (file_put_contents($files[$name], $data) === false) {
                    throw new FiscalCredentialException('credential_workspace_unavailable');
                }
                chmod($files[$name], 0600);
            }
            return $operation(new CertConfig($cnpj, '', 'unused', $files['transport-cert.pem'], $files['transport-key.pem']));
        } finally {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @file_put_contents($file, str_repeat("\0", (int)@filesize($file)));
                    @unlink($file);
                }
            }
            if (is_dir($dir)) {
                @rmdir($dir);
            }
            umask($old);
            unset($parts);
        }
    }
}
