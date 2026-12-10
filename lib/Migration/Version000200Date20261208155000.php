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
 * Adds append-only, company-scoped issuer profile revisions. Existing draft
 * tables are not touched. No secret material is stored: only a scoped
 * credential reference.
 */
final class Version000200Date20261208155000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfn_issuer_profiles')) {
            $t = $schema->createTable('lfn_issuer_profiles');
            $t->addColumn('id', 'integer', ['notnull' => true, 'autoincrement' => true]);
            $t->addColumn('space_id', 'integer', ['notnull' => true]);
            $t->addColumn('company_id', 'integer', ['notnull' => true]);
            $t->addColumn('revision', 'integer', ['notnull' => true]);
            $t->addColumn('schema_version', 'integer', ['notnull' => true]);
            $t->addColumn('profile_hash', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('issuer_cnpj', 'string', ['notnull' => true, 'length' => 14]);
            $t->addColumn('municipality_code', 'string', ['notnull' => true, 'length' => 7]);
            $t->addColumn('service_code', 'string', ['notnull' => true, 'length' => 15]);
            $t->addColumn('municipal_registration', 'string', ['notnull' => false, 'length' => 15]);
            $t->addColumn('simples_option', 'string', ['notnull' => true, 'length' => 1]);
            $t->addColumn('simples_apuration', 'string', ['notnull' => false, 'length' => 1]);
            $t->addColumn('special_regime', 'string', ['notnull' => true, 'length' => 1]);
            $t->addColumn('issqn_taxation', 'string', ['notnull' => true, 'length' => 1]);
            $t->addColumn('credential_ref', 'string', ['notnull' => true, 'length' => 128]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'integer', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'company_id', 'revision'], 'lfn_ip_rev');
            $t->addIndex(['space_id', 'company_id'], 'lfn_ip_company');
        }
        return $schema;
    }
}
