<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Listener;

use OCA\LibreFinanceNfse\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Adds this app's screen to the LibreFinance page (core LoadModuleScreensEvent, core 0.18.80 or later;
 * an older core never dispatches it). The same bundle also serves this app's own page.
 *
 * @template-implements IEventListener<Event>
 */
final class ScreensListener implements IEventListener {
    public const EVENT = 'OCA\LibreFinance\PublicAPI\LoadModuleScreensEvent';
    public const SCRIPT = 'main';

    public function handle(Event $event): void {
        if (!is_a($event, self::EVENT)) {
            return;
        }
        $event->addScript(Application::APP_ID, self::SCRIPT);
        Util::addStyle(Application::APP_ID, self::SCRIPT);
    }
}
