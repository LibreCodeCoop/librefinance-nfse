<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\IssuerProfileService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class IssuerProfileController extends Controller {
    public function __construct(string $appName, IRequest $request, private IssuerProfileService $profiles) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/issuer-profile')]
    public function show(int $spaceId, int $companyId, string $issuerCnpj): JSONResponse {
        return $this->respond(fn() => $this->profiles->get($spaceId, $companyId, $issuerCnpj));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/issuer-readiness')]
    public function readiness(int $spaceId, int $companyId, string $issuerCnpj): JSONResponse {
        return $this->respond(fn() => $this->profiles->readiness($spaceId, $companyId, $issuerCnpj));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/issuer-profile')]
    public function save(int $spaceId, int $companyId, string $issuerCnpj, string $municipalityCode,
        string $serviceCode, string $simplesOption, string $specialRegime, string $issqnTaxation,
        string $credentialRef, ?string $simplesApuration = null,
        ?string $municipalRegistration = null): JSONResponse {
        // Raw values: only strings are accepted (absent or null keeps the latest revision's value, else the default), never coerced.
        $environment = $this->request->getParam('environment');
        $dpsSeries = $this->request->getParam('dpsSeries');
        // Schema 4 fiscal settings, raw: absent/null keeps the latest revision's value; the service checks types.
        $fiscal = [];
        foreach (array_merge(array_keys(IssuerProfileService::FISCAL_FIELDS),
            array_keys(IssuerProfileService::FISCAL_FLAGS)) as $key) {
            $value = $this->request->getParam($key);
            if ($value !== null) {
                $fiscal[$key] = $value;
            }
        }
        return $this->respond(function () use ($spaceId, $companyId, $issuerCnpj, $municipalityCode, $serviceCode,
            $simplesOption, $simplesApuration, $specialRegime, $issqnTaxation, $credentialRef, $municipalRegistration,
            $environment, $dpsSeries, $fiscal) {
            if ($environment !== null && !is_string($environment)) {
                throw new DomainException('environment_invalid');
            }
            if ($dpsSeries !== null && !is_string($dpsSeries)) {
                throw new DomainException('dps_series_invalid');
            }
            return $this->profiles->save($spaceId, $companyId, $issuerCnpj,
                $municipalityCode, $serviceCode, $simplesOption, $simplesApuration, $specialRegime,
                $issqnTaxation, $credentialRef, $municipalRegistration, $environment, $dpsSeries, $fiscal);
        }, 201);
    }

    private function respond(callable $work, int $status = 200): JSONResponse {
        try {
            $result = $work();
            if (is_array($result) && ($result['replayed'] ?? false) === true) {
                $status = 200;
            }
            return new JSONResponse($result, $status);
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'company_not_found' => 404,
                'permission_denied', 'module_disabled' => 403,
                'revision_conflict' => 409,
                'authentication_required' => 401,
                default => 422,
            });
        }
    }
}
