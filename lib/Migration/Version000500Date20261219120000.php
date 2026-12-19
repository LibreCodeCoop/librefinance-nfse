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
 * Additive: production environment and configurable DPS series.
 *  - lfn_issuer_profiles gains `environment` ('restricted' | 'production') and `dps_series`
 *    (five digits). Existing revisions keep their data and read as restricted / 00001.
 *  - lfn_submissions: produção and produção restrita are separate SEFIN databases and the
 *    official DPS id carries no environment, so the same series + number (and the same DPS
 *    id) may legitimately exist once per environment. The uniqueness of the DPS number and
 *    of the DPS id becomes per environment. Every existing row stays unique under the new,
 *    wider keys, so no data is rewritten.
 */
final class Version000500Date20261219120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfn_issuer_profiles')) {
            $t = $schema->getTable('lfn_issuer_profiles');
            if (!$t->hasColumn('environment')) {
                $t->addColumn('environment', 'string', ['notnull' => false, 'length' => 16, 'default' => 'restricted']);
            }
            if (!$t->hasColumn('dps_series')) {
                $t->addColumn('dps_series', 'string', ['notnull' => false, 'length' => 5, 'default' => '00001']);
            }
        }
        if ($schema->hasTable('lfn_submissions')) {
            $t = $schema->getTable('lfn_submissions');
            if ($t->hasIndex('lfn_sub_number')) {
                $t->dropIndex('lfn_sub_number');
            }
            if (!$t->hasIndex('lfn_sub_env_number')) {
                $t->addUniqueIndex(['issuer_cnpj', 'environment', 'dps_serie', 'dps_number'], 'lfn_sub_env_number');
            }
            if ($t->hasIndex('lfn_sub_dpsid')) {
                $t->dropIndex('lfn_sub_dpsid');
            }
            if (!$t->hasIndex('lfn_sub_env_dpsid')) {
                $t->addUniqueIndex(['environment', 'dps_id'], 'lfn_sub_env_dpsid');
            }
        }
        return $schema;
    }
}
