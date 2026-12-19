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
 * Additive: append-only per-category issuance policies and tax fiscal associations, ported from
 * akaunting-nfse (nfse_category_issuance_policies, nfse_tax_fiscal_associations). Rows are never
 * updated or deleted; (scope, subject, revision) is unique so concurrent writers cannot fork a history.
 */
final class Version000800Date20261219180000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lfn_category_policies')) {
            $t = $schema->createTable('lfn_category_policies');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true]);
            $t->addColumn('company_id', 'bigint', ['notnull' => true]);
            $t->addColumn('category_id', 'bigint', ['notnull' => true]);
            $t->addColumn('revision', 'integer', ['notnull' => true]);
            $t->addColumn('mode', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('previous_mode', 'string', ['notnull' => false, 'length' => 16]);
            $t->addColumn('justification', 'text', ['notnull' => true]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'company_id', 'category_id', 'revision'], 'lfn_catpol_rev');
            $changed = true;
        }
        if (!$schema->hasTable('lfn_tax_associations')) {
            $t = $schema->createTable('lfn_tax_associations');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true]);
            $t->addColumn('company_id', 'bigint', ['notnull' => true]);
            $t->addColumn('tax_code', 'string', ['notnull' => true, 'length' => 40]);
            $t->addColumn('revision', 'integer', ['notnull' => true]);
            $t->addColumn('fiscal_identity', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('fiscal_role', 'string', ['notnull' => true, 'length' => 32]);
            $t->addColumn('effective_from', 'string', ['notnull' => true, 'length' => 10]);
            $t->addColumn('justification', 'text', ['notnull' => true]);
            $t->addColumn('supersedes_id', 'bigint', ['notnull' => false]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'company_id', 'tax_code', 'revision'], 'lfn_taxassoc_rev');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
