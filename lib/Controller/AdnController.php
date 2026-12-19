<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\AdnSyncException;
use OCA\LibreFinanceNfse\Service\AdnSyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * API-only (docs/BULK-AND-ADN.md). Read-only ADN distribution: synchronize by NSU (operator; needs the
 * environment's server-owned opt-in), cursor and reconciliation status and the stored documents (viewer),
 * and one document with its XML (operator).
 */
final class AdnController extends Controller {
    private const DOC = ['adnId' => '[0-9]+'];

    public function __construct(string $appName, IRequest $request, private AdnSyncService $adn) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/adn/sync')]
    public function sync(int $spaceId, int $companyId, string $issuerCnpj = '', int $pages = 0): JSONResponse {
        return $this->respond(fn(): array => $this->adn->sync($spaceId, $companyId, $issuerCnpj, $pages));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/adn/status')]
    public function status(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        return $this->respond(fn(): array => $this->adn->status($spaceId, $companyId, $issuerCnpj));
    }

    /** ?issuerCnpj=…&environment=&role=&notKnownOnly=1&afterId=&limit= (ids as strings: no int parsing upstream). */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/adn/documents')]
    public function documents(int $spaceId, int $companyId, string $issuerCnpj = '', string $environment = '',
        string $role = '', string $notKnownOnly = '', string $afterId = '0', string $limit = '50'): JSONResponse {
        return $this->respond(fn(): array => $this->adn->documents($spaceId, $companyId, $issuerCnpj, $environment,
            $role, in_array($notKnownOnly, ['1', 'true'], true), self::int($afterId), self::int($limit)));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/adn/documents/{adnId}',
        requirements: self::DOC)]
    public function document(int $spaceId, int $companyId, string $adnId, string $issuerCnpj = ''): JSONResponse {
        return $this->respond(fn(): array => $this->adn->document($spaceId, $companyId, $issuerCnpj, self::int($adnId, 18)));
    }

    private static function int(string $value, int $digits = 9): int {
        if (preg_match('/^[0-9]{1,' . $digits . '}$/D', $value) !== 1) {
            throw new DomainException('pagination_invalid');
        }
        return (int)$value;
    }

    private function respond(callable $work): JSONResponse {
        try {
            return new JSONResponse($work(), 200);
        } catch (AdnSyncException $e) {
            return new JSONResponse(['error' => $e->getMessage(), 'upstream' => ['httpStatus' => $e->httpStatus]], 502);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'company_not_found', 'adn_document_not_found' => 404,
                'permission_denied', 'module_disabled', 'restricted_submission_disabled',
                    'production_submission_disabled' => 403,
                'authentication_required' => 401,
                'adn_sync_concurrent' => 409,
                'library_unavailable' => 503,
                default => 422,
            });
        }
    }
}
