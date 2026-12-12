<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceNfse\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Additive only: durable restricted-environment submissions and an append-only
 * evidence log. lfn_drafts and lfn_issuer_profiles are not touched. No secret
 * material is stored, only non-secret scope, hashes and fiscal evidence.
 */
final class Version000300Date20261212150000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfn_submissions')) {
            $t = $schema->createTable('lfn_submissions');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('company_id', 'integer', ['notnull' => true]);
            $t->addColumn('draft_id', 'integer', ['notnull' => true]);
            $t->addColumn('draft_request_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('profile_revision', 'integer', ['notnull' => true]);
            $t->addColumn('credential_revision', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('issuer_cnpj', 'string', ['notnull' => true, 'length' => 14]);
            $t->addColumn('environment', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('schema_release', 'string', ['notnull' => true, 'length' => 8]);
            $t->addColumn('dps_serie', 'string', ['notnull' => true, 'length' => 5]);
            $t->addColumn('dps_number', 'integer', ['notnull' => true]);
            $t->addColumn('dps_id', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('attempts', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('unsigned_xml_sha256', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('signed_xml_sha256', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('signed_xml', 'text', ['notnull' => false]);
            $t->addColumn('certificate_fingerprint', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('http_status', 'integer', ['notnull' => false]);
            $t->addColumn('response_sha256', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('response_body', 'text', ['notnull' => false]);
            $t->addColumn('access_key', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('nfse_number', 'string', ['notnull' => false, 'length' => 32]);
            $t->addColumn('issued_at', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('error_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            // One submission per immutable draft revision. The DPS identity is global to the
            // issuer (CNPJ + series + number): the same issuer in several workspaces or
            // companies can never reuse a number. The official DPS id carries no environment.
            $t->addUniqueIndex(['space_id', 'company_id', 'draft_id', 'draft_request_hash'], 'lfn_sub_draft');
            $t->addUniqueIndex(['issuer_cnpj', 'dps_serie', 'dps_number'], 'lfn_sub_number');
            $t->addUniqueIndex(['dps_id'], 'lfn_sub_dpsid');
            $t->addIndex(['space_id', 'company_id'], 'lfn_sub_company');
        }
        if (!$schema->hasTable('lfn_submission_events')) {
            $t = $schema->createTable('lfn_submission_events');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('submission_id', 'integer', ['notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('company_id', 'integer', ['notnull' => true]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('attempt', 'integer', ['notnull' => true]);
            $t->addColumn('outcome', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('http_status', 'integer', ['notnull' => false]);
            $t->addColumn('payload_sha256', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('error_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['submission_id'], 'lfn_sev_sub');
        }
        return $schema;
    }
}
