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
 * Additive: the per-company fiscal settings of the issuer profile (schema 4), ported from the
 * akaunting-nfse company profile. Every column is nullable without a default: existing revisions
 * keep their data and read with neutral values (nothing configured, emission policy manual,
 * IBS/CBS disabled, establishment not confirmed). No index is added.
 */
final class Version000600Date20261219150000 extends SimpleMigrationStep {
    /** column => [type, length] */
    private const COLUMNS = [
        'uf' => ['string', 2],
        'municipality_name' => ['string', 255],
        'provider_phone' => ['string', 25],
        'provider_email' => ['string', 255],
        'est_confirmed' => ['smallint', null],
        'est_confirmed_cnpj' => ['string', 14],
        'est_confirmed_municipality' => ['string', 7],
        'est_confirmed_by' => ['string', 64],
        'est_confirmed_at' => ['bigint', null],
        'iss_retention_type' => ['string', 1],
        'issqn_immunity_type' => ['string', 1],
        'issqn_result_country' => ['string', 2],
        'issqn_suspension_type' => ['string', 1],
        'issqn_suspension_process' => ['string', 30],
        'emission_policy' => ['string', 16],
        'piscofins_cst' => ['string', 2],
        'piscofins_retention' => ['string', 1],
        'ibscbs_enabled' => ['smallint', null],
        'ibscbs_ind_final' => ['string', 1],
        'ibscbs_op_indicator' => ['string', 6],
        'ibscbs_ind_dest' => ['string', 1],
        'ibscbs_cst' => ['string', 3],
        'ibscbs_class_trib' => ['string', 6],
    ];

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('lfn_issuer_profiles')) {
            return null;
        }
        $t = $schema->getTable('lfn_issuer_profiles');
        $changed = false;
        foreach (self::COLUMNS as $name => [$type, $length]) {
            if ($t->hasColumn($name)) {
                continue;
            }
            $t->addColumn($name, $type, $length === null ? ['notnull' => false] : ['notnull' => false, 'length' => $length]);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
