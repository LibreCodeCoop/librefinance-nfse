<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Controller;

use DomainException;
use OCA\LibreFinanceNfse\Service\BulkNfseService;
use OCA\LibreFinanceNfse\Service\NfseReportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * API-only (docs/BULK-AND-ADN.md). Bulk NFS-e from sales invoices (operator; synchronous, at most 50 invoices,
 * literal authorization flags read raw from the request) and the monthly NFS-e report (viewer; JSON or CSV).
 */
final class BulkNfseController extends Controller {
    public function __construct(string $appName, IRequest $request, private BulkNfseService $bulk,
        private NfseReportService $reports) {
        parent::__construct($appName, $request);
    }

    /**
     * documentIds: "1,2,3" (a JSON array of ids is also accepted). mode: emit | submit. In mode submit,
     * authorizeRestrictedSubmission and, for a production profile, authorizeProductionSubmission must be the
     * literal JSON true (never typed bool parameters).
     */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies/{companyId}/invoice-nfse/bulk')]
    public function run(int $spaceId, int $companyId, string $issuerCnpj = '', string $mode = 'emit',
        int $expectedProfileRevision = 0): JSONResponse {
        return $this->respond(function () use ($spaceId, $companyId, $issuerCnpj, $mode, $expectedProfileRevision): JSONResponse {
            $facts = $this->request->getParam('facts');
            return new JSONResponse($this->bulk->run($spaceId, $companyId, $issuerCnpj, $mode, $this->ids(),
                $this->request->getParam('authorizeRestrictedSubmission'),
                $this->request->getParam('authorizeProductionSubmission'), $expectedProfileRevision,
                is_array($facts) ? $facts : []), 200);
        });
    }

    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/invoice-nfse/bulk-runs')]
    public function runs(int $spaceId, int $companyId, string $issuerCnpj = '', string $limit = '20'): JSONResponse {
        return $this->respond(fn(): JSONResponse => new JSONResponse(
            $this->bulk->runs($spaceId, $companyId, $issuerCnpj, self::int($limit)), 200));
    }

    /** ?issuerCnpj=…&competence=YYYY-MM&environment=production|restricted&format=json|csv */
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies/{companyId}/nfse-report')]
    public function report(int $spaceId, int $companyId, string $issuerCnpj = '', string $competence = '',
        string $environment = 'production', string $format = 'json'): Response {
        return $this->respond(function () use ($spaceId, $companyId, $issuerCnpj, $competence, $environment,
            $format): Response {
            if (!in_array($format, ['json', 'csv'], true)) {
                throw new DomainException('format_invalid');
            }
            $report = $this->reports->monthly($spaceId, $companyId, $issuerCnpj, $competence, $environment);
            if ($format === 'csv') {
                return new DataDownloadResponse(NfseReportService::csv($report),
                    'nfse-' . $report['environment'] . '-' . $report['competence'] . '.csv', 'text/csv; charset=UTF-8');
            }
            return new JSONResponse($report, 200);
        });
    }

    private function ids(): string {
        $raw = $this->request->getParam('documentIds');
        if (is_array($raw)) {
            return implode(',', array_map(static fn(mixed $v): string => is_int($v) || is_string($v) ? (string)$v : 'x',
                $raw));
        }
        return is_string($raw) ? $raw : '';
    }

    private static function int(string $value): int {
        if (preg_match('/^[0-9]{1,6}$/D', $value) !== 1) {
            throw new DomainException('pagination_invalid');
        }
        return (int)$value;
    }

    private function respond(callable $work): Response {
        try {
            return $work();
        } catch (DomainException $e) {
            $code = $e->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'company_not_found' => 404,
                'permission_denied', 'module_disabled', 'restricted_submission_disabled',
                    'production_submission_disabled' => 403,
                'authentication_required' => 401,
                'stale_profile_revision' => 409,
                'library_unavailable' => 503,
                default => 422,
            });
        }
    }
}
