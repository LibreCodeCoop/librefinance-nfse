<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use OCA\LibreFinanceNfse\Service\CategoryIssuancePolicyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Per-category NFS-e issuance policy (operator only, read and write). */
final class CategoryIssuanceController extends Controller {
    public function __construct(string $appName, IRequest $request, private CategoryIssuancePolicyService $policies) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/category-issuance')]
    public function index(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        return PolicyResponse::of(fn() => $this->policies->list($spaceId, $companyId, $issuerCnpj));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/category-issuance')]
    public function store(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        // Raw body values: only the expected JSON types are accepted, never coerced.
        $categoryId = $this->request->getParam('categoryId');
        $mode = $this->request->getParam('mode');
        $justification = $this->request->getParam('justification');
        // A non-integer category id reads as 0 (category_not_found after the authorization checks).
        return PolicyResponse::of(fn() => $this->policies->record($spaceId, $companyId, $issuerCnpj,
            is_int($categoryId) ? $categoryId : 0, is_string($mode) ? $mode : '',
            is_string($justification) ? $justification : ''), 201);
    }
}
