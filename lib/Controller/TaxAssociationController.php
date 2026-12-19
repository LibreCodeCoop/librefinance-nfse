<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use OCA\LibreFinanceNfse\Service\TaxAssociationService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Fiscal meaning of existing core taxes (operator only); never changes a tax or a document. */
final class TaxAssociationController extends Controller {
    public function __construct(string $appName, IRequest $request, private TaxAssociationService $associations) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/tax-associations/catalog')]
    public function catalog(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        return PolicyResponse::of(fn() => $this->associations->catalog($spaceId, $companyId, $issuerCnpj));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/tax-associations')]
    public function index(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        return PolicyResponse::of(fn() => $this->associations->list($spaceId, $companyId, $issuerCnpj));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/tax-associations')]
    public function create(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        $v = $this->strings(['taxCode', 'identity', 'role', 'effectiveFrom', 'justification']);
        return PolicyResponse::of(fn() => $this->associations->create($spaceId, $companyId, $issuerCnpj,
            $v['taxCode'], $v['identity'], $v['role'], $v['effectiveFrom'], $v['justification']), 201);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PATCH', url: '/api/spaces/{spaceId}/companies/{companyId}/tax-associations/{associationId}')]
    public function revise(int $spaceId, int $companyId, int $associationId, string $issuerCnpj = ''): JSONResponse {
        $v = $this->strings(['identity', 'role', 'effectiveFrom', 'justification']);
        return PolicyResponse::of(fn() => $this->associations->revise($spaceId, $companyId, $issuerCnpj,
            $associationId, $v['identity'], $v['role'], $v['effectiveFrom'], $v['justification']), 201);
    }

    /** Raw body strings; any other JSON type reads as '' and is refused by the service. @return array<string,string> */
    private function strings(array $keys): array {
        $values = [];
        foreach ($keys as $key) {
            $value = $this->request->getParam($key);
            $values[$key] = is_string($value) ? $value : '';
        }
        return $values;
    }
}
