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
 * Additive (docs/BULK-AND-ADN.md):
 *  - lfn_bulk_runs: one row per bulk NFS-e request (run_mode emit / submit) with its per-invoice results (JSON);
 *  - lfn_adn_cursors: the ADN distribution cursor (last NSU) per space, company, environment and issuer CNPJ;
 *  - lfn_adn_documents: each DF-e distributed by the ADN (NFS-e, events), unique per scope and NSU, with its
 *    metadata, the company's role in it and the XML as distributed (evidence).
 * Portable types only; short index names.
 */
final class Version001300Date20261223120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lfn_bulk_runs')) {
            $t = $schema->createTable('lfn_bulk_runs');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true]);
            $t->addColumn('company_id', 'bigint', ['notnull' => true]);
            $t->addColumn('issuer_cnpj', 'string', ['notnull' => true, 'length' => 14]);
            $t->addColumn('run_mode', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('environment', 'string', ['notnull' => false, 'length' => 16]);
            $t->addColumn('requested', 'integer', ['notnull' => true]);
            $t->addColumn('aborted', 'string', ['notnull' => false, 'length' => 80]);
            $t->addColumn('results', 'text', ['notnull' => true]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['space_id', 'company_id', 'id'], 'lfn_bulkr_co');
            $changed = true;
        }
        if (!$schema->hasTable('lfn_adn_cursors')) {
            $t = $schema->createTable('lfn_adn_cursors');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true]);
            $t->addColumn('company_id', 'bigint', ['notnull' => true]);
            $t->addColumn('environment', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('issuer_cnpj', 'string', ['notnull' => true, 'length' => 14]);
            $t->addColumn('last_nsu', 'bigint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('last_success_at', 'bigint', ['notnull' => false]);
            $t->addColumn('last_error', 'string', ['notnull' => false, 'length' => 80]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'company_id', 'environment', 'issuer_cnpj'], 'lfn_adnc_scope');
            $changed = true;
        }
        if (!$schema->hasTable('lfn_adn_documents')) {
            $t = $schema->createTable('lfn_adn_documents');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true]);
            $t->addColumn('company_id', 'bigint', ['notnull' => true]);
            $t->addColumn('environment', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('issuer_cnpj', 'string', ['notnull' => true, 'length' => 14]);
            $t->addColumn('nsu', 'bigint', ['notnull' => true]);
            $t->addColumn('access_key', 'string', ['notnull' => false, 'length' => 50]);
            $t->addColumn('doc_type', 'string', ['notnull' => true, 'length' => 40]);
            $t->addColumn('event_type', 'string', ['notnull' => false, 'length' => 20]);
            $t->addColumn('generated_at', 'string', ['notnull' => false, 'length' => 40]);
            $t->addColumn('fiscal_role', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('nfse_number', 'string', ['notnull' => false, 'length' => 20]);
            $t->addColumn('competence', 'string', ['notnull' => false, 'length' => 10]);
            $t->addColumn('service_minor', 'bigint', ['notnull' => false]);
            $t->addColumn('emitter_doc', 'string', ['notnull' => false, 'length' => 14]);
            $t->addColumn('taker_doc', 'string', ['notnull' => false, 'length' => 14]);
            $t->addColumn('xml', 'text', ['notnull' => false]);
            $t->addColumn('xml_sha256', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('xml_size', 'bigint', ['notnull' => false]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'company_id', 'environment', 'issuer_cnpj', 'nsu'], 'lfn_adnd_nsu');
            $t->addIndex(['space_id', 'company_id', 'access_key'], 'lfn_adnd_key');
            $t->addIndex(['space_id', 'company_id', 'issuer_cnpj', 'fiscal_role'], 'lfn_adnd_role');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
