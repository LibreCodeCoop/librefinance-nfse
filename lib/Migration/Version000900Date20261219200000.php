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
 * Additive: append-only approximate tax sources (Lei 12.741/2012), ported from akaunting-nfse
 * nfse_approximate_tax_sources. Rows are never updated or deleted. Percentages are stored as
 * normalized two-decimal strings ("13.45") so every database keeps the declared value exactly;
 * dates are Y-m-d strings, compared lexicographically.
 */
final class Version000900Date20261219200000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfn_approx_tax_sources')) {
            return null;
        }
        $t = $schema->createTable('lfn_approx_tax_sources');
        $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
        $t->addColumn('space_id', 'bigint', ['notnull' => true]);
        $t->addColumn('company_id', 'bigint', ['notnull' => true]);
        $t->addColumn('national_service_code', 'string', ['notnull' => true, 'length' => 6]);
        $t->addColumn('simples_option', 'smallint', ['notnull' => true]);
        $t->addColumn('competence_from', 'string', ['notnull' => true, 'length' => 10]);
        $t->addColumn('competence_until', 'string', ['notnull' => false, 'length' => 10]);
        $t->addColumn('source_kind', 'string', ['notnull' => true, 'length' => 32]);
        $t->addColumn('source_name', 'string', ['notnull' => true, 'length' => 160]);
        $t->addColumn('source_version', 'string', ['notnull' => true, 'length' => 80]);
        $t->addColumn('source_reference', 'string', ['notnull' => true, 'length' => 255]);
        $t->addColumn('federal_percent', 'string', ['notnull' => true, 'length' => 6]);
        $t->addColumn('state_percent', 'string', ['notnull' => true, 'length' => 6]);
        $t->addColumn('municipal_percent', 'string', ['notnull' => true, 'length' => 6]);
        $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'bigint', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        // Also serves the resolution lookup (space, company, service, regime, start).
        $t->addUniqueIndex(['space_id', 'company_id', 'national_service_code', 'simples_option', 'competence_from',
            'source_version'], 'lfn_aprox_src_ver');
        return $schema;
    }
}
