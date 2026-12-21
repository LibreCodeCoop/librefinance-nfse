<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Listener;

use OCA\LibreFinance\PublicAPI\RegisterFiscalDocumentSourcesEvent;
use OCA\LibreFinanceNfse\Service\NfseFiscalDocumentSource;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** Publishes the issued NFS-e to the core fiscal document contract (core 0.18.68 or later). */
final class FiscalDocumentSourceListener implements IEventListener {
    public function __construct(private NfseFiscalDocumentSource $source) {}

    public function handle(Event $event): void {
        if ($event instanceof RegisterFiscalDocumentSourcesEvent) {
            $event->register($this->source);
        }
    }
}
