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
 * Additive (docs/ARTIFACT-PATHS.md): lfn_artifact_files, one row per preserved fiscal artifact (NFS-e XML,
 * DANFSe PDF) written (or tried) to Nextcloud Files through the core, at the workspace's `nfse` file layout,
 * with the path, file id and core evidence id the core returned; status writing | stored | failed. The unique
 * artifact id makes the write idempotent: a stored artifact is never written again. The folder and name pattern
 * lives in the core (one template per file kind), never here.
 * Portable types only; short index names.
 */
final class Version001100Date20261221120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfn_artifact_files')) {
            $t = $schema->createTable('lfn_artifact_files');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true]);
            $t->addColumn('company_id', 'bigint', ['notnull' => true]);
            $t->addColumn('draft_id', 'bigint', ['notnull' => true]);
            $t->addColumn('submission_id', 'bigint', ['notnull' => true]);
            $t->addColumn('artifact_id', 'bigint', ['notnull' => true]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 32]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('path', 'string', ['notnull' => false, 'length' => 4000]);
            $t->addColumn('file_id', 'bigint', ['notnull' => false]);
            $t->addColumn('evidence_id', 'string', ['notnull' => false, 'length' => 100]);
            $t->addColumn('error_code', 'string', ['notnull' => false, 'length' => 80]);
            $t->addColumn('attempts', 'integer', ['notnull' => true, 'default' => 0]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['artifact_id'], 'lfn_artf_art');
            $t->addIndex(['space_id', 'company_id', 'draft_id'], 'lfn_artf_draft');
            return $schema;
        }
        return null;
    }
}
