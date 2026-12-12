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
 * Additive only: immutable fiscal evidence artifacts and one cancellation
 * record per fiscal document. lfn_drafts, lfn_issuer_profiles and
 * lfn_submissions (including every populated historical row) are not touched.
 * No secret material is stored, only fiscal evidence, hashes and scope.
 */
final class Version000400Date20261212150000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfn_fiscal_artifacts')) {
            $t = $schema->createTable('lfn_fiscal_artifacts');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('submission_id', 'integer', ['notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('company_id', 'integer', ['notnull' => true]);
            $t->addColumn('draft_id', 'integer', ['notnull' => true]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 32]);
            $t->addColumn('media_type', 'string', ['notnull' => true, 'length' => 48]);
            $t->addColumn('sha256', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('size_bytes', 'integer', ['notnull' => true]);
            $t->addColumn('content_b64', 'text', ['notnull' => true]);
            $t->addColumn('identity_verified', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('source', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            // Artifacts are append-only: the same bytes are stored once per document and kind.
            $t->addUniqueIndex(['submission_id', 'kind', 'sha256'], 'lfn_art_uq');
            $t->addIndex(['space_id', 'company_id', 'draft_id'], 'lfn_art_scope');
        }
        if (!$schema->hasTable('lfn_fiscal_cancellations')) {
            $t = $schema->createTable('lfn_fiscal_cancellations');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('submission_id', 'integer', ['notnull' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('company_id', 'integer', ['notnull' => true]);
            $t->addColumn('draft_id', 'integer', ['notnull' => true]);
            $t->addColumn('access_key', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('idempotency_sha256', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('request_sha256', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('reason_code', 'string', ['notnull' => true, 'length' => 2]);
            $t->addColumn('reason_text', 'string', ['notnull' => true, 'length' => 255]);
            $t->addColumn('event_sequence', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 24]);
            $t->addColumn('attempts', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('signed_event_xml', 'text', ['notnull' => false]);
            $t->addColumn('signed_event_sha256', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('http_status', 'integer', ['notnull' => false]);
            $t->addColumn('response_sha256', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('response_body', 'text', ['notnull' => false]);
            $t->addColumn('error_code', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->addColumn('updated_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            // One cancellation per fiscal document (event type 101101, sequence 1), and one
            // idempotency key per workspace/company: duplicates can never be created.
            $t->addUniqueIndex(['submission_id'], 'lfn_can_sub');
            $t->addUniqueIndex(['space_id', 'company_id', 'idempotency_sha256'], 'lfn_can_idem');
            $t->addIndex(['space_id', 'company_id', 'draft_id'], 'lfn_can_scope');
        }
        return $schema;
    }
}
