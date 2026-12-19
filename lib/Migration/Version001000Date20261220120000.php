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
 * Additive: link between a core sales invoice and the NFS-e drafts/submissions made from it
 * (akaunting-nfse nfse_receipts.invoice_id, emission and substitution history). One row per
 * attempt; rows are never deleted. "One active NFS-e per invoice" is enforced portably by the
 * unique (space_id, document_id, slot) index: an active row holds slot "primary" (the current
 * emission) or "substitution" (a pending replacement); a finished row (rejected, cancelled,
 * substituted) gets the unique slot "closed:<id>". No partial indexes, no database-specific types.
 */
final class Version001000Date20261220120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if ($schema->hasTable('lfn_invoice_nfse')) {
            return null;
        }
        $t = $schema->createTable('lfn_invoice_nfse');
        $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
        $t->addColumn('space_id', 'bigint', ['notnull' => true]);
        $t->addColumn('company_id', 'bigint', ['notnull' => true]);
        $t->addColumn('document_id', 'bigint', ['notnull' => true]);
        $t->addColumn('draft_id', 'bigint', ['notnull' => true]);
        $t->addColumn('issuer_cnpj', 'string', ['notnull' => true, 'length' => 14]);
        $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
        $t->addColumn('slot', 'string', ['notnull' => true, 'length' => 40]);
        $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
        $t->addColumn('document_number', 'string', ['notnull' => false, 'length' => 120]);
        $t->addColumn('category_id', 'bigint', ['notnull' => false]);
        $t->addColumn('competence', 'string', ['notnull' => true, 'length' => 10]);
        $t->addColumn('amount_minor', 'bigint', ['notnull' => true]);
        $t->addColumn('facts', 'text', ['notnull' => true]);
        $t->addColumn('replaces_id', 'bigint', ['notnull' => false]);
        $t->addColumn('replaces_access_key', 'string', ['notnull' => false, 'length' => 64]);
        $t->addColumn('subst_reason_code', 'string', ['notnull' => false, 'length' => 2]);
        $t->addColumn('subst_reason', 'string', ['notnull' => false, 'length' => 255]);
        $t->addColumn('submission_id', 'bigint', ['notnull' => false]);
        $t->addColumn('environment', 'string', ['notnull' => false, 'length' => 16]);
        $t->addColumn('dps_id', 'string', ['notnull' => false, 'length' => 64]);
        $t->addColumn('access_key', 'string', ['notnull' => false, 'length' => 64]);
        $t->addColumn('nfse_number', 'string', ['notnull' => false, 'length' => 32]);
        $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
        $t->addColumn('created_at', 'bigint', ['notnull' => true]);
        $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
        $t->setPrimaryKey(['id']);
        $t->addUniqueIndex(['space_id', 'document_id', 'slot'], 'lfn_invnfse_slot');
        $t->addUniqueIndex(['space_id', 'draft_id'], 'lfn_invnfse_draft');
        $t->addIndex(['space_id', 'company_id', 'document_id'], 'lfn_invnfse_doc');
        return $schema;
    }
}
