<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

use DomainException;
use LibreCodeCoop\NfsePHP\Config\AdnEnvironmentConfig;
use LibreCodeCoop\NfsePHP\Config\CertConfig;
use LibreCodeCoop\NfsePHP\Dto\AdnDistributionData;
use LibreCodeCoop\NfsePHP\Exception\NetworkException;
use LibreCodeCoop\NfsePHP\Exception\QueryException;
use LibreCodeCoop\NfsePHP\Http\AdnClient;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Read-only ADN synchronization (akaunting-nfse AdnSynchronizationService / nfse:adn-sync): downloads the
 * DF-e distributed to the issuer CNPJ by NSU (nfse-php AdnClient::getDfe(), `GET /contribuintes/DFe/{NSU}`)
 * and keeps each document (metadata and XML) as evidence, with a cursor (last NSU) per space, company,
 * environment and CNPJ. It lets LibreFinance see NFS-e issued elsewhere (for instance by a parallel
 * Akaunting installation, or the national portal), NFS-e received by the company, and events (such as a
 * cancellation, e101101) registered outside LibreFinance.
 *
 * Nothing here issues, cancels or changes a local NFS-e: documents are stored, classified (emitted /
 * received / intermediated / event / unknown) and compared with the local records only when read. The
 * environment is the issuer profile's; the transport needs that environment's server-owned opt-in
 * (default off) and nothing else, as every read-only lookup. A page and its cursor advance are committed
 * together (fenced by the observed NSU): a failure keeps the previous cursor and the next run repeats the
 * page; documents are unique per NSU.
 */
