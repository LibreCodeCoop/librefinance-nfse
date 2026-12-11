<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

/**
 * Read-only provider over an administrator-provisioned private mount (for
 * example files rendered by a vault agent). Unavailable unless the
 * administrator sets the system config value `librefinance_nfse_credential_root`
 * to an absolute directory. Layout, derived only from the validated binding:
 *   <root>/fiscal-certificate/<environment>/space-<S>/company-<C>/<revision>/
 *     binding.json  certificate.pfx  password
 * `password` holds the exact PKCS#12 password bytes: nothing is trimmed, so the
 * administrator must write it without an added trailing newline (for example
 * `printf %s`). The file must be non-empty.
 * The module never writes, creates or authenticates anything, and never logs
 * paths or contents. Directories must not be symlinks or world-writable; files
 * must not be symlinks or have any "other" permission bit.
 */
final class RenderedFiscalCredentialProvider implements FiscalCredentialProvider {
    public const CONFIG_KEY = 'librefinance_nfse_credential_root';
    private const MANIFEST_MAX = 4096;
    private const PFX_MAX = 262144;
    private const PASSWORD_MAX = 1024;

    /** @param string $root administrator-configured absolute mount; '' means unavailable */
    public function __construct(private string $root = '') {}

    public function manifest(FiscalCredentialBinding $b): array {
        $dir = $this->directory($b);
        $raw = $this->read($dir . '/binding.json', self::MANIFEST_MAX);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new FiscalCredentialException('credential_manifest_invalid');
        }
        return $data;
    }

    public function material(FiscalCredentialBinding $b): FiscalCredentialMaterial {
        $dir = $this->directory($b);
        $pfx = $this->read($dir . '/certificate.pfx', self::PFX_MAX);
        // Exact bytes: the file content IS the password (no trimming), so every
        // legitimate password, including one ending in a newline, is preserved.
        $password = $this->read($dir . '/password', self::PASSWORD_MAX);
        return new FiscalCredentialMaterial($pfx, $password);
    }

    private function directory(FiscalCredentialBinding $b): string {
        $configured = $this->root;
        if ($configured === '' || $configured[0] !== '/') {
            throw new FiscalCredentialException('provider_unavailable');
        }
        $root = realpath($configured);
        if ($root === false || !is_dir($root)) {
            throw new FiscalCredentialException('provider_unavailable');
        }
        $relative = ['fiscal-certificate', $b->environment, 'space-' . $b->spaceId,
            'company-' . $b->companyId, $b->credentialRevision];
        $path = $root;
        $this->requireSafeDirectory($path);
        foreach ($relative as $segment) {
            $path .= '/' . $segment;
            if (is_link($path) || !is_dir($path)) {
                throw new FiscalCredentialException('credential_not_found');
            }
            $this->requireSafeDirectory($path);
        }
        if (realpath($path) !== $path) {
            throw new FiscalCredentialException('credential_path_unsafe');
        }
        return $path;
    }

    private function requireSafeDirectory(string $dir): void {
        $perms = @fileperms($dir);
        if ($perms === false || is_link($dir) || ($perms & 0002) !== 0) {
            throw new FiscalCredentialException('credential_permissions_unsafe');
        }
    }

    private function read(string $file, int $max): string {
        if (is_link($file)) {
            throw new FiscalCredentialException('credential_path_unsafe');
        }
        if (!is_file($file)) {
            throw new FiscalCredentialException('credential_not_found');
        }
        $perms = @fileperms($file);
        if ($perms === false || ($perms & 0007) !== 0) {
            throw new FiscalCredentialException('credential_permissions_unsafe');
        }
        if (!is_readable($file)) {
            throw new FiscalCredentialException('credential_unreadable');
        }
        $size = @filesize($file);
        if ($size === false || $size < 1 || $size > $max) {
            throw new FiscalCredentialException('credential_file_invalid');
        }
        $data = @file_get_contents($file, false, null, 0, $max + 1);
        if (!is_string($data) || strlen($data) > $max) {
            throw new FiscalCredentialException('credential_file_invalid');
        }
        return $data;
    }
}
