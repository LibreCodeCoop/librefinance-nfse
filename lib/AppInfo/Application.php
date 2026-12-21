<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\AppInfo;
use OCA\LibreFinance\PublicAPI\RegisterModulesEvent;
use OCA\LibreFinanceNfse\Listener\ModuleRegistrationListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
final class Application extends App implements IBootstrap {
    public const APP_ID='librefinance_nfse';
    public function __construct(array $urlParams=[]) {parent::__construct(self::APP_ID,$urlParams);}
    public function register(IRegistrationContext $context):void {
        $context->registerEventListener(RegisterModulesEvent::class,ModuleRegistrationListener::class);
        // Issued NFS-e for other apps (core fiscal document contract). By name: the event class exists only
        // in core 0.18.68 or later, and it is never dispatched by older cores.
        $context->registerEventListener('OCA\LibreFinance\PublicAPI\RegisterFiscalDocumentSourcesEvent',
            \OCA\LibreFinanceNfse\Listener\FiscalDocumentSourceListener::class);
        // This app's screen inside the LibreFinance page (core 0.18.80 or later; by name, as above).
        $context->registerEventListener(\OCA\LibreFinanceNfse\Listener\ScreensListener::EVENT,
            \OCA\LibreFinanceNfse\Listener\ScreensListener::class);
        // Administrator-owned system config only; empty (default) means unavailable.
        $context->registerService(\OCA\LibreFinanceNfse\Service\FiscalCredentialProvider::class,
            static fn($c)=>new \OCA\LibreFinanceNfse\Service\RenderedFiscalCredentialProvider(
                $c->get(\OCP\IConfig::class)->getSystemValueString(
                    \OCA\LibreFinanceNfse\Service\RenderedFiscalCredentialProvider::CONFIG_KEY,'')));
        // Trusted, server-owned opt-ins, one per environment (restricted, production). Each is off
        // unless the administrator sets its system value to boolean true; no request can enable it.
        $context->registerService(\OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport::class,
            static function($c){
                $config=$c->get(\OCP\IConfig::class);
                return new \OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport(
                    $config->getSystemValue(\OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport::CONFIG_KEY,false)===true,
                    null,
                    $config->getSystemValue(\OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport::PRODUCTION_CONFIG_KEY,false)===true);
            });
        // Administrator-owned DPS next-number floor per environment and issuer (system value).
        $context->registerService(\OCA\LibreFinanceNfse\Service\FiscalSubmissionRepository::class,
            static fn($c)=>new \OCA\LibreFinanceNfse\Service\FiscalSubmissionRepository(
                $c->get(\OCP\IDBConnection::class),
                $c->get(\OCP\IConfig::class)->getSystemValue(
                    \OCA\LibreFinanceNfse\Service\FiscalSubmissionRepository::NEXT_NUMBER_CONFIG_KEY,[]),
                $c->get(\OCP\IAppConfig::class)));
        $context->registerService(\OCA\LibreFinanceNfse\Service\FiscalEvidenceService::class,
            static fn($c)=>new \OCA\LibreFinanceNfse\Service\FiscalEvidenceService(
                $c->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalSubmissionRepository::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalEvidenceRepository::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalEvidenceGateway::class),
                $c->get(\OCP\IUserSession::class),
                $c->get(\Psr\Log\LoggerInterface::class),
                // Trusted, server-owned opt-in (system value, boolean true only): also save retrieved
                // NFS-e XML/PDF in Nextcloud Files, where the workspace's `nfse` file layout says. Default off.
                $c->get(\OCP\IConfig::class)->getSystemValue(
                    \OCA\LibreFinanceNfse\Service\FiscalEvidenceService::LAYOUT_FILES_CONFIG_KEY, false) === true,
                // E-mail of the accepted NFS-e to its taker: company setting, default off (docs/TAKER-EMAIL.md).
                $c->get(\OCA\LibreFinanceNfse\Service\NfseMailService::class)));
        // Native mailer (OCP\Mail\IMailer); nothing is sent unless a company enables it or an operator asks.
        $context->registerService(\OCA\LibreFinanceNfse\Service\NfseMailService::class,
            static fn($c)=>new \OCA\LibreFinanceNfse\Service\NfseMailService(
                $c->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
                $c->get(\OCP\IDBConnection::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalSubmissionRepository::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalEvidenceRepository::class),
                $c->get(\OCP\Mail\IMailer::class),
                $c->get(\OCP\IUserSession::class),
                $c->get(\Psr\Log\LoggerInterface::class)));
        // Same trusted, server-owned opt-ins for evidence retrieval and cancellation; default off.
        $context->registerService(\OCA\LibreFinanceNfse\Service\FiscalEvidenceTransport::class,
            static function($c){
                $config=$c->get(\OCP\IConfig::class);
                return new \OCA\LibreFinanceNfse\Service\FiscalEvidenceTransport(
                    $config->getSystemValue(\OCA\LibreFinanceNfse\Service\FiscalEvidenceTransport::CONFIG_KEY,false)===true,
                    null,false,
                    $config->getSystemValue(\OCA\LibreFinanceNfse\Service\FiscalEvidenceTransport::PRODUCTION_CONFIG_KEY,false)===true);
            });
        // Municipal parameters (ADN parametrização) need the client certificate: same opt-ins, default off.
        $context->registerService(\OCA\LibreFinanceNfse\Service\MunicipalParametersTransport::class,
            static function($c){
                $config=$c->get(\OCP\IConfig::class);
                return new \OCA\LibreFinanceNfse\Service\MunicipalParametersTransport(
                    $config->getSystemValue(\OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport::CONFIG_KEY,false)===true,
                    null,
                    $config->getSystemValue(\OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport::PRODUCTION_CONFIG_KEY,false)===true);
            });
        // ADN DF-e distribution (read-only, client certificate): same per-environment opt-ins, default off.
        $context->registerService(\OCA\LibreFinanceNfse\Service\AdnDistributionTransport::class,
            static function($c){
                $config=$c->get(\OCP\IConfig::class);
                return new \OCA\LibreFinanceNfse\Service\AdnDistributionTransport(
                    $config->getSystemValue(\OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport::CONFIG_KEY,false)===true,
                    null,
                    $config->getSystemValue(\OCA\LibreFinanceNfse\Service\FiscalSubmissionTransport::PRODUCTION_CONFIG_KEY,false)===true);
            });
        // Bulk NFS-e: loosely typed profile/gateway collaborators (see BulkNfseService), wired explicitly.
        $context->registerService(\OCA\LibreFinanceNfse\Service\BulkNfseService::class,
            static fn($c)=>new \OCA\LibreFinanceNfse\Service\BulkNfseService(
                $c->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
                $c->get(\OCP\IDBConnection::class),
                $c->get(\OCA\LibreFinanceNfse\Service\InvoiceNfseService::class),
                $c->get(\OCA\LibreFinanceNfse\Service\IssuerProfileService::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalSubmissionGateway::class),
                $c->get(\OCP\IUserSession::class)));
        $context->registerService(\OCA\LibreFinanceNfse\Service\FiscalLookupService::class,
            static fn($c)=>new \OCA\LibreFinanceNfse\Service\FiscalLookupService(
                $c->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
                $c->get(\OCA\LibreFinanceNfse\Service\IbgeLocalityClient::class),
                $c->get(\OCP\ICacheFactory::class)));
        // Loosely typed submission/evidence collaborators (see InvoiceNfseService): wired explicitly.
        $context->registerService(\OCA\LibreFinanceNfse\Service\InvoiceNfseService::class,
            static fn($c)=>new \OCA\LibreFinanceNfse\Service\InvoiceNfseService(
                $c->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
                $c->get(\OCP\IDBConnection::class),
                $c->get(\OCA\LibreFinanceNfse\Service\IssuerProfileService::class),
                $c->get(\OCA\LibreFinanceNfse\Service\CategoryIssuancePolicyService::class),
                $c->get(\OCA\LibreFinanceNfse\Service\TaxAssociationService::class),
                $c->get(\OCA\LibreFinanceNfse\Service\DraftService::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalSubmissionRepository::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalEvidenceRepository::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalSubmissionService::class),
                $c->get(\OCA\LibreFinanceNfse\Service\FiscalEvidenceService::class),
                $c->get(\OCP\IUserSession::class)));
    }
    public function boot(IBootContext $context):void {}
}