final class AdnSyncService {
    public const DEFAULT_PAGES = 5;
    public const MAX_PAGES = 20;
    public const TIMEOUT_SECONDS = 30.0;
    public const LIST_MAX = 100;
    /** Larger decoded documents keep their metadata and hash only. */
    public const XML_MAX = 2000000;
    public const ROLES = ['emitted', 'received', 'intermediated', 'event', 'unknown'];
    public const EVENT_CANCELLATION = '101101';
    /**
     * tipoEvento values of a plain cancellation: the event code, and the word the ADN distribution actually
     * reports (`CANCELAMENTO`).
     */
    public const CANCELLATION_EVENT_TYPES = [self::EVENT_CANCELLATION, 'CANCELAMENTO'];
    /**
     * tipoEvento of a cancellation by substitution (the original replaced by a new NFS-e, e105102): never
     * counted as a plain cancellation.
     */
    public const SUBSTITUTION_CANCELLATION_EVENT_TYPES = ['105102', 'CANCELAMENTO_POR_SUB',
        'CANCELAMENTO_POR_SUBSTITUICAO'];
    public const CURSORS = 'lfn_adn_cursors';
    public const DOCUMENTS = 'lfn_adn_documents';
    /** StatusProcessamento of an exhausted distribution (sometimes answered with HTTP 404). */
    private const NO_DOCUMENTS = 'NENHUM_DOCUMENTO_LOCALIZADO';

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private IssuerProfileService $profiles, private FiscalCredentialResolver $resolver,
        private AdnDistributionTransport $transport, private IUserSession $session) {}

    /**
     * Fetch up to $pages ADN batches after the stored cursor. Operator only.
     * @return array<string,mixed>
     */
    public function sync(int $spaceId, int $companyId, string $issuerCnpj, int $pages = 0): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $uid = $this->uid();
        $pages = $pages === 0 ? self::DEFAULT_PAGES : $pages;
        if ($pages < 1 || $pages > self::MAX_PAGES) {
            throw new DomainException('adn_pages_invalid');
        }
        $profile = $this->profiles->get($spaceId, $companyId, $cnpj)['profile'];
        $env = $profile === null ? IssuerProfileService::DEFAULT_ENVIRONMENT : (string)$profile['environment'];
        // Before any credential read or wire use.
        if (!$this->transport->enabledFor($env)) {
            throw new DomainException($env . '_submission_disabled');
        }
        if ($profile === null) {
            throw new DomainException('issuer_profile_missing');
        }
        $this->requireLibrary();
        $binding = FiscalCredentialBinding::fromReference((string)$profile['credentialRef'], $spaceId, $companyId,
            $cnpj, $env, 'dps-signing', (int)$profile['revision']);
        $cursorRow = $this->cursorRow($spaceId, $companyId, $env, $cnpj, $uid);
        $start = (int)$cursorRow['last_nsu'];
        $session = $this->transport->session($env);
        $stats = ['pages' => 0, 'documents' => 0, 'stored' => 0, 'duplicates' => 0, 'withoutNsu' => 0,
            'byRole' => array_fill_keys(self::ROLES, 0)];
        $cursor = $start;
        $finished = false;
        try {
            // Plain closures: they update $stats, $cursor and $finished by reference.
            $this->resolver->withMaterial($binding, function (FiscalCredentialMaterial $m, array $meta) use ($cnpj,
                $env, $session, $pages, $spaceId, $companyId, $uid, &$stats, &$cursor, &$finished): void {
                ClientCertificateFiles::with($m, $cnpj, 'lfn-adn-', function (CertConfig $cert) use ($cnpj, $env,
                    $session, $pages, $spaceId, $companyId, $uid, &$stats, &$cursor, &$finished): void {
                    $client = new AdnClient(new AdnEnvironmentConfig(sandboxMode: $env === 'restricted',
                        timeoutSeconds: self::TIMEOUT_SECONDS), $cert, $session->asHttpTransport());
                    for ($page = 0; $page < $pages; $page++) {
                        try {
                            $distribution = $client->getDfe($cursor, $cnpj, true);
                        } catch (QueryException $e) {
                            if ($e->httpStatus === 404
                                && ($e->upstreamPayload['StatusProcessamento'] ?? null) === self::NO_DOCUMENTS) {
                                $finished = true;
                                return;
                            }
                            throw $e;
                        }
                        $stats['pages']++;
                        $next = $this->apply($spaceId, $companyId, $env, $cnpj, $uid, $cursor, $distribution, $stats);
                        if ($distribution->documents === [] || $next <= $cursor) {
                            $cursor = max($cursor, $next);
                            $finished = true;
                            return;
                        }
                        $cursor = $next;
                    }
                });
            });
        } catch (FiscalCredentialException $e) {
            $this->markError((int)$cursorRow['id'], $e->getMessage());
            throw new DomainException($e->getMessage());
        } catch (QueryException $e) {
            $this->markError((int)$cursorRow['id'], 'adn_query_failed');
            throw new AdnSyncException('adn_query_failed', $e->httpStatus);
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'adn_sync_concurrent') {
                $this->markError((int)$cursorRow['id'], mb_substr($e->getMessage(), 0, 80));
            }
            throw $e;
        } catch (NetworkException $e) {
            // The transport refused an oversized or undecodable batch before the library inflated it.
            $code = $e->getMessage() === AdnDistributionTransport::TOO_LARGE ? AdnDistributionTransport::TOO_LARGE
                : 'adn_query_failed';
            $this->markError((int)$cursorRow['id'], $code);
            throw new AdnSyncException($code, null);
        } catch (\Throwable $e) {
            $this->markError((int)$cursorRow['id'], 'adn_query_failed');
            throw new AdnSyncException('adn_query_failed', null);
        }
        return ['environment' => $env, 'issuerCnpj' => $cnpj, 'startNsu' => $start, 'lastNsu' => $cursor,
            'finished' => $finished, 'requests' => $session->started(), 'source' => AdnDistributionTransport::BASES[$env]]
            + $stats + ['readOnly' => true];
    }

    /**
     * Cursor and reconciliation of the stored ADN documents with the local NFS-e records. Read-only.
     * @return array<string,mixed>
     */
    public function status(int $spaceId, int $companyId, string $issuerCnpj): array {
        $cnpj = $this->authorizeRead($spaceId, $companyId, $issuerCnpj);
        $q = $this->db->getQueryBuilder();
        $q->select('environment', 'last_nsu', 'last_success_at', 'last_error', 'updated_at')->from(self::CURSORS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('issuer_cnpj', $q->createNamedParameter($cnpj)))
            ->orderBy('environment', 'ASC');
        $cursors = array_map(static fn(array $r): array => ['environment' => (string)$r['environment'],
            'lastNsu' => (int)$r['last_nsu'],
            'lastSuccessAt' => $r['last_success_at'] === null ? null : (int)$r['last_success_at'],
            'lastError' => $r['last_error'], 'updatedAt' => (int)$r['updated_at']],
            $q->executeQuery()->fetchAll());
        $q = $this->db->getQueryBuilder();
        $q->select('environment', 'fiscal_role', 'access_key', 'event_type')->from(self::DOCUMENTS);
        $this->scope($q, $spaceId, $companyId, $cnpj);
        $rows = $q->executeQuery()->fetchAll();
        $local = $this->localByKey($spaceId, $companyId, array_column($rows, 'access_key'));
        $out = [];
        foreach ($rows as $r) {
            $env = (string)$r['environment'];
            $out[$env] ??= ['documents' => 0, 'byRole' => array_fill_keys(self::ROLES, 0), 'emittedKnownLocally' => 0,
                'emittedNotKnownLocally' => 0, 'cancellationEvents' => 0, 'cancelledElsewhere' => 0,
                'substitutionCancellationEvents' => 0];
            $out[$env]['documents']++;
            $out[$env]['byRole'][(string)$r['fiscal_role']] = ($out[$env]['byRole'][(string)$r['fiscal_role']] ?? 0) + 1;
            $l = $local[(string)$r['access_key']] ?? null;
            if ($r['fiscal_role'] === 'emitted') {
                $out[$env][$l === null ? 'emittedNotKnownLocally' : 'emittedKnownLocally']++;
            }
            $eventType = strtoupper(trim((string)($r['event_type'] ?? '')));
            if ($r['fiscal_role'] === 'event' && in_array($eventType, self::SUBSTITUTION_CANCELLATION_EVENT_TYPES, true)) {
                // Replaced by a substitute NFS-e: not a cancellation to reconcile.
                $out[$env]['substitutionCancellationEvents']++;
            } elseif ($r['fiscal_role'] === 'event' && in_array($eventType, self::CANCELLATION_EVENT_TYPES, true)) {
                $out[$env]['cancellationEvents']++;
                if ($l !== null && !$l['cancelled']) {
                    // Cancelled in the national environment, still accepted here: needs an operator.
                    $out[$env]['cancelledElsewhere']++;
                }
            }
        }
        return ['issuerCnpj' => $cnpj, 'cursors' => $cursors, 'reconciliation' => $out,
            'syncEnabled' => ['restricted' => $this->transport->enabledFor('restricted'),
                'production' => $this->transport->enabledFor('production')]];
    }

    /**
     * Stored ADN documents (metadata only, never the XML), newest NSU last, with their local counterpart.
     * @return array<string,mixed>
     */
    public function documents(int $spaceId, int $companyId, string $issuerCnpj, string $environment = '',
        string $role = '', bool $notKnownOnly = false, int $afterId = 0, int $limit = 50): array {
        $cnpj = $this->authorizeRead($spaceId, $companyId, $issuerCnpj);
        if ($environment !== '' && !isset(AdnDistributionTransport::BASES[$environment])) {
            throw new DomainException('environment_invalid');
        }
        if ($role !== '' && !in_array($role, self::ROLES, true)) {
            throw new DomainException('adn_role_invalid');
        }
        if ($afterId < 0 || $limit < 1 || $limit > self::LIST_MAX) {
            throw new DomainException('pagination_invalid');
        }
        $out = [];
        $more = true;
        // "Not known locally" is decided after the query: read batches until the page is full or rows run out.
        while (count($out) < $limit && $more) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'environment', 'nsu', 'access_key', 'doc_type', 'event_type', 'generated_at', 'fiscal_role',
                'nfse_number', 'competence', 'service_minor', 'emitter_doc', 'taker_doc', 'xml_sha256', 'xml_size',
                'created_at')->from(self::DOCUMENTS);
            $this->scope($q, $spaceId, $companyId, $cnpj);
            $q->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)));
            if ($environment !== '') {
                $q->andWhere($q->expr()->eq('environment', $q->createNamedParameter($environment)));
            }
            if ($role !== '') {
                $q->andWhere($q->expr()->eq('fiscal_role', $q->createNamedParameter($role)));
            }
            $q->orderBy('id', 'ASC')->setMaxResults($limit + 1);
            $rows = $q->executeQuery()->fetchAll();
            $more = count($rows) > $limit;
            $local = $this->localByKey($spaceId, $companyId, array_column($rows, 'access_key'));
            foreach ($rows as $r) {
                if (count($out) === $limit) {
                    $more = true;
                    break;
                }
                $afterId = (int)$r['id'];
                $l = $local[(string)$r['access_key']] ?? null;
                if (!$notKnownOnly || $l === null) {
                    $out[] = self::present($r, $l);
                }
            }
        }
        $next = $more && $out !== [] ? (int)$out[count($out) - 1]['id'] : null;
        return ['documents' => $out, 'nextAfterId' => $next];
    }

    /**
     * One stored ADN document with its XML (as distributed). Operator only.
     * @return array<string,mixed>
     */
    public function document(int $spaceId, int $companyId, string $issuerCnpj, int $id): array {
        $this->finance->requireModule($spaceId, DraftService::MODULE, 'operator');
        $cnpj = (string)preg_replace('/\D+/', '', $issuerCnpj);
        $this->finance->requireCompanyCnpj($spaceId, DraftService::MODULE, $companyId, $cnpj);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::DOCUMENTS);
        $this->scope($q, $spaceId, $companyId, $cnpj);
        $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative() ?: throw new DomainException('adn_document_not_found');
        $local = $this->localByKey($spaceId, $companyId, [(string)$row['access_key']]);
        return ['document' => self::present($row, $local[(string)$row['access_key']] ?? null),
            'xml' => $row['xml'] === null ? null : (string)$row['xml']];
    }

    // ------------------------------------------------------------------------------ write path

    /**
     * Stores one batch and advances the cursor in the same transaction, fenced by the observed NSU.
     * @param array<string,mixed> $stats
     */
    private function apply(int $spaceId, int $companyId, string $env, string $cnpj, string $uid, int $observed,
        AdnDistributionData $distribution, array &$stats): int {
        $next = $observed;
        $this->db->beginTransaction();
        try {
            foreach ($distribution->documents as $document) {
                $stats['documents']++;
                if ($document->nsu === null || $document->nsu < 1) {
                    $stats['withoutNsu']++;
                    continue;
                }
                $next = max($next, $document->nsu);
                if ($this->hasNsu($spaceId, $companyId, $env, $cnpj, $document->nsu)) {
                    $stats['duplicates']++;
                    continue;
                }
                $xml = $document->xml;
                $eventType = trim((string)$document->tipoEvento);
                $docType = mb_substr(trim($document->tipoDocumento), 0, 40);
                $meta = self::metadata($xml);
                $role = self::classify($meta, $cnpj, $docType, $eventType);
                $key = AccessKey::clean((string)$document->chaveAcesso);
                if ($key === '' && $meta['key'] !== null) {
                    $key = $meta['key'];
                }
                $this->insert(self::DOCUMENTS, [
                    'space_id' => $spaceId, 'company_id' => $companyId, 'environment' => $env, 'issuer_cnpj' => $cnpj,
                    'nsu' => $document->nsu, 'access_key' => $key === '' ? null : mb_substr($key, 0, 50),
                    'doc_type' => $docType === '' ? 'NENHUM' : $docType,
                    'event_type' => $eventType === '' ? null : mb_substr($eventType, 0, 20),
                    'generated_at' => $document->dataHoraGeracao === null ? null
                        : mb_substr($document->dataHoraGeracao, 0, 40),
                    'fiscal_role' => $role, 'nfse_number' => $meta['number'], 'competence' => $meta['competence'],
                    'service_minor' => $meta['serviceMinor'], 'emitter_doc' => $meta['emitter'],
                    'taker_doc' => $meta['taker'],
                    'xml' => $xml !== null && strlen($xml) <= self::XML_MAX ? $xml : null,
                    'xml_sha256' => $xml === null ? null : hash('sha256', $xml),
                    'xml_size' => $xml === null ? null : strlen($xml),
                    'created_by' => $uid, 'created_at' => time(),
                ]);
                $stats['stored']++;
                $stats['byRole'][$role]++;
            }
            // UltimoNSU is the distribution's overall last NSU, not this page's: only an empty page may jump to it.
            // Otherwise the cursor advances to the highest document NSU of the page, so no document is skipped.
            if ($distribution->documents === [] && $distribution->ultimoNsu !== null) {
                $next = max($next, $distribution->ultimoNsu);
            }
            // Fenced by the observed NSU. A batch that does not move the cursor changes no fenced value, and some
            // databases report 0 affected rows for an unchanged row: re-read the fence instead.
            $q = $this->db->getQueryBuilder();
            $q->update(self::CURSORS)
                ->set('last_nsu', $q->createNamedParameter($next, IQueryBuilder::PARAM_INT))
                ->set('last_success_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->set('last_error', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('updated_by', $q->createNamedParameter($uid))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
            $this->cursorScope($q, $spaceId, $companyId, $env, $cnpj);
            $q->andWhere($q->expr()->eq('last_nsu', $q->createNamedParameter($observed, IQueryBuilder::PARAM_INT)));
            $updated = $q->executeStatement();
            if ($updated !== 1 && ($next !== $observed || $this->cursorNsu($spaceId, $companyId, $env, $cnpj) !== $observed)) {
                throw new DomainException('adn_sync_concurrent');
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('adn_sync_concurrent', previous: $e);
            }
            throw $e;
        }
        return $next;
    }

    /** @return array<string,mixed> the cursor row of the scope, created at NSU 0 when missing */
    private function cursorRow(int $spaceId, int $companyId, string $env, string $cnpj, string $uid): array {
        $find = function () use ($spaceId, $companyId, $env, $cnpj): ?array {
            $q = $this->db->getQueryBuilder();
            $q->select('*')->from(self::CURSORS);
            $this->cursorScope($q, $spaceId, $companyId, $env, $cnpj);
            return $q->executeQuery()->fetchAssociative() ?: null;
        };
        $row = $find();
        if ($row !== null) {
            return $row;
        }
        try {
            $this->insert(self::CURSORS, ['space_id' => $spaceId, 'company_id' => $companyId, 'environment' => $env,
                'issuer_cnpj' => $cnpj, 'last_nsu' => 0, 'last_success_at' => null, 'last_error' => null,
                'updated_by' => $uid, 'created_at' => time(), 'updated_at' => time()]);
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
        return $find() ?? throw new DomainException('adn_sync_concurrent');
    }

    private function markError(int $cursorId, string $code): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::CURSORS)
            ->set('last_error', $q->createNamedParameter($code))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($cursorId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    private function cursorScope(IQueryBuilder $q, int $spaceId, int $companyId, string $env, string $cnpj): void {
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('environment', $q->createNamedParameter($env)))
            ->andWhere($q->expr()->eq('issuer_cnpj', $q->createNamedParameter($cnpj)));
    }

    private function cursorNsu(int $spaceId, int $companyId, string $env, string $cnpj): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('last_nsu')->from(self::CURSORS);
        $this->cursorScope($q, $spaceId, $companyId, $env, $cnpj);
        $v = $q->executeQuery()->fetchOne();
        return $v === false ? null : (int)$v;
    }

    private function hasNsu(int $spaceId, int $companyId, string $env, string $cnpj, int $nsu): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from(self::DOCUMENTS);
        $this->scope($q, $spaceId, $companyId, $cnpj);
        $q->andWhere($q->expr()->eq('environment', $q->createNamedParameter($env)))
            ->andWhere($q->expr()->eq('nsu', $q->createNamedParameter($nsu, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    // ------------------------------------------------------------------------------ reads

    /**
     * Local counterparts of access keys: an accepted submission of the company (any draft, invoice or not)
     * and whether its cancellation is registered here.
     * @param list<mixed> $keys
     * @return array<string,array{submissionId:int,draftId:int,environment:string,cancelled:bool}>
     */
    private function localByKey(int $spaceId, int $companyId, array $keys): array {
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys), static fn(string $k): bool => $k !== '')));
        $out = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'draft_id', 'environment', 'access_key')->from(FiscalSubmissionRepository::TABLE)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('accepted')))
                ->andWhere($q->expr()->in('access_key', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAll() as $r) {
                $out[(string)$r['access_key']] = ['submissionId' => (int)$r['id'], 'draftId' => (int)$r['draft_id'],
                    'environment' => (string)$r['environment'], 'cancelled' => false];
            }
            $q = $this->db->getQueryBuilder();
            $q->select('access_key')->from(FiscalEvidenceRepository::CANCELLATIONS)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('registered')))
                ->andWhere($q->expr()->in('access_key', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAll() as $r) {
                if (isset($out[(string)$r['access_key']])) {
                    $out[(string)$r['access_key']]['cancelled'] = true;
                }
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $r @param array<string,mixed>|null $local @return array<string,mixed> */
    private static function present(array $r, ?array $local): array {
        return ['id' => (int)$r['id'], 'environment' => (string)$r['environment'], 'nsu' => (int)$r['nsu'],
            'accessKey' => $r['access_key'], 'documentType' => (string)$r['doc_type'], 'eventType' => $r['event_type'],
            'generatedAt' => $r['generated_at'], 'role' => (string)$r['fiscal_role'], 'nfseNumber' => $r['nfse_number'],
            'competence' => $r['competence'],
            'serviceMinor' => $r['service_minor'] === null ? null : (int)$r['service_minor'],
            'emitterDocument' => $r['emitter_doc'], 'takerDocument' => $r['taker_doc'],
            'xmlSha256' => $r['xml_sha256'], 'xmlSize' => $r['xml_size'] === null ? null : (int)$r['xml_size'],
            'knownLocally' => $local !== null, 'local' => $local, 'createdAt' => (int)$r['created_at']];
    }

    // ------------------------------------------------------------------------------ XML

    /**
     * A few facts of a distributed NFS-e / DPS / event XML (local-name XPath, no network, no entities).
     * @return array{key:?string,number:?string,competence:?string,serviceMinor:?int,emitter:?string,taker:?string,intermediary:?string}
     */
    public static function metadata(?string $xml): array {
        $out = ['key' => null, 'number' => null, 'competence' => null, 'serviceMinor' => null, 'emitter' => null,
            'taker' => null, 'intermediary' => null];
        // Oversized documents keep their metadata from the distribution envelope and their hash only.
        if ($xml === null || strlen($xml) > self::XML_MAX || trim($xml) === '' || stripos($xml, '<!DOCTYPE') !== false) {
            return $out;
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $dom->doctype !== null) {
                return $out;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $x = new \DOMXPath($dom);
        $first = static function (array $paths) use ($x): ?string {
            foreach ($paths as $path) {
                $nodes = $x->query($path);
                if ($nodes !== false && $nodes->length > 0) {
                    $text = trim((string)$nodes->item(0)?->textContent);
                    if ($text !== '') {
                        return $text;
                    }
                }
            }
            return null;
        };
        $n = static fn(string $name): string => '*[local-name()="' . $name . '"]';
        $doc = static fn(?string $v): ?string => $v === null ? null
            : (($d = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $v))) === '' ? null : mb_substr($d, 0, 14));
        $id = $first(['//' . $n('infNFSe') . '/@Id']);
        if ($id !== null && preg_match('/^NFS(' . AccessKey::SHAPE . ')$/D', strtoupper($id), $m) === 1) {
            $out['key'] = $m[1];
        }
        $number = $first(['//' . $n('infNFSe') . '/' . $n('nNFSe')]);
        $out['number'] = $number === null ? null : mb_substr($number, 0, 20);
        $competence = $first(['//' . $n('infDPS') . '/' . $n('dCompet')]);
        $out['competence'] = $competence !== null && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $competence) === 1
            ? $competence : null;
        $out['serviceMinor'] = self::minor($first(['//' . $n('infDPS') . '/' . $n('valores') . '/' . $n('vServPrest')
            . '/' . $n('vServ')]));
        $dps = '//' . $n('infDPS') . '/';
        $out['emitter'] = $doc($first(['//' . $n('infNFSe') . '/' . $n('emit') . '/' . $n('CNPJ'),
            '//' . $n('infNFSe') . '/' . $n('emit') . '/' . $n('CPF'), $dps . $n('prest') . '/' . $n('CNPJ'),
            $dps . $n('prest') . '/' . $n('CPF')]));
        $out['taker'] = $doc($first([$dps . $n('toma') . '/' . $n('CNPJ'), $dps . $n('toma') . '/' . $n('CPF')]));
        $out['intermediary'] = $doc($first([$dps . $n('interm') . '/' . $n('CNPJ'), $dps . $n('interm') . '/' . $n('CPF')]));
        return $out;
    }

    /**
     * akaunting-nfse AdnImportCandidateClassifier: the company's role in a distributed document.
     * @param array{emitter:?string,taker:?string,intermediary:?string} $meta
     */
    public static function classify(array $meta, string $cnpj, string $documentType, string $eventType): string {
        if ($eventType !== '' || str_contains(strtoupper($documentType), 'EVENT')) {
            return 'event';
        }
        return match (true) {
            $meta['emitter'] !== null && $meta['emitter'] === $cnpj => 'emitted',
            $meta['taker'] !== null && $meta['taker'] === $cnpj => 'received',
            $meta['intermediary'] !== null && $meta['intermediary'] === $cnpj => 'intermediated',
            default => 'unknown',
        };
    }

    /** "1234.5" -> 123450; null when not a plain non-negative decimal with up to 2 places. */
    public static function minor(?string $value): ?int {
        if ($value === null || preg_match('/^([0-9]{1,15})(?:\.([0-9]{1,2}))?$/D', trim($value), $m) !== 1) {
            return null;
        }
        return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
    }

    // ------------------------------------------------------------------------------ helpers

    private function authorizeRead(int $spaceId, int $companyId, string $issuerCnpj): string {
        $this->finance->requireModule($spaceId, DraftService::MODULE);
        // Viewers read the status and the metadata: company resolution is an operator capability in the core
        // API, so the queries are bound by space, company and issuer CNPJ (scope()) instead.
        return BulkNfseService::readScope($companyId, $issuerCnpj);
    }

    private function scope(IQueryBuilder $q, int $spaceId, int $companyId, string $cnpj): void {
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('company_id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('issuer_cnpj', $q->createNamedParameter($cnpj)));
    }

    /** @param array<string,mixed> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $field => $value) {
            $params[$field] = $q->createNamedParameter($value, match (true) {
                $value === null => IQueryBuilder::PARAM_NULL,
                is_int($value) => IQueryBuilder::PARAM_INT,
                default => IQueryBuilder::PARAM_STR,
            });
        }
        $q->insert($table)->values($params)->executeStatement();
    }

    private function requireLibrary(): void {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (!class_exists(AdnClient::class) && is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists(AdnClient::class)) {
            throw new DomainException('library_unavailable');
        }
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
