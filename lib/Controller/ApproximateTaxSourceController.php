<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use OCA\LibreFinanceNfse\Service\ApproximateTaxSourceService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Append-only approximate tax sources (Lei 12.741/2012), operator only; never edits a prepared DPS. */
final class ApproximateTaxSourceController extends Controller {
    private const FIELDS = ['nationalServiceCode', 'simplesOption', 'competenceFrom', 'competenceUntil', 'sourceKind',
        'sourceName', 'sourceVersion', 'sourceReference', 'federalPercent', 'statePercent', 'municipalPercent'];

    public function __construct(string $appName, IRequest $request, private ApproximateTaxSourceService $sources) {
        parent::__construct($appName, $request);
    }

    /** limit and page are strings on purpose: the service validates them (1..100, >= 1). */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/approximate-taxes')]
    public function index(int $spaceId, int $companyId, string $issuerCnpj = '', string $limit = '',
        string $page = ''): JSONResponse {
        return PolicyResponse::of(fn() => $this->sources->list($spaceId, $companyId, $issuerCnpj, $limit, $page));
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/approximate-taxes')]
    public function create(int $spaceId, int $companyId, string $issuerCnpj = ''): JSONResponse {
        $input = [];
        foreach (self::FIELDS as $key) {
            $input[$key] = $this->request->getParam($key);
        }
        return PolicyResponse::of(fn() => $this->sources->create($spaceId, $companyId, $issuerCnpj, $input), 201);
    }
}
