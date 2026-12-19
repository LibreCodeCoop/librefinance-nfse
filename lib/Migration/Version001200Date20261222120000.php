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
 * Additive (docs/TAKER-EMAIL.md):
 *  - lfn_mail_settings: one row per (space, company) with the NFS-e e-mail settings (automatic sending, default
 *    off; Cc/Bcc; Reply-To; subject and body templates, null = the default template);
 *  - lfn_mail_log: one row per send attempt (automatic or manual) of an accepted NFS-e to its taker, with the
 *    recipients actually used (audit), the outcome and the actor. `auto_key` is unique: the automatic sending
 *    happens at most once per accepted NFS-e; manual sends (resends) have no key and add a row each.
 * Portable types only; short index names.
 */
final class Version001200Date20261222120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('lfn_mail_settings')) {
            $t = $schema->createTable('lfn_mail_settings');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true]);
            $t->addColumn('company_id', 'bigint', ['notnull' => true]);
            $t->addColumn('auto_send', 'smallint', ['notnull' => true, 'default' => 0]);
            $t->addColumn('cc', 'string', ['notnull' => false, 'length' => 1400]);
            $t->addColumn('bcc', 'string', ['notnull' => false, 'length' => 1400]);
            $t->addColumn('reply_to', 'string', ['notnull' => false, 'length' => 254]);
            $t->addColumn('subject', 'string', ['notnull' => false, 'length' => 255]);
            $t->addColumn('body', 'text', ['notnull' => false]);
            $t->addColumn('revision', 'integer', ['notnull' => true, 'default' => 1]);
            $t->addColumn('updated_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['space_id', 'company_id'], 'lfn_mails_co');
            $changed = true;
        }
        if (!$schema->hasTable('lfn_mail_log')) {
            $t = $schema->createTable('lfn_mail_log');
            $t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('space_id', 'bigint', ['notnull' => true]);
            $t->addColumn('company_id', 'bigint', ['notnull' => true]);
            $t->addColumn('draft_id', 'bigint', ['notnull' => true]);
            $t->addColumn('submission_id', 'bigint', ['notnull' => true]);
            $t->addColumn('document_id', 'bigint', ['notnull' => false]);
            $t->addColumn('environment', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('kind', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('send_trigger', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('auto_key', 'string', ['notnull' => false, 'length' => 64]);
            $t->addColumn('recipient', 'string', ['notnull' => false, 'length' => 254]);
            $t->addColumn('cc', 'string', ['notnull' => false, 'length' => 1400]);
            $t->addColumn('bcc', 'string', ['notnull' => false, 'length' => 1400]);
            $t->addColumn('recipient_source', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('override_reason', 'string', ['notnull' => false, 'length' => 255]);
            $t->addColumn('subject', 'string', ['notnull' => false, 'length' => 300]);
            $t->addColumn('attachments', 'string', ['notnull' => false, 'length' => 255]);
            $t->addColumn('status', 'string', ['notnull' => true, 'length' => 16]);
            $t->addColumn('error_code', 'string', ['notnull' => false, 'length' => 80]);
            $t->addColumn('created_by', 'string', ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_at', 'bigint', ['notnull' => true]);
            $t->addColumn('updated_at', 'bigint', ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['auto_key'], 'lfn_maill_auto');
            $t->addIndex(['space_id', 'company_id', 'draft_id'], 'lfn_maill_draft');
            $t->addIndex(['space_id', 'company_id', 'document_id'], 'lfn_maill_doc');
            $t->addIndex(['submission_id', 'created_at'], 'lfn_maill_sub');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
