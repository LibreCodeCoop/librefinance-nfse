<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\FiscalLookupService;
use OCA\LibreFinanceNfse\Service\MunicipalParametersException;
use OCA\LibreFinanceNfse\Service\MunicipalParametersService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Read-only lookups for the issuer profile form (operator role). */
final class FiscalLookupController extends Controller {
    public function __construct(string $appName, IRequest $request, private FiscalLookupService $lookups,
        private MunicipalParametersService $parameters) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/lookups/ufs')]
    public function ufs(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->lookups->ufs($spaceId));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/lookups/municipalities/{uf}')]
    public function municipalities(int $spaceId, string $uf): JSONResponse {
        return $this->respond(fn() => $this->lookups->municipalities($spaceId, $uf));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/lookups/lc116-services')]
    public function lc116Services(int $spaceId, string $q = '', int $limit = 200): JSONResponse {
        return $this->respond(fn() => $this->lookups->lc116Services($spaceId, $q, $limit));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/lookups/national-services')]
    public function nationalServices(int $spaceId, string $q = '', string $lc116 = '', int $limit = 50): JSONResponse {
        return $this->respond(fn() => $this->lookups->nationalServices($spaceId, $q, $lc116, $limit));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/municipal-parameters')]
    public function municipalParameters(int $spaceId, int $companyId, string $issuerCnpj = '',
        string $municipalityCode = '', string $serviceCode = '', string $competence = ''): JSONResponse {
        return $this->respond(fn() => $this->parameters->consult($spaceId, $companyId, $issuerCnpj,
            $municipalityCode, $serviceCode, $competence));
    }

    private function respond(callable $work): JSONResponse {
        try {
            return new JSONResponse($work(), 200);
        } catch (MunicipalParametersException $e) {
            return new JSONResponse(['error' => $e->getMessage(), 'upstream' => ['httpStatus' => $e->httpStatus]], 502);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'company_not_found' => 404,
                'permission_denied', 'module_disabled', 'restricted_submission_disabled',
                    'production_submission_disabled' => 403,
                'authentication_required' => 401,
                'lookup_unavailable', 'library_unavailable' => 503,
                default => 422,
            });
        }
    }
}
