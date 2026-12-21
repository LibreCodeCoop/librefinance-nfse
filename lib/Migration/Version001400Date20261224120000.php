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
 * Additive: the default service classification of the issuer profile (schema 5): cTribNac,
 * cTribMun, NBS and ISS rate used when a draft's facts omit them. Nullable without a default:
 * existing revisions read them as not configured. No index is added.
 */
final class Version001400Date20261224120000 extends SimpleMigrationStep {
    /** column => length (string) */
    private const COLUMNS = [
        'default_ctrib_nac' => 6,
        'default_ctrib_mun' => 3,
        'default_nbs' => 9,
        'default_iss_rate' => 5,
    ];

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfn_issuer_profiles')) {
            return null;
        }
        $t = $schema->getTable('lfn_issuer_profiles');
        $changed = false;
        foreach (self::COLUMNS as $name => $length) {
            if ($t->hasColumn($name)) {
                continue;
            }
            $t->addColumn($name, 'string', ['notnull' => false, 'length' => $length]);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
