<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Internal (no HTTP route) credential readiness check for the latest immutable
 * issuer profile revision. Native authorization and company/CNPJ resolution run
 * before the provider is touched. Audits only non-secret scope, revision and
 * outcome. Ordinary read-only DPS preparation does not call this service.
 * Same-process trust limit: any code in this PHP process can call it.
 */
final class FiscalCredentialReadinessService {
    public function __construct(private FinanceApi $finance, private IssuerProfileService $profiles,
        private FiscalCredentialResolver $resolver, private IUserSession $session,
        private LoggerInterface $logger) {}

    /**
     * @return array<string,mixed> safe metadata and stable code; never secrets
     * @throws DomainException authorization/company errors from the core API
     */
    public function check(int $spaceId, int $companyId, string $issuerCnpj, int $expectedProfileRevision,
        string $environment, string $purpose): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $revision = null;
        $credentialRevision = null;
        try {
            $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile'];
            if ($profile === null) {
                throw new FiscalCredentialException('issuer_profile_missing');
            }
            $revision = (int)$profile['revision'];
            if ($expectedProfileRevision < 1 || $revision !== $expectedProfileRevision) {
                throw new FiscalCredentialException('stale_profile_revision');
            }
            // The credential must be the one of the environment the profile issues in.
            if ((string)$profile['environment'] !== $environment) {
                throw new FiscalCredentialException('environment_profile_mismatch');
            }
            $binding = FiscalCredentialBinding::fromReference((string)$profile['credentialRef'],
                $spaceId, $companyId, (string)$profile['issuerCnpj'], $environment, $purpose, $revision);
            $credentialRevision = $binding->credentialRevision;
            $meta = $this->resolver->inspect($binding);
            $result = ['code' => 'credential_ready', 'profileRevision' => $revision,
                'environment' => $environment, 'purpose' => $purpose] + $meta;
        } catch (FiscalCredentialException $e) {
            $result = ['credentialReady' => false, 'code' => $e->getMessage(), 'profileRevision' => $revision,
                'environment' => $environment, 'purpose' => $purpose, 'trustAssessed' => false,
                'eligibleToEmit' => false];
        }
        $this->logger->info('librefinance_nfse credential check', [
            'app' => 'librefinance_nfse', 'event' => 'fiscal_credential_check',
            'uid' => $this->session->getUser()?->getUID(), 'spaceId' => $spaceId,
            'companyId' => $companyId, 'environment' => $environment, 'purpose' => $purpose,
            'profileRevision' => $revision, 'credentialRevision' => $credentialRevision,
            'outcome' => $result['code'],
        ]);
        return $result;
    }
}
