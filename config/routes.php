<?php

declare(strict_types=1);

/**
 * Déclaration des routes de l'application + enregistrement des services requis.
 *
 * Renvoie une closure recevant le Router et le Container. Les phases suivantes
 * ajouteront ici les routes de l'API (/api/*) et du widget (/widget/*).
 */

use Keepnew\Admin\AuthController;
use Keepnew\Admin\CalendarController;
use Keepnew\Admin\CatalogController;
use Keepnew\Admin\CatalogueImportController;
use Keepnew\Admin\CatalogueImporter;
use Keepnew\Admin\CategoryController;
use Keepnew\Admin\CustomerController;
use Keepnew\Admin\DemoDataService;
use Keepnew\Admin\DiagnosticController;
use Keepnew\Admin\DispatchController;
use Keepnew\Admin\DispatchService;
use Keepnew\Admin\ExtraController;
use Keepnew\Admin\JobController;
use Keepnew\Admin\LocationController;
use Keepnew\Admin\RescheduleAvailabilityService;
use Keepnew\Admin\SimulatorController;
use Keepnew\Admin\NotificationController;
use Keepnew\Admin\SettingsController;
use Keepnew\Admin\TechnicianController;
use Keepnew\Public\ManageBookingController;
use Keepnew\Admin\UserController;
use Keepnew\Admin\ZoneController;
use Keepnew\Availability\EngineConfig;
use Keepnew\Auth\UserRepository;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\ExtraRepository;
use Keepnew\Customer\CustomerRepository;
use Keepnew\Catalog\SimulatorService;
use Keepnew\Core\Container;
use Keepnew\Core\Csrf;
use Keepnew\Core\Response;
use Keepnew\Core\Database;
use Keepnew\Core\Router;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Http\Controller\HealthController;
use Keepnew\Http\Middleware\AuthMiddleware;
use Keepnew\Http\Middleware\CsrfMiddleware;
use Keepnew\Http\Middleware\RateLimitMiddleware;
use Keepnew\Http\Middleware\RoleMiddleware;
use Keepnew\Availability\AvailabilityRepository;
use Keepnew\Availability\AvailabilityService;
use Keepnew\Availability\ZoneResolver;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Geo\ChainGeoProvider;
use Keepnew\Geo\GeoProviderInterface;
use Keepnew\Geo\HaversineGeoProvider;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Geo\PostalMatrixGeoProvider;
use Keepnew\Geo\PostalPointGeoProvider;
use Keepnew\Http\Api\AvailabilityApiController;
use Keepnew\Http\Api\ZoneCheckApiController;
use Keepnew\Http\Api\BookingApiController;
use Keepnew\Http\Api\CartApiController;
use Keepnew\Http\Api\CatalogApiController;
use Keepnew\Http\Api\FormApiController;
use Keepnew\Admin\FormBuilderController;
use Keepnew\Admin\TunnelTextsController;
use Keepnew\Form\FormRepository;
use Keepnew\Form\FormValidator;
use Keepnew\Admin\FinanceService;
use Keepnew\Admin\InvoiceController;
use Keepnew\Customer\BillingProfile;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Invoice\JournalExporter;
use Keepnew\Invoice\UblGenerator;
use Keepnew\Notification\BrevoSmsProvider;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\SmsProviderInterface;
use Keepnew\Notification\SmtpMailer;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Notification\TwilioSmsProvider;
use Keepnew\Tech\TechController;
use Keepnew\Tech\TimeEntryService;
use Keepnew\Technician\TechnicianRepository;
use Keepnew\Zone\ZoneRepository;
use Keepnew\Support\ImageUpload;
use Keepnew\Admin\ReportController;
use Keepnew\Tracking\MetaCapiClient;
use Keepnew\Tracking\TrackingService;
use Keepnew\Core\Config;

return static function (Router $router, Container $container): void {
    // --- Services partagés -------------------------------------------------
    $container->singleton(CatalogRepository::class, static fn (Container $c): CatalogRepository => new CatalogRepository($c->get(Database::class)));
    $container->singleton(ExtraRepository::class, static fn (Container $c): ExtraRepository => new ExtraRepository($c->get(Database::class)));
    $container->singleton(UserRepository::class, static fn (Container $c): UserRepository => new UserRepository($c->get(Database::class)));
    $container->singleton(\Keepnew\Pricing\PriceCalculator::class, static fn (): \Keepnew\Pricing\PriceCalculator => new \Keepnew\Pricing\PriceCalculator());
    $container->singleton(\Keepnew\Pricing\CartPricer::class, static fn (Container $c): \Keepnew\Pricing\CartPricer => new \Keepnew\Pricing\CartPricer($c->get(\Keepnew\Pricing\PriceCalculator::class)));
    $container->singleton(\Keepnew\Catalog\LineResolver::class, static fn (Container $c): \Keepnew\Catalog\LineResolver => new \Keepnew\Catalog\LineResolver($c->get(CatalogRepository::class)));
    $container->singleton(SimulatorService::class, static fn (Container $c): SimulatorService => new SimulatorService(
        $c->get(CatalogRepository::class),
        $c->get(\Keepnew\Pricing\PriceCalculator::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Catalog\LineResolver::class),
    ));
    $container->singleton(\Keepnew\Catalog\CartPricingService::class, static fn (Container $c): \Keepnew\Catalog\CartPricingService => new \Keepnew\Catalog\CartPricingService(
        $c->get(Database::class),
        $c->get(\Keepnew\Catalog\LineResolver::class),
        $c->get(\Keepnew\Pricing\CartPricer::class),
    ));

    // --- Geo : temps de route du planning, estimé (matrice CP → haversine). Les
    // kilomètres payés, eux, viennent de RoadDistances (page Trajets).
    $container->singleton(GeoProviderInterface::class, static function (Container $c): GeoProviderInterface {
        $db = $c->get(Database::class);

        return new ChainGeoProvider(
            new PostalMatrixGeoProvider($db),
            new HaversineGeoProvider(),
            // Adresse pas encore connue (réservation en ligne) : centre du code postal.
            new PostalPointGeoProvider(__DIR__ . '/postal-points.php'),
        );
    });

    // --- Disponibilité -----------------------------------------------------
    $container->singleton(AvailabilityRepository::class, static fn (Container $c): AvailabilityRepository => new AvailabilityRepository($c->get(Database::class)));
    $container->singleton(ZoneResolver::class, static fn (): ZoneResolver => new ZoneResolver());
    $container->singleton(AvailabilityService::class, static fn (Container $c): AvailabilityService => new AvailabilityService(
        $c->get(AvailabilityRepository::class),
        $c->get(CatalogRepository::class),
        $c->get(\Keepnew\Catalog\LineResolver::class),
        $c->get(\Keepnew\Pricing\PriceCalculator::class),
        $c->get(ZoneResolver::class),
        $c->get(GeoProviderInterface::class),
        $c->get(Database::class),
    ));

    // --- Panier / commande -------------------------------------------------
    $container->singleton(CartService::class, static fn (Container $c): CartService => new CartService(
        $c->get(Database::class),
        $c->get(CatalogRepository::class),
        $c->get(\Keepnew\Catalog\LineResolver::class),
        $c->get(\Keepnew\Pricing\PriceCalculator::class),
        $c->get(\Keepnew\Catalog\CartPricingService::class),
    ));
    $container->singleton(\Keepnew\Booking\BookingEditService::class, static fn (Container $c): \Keepnew\Booking\BookingEditService => new \Keepnew\Booking\BookingEditService(
        $c->get(Database::class),
        $c->get(CatalogRepository::class),
    ));
    $container->singleton(\Keepnew\Subscription\SubscriptionService::class, static fn (Container $c): \Keepnew\Subscription\SubscriptionService => new \Keepnew\Subscription\SubscriptionService(
        $c->get(Database::class),
        $c->get(CatalogRepository::class),
        $c->get(\Keepnew\Booking\BookingEditService::class),
    ));
    $container->singleton(HoldService::class, static fn (Container $c): HoldService => new HoldService($c->get(Database::class)));
    // Registre officiel des rues : une adresse trouvée doit être dans la bonne commune.
    $container->singleton(\Keepnew\Geo\StreetPoints::class, static fn (): \Keepnew\Geo\StreetPoints => new \Keepnew\Geo\StreetPoints(__DIR__ . '/street-points.tsv'));
    $container->singleton(NominatimGeocoder::class, static fn (Container $c): NominatimGeocoder => new NominatimGeocoder(streets: $c->get(\Keepnew\Geo\StreetPoints::class)));
    $container->singleton(\Keepnew\Geo\AddressCheck::class, static fn (Container $c): \Keepnew\Geo\AddressCheck => new \Keepnew\Geo\AddressCheck(
        $c->get(Database::class),
        $c->get(\Keepnew\Geo\StreetPoints::class),
    ));
    $container->singleton(BookingService::class, static function (Container $c): BookingService {
        $service = new BookingService(
            $c->get(Database::class),
            $c->get(CartService::class),
            $c->get(CatalogRepository::class),
            $c->get(\Keepnew\Catalog\CartPricingService::class),
            $c->get(HoldService::class),
            $c->get(FormRepository::class),
            $c->get(NominatimGeocoder::class),
            $c->get(NotificationService::class),
        );
        // Tapis emportés pendant un rendez-vous : résolus à l'usage (les tapis
        // dépendent eux-mêmes des réservations, via les demandes).
        $service->setRugs(static fn (): \Keepnew\Rug\RugService => $c->get(\Keepnew\Rug\RugService::class));
        $service->setNews($c->get(\Keepnew\Push\OfficeNews::class));

        return $service;
    });

    // --- Notifications sur le téléphone (équipe et bureau) -------------------
    $container->singleton(\Keepnew\Push\PushDevices::class, static fn (Container $c): \Keepnew\Push\PushDevices => new \Keepnew\Push\PushDevices($c->get(Database::class)));
    $container->singleton(\Keepnew\Push\Bell::class, static fn (Container $c): \Keepnew\Push\Bell => new \Keepnew\Push\Bell($c->get(Database::class)));
    $container->singleton(\Keepnew\Push\PushTransport::class, static fn (): \Keepnew\Push\PushTransport => new \Keepnew\Push\CurlPushTransport());
    $container->singleton(\Keepnew\Push\WebPush::class, static fn (Container $c): \Keepnew\Push\WebPush => new \Keepnew\Push\WebPush(
        $c->get(Database::class),
        (string) $c->get(Config::class)->get('app.url', ''),
    ));
    $container->singleton(\Keepnew\Push\PushQueue::class, static fn (Container $c): \Keepnew\Push\PushQueue => new \Keepnew\Push\PushQueue(
        $c->get(Database::class),
        $c->get(\Keepnew\Push\WebPush::class),
        $c->get(\Keepnew\Push\PushTransport::class),
        $c->get(\Keepnew\Push\PushDevices::class),
    ));
    $container->singleton(\Keepnew\Push\OfficeNews::class, static fn (Container $c): \Keepnew\Push\OfficeNews => new \Keepnew\Push\OfficeNews(
        $c->get(Database::class),
        $c->get(\Keepnew\Push\PushDevices::class),
        $c->get(\Keepnew\Push\PushQueue::class),
    ));
    $container->singleton(\Keepnew\Push\JobWatcher::class, static fn (Container $c): \Keepnew\Push\JobWatcher => new \Keepnew\Push\JobWatcher(
        $c->get(Database::class),
        $c->get(\Keepnew\Push\PushDevices::class),
        $c->get(\Keepnew\Push\PushQueue::class),
    ));
    $container->singleton(\Keepnew\Push\PushAfterRequest::class, static fn (Container $c): \Keepnew\Push\PushAfterRequest => new \Keepnew\Push\PushAfterRequest(
        $c->get(\Keepnew\Push\PushDevices::class),
        $c->get(\Keepnew\Push\JobWatcher::class),
        $c->get(\Keepnew\Push\PushQueue::class),
    ));
    $container->singleton(\Keepnew\Push\DailyPush::class, static fn (Container $c): \Keepnew\Push\DailyPush => new \Keepnew\Push\DailyPush(
        $c->get(Database::class),
        $c->get(\Keepnew\Push\PushDevices::class),
        $c->get(\Keepnew\Push\PushQueue::class),
        $c->get(\Keepnew\Tech\AgendaService::class),
        $c->get(\Keepnew\TimeClock\WorkDayService::class),
        $c->get(\Keepnew\Review\SatisfactionService::class),
        $c->get(\Keepnew\Receipts\ReceiptJournal::class),
    ));
    $container->singleton(\Keepnew\Push\PushController::class, static fn (Container $c): \Keepnew\Push\PushController => new \Keepnew\Push\PushController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Push\PushDevices::class),
        $c->get(\Keepnew\Push\PushQueue::class),
        $c->get(\Keepnew\Push\JobWatcher::class),
        $c->get(\Keepnew\Push\WebPush::class),
        $c->get(\Keepnew\Push\Bell::class),
    ));

    // --- Contrôleurs API ---------------------------------------------------
    // Derniers posts Instagram de l'écran de fin (copies dans public/uploads).
    $container->singleton(\Keepnew\Social\InstagramFeed::class, static fn (Container $c): \Keepnew\Social\InstagramFeed => new \Keepnew\Social\InstagramFeed(
        $c->get(Database::class),
        dirname(__DIR__) . '/public/uploads',
    ));
    $container->singleton(CatalogApiController::class, static fn (Container $c): CatalogApiController => new CatalogApiController(
        $c->get(CatalogRepository::class),
        $c->get(Database::class),
        (string) $c->get(Config::class)->get('app.url', ''),
        $c->get(\Keepnew\Social\InstagramFeed::class),
    ));
    $container->singleton(CartApiController::class, static fn (Container $c): CartApiController => new CartApiController(
        $c->get(CartService::class),
        $c->get(\Keepnew\Catalog\CartPricingService::class),
    ));
    $container->singleton(AvailabilityApiController::class, static fn (Container $c): AvailabilityApiController => new AvailabilityApiController(
        $c->get(CartService::class),
        $c->get(AvailabilityService::class),
        $c->get(AvailabilityRepository::class),
    ));
    $container->singleton(ZoneCheckApiController::class, static fn (Container $c): ZoneCheckApiController => new ZoneCheckApiController(
        $c->get(AvailabilityRepository::class),
        $c->get(ZoneResolver::class),
        $c->get(\Keepnew\Geo\AddressDirectory::class),
    ));
    $container->singleton(\Keepnew\Geo\AddressDirectory::class, static fn (Container $c): \Keepnew\Geo\AddressDirectory => new \Keepnew\Geo\AddressDirectory($c->get(Database::class)));
    $container->singleton(\Keepnew\Http\Api\AddressApiController::class, static fn (Container $c): \Keepnew\Http\Api\AddressApiController => new \Keepnew\Http\Api\AddressApiController($c->get(\Keepnew\Geo\AddressDirectory::class)));
    $container->singleton(FormRepository::class, static fn (Container $c): FormRepository => new FormRepository($c->get(Database::class)));
    $container->singleton(FormValidator::class, static fn (): FormValidator => new FormValidator());

    // --- Notifications (Phase 9) -------------------------------------------
    $container->singleton(TemplateRenderer::class, static fn (): TemplateRenderer => new TemplateRenderer());
    $container->singleton(\Keepnew\Brevo\BrevoClient::class, static fn (Container $c): \Keepnew\Brevo\BrevoClient => new \Keepnew\Brevo\BrevoClient(
        (string) $c->get(Config::class)->get('brevo.key', ''),
        null,
        (string) $c->get(Config::class)->get('brevo.base_url', ''),
    ));
    $container->singleton(\Keepnew\Brevo\ContactProfile::class, static fn (Container $c): \Keepnew\Brevo\ContactProfile => new \Keepnew\Brevo\ContactProfile($c->get(Database::class)));
    $container->singleton(\Keepnew\Brevo\BrevoWebhook::class, static fn (Container $c): \Keepnew\Brevo\BrevoWebhook => new \Keepnew\Brevo\BrevoWebhook($c->get(Database::class)));
    $container->singleton(\Keepnew\Brevo\BrevoSync::class, static function (Container $c): \Keepnew\Brevo\BrevoSync {
        $cfg = $c->get(Config::class);

        return new \Keepnew\Brevo\BrevoSync(
            $c->get(Database::class),
            $c->get(\Keepnew\Brevo\BrevoClient::class),
            $c->get(\Keepnew\Brevo\ContactProfile::class),
            rtrim((string) $cfg->get('app.url', ''), '/') . '/webhooks/brevo/' . \Keepnew\Brevo\BrevoWebhook::key((string) $cfg->get('app.key', '')),
        );
    });
    // Mode test : tous les e-mails vers l'adresse de test, aucun SMS. Le
    // filtre enveloppe l'expéditeur réel : aucun chemin d'envoi n'y échappe.
    $container->singleton(MailerInterface::class, static fn (Container $c): MailerInterface => new \Keepnew\Notification\TestModeMailer(
        $c->get('mailer.real'),
        $c->get(Database::class),
    ));
    $container->singleton('mailer.real', static function (Container $c): MailerInterface {
        $cfg = $c->get(Config::class);
        $local = $c->get('mailer.local');
        // Brevo expédie les e-mails si c'est activé dans Admin → Brevo ; le
        // SMTP (ou le journal) reste en secours si Brevo refuse ou est en panne.
        $brevo = $c->get(\Keepnew\Brevo\BrevoClient::class);
        if ($brevo->configured()) {
            try {
                $on = $c->get(Database::class)->scalar("SELECT `value` FROM settings WHERE `key` = 'brevo.send_email'") === '1';
            } catch (\Throwable) {
                $on = false;
            }
            if ($on) {
                $sender = \Keepnew\Notification\EmailAppearance::sender($c->get(Database::class), $cfg);
                return new \Keepnew\Notification\FallbackMailer(
                    new \Keepnew\Brevo\BrevoMailer(
                        $brevo,
                        (string) $cfg->get('mail.from_address', 'hello@keepnew.be'),
                        $sender['name'],
                        $sender['reply_to'],
                    ),
                    $local,
                );
            }
        }

        return $local;
    });
    $container->singleton('mailer.local', static function (Container $c): MailerInterface {
        $cfg = $c->get(Config::class);
        // SMTP si configuré ET PHPMailer présent, sinon LogMailer.
        if ((string) $cfg->get('mail.host', '') !== '' && class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
            return new SmtpMailer([
                'host' => (string) $cfg->get('mail.host'),
                'port' => (int) $cfg->get('mail.port', 587),
                'user' => (string) $cfg->get('mail.user', ''),
                'password' => (string) $cfg->get('mail.password', ''),
                'encryption' => (string) $cfg->get('mail.encryption', 'tls'),
                'from_address' => (string) $cfg->get('mail.from_address', 'hello@keepnew.be'),
                'from_name' => \Keepnew\Notification\EmailAppearance::sender($c->get(Database::class), $cfg)['name'],
                'reply_to' => \Keepnew\Notification\EmailAppearance::sender($c->get(Database::class), $cfg)['reply_to'],
            ]);
        }

        return new LogMailer(dirname(__DIR__) . '/storage/logs');
    });
    $container->singleton(SmsProviderInterface::class, static fn (Container $c): SmsProviderInterface => new \Keepnew\Notification\TestModeSms(
        $c->get('sms.real'),
        $c->get(Database::class),
    ));
    $container->singleton('sms.real', static function (Container $c): SmsProviderInterface {
        $cfg = $c->get(Config::class);
        return match ((string) $cfg->get('sms.provider', 'none')) {
            'twilio' => new TwilioSmsProvider((string) $cfg->get('sms.twilio_sid', ''), (string) $cfg->get('sms.twilio_token', ''), (string) $cfg->get('sms.twilio_from', '')),
            'brevo' => new BrevoSmsProvider((string) $cfg->get('sms.brevo_key', ''), (string) $cfg->get('sms.brevo_sender', 'Keepnew')),
            default => new NullSmsProvider(),
        };
    });
    $container->singleton(NotificationService::class, static function (Container $c): NotificationService {
        $service = new NotificationService(
            $c->get(Database::class),
            $c->get(TemplateRenderer::class),
            $c->get(MailerInterface::class),
            $c->get(SmsProviderInterface::class),
            $c->get(Config::class),
        );
        // Chaque événement client part aussi vers Brevo (s'il est activé).
        $service->addListener($c->get(\Keepnew\Brevo\BrevoSync::class));
        // L'e-mail « Facture envoyée au client » joint le PDF.
        $service->setInvoicePdf($c->get(InvoicePdf::class));
        // L'e-mail « choisissez votre date » propose les 3 prochains créneaux libres.
        $service->setSlotSuggestions($c->get(\Keepnew\Notification\SlotSuggestions::class));
        // Solde et passages d'abonnement dans les messages.
        $service->setSubscriptions($c->get(\Keepnew\Subscription\SubscriptionService::class));
        // Demandes et devis (e-mails avec le devis PDF joint) : résolu au
        // premier envoi, pour éviter une dépendance circulaire au démarrage.
        $service->registerEntityNotifier('request', new \Keepnew\Notification\LazyEntityNotifier(
            static fn (): \Keepnew\Notification\EntityNotifier => $c->get(\Keepnew\Request\RequestNotifier::class),
        ));
        // Tapis : messages de commande (passage, retour, tapis prêts).
        $service->registerEntityNotifier('rug', new \Keepnew\Notification\LazyEntityNotifier(
            static fn (): \Keepnew\Notification\EntityNotifier => $c->get(\Keepnew\Rug\RugNotifier::class),
        ));
        // Rendez-vous récurrents : un seul e-mail pour toutes les dates.
        $service->registerEntityNotifier('series', new \Keepnew\Notification\LazyEntityNotifier(
            static fn (): \Keepnew\Notification\EntityNotifier => $c->get(\Keepnew\Booking\SeriesNotifier::class),
        ));
        // Bienvenue sur la nouvelle plateforme (Réglages → Lancement).
        $service->registerEntityNotifier('launch', new \Keepnew\Notification\LazyEntityNotifier(
            static fn (): \Keepnew\Notification\EntityNotifier => $c->get(\Keepnew\Launch\WelcomeNotifier::class),
        ));

        return $service;
    });
    $container->singleton(\Keepnew\Http\Controller\BrevoWebhookController::class, static fn (Container $c): \Keepnew\Http\Controller\BrevoWebhookController => new \Keepnew\Http\Controller\BrevoWebhookController(
        $c->get(\Keepnew\Brevo\BrevoWebhook::class),
        $c->get(Config::class),
    ));
    $container->singleton(\Keepnew\Admin\BrevoController::class, static fn (Container $c): \Keepnew\Admin\BrevoController => new \Keepnew\Admin\BrevoController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Brevo\BrevoClient::class),
        $c->get(\Keepnew\Brevo\BrevoSync::class),
        $c->get(Config::class),
    ));

    // --- Facturation & Peppol ----------------------------------------------
    $container->singleton(InvoiceService::class, static fn (Container $c): InvoiceService => new InvoiceService($c->get(Database::class)));
    $container->singleton(FinanceService::class, static fn (Container $c): FinanceService => new FinanceService($c->get(Database::class)));
    $container->singleton(BillingProfile::class, static fn (Container $c): BillingProfile => new BillingProfile($c->get(Database::class)));
    $container->singleton(InvoicePdf::class, static fn (Container $c): InvoicePdf => new InvoicePdf($c->get(Database::class)));
    $container->singleton(\Keepnew\Invoice\AccountableBridge::class, static fn (Container $c): \Keepnew\Invoice\AccountableBridge => new \Keepnew\Invoice\AccountableBridge(
        $c->get(Database::class),
        $c->get(MailerInterface::class),
        $c->get(InvoicePdf::class),
    ));
    $container->singleton(\Keepnew\Invoice\InvoiceDispatcher::class, static fn (Container $c): \Keepnew\Invoice\InvoiceDispatcher => new \Keepnew\Invoice\InvoiceDispatcher(
        $c->get(Database::class),
        $c->get(NotificationService::class),
        $c->get(\Keepnew\Invoice\AccountableBridge::class),
    ));
    $container->singleton(UblGenerator::class, static fn (): UblGenerator => new UblGenerator());
    $container->singleton(JournalExporter::class, static fn (Container $c): JournalExporter => new JournalExporter($c->get(Database::class)));
    $container->singleton(TimeEntryService::class, static fn (Container $c): TimeEntryService => new TimeEntryService($c->get(Database::class)));
    $container->singleton(ImageUpload::class, static fn (): ImageUpload => new ImageUpload(dirname(__DIR__) . '/storage/uploads'));
    $container->singleton(InvoiceController::class, static fn (Container $c): InvoiceController => new InvoiceController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(InvoiceService::class),
        $c->get(UblGenerator::class),
        $c->get(JournalExporter::class),
        $c->get(FinanceService::class),
        $c->get(InvoicePdf::class),
        $c->get(NotificationService::class),
        $c->get(\Keepnew\Invoice\AccountableBridge::class),
        $c->get(\Keepnew\Invoice\InvoiceDispatcher::class),
        $c->get(\Keepnew\Invoice\PaymentCorrection::class),
    ));
    $container->singleton(\Keepnew\Invoice\PaymentCorrection::class, static fn (Container $c): \Keepnew\Invoice\PaymentCorrection => new \Keepnew\Invoice\PaymentCorrection(
        $c->get(Database::class),
        $c->get(\Keepnew\Invoice\InvoiceDispatcher::class),
        $c->get(BillingProfile::class),
    ));
    $container->singleton(\Keepnew\Tech\TechPaymentController::class, static fn (Container $c): \Keepnew\Tech\TechPaymentController => new \Keepnew\Tech\TechPaymentController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Invoice\PaymentCorrection::class),
        $c->get(BillingProfile::class),
    ));
    $container->singleton(\Keepnew\Tech\AgendaService::class, static fn (Container $c): \Keepnew\Tech\AgendaService => new \Keepnew\Tech\AgendaService(
        $c->get(Database::class),
        $c->get(DispatchService::class),
        $c->get(RescheduleAvailabilityService::class),
        $c->get(BookingService::class),
    ));
    $container->singleton(\Keepnew\Tech\AgendaController::class, static fn (Container $c): \Keepnew\Tech\AgendaController => new \Keepnew\Tech\AgendaController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Tech\AgendaService::class),
        $c->get(\Keepnew\Cash\CashService::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
    ));
    $container->singleton(TechController::class, static fn (Container $c): TechController => new TechController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(TimeEntryService::class),
        $c->get(NotificationService::class),
        $c->get(ImageUpload::class),
        $c->get(BookingService::class),
        $c->get(BillingProfile::class),
        $c->get(\Keepnew\Tech\FieldEditService::class),
        $c->get(\Keepnew\Tech\AgendaService::class),
        $c->get(\Keepnew\Subscription\SubscriptionService::class),
        $c->get(\Keepnew\TimeClock\WorkDayService::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Invoice\InvoiceDispatcher::class),
        $c->get(\Keepnew\Cash\CashService::class),
    ));
    $container->singleton(\Keepnew\Cash\CashService::class, static fn (Container $c): \Keepnew\Cash\CashService => new \Keepnew\Cash\CashService($c->get(Database::class)));
    $container->singleton(\Keepnew\Receipts\ReceiptJournal::class, static fn (Container $c): \Keepnew\Receipts\ReceiptJournal => new \Keepnew\Receipts\ReceiptJournal($c->get(Database::class)));
    $container->singleton(\Keepnew\Admin\ReceiptController::class, static fn (Container $c): \Keepnew\Admin\ReceiptController => new \Keepnew\Admin\ReceiptController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Receipts\ReceiptJournal::class),
    ));
    $container->singleton(\Keepnew\Admin\CashController::class, static fn (Container $c): \Keepnew\Admin\CashController => new \Keepnew\Admin\CashController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Cash\CashService::class),
        $c->get(ImageUpload::class),
    ));
    $container->singleton(\Keepnew\TimeClock\WorkDayService::class, static fn (Container $c): \Keepnew\TimeClock\WorkDayService => new \Keepnew\TimeClock\WorkDayService($c->get(Database::class)));
    $container->singleton(\Keepnew\TimeClock\TimeClockStats::class, static fn (Container $c): \Keepnew\TimeClock\TimeClockStats => new \Keepnew\TimeClock\TimeClockStats(
        $c->get(Database::class),
        $c->get(\Keepnew\TimeClock\WorkDayService::class),
    ));
    $container->singleton(\Keepnew\Admin\TimeClockController::class, static fn (Container $c): \Keepnew\Admin\TimeClockController => new \Keepnew\Admin\TimeClockController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\TimeClock\WorkDayService::class),
        $c->get(\Keepnew\TimeClock\TimeClockStats::class),
    ));
    // --- Trajets du mois (indemnités de mobilité, CP 121) ---
    $container->singleton(\Keepnew\Travel\TravelRates::class, static fn (Container $c): \Keepnew\Travel\TravelRates => new \Keepnew\Travel\TravelRates($c->get(Database::class)));
    $container->singleton(\Keepnew\Travel\TravelProfiles::class, static fn (Container $c): \Keepnew\Travel\TravelProfiles => new \Keepnew\Travel\TravelProfiles(
        $c->get(Database::class),
        $c->get(NominatimGeocoder::class),
    ));
    $container->singleton(\Keepnew\Travel\RoadDistances::class, static fn (Container $c): \Keepnew\Travel\RoadDistances => new \Keepnew\Travel\RoadDistances(
        $c->get(Database::class),
        (string) $c->get(Config::class)->get('geo.ors_api_key', ''),
    ));
    $container->singleton(\Keepnew\Travel\DistanceFiller::class, static fn (Container $c): \Keepnew\Travel\DistanceFiller => new \Keepnew\Travel\DistanceFiller(
        $c->get(Database::class),
        // Sans recherche d'adresse : la page s'en charge, une fois par visite.
        new \Keepnew\Travel\TravelMonth(
            $c->get(Database::class),
            $c->get(\Keepnew\Travel\RoadDistances::class),
            $c->get(\Keepnew\Travel\TravelRates::class),
            $c->get(\Keepnew\Travel\TravelProfiles::class),
        ),
        $c->get(\Keepnew\Travel\RoadDistances::class),
    ));
    $container->singleton(\Keepnew\Admin\TravelController::class, static fn (Container $c): \Keepnew\Admin\TravelController => new \Keepnew\Admin\TravelController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        new \Keepnew\Travel\TravelMonth(
            $c->get(Database::class),
            $c->get(\Keepnew\Travel\RoadDistances::class),
            $c->get(\Keepnew\Travel\TravelRates::class),
            $c->get(\Keepnew\Travel\TravelProfiles::class),
            $c->get(NominatimGeocoder::class),
        ),
        $c->get(\Keepnew\Travel\TravelRates::class),
        $c->get(\Keepnew\Travel\RoadDistances::class),
        $c->get(\Keepnew\Geo\AddressCheck::class),
    ));
    $container->singleton(\Keepnew\Tech\FieldEditService::class, static fn (Container $c): \Keepnew\Tech\FieldEditService => new \Keepnew\Tech\FieldEditService(
        $c->get(Database::class),
        $c->get(\Keepnew\Booking\BookingEditService::class),
        $c->get(\Keepnew\Catalog\CatalogRepository::class),
    ));
    $container->singleton(BookingApiController::class, static fn (Container $c): BookingApiController => new BookingApiController(
        $c->get(BookingService::class),
        $c->get(CartService::class),
        $c->get(FormRepository::class),
        $c->get(FormValidator::class),
        $c->get(NotificationService::class),
        $c->get(TrackingService::class),
        new \Keepnew\Security\AbuseGuard($c->get(Database::class)),
        new \Keepnew\Funnel\FunnelRecorder($c->get(Database::class)),
    ));
    // Comptage anonyme du parcours de réservation (Finances → Parcours)
    $container->singleton(\Keepnew\Http\Api\FunnelApiController::class, static fn (Container $c): \Keepnew\Http\Api\FunnelApiController => new \Keepnew\Http\Api\FunnelApiController(
        new \Keepnew\Funnel\FunnelRecorder($c->get(Database::class)),
        $c->get(Session::class),
    ));
    $container->singleton(\Keepnew\Admin\FunnelController::class, static fn (Container $c): \Keepnew\Admin\FunnelController => new \Keepnew\Admin\FunnelController(
        $c->get(View::class),
        $c->get(Session::class),
        new \Keepnew\Funnel\FunnelStats($c->get(Database::class)),
    ));
    $container->singleton(FormApiController::class, static fn (Container $c): FormApiController => new FormApiController(
        $c->get(FormRepository::class),
        $c->get(CartService::class),
    ));

    // --- Tracking (Phase 11) -----------------------------------------------
    $container->singleton(MetaCapiClient::class, static function (Container $c): MetaCapiClient {
        $cfg = $c->get(Config::class);
        return new MetaCapiClient((string) $cfg->get('tracking.meta_pixel_id', ''), (string) $cfg->get('tracking.meta_token', ''));
    });
    $container->singleton(TrackingService::class, static fn (Container $c): TrackingService => new TrackingService($c->get(Database::class), $c->get(MetaCapiClient::class)));
    $container->singleton(ReportController::class, static fn (Container $c): ReportController => new ReportController($c->get(View::class), $c->get(Session::class), $c->get(FinanceService::class)));
    $container->singleton(FormBuilderController::class, static fn (Container $c): FormBuilderController => new FormBuilderController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(FormRepository::class),
        $c->get(CatalogRepository::class),
    ));
    $container->singleton(TunnelTextsController::class, static fn (Container $c): TunnelTextsController => new TunnelTextsController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        new ImageUpload(dirname(__DIR__) . '/public/uploads'),
    ));

    // --- Middlewares -------------------------------------------------------
    $container->singleton(CsrfMiddleware::class, static fn (Container $c): CsrfMiddleware => new CsrfMiddleware($c->get(Csrf::class)));
    $container->singleton(\Keepnew\Auth\StayConnected::class, static fn (Container $c): \Keepnew\Auth\StayConnected => new \Keepnew\Auth\StayConnected($c->get(Database::class), $c->get(Session::class)));
    $container->singleton(AuthMiddleware::class, static fn (Container $c): AuthMiddleware => new AuthMiddleware($c->get(Session::class), $c->get(\Keepnew\Auth\StayConnected::class)));

    // --- Contrôleurs -------------------------------------------------------
    $container->singleton(HealthController::class, static fn (): HealthController => new HealthController());
    $container->singleton(\Keepnew\Http\Controller\CronController::class, static fn (Container $c): \Keepnew\Http\Controller\CronController => new \Keepnew\Http\Controller\CronController(
        $c,
        $c->get(Config::class),
    ));
    $container->singleton(TechnicianRepository::class, static fn (Container $c): TechnicianRepository => new TechnicianRepository($c->get(Database::class)));
    $container->singleton(AuthController::class, static fn (Container $c): AuthController => new AuthController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(UserRepository::class),
        $c->get(Database::class),
        $c->get(TechnicianRepository::class),
        $c->get(\Keepnew\Auth\StayConnected::class),
    ));
    // Uploader d'images du catalogue : cible le webroot (public/uploads) car
    // ces images sont publiques (affichées dans le widget), contrairement aux
    // photos privées de l'app technicien (ImageUpload::class → storage/uploads).
    $catalogImages = new ImageUpload(dirname(__DIR__) . '/public/uploads');
    $container->singleton(CatalogController::class, static fn (Container $c): CatalogController => new CatalogController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(CatalogRepository::class),
        $c->get(ExtraRepository::class),
        $catalogImages,
        $c->get(Database::class),
    ));
    $container->singleton(CategoryController::class, static fn (Container $c): CategoryController => new CategoryController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(CatalogRepository::class),
        $catalogImages,
    ));
    $container->singleton(ExtraController::class, static fn (Container $c): ExtraController => new ExtraController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(ExtraRepository::class),
        $catalogImages,
        $c->get(Database::class),
    ));

    // --- Dispatch / opérationnel (Phase 7) ---------------------------------
    $container->singleton(EngineConfig::class, static fn (): EngineConfig => new EngineConfig());
    $container->singleton(DispatchService::class, static fn (Container $c): DispatchService => new DispatchService(
        $c->get(Database::class),
        $c->get(GeoProviderInterface::class),
        $c->get(EngineConfig::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
    ));
    $container->singleton(DispatchController::class, static fn (Container $c): DispatchController => new DispatchController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(DispatchService::class),
        $c->get(ZoneRepository::class),
        $c->get(TechnicianRepository::class),
        $c->get(Database::class),
        $c->get(BookingService::class),
    ));
    $container->singleton(RescheduleAvailabilityService::class, static fn (Container $c): RescheduleAvailabilityService => new RescheduleAvailabilityService(
        $c->get(Database::class),
        $c->get(AvailabilityRepository::class),
        $c->get(CatalogRepository::class),
        $c->get(ZoneResolver::class),
        $c->get(GeoProviderInterface::class),
        $c->get(AvailabilityService::class),
    ));
    $container->singleton(JobController::class, static fn (Container $c): JobController => new JobController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(DispatchService::class),
        $c->get(RescheduleAvailabilityService::class),
        $c->get(NominatimGeocoder::class),
        $c->get(BookingService::class),
        $c->get(NotificationService::class),
        $c->get(\Keepnew\Booking\BookingEditService::class),
        $c->get(CatalogRepository::class),
        $c->get(FinanceService::class),
        $c->get(InvoiceService::class),
        $c->get(BillingProfile::class),
        $c->get(\Keepnew\Invoice\AccountableBridge::class),
        $c->get(\Keepnew\Invoice\InvoiceDispatcher::class),
        $c->get(\Keepnew\Subscription\SubscriptionService::class),
        $c->get(\Keepnew\Coupon\BookingCouponService::class),
        $c->get(\Keepnew\Booking\SeriesService::class),
        $c->get(\Keepnew\Invoice\PaymentCorrection::class),
    ));
    $container->singleton(\Keepnew\Admin\LeaveController::class, static fn (Container $c): \Keepnew\Admin\LeaveController => new \Keepnew\Admin\LeaveController(
        $c->get(Session::class),
        $c->get(Database::class),
        new \Keepnew\Technician\Leave($c->get(Database::class)),
        new \Keepnew\Admin\EntrustService(
            $c->get(Database::class),
            $c->get(DispatchService::class),
            $c->get(RescheduleAvailabilityService::class),
            new \Keepnew\Booking\VisitPlanner($c->get(Database::class)),
            $c->get(BookingService::class),
        ),
        $c->get(\Keepnew\Rug\RugTourService::class),
        new \Keepnew\Technician\TimeBlocks($c->get(Database::class)),
    ));
    $container->singleton(CalendarController::class, static fn (Container $c): CalendarController => new CalendarController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(DispatchService::class),
        $c->get(ZoneRepository::class),
        $c->get(TechnicianRepository::class),
        $c->get(Csrf::class),
    ));
    $container->singleton(\Keepnew\Admin\EraseService::class, static fn (Container $c): \Keepnew\Admin\EraseService => new \Keepnew\Admin\EraseService(
        $c->get(Database::class),
        $c->get(\Keepnew\Invoice\InvoicePdf::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Brevo\BrevoSync::class),
    ));
    $container->singleton(\Keepnew\Admin\EraseController::class, static fn (Container $c): \Keepnew\Admin\EraseController => new \Keepnew\Admin\EraseController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Admin\EraseService::class),
        $c->get(\Keepnew\Booking\SeriesService::class),
    ));
    $container->singleton(CustomerRepository::class, static fn (Container $c): CustomerRepository => new CustomerRepository($c->get(Database::class), $c->get(NominatimGeocoder::class)));
    $container->singleton(CustomerController::class, static fn (Container $c): CustomerController => new CustomerController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(CustomerRepository::class),
        $c->get(\Keepnew\Customer\CustomerDirectory::class),
        $c->get(\Keepnew\Brevo\BrevoSync::class),
        $c->get(\Keepnew\Subscription\SubscriptionService::class),
        $c->get(\Keepnew\Booking\SeriesService::class),
    ));
    $container->singleton(\Keepnew\Admin\SubscriptionController::class, static fn (Container $c): \Keepnew\Admin\SubscriptionController => new \Keepnew\Admin\SubscriptionController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Subscription\SubscriptionService::class),
        $c->get(NotificationService::class),
    ));
    // --- Demandes (devis, terrasses, rappels) -----------------------------
    $container->singleton(\Keepnew\Request\RequestService::class, static fn (Container $c): \Keepnew\Request\RequestService => new \Keepnew\Request\RequestService(
        $c->get(Database::class),
        $c->get(BookingService::class),
        $c->get(\Keepnew\Booking\BookingEditService::class),
        $c->get(ImageUpload::class),
        $c->get(\Keepnew\Push\OfficeNews::class),
    ));
    $container->singleton(\Keepnew\Request\QuoteService::class, static fn (Container $c): \Keepnew\Request\QuoteService => new \Keepnew\Request\QuoteService(
        $c->get(Database::class),
        $c->get(\Keepnew\Request\RequestService::class),
        $c->get(\Keepnew\Push\OfficeNews::class),
    ));
    $container->singleton(\Keepnew\Request\QuotePdf::class, static fn (Container $c): \Keepnew\Request\QuotePdf => new \Keepnew\Request\QuotePdf(
        $c->get(Database::class),
        $c->get(\Keepnew\Request\QuoteService::class),
        $c->get(\Keepnew\Request\RequestService::class),
        rtrim((string) $c->get(Config::class)->get('app.url', ''), '/'),
    ));
    $container->singleton(\Keepnew\Request\RequestNotifier::class, static fn (Container $c): \Keepnew\Request\RequestNotifier => new \Keepnew\Request\RequestNotifier(
        $c->get(\Keepnew\Request\RequestService::class),
        $c->get(\Keepnew\Request\QuoteService::class),
        $c->get(\Keepnew\Request\QuotePdf::class),
    ));
    $container->singleton(\Keepnew\Admin\RequestController::class, static fn (Container $c): \Keepnew\Admin\RequestController => new \Keepnew\Admin\RequestController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Request\RequestService::class),
        $c->get(\Keepnew\Request\QuoteService::class),
        $c->get(\Keepnew\Request\QuotePdf::class),
        $c->get(NotificationService::class),
    ));
    $container->singleton(\Keepnew\Public\QuotePageController::class, static fn (Container $c): \Keepnew\Public\QuotePageController => new \Keepnew\Public\QuotePageController(
        $c->get(View::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Request\QuoteService::class),
        $c->get(\Keepnew\Request\RequestService::class),
        $c->get(\Keepnew\Request\QuotePdf::class),
        $c->get(NotificationService::class),
    ));
    // --- Tapis (commandes, tournées, partenaire) --------------------------
    $container->singleton(\Keepnew\Rug\RugSettings::class, static fn (Container $c): \Keepnew\Rug\RugSettings => new \Keepnew\Rug\RugSettings($c->get(Database::class)));
    $container->singleton(\Keepnew\Rug\RugTourService::class, static fn (Container $c): \Keepnew\Rug\RugTourService => new \Keepnew\Rug\RugTourService(
        $c->get(Database::class),
        $c->get(\Keepnew\Rug\RugSettings::class),
        $c->get(GeoProviderInterface::class),
    ));
    $container->singleton(\Keepnew\Http\Api\RugCartApiController::class, static fn (Container $c): \Keepnew\Http\Api\RugCartApiController => new \Keepnew\Http\Api\RugCartApiController(
        $c->get(\Keepnew\Booking\CartService::class),
        $c->get(\Keepnew\Rug\RugService::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Rug\RugSettings::class),
        $c->get(NominatimGeocoder::class),
    ));
    $container->singleton(\Keepnew\Http\Api\SiteApiController::class, static fn (Container $c): \Keepnew\Http\Api\SiteApiController => new \Keepnew\Http\Api\SiteApiController(
        $c->get(Database::class),
        $c->get(\Keepnew\Rug\RugSettings::class),
        $c->get(\Keepnew\Rug\RugService::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Request\RequestService::class),
        $c->get(NotificationService::class),
        rtrim((string) $c->get(Config::class)->get('app.url', ''), '/'),
        $c->get(NominatimGeocoder::class),
        new \Keepnew\Request\RequestTeamNotifier(
            $c->get(Database::class),
            $c->get(\Keepnew\Request\RequestService::class),
            $c->get(MailerInterface::class),
            rtrim((string) $c->get(Config::class)->get('app.url', ''), '/'),
        ),
    ));
    $container->singleton(\Keepnew\Rug\RugService::class, static function (Container $c): \Keepnew\Rug\RugService {
        $service = new \Keepnew\Rug\RugService(
            $c->get(Database::class),
            $c->get(\Keepnew\Rug\RugSettings::class),
            $c->get(\Keepnew\Rug\RugTourService::class),
            $c->get(\Keepnew\Request\RequestService::class),
            $c->get(ImageUpload::class),
            $c->get(NominatimGeocoder::class),
        );
        // Résolu à l'envoi : NotificationService dépend lui-même des tapis.
        $service->onNotify(static fn (string $event, int $id): int => $c->get(NotificationService::class)->triggerEntity('rug', $event, $id));
        $service->setNews($c->get(\Keepnew\Push\OfficeNews::class));

        return $service;
    });
    $container->singleton(\Keepnew\Rug\RugNotifier::class, static fn (Container $c): \Keepnew\Rug\RugNotifier => new \Keepnew\Rug\RugNotifier(
        $c->get(\Keepnew\Rug\RugService::class),
        $c->get(NotificationService::class)->links(),
        rtrim((string) $c->get(Config::class)->get('app.url', ''), '/'),
    ));
    $container->singleton(\Keepnew\Admin\RugController::class, static fn (Container $c): \Keepnew\Admin\RugController => new \Keepnew\Admin\RugController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Rug\RugService::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Rug\RugSettings::class),
        $c->get(NotificationService::class),
        $c->get(\Keepnew\Invoice\InvoiceDispatcher::class),
        $c->get(\Keepnew\Rug\RugFollowUp::class),
        new \Keepnew\Rug\RugSheet($c->get(\Keepnew\Rug\RugFollowUp::class), $c->get(\Keepnew\Rug\RugSettings::class)),
    ));
    $container->singleton(\Keepnew\Rug\RugFollowUp::class, static fn (Container $c): \Keepnew\Rug\RugFollowUp => new \Keepnew\Rug\RugFollowUp(
        $c->get(Database::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Rug\RugSettings::class),
    ));
    $container->singleton(\Keepnew\Admin\RugDialogController::class, static fn (Container $c): \Keepnew\Admin\RugDialogController => new \Keepnew\Admin\RugDialogController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Rug\RugService::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Rug\RugSettings::class),
        $c->get(\Keepnew\Rug\RugFollowUp::class),
    ));
    $container->singleton(\Keepnew\Tech\TechRugController::class, static fn (Container $c): \Keepnew\Tech\TechRugController => new \Keepnew\Tech\TechRugController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Rug\RugService::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Invoice\InvoiceDispatcher::class),
        $c->get(BillingProfile::class),
        $c->get(\Keepnew\Review\SatisfactionService::class),
    ));
    $container->singleton(\Keepnew\Review\SatisfactionService::class, static fn (Container $c): \Keepnew\Review\SatisfactionService => new \Keepnew\Review\SatisfactionService(
        $c->get(Database::class),
        $c->get(NotificationService::class),
        $c->get(\Keepnew\Push\OfficeNews::class),
    ));
    $container->singleton(\Keepnew\Tech\TechSatisfactionController::class, static fn (Container $c): \Keepnew\Tech\TechSatisfactionController => new \Keepnew\Tech\TechSatisfactionController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Review\SatisfactionService::class),
    ));
    $container->singleton(\Keepnew\Admin\SatisfactionController::class, static fn (Container $c): \Keepnew\Admin\SatisfactionController => new \Keepnew\Admin\SatisfactionController(
        $c->get(Session::class),
        $c->get(\Keepnew\Review\SatisfactionService::class),
    ));
    $container->singleton(\Keepnew\Public\RugPageController::class, static fn (Container $c): \Keepnew\Public\RugPageController => new \Keepnew\Public\RugPageController(
        $c->get(View::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Rug\RugService::class),
        $c->get(\Keepnew\Rug\RugTourService::class),
        $c->get(\Keepnew\Rug\RugSettings::class),
    ));
    $container->singleton(\Keepnew\Customer\CustomerDirectory::class, static fn (Container $c): \Keepnew\Customer\CustomerDirectory => new \Keepnew\Customer\CustomerDirectory($c->get(Database::class)));
    $container->singleton(\Keepnew\Coupon\BookingCouponService::class, static fn (Container $c): \Keepnew\Coupon\BookingCouponService => new \Keepnew\Coupon\BookingCouponService(
        $c->get(Database::class),
        new \Keepnew\Coupon\CouponService($c->get(Database::class)),
        $c->get(\Keepnew\Booking\BookingEditService::class),
        $c->get(\Keepnew\Rug\RugService::class),
    ));
    $container->singleton(\Keepnew\Admin\CouponController::class, static fn (Container $c): \Keepnew\Admin\CouponController => new \Keepnew\Admin\CouponController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        new \Keepnew\Coupon\CouponService($c->get(Database::class)),
        $c->get(\Keepnew\Coupon\BookingCouponService::class),
        $c->get(NotificationService::class),
    ));
    $container->singleton(LocationController::class, static fn (Container $c): LocationController => new LocationController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
    ));
    $container->singleton(UserController::class, static fn (Container $c): UserController => new UserController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(UserRepository::class),
        $c->get(TechnicianRepository::class),
    ));
    $container->singleton(TechnicianController::class, static fn (Container $c): TechnicianController => new TechnicianController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(TechnicianRepository::class),
        $c->get(\Keepnew\Admin\TeamService::class),
        new \Keepnew\Technician\Leave($c->get(Database::class)),
        $c->get(NominatimGeocoder::class),
        $c->get(\Keepnew\Travel\TravelProfiles::class),
        $c->get(\Keepnew\Travel\TravelRates::class),
        $c->get(Database::class),
    ));
    $container->singleton(\Keepnew\Admin\TeamService::class, static fn (Container $c): \Keepnew\Admin\TeamService => new \Keepnew\Admin\TeamService($c->get(Database::class)));
    $container->singleton(NotificationController::class, static fn (Container $c): NotificationController => new NotificationController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(NotificationService::class),
        new \Keepnew\Notification\MessageEditor($c->get(Database::class)),
        $c->get(Config::class),
        new ImageUpload(dirname(__DIR__) . '/public/uploads'),
    ));
    $container->singleton(\Keepnew\Admin\SentMessagesController::class, static fn (Container $c): \Keepnew\Admin\SentMessagesController => new \Keepnew\Admin\SentMessagesController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Database::class),
        new \Keepnew\Notification\SentMessages($c->get(Database::class)),
    ));
    $container->singleton(DemoDataService::class, static fn (Container $c): DemoDataService => new DemoDataService(
        $c->get(Database::class),
    ));
    $container->singleton(\Keepnew\Admin\HomeController::class, static fn (Container $c): \Keepnew\Admin\HomeController => new \Keepnew\Admin\HomeController(
        $c->get(View::class),
        $c->get(Session::class),
        new \Keepnew\Admin\HomeService($c->get(Database::class), $c->get(\Keepnew\Rug\RugFollowUp::class)),
        $c->get(TechnicianRepository::class),
        $c->get(Csrf::class),
    ));
    $container->singleton(\Keepnew\Admin\JobListController::class, static fn (Container $c): \Keepnew\Admin\JobListController => new \Keepnew\Admin\JobListController(
        $c->get(View::class),
        $c->get(Session::class),
        new \Keepnew\Admin\JobSearch($c->get(Database::class)),
        $c->get(\Keepnew\Admin\DispatchService::class),
    ));

    $container->singleton(\Keepnew\Booking\SeriesService::class, static fn (Container $c): \Keepnew\Booking\SeriesService => new \Keepnew\Booking\SeriesService(
        $c->get(Database::class),
        $c->get(BookingService::class),
        $c->get(\Keepnew\Subscription\SubscriptionService::class),
        $c->get(NotificationService::class),
    ));
    // Lancement : bienvenue, relance des anciens clients.
    $container->singleton(\Keepnew\Launch\WelcomeNotifier::class, static fn (Container $c): \Keepnew\Launch\WelcomeNotifier => new \Keepnew\Launch\WelcomeNotifier(
        $c->get(Database::class),
        $c->get(NotificationService::class),
        $c->get(\Keepnew\Subscription\SubscriptionService::class),
        (string) $c->get(Config::class)->get('app.url', ''),
    ));
    $container->singleton(\Keepnew\Launch\Welcome::class, static fn (Container $c): \Keepnew\Launch\Welcome => new \Keepnew\Launch\Welcome(
        $c->get(Database::class),
        $c->get(NotificationService::class),
    ));
    $container->singleton(\Keepnew\Launch\FormerClients::class, static fn (Container $c): \Keepnew\Launch\FormerClients => new \Keepnew\Launch\FormerClients(
        $c->get(Database::class),
        $c->get(NotificationService::class),
    ));
    $container->singleton(\Keepnew\Admin\LaunchController::class, static fn (Container $c): \Keepnew\Admin\LaunchController => new \Keepnew\Admin\LaunchController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Launch\Welcome::class),
        $c->get(\Keepnew\Launch\FormerClients::class),
        $c->get(\Keepnew\Brevo\BrevoSync::class),
        $c->get(NotificationService::class),
    ));
    $container->singleton(\Keepnew\Booking\SeriesNotifier::class, static fn (Container $c): \Keepnew\Booking\SeriesNotifier => new \Keepnew\Booking\SeriesNotifier(
        $c->get(\Keepnew\Booking\SeriesService::class),
        $c->get(Database::class),
        rtrim((string) $c->get(Config::class)->get('app.url', ''), '/'),
    ));
    $container->singleton(\Keepnew\Admin\SeriesController::class, static fn (Container $c): \Keepnew\Admin\SeriesController => new \Keepnew\Admin\SeriesController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Booking\SeriesService::class),
        $c->get(BookingService::class),
        $c->get(DispatchService::class),
    ));
    $container->singleton(\Keepnew\Admin\JobCreateController::class, static fn (Container $c): \Keepnew\Admin\JobCreateController => new \Keepnew\Admin\JobCreateController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(BookingService::class),
        $c->get(NotificationService::class),
        $c->get(\Keepnew\Booking\SeriesService::class),
        $c->get(DispatchService::class),
        $c->get(\Keepnew\Booking\BookingEditService::class),
    ));
    $container->singleton(\Keepnew\Http\Api\BookingLinkApiController::class, static fn (Container $c): \Keepnew\Http\Api\BookingLinkApiController => new \Keepnew\Http\Api\BookingLinkApiController(
        $c->get(BookingService::class),
        $c->get(RescheduleAvailabilityService::class),
        $c->get(AvailabilityService::class),
        $c->get(\Keepnew\Booking\BookingEditService::class),
        new \Keepnew\Booking\Utilities($c->get(Database::class)),
    ));

    // OUTIL DE DÉVELOPPEMENT — à retirer avant la mise en service.
    $container->singleton(\Keepnew\Admin\DevResetController::class, static fn (Container $c): \Keepnew\Admin\DevResetController => new \Keepnew\Admin\DevResetController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        new \Keepnew\Admin\DevResetService($c->get(Database::class)),
    ));
    $container->singleton(DiagnosticController::class, static fn (Container $c): DiagnosticController => new DiagnosticController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Database::class),
        $c->get(Router::class),
        $c->get(Csrf::class),
        $c->get(DemoDataService::class),
        $c->get(Config::class),
        $c->get(MailerInterface::class),
        $c->get(SmsProviderInterface::class),
        $c->get(NotificationService::class),
    ));
    $container->singleton(CatalogueImporter::class, static fn (Container $c): CatalogueImporter => new CatalogueImporter(
        $c->get(Database::class),
    ));
    $container->singleton(CatalogueImportController::class, static fn (Container $c): CatalogueImportController => new CatalogueImportController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(CatalogueImporter::class),
    ));
    $container->singleton(SettingsController::class, static fn (Container $c): SettingsController => new SettingsController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        new ImageUpload(dirname(__DIR__) . '/public/uploads'),
        $c->get(\Keepnew\Social\InstagramFeed::class),
    ));
    $container->singleton(\Keepnew\Notification\SlotSuggestions::class, static fn (Container $c): \Keepnew\Notification\SlotSuggestions => new \Keepnew\Notification\SlotSuggestions(
        $c->get(Database::class),
        $c->get(RescheduleAvailabilityService::class),
        $c->get(\Keepnew\Availability\AvailabilityService::class),
        $c->get(Config::class),
    ));
    $container->singleton(\Keepnew\Public\SlotChoiceController::class, static fn (Container $c): \Keepnew\Public\SlotChoiceController => new \Keepnew\Public\SlotChoiceController(
        $c->get(View::class),
        $c->get(Csrf::class),
        $c->get(BookingService::class),
        $c->get(\Keepnew\Notification\SlotSuggestions::class),
        $c->get(NotificationService::class),
    ));
    $container->singleton(ManageBookingController::class, static fn (Container $c): ManageBookingController => new ManageBookingController(
        $c->get(View::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(BookingService::class),
        $c->get(RescheduleAvailabilityService::class),
        $c->get(NotificationService::class),
        $c->get(\Keepnew\Booking\BookingEditService::class),
        new \Keepnew\Booking\Utilities($c->get(Database::class)),
    ));
    $container->singleton(\Keepnew\Public\SubscriptionPortalController::class, static fn (Container $c): \Keepnew\Public\SubscriptionPortalController => new \Keepnew\Public\SubscriptionPortalController(
        $c->get(View::class),
        $c->get(Csrf::class),
        $c->get(Database::class),
        $c->get(\Keepnew\Subscription\SubscriptionService::class),
        $c->get(InvoicePdf::class),
        $c->get(Config::class),
    ));
    $container->singleton(\Keepnew\Public\ShortLinkController::class, static fn (Container $c): \Keepnew\Public\ShortLinkController => new \Keepnew\Public\ShortLinkController(
        $c->get(Database::class),
        $c->get(Config::class),
        $c->get(NotificationService::class),
        $c->get(CartService::class),
    ));
    $container->singleton(ZoneRepository::class, static fn (Container $c): ZoneRepository => new ZoneRepository($c->get(Database::class)));
    $container->singleton(ZoneController::class, static fn (Container $c): ZoneController => new ZoneController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(ZoneRepository::class),
    ));
    $container->singleton(SimulatorController::class, static fn (Container $c): SimulatorController => new SimulatorController(
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Csrf::class),
        $c->get(CatalogRepository::class),
        $c->get(SimulatorService::class),
        $c->get(\Keepnew\Catalog\CartPricingService::class),
    ));

    // --- Racine : l'équipe va au back-office, un client retourne sur le site.
    // Un client arrive ici en fermant le formulaire ou en tapant l'adresse :
    // la connexion admin ne lui sert à rien.
    $router->get('/', static function () use ($container): Response {
        if (!isset($_COOKIE['kn_session'])) {
            $site = \Keepnew\Support\PublicSite::url(
                $container->get(Database::class),
                (string) $container->get(Config::class)->get('app.url', ''),
            );
            if ($site !== null) {
                return Response::redirect($site);
            }
        }

        return Response::redirect('/admin/connexion');
    });

    // --- Santé / démonstration du noyau ------------------------------------
    $router->get('/health', [HealthController::class, 'index']);
    $router->get('/health/echo/{value}', [HealthController::class, 'echo']);
    // Tâches planifiées par HTTP (clé CRON_KEY), pour un hébergement sans cron à la minute.
    $router->get('/cron/{key}', [\Keepnew\Http\Controller\CronController::class, 'run']);
    $router->post('/webhooks/brevo/{key}', [\Keepnew\Http\Controller\BrevoWebhookController::class, 'receive']);

    // --- Authentification (public, CSRF sur le POST) -----------------------
    $router->get('/admin/connexion', [AuthController::class, 'showLogin']);
    $router->post('/admin/connexion', [AuthController::class, 'login'], [CsrfMiddleware::class]);
    $router->get('/admin/deconnexion', [AuthController::class, 'logout']);

    // --- Notifications sur le téléphone : communes au bureau et à l'app ----
    $router->group('/mes-notifications', [AuthMiddleware::class], static function (Router $r): void {
        $r->get('/installer', [\Keepnew\Push\PushController::class, 'install']);
        $r->get('/etat', [\Keepnew\Push\PushController::class, 'state']);
        // La cloche : la liste, son chiffre, « J'ai vu »
        $r->get('/cloche', [\Keepnew\Push\PushController::class, 'bell']);
        $r->get('/compte', [\Keepnew\Push\PushController::class, 'count']);
        $r->post('/vu', [\Keepnew\Push\PushController::class, 'planningRead'], [CsrfMiddleware::class]);
        $r->post('/appareil', [\Keepnew\Push\PushController::class, 'subscribe'], [CsrfMiddleware::class]);
        $r->post('/test', [\Keepnew\Push\PushController::class, 'test'], [CsrfMiddleware::class]);
        $r->post('/choix', [\Keepnew\Push\PushController::class, 'choose'], [CsrfMiddleware::class]);
        $r->post('/retirer', [\Keepnew\Push\PushController::class, 'remove'], [CsrfMiddleware::class]);
    });

    // --- Contrôle d'accès par rôle (RBAC) ----------------------------------
    // Instancié une fois puis appliqué en middleware additionnel aux sous-groupes.
    $session = $container->get(Session::class);
    $adminOnly = new RoleMiddleware($session, ['admin']);
    $ops = new RoleMiddleware($session, ['admin', 'dispatcher']);
    $accounting = new RoleMiddleware($session, ['admin', 'accountant']);
    $opsAccounting = new RoleMiddleware($session, ['admin', 'dispatcher', 'accountant']);

    // --- Back-office (authentifié) -----------------------------------------
    $router->group('/admin', [AuthMiddleware::class], static function (Router $r) use ($adminOnly, $ops, $accounting, $opsAccounting): void {
        // /admin seul : accueil selon le rôle (était un 404).
        $r->get('', [AuthController::class, 'home']);

        // ===== Sections réservées à l'administrateur =====
        $r->group('', [$adminOnly], static function (Router $r): void {
            // Suppression définitive : prestation, client, demande, tapis
            $r->get('/supprimer/{what}/{id}', [\Keepnew\Admin\EraseController::class, 'form']);
            $r->post('/supprimer/{what}/{id}', [\Keepnew\Admin\EraseController::class, 'erase'], [CsrfMiddleware::class]);
            // Codes promo (Réglages → Facturation)
            $r->get('/codes-promo', [\Keepnew\Admin\CouponController::class, 'index']);
            $r->get('/codes-promo/nouveau', [\Keepnew\Admin\CouponController::class, 'createForm']);
            $r->post('/codes-promo', [\Keepnew\Admin\CouponController::class, 'save'], [CsrfMiddleware::class]);
            $r->get('/codes-promo/{id}', [\Keepnew\Admin\CouponController::class, 'show']);
            $r->get('/codes-promo/{id}/modifier', [\Keepnew\Admin\CouponController::class, 'edit']);
            $r->get('/codes-promo/{id}/export', [\Keepnew\Admin\CouponController::class, 'export']);
            $r->post('/codes-promo/{id}', [\Keepnew\Admin\CouponController::class, 'save'], [CsrfMiddleware::class]);
            $r->post('/codes-promo/{id}/activer', [\Keepnew\Admin\CouponController::class, 'toggle'], [CsrfMiddleware::class]);
            // Statistiques d'équipe (pointage, chrono, productivité)
            $r->get('/statistiques', [\Keepnew\Admin\TimeClockController::class, 'statistics']);
            $r->post('/statistiques/ajuster', [\Keepnew\Admin\TimeClockController::class, 'adjust'], [CsrfMiddleware::class]);
            // Finances → Parcours : où s'arrêtent les visiteurs du formulaire
            $r->get('/parcours', [\Keepnew\Admin\FunnelController::class, 'index']);
            // Trajets du mois et leurs tarifs (indemnités de mobilité)
            $r->get('/trajets', [\Keepnew\Admin\TravelController::class, 'index']);
            $r->get('/trajets/export', [\Keepnew\Admin\TravelController::class, 'export']);
            $r->post('/trajets/kilometres', [\Keepnew\Admin\TravelController::class, 'fix'], [CsrfMiddleware::class]);
            // Catalogue — vue d'ensemble
            $r->get('/catalogue', [CatalogController::class, 'index']);
            // Grille tarifaire Keepnew : aperçu (GET) puis application (POST).
            $r->get('/catalogue/importer', [CatalogueImportController::class, 'preview']);
            $r->post('/catalogue/importer', [CatalogueImportController::class, 'apply'], [CsrfMiddleware::class]);

            // Catégories (CRUD + réordonnancement)
            $r->post('/catalogue/categorie', [CategoryController::class, 'create'], [CsrfMiddleware::class]);
            $r->get('/catalogue/categorie/{id}', [CategoryController::class, 'edit']);
            $r->post('/catalogue/categorie/{id}', [CategoryController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/catalogue/categorie/{id}/supprimer', [CategoryController::class, 'delete'], [CsrfMiddleware::class]);
            $r->post('/catalogue/categories/ordre', [CategoryController::class, 'reorder'], [CsrfMiddleware::class]);

            // Services (CRUD + duplication + réordonnancement)
            $r->post('/catalogue/service', [CatalogController::class, 'createService'], [CsrfMiddleware::class]);
            $r->get('/catalogue/service/{id}', [CatalogController::class, 'editService']);
            $r->post('/catalogue/service/{id}', [CatalogController::class, 'saveService'], [CsrfMiddleware::class]);
            $r->post('/catalogue/service/{id}/dupliquer', [CatalogController::class, 'duplicateService'], [CsrfMiddleware::class]);
            $r->post('/catalogue/service/{id}/visibilite', [CatalogController::class, 'toggleService'], [CsrfMiddleware::class]);
            $r->post('/catalogue/service/{id}/supprimer', [CatalogController::class, 'deleteService'], [CsrfMiddleware::class]);
            $r->post('/catalogue/services/ordre', [CatalogController::class, 'reorderServices'], [CsrfMiddleware::class]);

            // Variantes (CRUD + réordonnancement)
            $r->post('/catalogue/service/{id}/variante', [CatalogController::class, 'createVariant'], [CsrfMiddleware::class]);
            $r->post('/catalogue/service/{id}/variante/{variantId}', [CatalogController::class, 'updateVariant'], [CsrfMiddleware::class]);
            $r->post('/catalogue/service/{id}/variante/{variantId}/supprimer', [CatalogController::class, 'deleteVariant'], [CsrfMiddleware::class]);
            $r->post('/catalogue/service/{id}/variantes/ordre', [CatalogController::class, 'reorderVariants'], [CsrfMiddleware::class]);

            // Extras — catalogue central (CRUD)
            $r->get('/extras', [ExtraController::class, 'index']);
            $r->post('/extras', [ExtraController::class, 'create'], [CsrfMiddleware::class]);
            $r->post('/extras/{id}', [ExtraController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/extras/{id}/supprimer', [ExtraController::class, 'delete'], [CsrfMiddleware::class]);
            // Extras — rattachement à un service (pivot)
            $r->post('/catalogue/service/{id}/extras', [ExtraController::class, 'attach'], [CsrfMiddleware::class]);
            $r->post('/catalogue/service/{id}/extras/{extraId}/detacher', [ExtraController::class, 'detach'], [CsrfMiddleware::class]);

            // Form builder
            $r->get('/formulaire', [FormBuilderController::class, 'index']);
            $r->post('/formulaire', [FormBuilderController::class, 'createVersion'], [CsrfMiddleware::class]);
            // Déclarées avant /formulaire/{id} : le routeur fait matcher {id}
            // sur n'importe quel segment (dont « textes »), premier match gagne.
            $r->get('/formulaire/textes', [TunnelTextsController::class, 'index']);
            $r->post('/formulaire/textes', [TunnelTextsController::class, 'update'], [CsrfMiddleware::class]);
            $r->get('/formulaire/{id}', [FormBuilderController::class, 'edit']);
            $r->post('/formulaire/{id}/publier', [FormBuilderController::class, 'publish'], [CsrfMiddleware::class]);
            $r->post('/formulaire/{id}/champ', [FormBuilderController::class, 'addField'], [CsrfMiddleware::class]);
            $r->post('/formulaire/{id}/champ/{fieldId}/supprimer', [FormBuilderController::class, 'deleteField'], [CsrfMiddleware::class]);
            $r->post('/formulaire/{id}/champs/ordre', [FormBuilderController::class, 'reorderFields'], [CsrfMiddleware::class]);
            $r->post('/formulaire/{id}/champ/{fieldId}/services', [FormBuilderController::class, 'updateFieldServices'], [CsrfMiddleware::class]);
            $r->post('/formulaire/{id}/champ/{fieldId}/option', [FormBuilderController::class, 'addOption'], [CsrfMiddleware::class]);
            // Suppression en POST + CSRF, comme toutes les autres : en GET, un
            // simple <img src> sur une page tierce suffisait à l'exécuter dans le
            // navigateur d'un administrateur connecté.
            $r->post('/formulaire/{id}/option/{optionId}/supprimer', [FormBuilderController::class, 'deleteOption'], [CsrfMiddleware::class]);
            $r->post('/formulaire/{id}/condition', [FormBuilderController::class, 'addCondition'], [CsrfMiddleware::class]);
            $r->post('/formulaire/{id}/condition/{conditionId}/supprimer', [FormBuilderController::class, 'deleteCondition'], [CsrfMiddleware::class]);

            // Utilisateurs & rôles
            $r->get('/utilisateurs', [UserController::class, 'index']);
            $r->get('/utilisateurs/nouveau', [UserController::class, 'createForm']);
            $r->post('/utilisateurs', [UserController::class, 'create'], [CsrfMiddleware::class]);
            $r->get('/utilisateurs/{id}', [UserController::class, 'edit']);
            $r->post('/utilisateurs/{id}', [UserController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/utilisateurs/{id}/actif', [UserController::class, 'toggleActive'], [CsrfMiddleware::class]);
            $r->post('/utilisateurs/{id}/supprimer', [UserController::class, 'delete'], [CsrfMiddleware::class]);

            // Catalogue des compétences (skills)
            $r->get('/competences', [TechnicianController::class, 'skillsIndex']);
            $r->post('/competences', [TechnicianController::class, 'createSkill'], [CsrfMiddleware::class]);
            $r->post('/competences/{id}', [TechnicianController::class, 'updateSkill'], [CsrfMiddleware::class]);
            $r->post('/competences/{id}/supprimer', [TechnicianController::class, 'deleteSkill'], [CsrfMiddleware::class]);

            // Notifications email/SMS (textes, délais, canaux)
            $r->get('/notifications', [NotificationController::class, 'index']);
            $r->post('/notifications/envois', [NotificationController::class, 'sending'], [CsrfMiddleware::class]);
            $r->get('/notifications/apparence', [NotificationController::class, 'appearance']);
            $r->post('/notifications/apparence', [NotificationController::class, 'saveAppearance'], [CsrfMiddleware::class]);
            $r->post('/notifications/apparence/apercu', [NotificationController::class, 'appearancePreview'], [CsrfMiddleware::class]);
            $r->post('/notifications/apparence/test', [NotificationController::class, 'appearanceTest'], [CsrfMiddleware::class]);
            $r->get('/notifications/apercu/{id}', [NotificationController::class, 'preview']);
            $r->get('/notifications/version/{id}', [NotificationController::class, 'version']);
            $r->post('/notifications/version/{id}/restaurer', [NotificationController::class, 'restore'], [CsrfMiddleware::class]);
            $r->get('/notifications/{id}', [NotificationController::class, 'edit']);
            $r->post('/notifications/{id}', [NotificationController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/notifications/{id}/actif', [NotificationController::class, 'toggle'], [CsrfMiddleware::class]);
            $r->post('/notifications/{id}/apercu', [NotificationController::class, 'livePreview'], [CsrfMiddleware::class]);
            $r->post('/notifications/{id}/test', [NotificationController::class, 'sendTest'], [CsrfMiddleware::class]);

            // Messages envoyés : combien, lesquels, bien arrivés ?
            $r->get('/messages-envoyes', [\Keepnew\Admin\SentMessagesController::class, 'index']);
            $r->get('/messages-envoyes/detail', [\Keepnew\Admin\SentMessagesController::class, 'detail']);

            // Lancement : rappels et Brevo, bienvenue, relance des anciens clients
            $r->get('/lancement', [\Keepnew\Admin\LaunchController::class, 'index']);
            $r->post('/lancement/activer', [\Keepnew\Admin\LaunchController::class, 'activate'], [CsrfMiddleware::class]);
            $r->post('/lancement/bienvenue', [\Keepnew\Admin\LaunchController::class, 'send'], [CsrfMiddleware::class]);
            $r->post('/lancement/bienvenue/choix', [\Keepnew\Admin\LaunchController::class, 'choose'], [CsrfMiddleware::class]);
            $r->post('/lancement/bienvenue/test', [\Keepnew\Admin\LaunchController::class, 'test'], [CsrfMiddleware::class]);
            $r->post('/lancement/relance', [\Keepnew\Admin\LaunchController::class, 'schedule'], [CsrfMiddleware::class]);
            $r->post('/lancement/relance/arreter', [\Keepnew\Admin\LaunchController::class, 'stop'], [CsrfMiddleware::class]);

            // Diagnostic (support) : état du serveur, routes, comptes tech.
            $r->get('/diagnostic', [DiagnosticController::class, 'index']);
            // Jeu de rendez-vous fictifs : écrit dans la vraie base, donc
            // POST + CSRF comme toute écriture, et réservé au rôle admin par
            // le groupe qui contient ces routes.
            $r->post('/diagnostic/demo', [DiagnosticController::class, 'generateDemo'], [CsrfMiddleware::class]);
            $r->post('/diagnostic/panier/{id}/relancer', [DiagnosticController::class, 'remindCart'], [CsrfMiddleware::class]);
            $r->post('/diagnostic/demo/supprimer', [DiagnosticController::class, 'purgeDemo'], [CsrfMiddleware::class]);
            // OUTIL DE DÉVELOPPEMENT — à retirer avant la mise en service.
            $r->get('/brevo', [\Keepnew\Admin\BrevoController::class, 'show']);
            $r->post('/brevo', [\Keepnew\Admin\BrevoController::class, 'action'], [CsrfMiddleware::class]);
            $r->get('/reinitialiser', [\Keepnew\Admin\DevResetController::class, 'show']);
            $r->post('/reinitialiser', [\Keepnew\Admin\DevResetController::class, 'wipe'], [CsrfMiddleware::class]);

            // Réglages généraux (contact, CGV, délai libre-service client)
            $r->get('/reglages', [SettingsController::class, 'index']);
            $r->post('/reglages', [SettingsController::class, 'update'], [CsrfMiddleware::class]);
            $r->get('/reglages/trajets', [\Keepnew\Admin\TravelController::class, 'settingsForm']);
            $r->post('/reglages/trajets', [\Keepnew\Admin\TravelController::class, 'saveSettings'], [CsrfMiddleware::class]);
            $r->post('/reglages/trajets/supprimer', [\Keepnew\Admin\TravelController::class, 'deleteRates'], [CsrfMiddleware::class]);
            $r->post('/reglages/trajets/cle', [\Keepnew\Admin\TravelController::class, 'saveKey'], [CsrfMiddleware::class]);
            $r->get('/reglages/{page}', [SettingsController::class, 'index']);
            $r->post('/reglages/{page}', [SettingsController::class, 'update'], [CsrfMiddleware::class]);

            // Zones de service (chalandise) : couverture, règles tarifaires, techniciens
            $r->get('/zones', [ZoneController::class, 'index']);
            $r->get('/zones/nouvelle', [ZoneController::class, 'createForm']);
            $r->post('/zones', [ZoneController::class, 'create'], [CsrfMiddleware::class]);
            $r->get('/zones/{id}', [ZoneController::class, 'edit']);
            $r->post('/zones/{id}', [ZoneController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/zones/{id}/supprimer', [ZoneController::class, 'delete'], [CsrfMiddleware::class]);
            $r->post('/zones/{id}/regle', [ZoneController::class, 'addModifier'], [CsrfMiddleware::class]);
            $r->post('/zones/{id}/regle/{modifierId}/supprimer', [ZoneController::class, 'deleteModifier'], [CsrfMiddleware::class]);
            $r->post('/zones/{id}/techniciens', [ZoneController::class, 'syncTechnicians'], [CsrfMiddleware::class]);
        });

        // ===== Opérationnel (admin + dispatcher) =====
        $r->group('', [$ops], static function (Router $r): void {
            // Pointages des techniciens
            $r->get('/pointages', [\Keepnew\Admin\TimeClockController::class, 'index']);
            $r->post('/pointages/corriger', [\Keepnew\Admin\TimeClockController::class, 'correct'], [CsrfMiddleware::class]);
            $r->get('/pointages/export', [\Keepnew\Admin\TimeClockController::class, 'export']);
            // Dispatch
            // Accueil « Aujourd'hui » : chiffres du jour et liste « À traiter »
            $r->get('/accueil', [\Keepnew\Admin\HomeController::class, 'index']);
            $r->get('/dispatch', [DispatchController::class, 'index']);
            $r->get('/dispatch/trajets', [DispatchController::class, 'routes']);
            $r->post('/dispatch/reassign', [DispatchController::class, 'reassign'], [CsrfMiddleware::class]);
            // Congés vus du planning : en noter un, confier un rendez-vous
            $r->get('/dispatch/conge', [\Keepnew\Admin\LeaveController::class, 'planned']);
            $r->post('/dispatch/conge', [\Keepnew\Admin\LeaveController::class, 'store'], [CsrfMiddleware::class]);
            $r->get('/dispatch/bloque', [\Keepnew\Admin\LeaveController::class, 'blockPlanned']);
            $r->post('/dispatch/bloque', [\Keepnew\Admin\LeaveController::class, 'block'], [CsrfMiddleware::class]);
            $r->post('/dispatch/bloque/{id}', [\Keepnew\Admin\LeaveController::class, 'blockUpdate'], [CsrfMiddleware::class]);
            $r->post('/dispatch/bloque/{id}/supprimer', [\Keepnew\Admin\LeaveController::class, 'blockDelete'], [CsrfMiddleware::class]);
            $r->get('/dispatch/confier/{id}', [\Keepnew\Admin\LeaveController::class, 'options']);
            $r->post('/dispatch/confier/{id}', [\Keepnew\Admin\LeaveController::class, 'entrust'], [CsrfMiddleware::class]);
            // Jobs — mutations
            $r->post('/job/{id}/statut', [JobController::class, 'updateStatus'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/terminer', [JobController::class, 'complete'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/paiement', [JobController::class, 'recordPayment'], [CsrfMiddleware::class]);
            $r->get('/job/{id}/paiement/corriger', [JobController::class, 'paymentFixForm']);
            $r->post('/job/{id}/paiement/corriger', [JobController::class, 'paymentFix'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/facture', [JobController::class, 'invoice'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/facturation', [JobController::class, 'billing'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/note-de-credit', [JobController::class, 'creditNote'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/note', [JobController::class, 'addNote'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/planifier', [JobController::class, 'updateSchedule'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/eau', [JobController::class, 'utilitiesYes'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/serie-appliquer', [JobController::class, 'applyToSeries'], [CsrfMiddleware::class]);
            $r->get('/annuler/prestation/{id}', [\Keepnew\Admin\EraseController::class, 'cancelForm']);
            $r->post('/job/{id}/annuler-commande', [JobController::class, 'cancelBooking'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/demande-avis', [JobController::class, 'requestReview'], [CsrfMiddleware::class]);
            $r->post('/satisfaction/{booking}', [\Keepnew\Admin\SatisfactionController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/lien', [JobController::class, 'sendLink'], [CsrfMiddleware::class]);
            // Nouvelle prestation préparée par l'équipe (client + prestations,
            // puis planification ou lien envoyé au client).
            $r->get('/prestations/nouvelle', [\Keepnew\Admin\JobCreateController::class, 'createForm']);
            $r->post('/prestations/nouvelle', [\Keepnew\Admin\JobCreateController::class, 'create'], [CsrfMiddleware::class]);
            $r->get('/clients/recherche', [\Keepnew\Admin\JobCreateController::class, 'searchCustomers']);
            // Demandes : saisie téléphone, devis, appels, planification.
            $r->get('/demandes/nouvelle', [\Keepnew\Admin\RequestController::class, 'createForm']);
            $r->post('/demandes', [\Keepnew\Admin\RequestController::class, 'create'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/devis', [\Keepnew\Admin\RequestController::class, 'draft'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/devis/{quote}', [\Keepnew\Admin\RequestController::class, 'saveQuote'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/devis/{quote}/reviser', [\Keepnew\Admin\RequestController::class, 'revise'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/appel', [\Keepnew\Admin\RequestController::class, 'call'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/note', [\Keepnew\Admin\RequestController::class, 'note'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/classer', [\Keepnew\Admin\RequestController::class, 'close'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/rouvrir', [\Keepnew\Admin\RequestController::class, 'reopen'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/planifier', [\Keepnew\Admin\RequestController::class, 'schedule'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/repondre', [\Keepnew\Admin\RequestController::class, 'reply'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/statut', [\Keepnew\Admin\RequestController::class, 'messageStatus'], [CsrfMiddleware::class]);
            $r->post('/demande/{id}/transformer', [\Keepnew\Admin\RequestController::class, 'convert'], [CsrfMiddleware::class]);
            // Tapis : commandes, réception, partenaire, tournées.
            $r->get('/tapis/nouvelle', [\Keepnew\Admin\RugController::class, 'createForm']);
            // Fenêtres qui posent une question (la réponse part en POST plus bas).
            $r->get('/tapis/commande/{id}/arrivee', [\Keepnew\Admin\RugDialogController::class, 'arrival']);
            $r->get('/tapis/commande/{id}/prix', [\Keepnew\Admin\RugDialogController::class, 'price']);
            $r->get('/tapis/commande/{id}/date', [\Keepnew\Admin\RugDialogController::class, 'date']);
            $r->get('/tapis/commande/{id}/rendre', [\Keepnew\Admin\RugDialogController::class, 'handBack']);
            $r->get('/tapis/commande/{id}/probleme', [\Keepnew\Admin\RugDialogController::class, 'problem']);
            $r->get('/tapis/commande/{id}/annuler', [\Keepnew\Admin\RugDialogController::class, 'cancel']);
            $r->get('/tapis/tapis/{rug}/mesures', [\Keepnew\Admin\RugDialogController::class, 'measures']);
            $r->get('/tapis/tapis/{rug}/etape', [\Keepnew\Admin\RugDialogController::class, 'step']);
            $r->get('/tapis/lot/{id}/facture', [\Keepnew\Admin\RugDialogController::class, 'lotInvoice']);
            $r->get('/tapis/tournees/ajouter', [\Keepnew\Admin\RugDialogController::class, 'addTour']);
            $r->post('/tapis', [\Keepnew\Admin\RugController::class, 'create'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/collecter', [\Keepnew\Admin\RugController::class, 'collect'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/planifier', [\Keepnew\Admin\RugController::class, 'schedule'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/rendu', [\Keepnew\Admin\RugController::class, 'complete'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/absence', [\Keepnew\Admin\RugController::class, 'absence'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/annuler', [\Keepnew\Admin\RugController::class, 'cancel'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/note', [\Keepnew\Admin\RugController::class, 'note'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/deposer', [\Keepnew\Admin\RugController::class, 'deposit'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/controler', [\Keepnew\Admin\RugController::class, 'check'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/probleme', [\Keepnew\Admin\RugController::class, 'problem'], [CsrfMiddleware::class]);
            $r->post('/tapis/commande/{id}/retirer-arret', [\Keepnew\Admin\RugController::class, 'removeStop'], [CsrfMiddleware::class]);
            $r->post('/tapis/tapis/{rug}/{action}', [\Keepnew\Admin\RugController::class, 'rugAction'], [CsrfMiddleware::class]);
            $r->post('/tapis/tournees/extra', [\Keepnew\Admin\RugController::class, 'addExtra'], [CsrfMiddleware::class]);
            $r->post('/tapis/tournees/supprimer', [\Keepnew\Admin\RugController::class, 'deleteTours'], [CsrfMiddleware::class]);
            $r->post('/tapis/tournee/{id}/{action}', [\Keepnew\Admin\RugController::class, 'tourAction'], [CsrfMiddleware::class]);
            $r->post('/tapis/partenaire/depart', [\Keepnew\Admin\RugController::class, 'partnerSend'], [CsrfMiddleware::class]);
            $r->post('/tapis/partenaire/retour', [\Keepnew\Admin\RugController::class, 'partnerBack'], [CsrfMiddleware::class]);
            $r->post('/tapis/lot/{id}/retour', [\Keepnew\Admin\RugController::class, 'lotReturn'], [CsrfMiddleware::class]);
            $r->post('/tapis/lot/{id}/facture', [\Keepnew\Admin\RugController::class, 'lotInvoice'], [CsrfMiddleware::class]);
            $r->post('/tapis/reglages', [\Keepnew\Admin\RugController::class, 'settingsSave'], [CsrfMiddleware::class]);
            $r->post('/tapis/reglages/cle', [\Keepnew\Admin\RugController::class, 'rotateSiteKey'], [CsrfMiddleware::class]);
            // Abonnements auto prépayés (création, solde, passages).
            // Rendez-vous récurrents (hors abonnement)
            $r->post('/series/apercu', [\Keepnew\Admin\SeriesController::class, 'preview'], [CsrfMiddleware::class]);
            $r->get('/serie/{id}/modifier', [\Keepnew\Admin\SeriesController::class, 'editForm']);
            $r->post('/serie/{id}/modifier', [\Keepnew\Admin\SeriesController::class, 'update'], [CsrfMiddleware::class]);
            $r->get('/serie/{id}/ajouter', [\Keepnew\Admin\SeriesController::class, 'addForm']);
            $r->post('/serie/{id}/ajouter', [\Keepnew\Admin\SeriesController::class, 'add'], [CsrfMiddleware::class]);
            $r->post('/serie/{id}/arreter', [\Keepnew\Admin\SeriesController::class, 'stop'], [CsrfMiddleware::class]);
            $r->post('/serie/{id}/terminer', [\Keepnew\Admin\SeriesController::class, 'close'], [CsrfMiddleware::class]);
            $r->get('/abonnements/nouveau', [\Keepnew\Admin\SubscriptionController::class, 'createForm']);
            $r->post('/abonnements/apercu', [\Keepnew\Admin\SubscriptionController::class, 'preview'], [CsrfMiddleware::class]);
            $r->post('/abonnements', [\Keepnew\Admin\SubscriptionController::class, 'create'], [CsrfMiddleware::class]);
            $r->post('/abonnement/{id}/solde', [\Keepnew\Admin\SubscriptionController::class, 'adjust'], [CsrfMiddleware::class]);
            $r->post('/abonnement/{id}/passages', [\Keepnew\Admin\SubscriptionController::class, 'addPassages'], [CsrfMiddleware::class]);
            $r->post('/abonnement/{id}/passage/{booking}/voitures', [\Keepnew\Admin\SubscriptionController::class, 'passageCars'], [CsrfMiddleware::class]);
            $r->post('/abonnement/{id}/arreter', [\Keepnew\Admin\SubscriptionController::class, 'stop'], [CsrfMiddleware::class]);
            $r->get('/abonnement/{id}/modifier', [\Keepnew\Admin\SubscriptionController::class, 'editForm']);
            $r->post('/abonnement/{id}/modifier', [\Keepnew\Admin\SubscriptionController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/abonnement/{id}/apercu', [\Keepnew\Admin\SubscriptionController::class, 'previewEdit'], [CsrfMiddleware::class]);
            // Notifications au client : actives ou coupées.
            $r->post('/abonnement/{id}/notifications', [\Keepnew\Admin\SubscriptionController::class, 'notifications'], [CsrfMiddleware::class]);
            $r->post('/serie/{id}/notifications', [\Keepnew\Admin\SeriesController::class, 'notifications'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/notifications', [JobController::class, 'notifications'], [CsrfMiddleware::class]);
            // Retouche d'une commande déjà passée (prix, prestations, remise).
            $r->post('/job/{id}/ligne', [JobController::class, 'addLine'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/ligne/{itemId}', [JobController::class, 'updateLine'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/ligne/{itemId}/supprimer', [JobController::class, 'removeLine'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/ligne/{itemId}/extra', [JobController::class, 'addExtra'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/ligne/{itemId}/extra/{extraRowId}/supprimer', [JobController::class, 'removeExtra'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/remise', [JobController::class, 'setDiscount'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/code-promo/apercu', [\Keepnew\Admin\CouponController::class, 'preview'], [CsrfMiddleware::class]);
            $r->post('/job/{id}/code-promo', [\Keepnew\Admin\CouponController::class, 'apply'], [CsrfMiddleware::class]);
            $r->get('/job/{id}/creneaux/mois', [JobController::class, 'slotDates']);
            $r->get('/job/{id}/creneaux', [JobController::class, 'slotsForDate']);

            // Ateliers
            $r->get('/ateliers', [LocationController::class, 'index']);
            $r->post('/ateliers/{id}/poste', [LocationController::class, 'addBay'], [CsrfMiddleware::class]);
            $r->post('/ateliers/{id}/fermeture', [LocationController::class, 'addClosure'], [CsrfMiddleware::class]);
            $r->post('/ateliers/{id}/fermeture/{closureId}/supprimer', [LocationController::class, 'deleteClosure'], [CsrfMiddleware::class]);

            // Clients — édition (lecture partagée plus bas)
            $r->get('/clients/nouveau', [CustomerController::class, 'createForm']);
            $r->get('/clients/doublons', [CustomerController::class, 'duplicates']);
            $r->post('/clients/fusionner', [CustomerController::class, 'merge'], [CsrfMiddleware::class]);
            $r->post('/clients/separer', [CustomerController::class, 'keepApart'], [CsrfMiddleware::class]);
            $r->post('/clients/signaler', [CustomerController::class, 'flagAgain'], [CsrfMiddleware::class]);
            $r->post('/clients', [CustomerController::class, 'create'], [CsrfMiddleware::class]);
            $r->get('/client/{id}/editer', [CustomerController::class, 'edit']);
            $r->post('/client/{id}', [CustomerController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/client/{id}/adresse', [CustomerController::class, 'addAddress'], [CsrfMiddleware::class]);
            $r->post('/client/{id}/adresse/{addrId}', [CustomerController::class, 'updateAddress'], [CsrfMiddleware::class]);
            $r->post('/client/{id}/adresse/{addrId}/supprimer', [CustomerController::class, 'deleteAddress'], [CsrfMiddleware::class]);
            $r->post('/client/{id}/note', [CustomerController::class, 'addNote'], [CsrfMiddleware::class]);

            // Techniciens (fiches, compétences, disponibilités, absences)
            $r->get('/techniciens', [TechnicianController::class, 'index']);
            $r->get('/techniciens/nouveau', [TechnicianController::class, 'createForm']);
            $r->post('/techniciens', [TechnicianController::class, 'create'], [CsrfMiddleware::class]);
            $r->get('/techniciens/{id}', [TechnicianController::class, 'edit']);
            $r->post('/techniciens/{id}', [TechnicianController::class, 'update'], [CsrfMiddleware::class]);
            $r->post('/techniciens/{id}/supprimer', [TechnicianController::class, 'delete'], [CsrfMiddleware::class]);
            $r->post('/techniciens/{id}/competences', [TechnicianController::class, 'syncSkills'], [CsrfMiddleware::class]);
            $r->post('/techniciens/{id}/zones', [TechnicianController::class, 'syncZones'], [CsrfMiddleware::class]);
            $r->post('/techniciens/{id}/disponibilite', [TechnicianController::class, 'addAvailability'], [CsrfMiddleware::class]);
            $r->post('/techniciens/{id}/disponibilite/{availId}/supprimer', [TechnicianController::class, 'deleteAvailability'], [CsrfMiddleware::class]);
            $r->post('/techniciens/{id}/absence', [TechnicianController::class, 'addTimeOff'], [CsrfMiddleware::class]);
            $r->post('/techniciens/{id}/absence/{offId}/supprimer', [TechnicianController::class, 'deleteTimeOff'], [CsrfMiddleware::class]);

            // Simulateur
            $r->get('/simulateur', [SimulatorController::class, 'index']);
            $r->get('/simulateur/service/{id}', [SimulatorController::class, 'serviceConfig']);
            $r->post('/simulateur/calcul', [SimulatorController::class, 'calculate'], [CsrfMiddleware::class]);
            $r->post('/simulateur/panier', [SimulatorController::class, 'cart'], [CsrfMiddleware::class]);
        });

        // ===== Comptabilité (admin + comptable) =====
        $r->group('', [$accounting], static function (Router $r): void {
            // Rapports
            $r->get('/rapports', [ReportController::class, 'index']);

            // Recettes du jour, à recopier dans Accountable
            $r->get('/recettes', [\Keepnew\Admin\ReceiptController::class, 'index']);
            $r->post('/recettes/reporter', [\Keepnew\Admin\ReceiptController::class, 'report'], [CsrfMiddleware::class]);
            $r->post('/recettes/annuler', [\Keepnew\Admin\ReceiptController::class, 'undo'], [CsrfMiddleware::class]);
            $r->post('/recettes/corriger', [\Keepnew\Admin\ReceiptController::class, 'correct'], [CsrfMiddleware::class]);

            // Suivi du cash
            $r->get('/cash', [\Keepnew\Admin\CashController::class, 'index']);
            $r->get('/cash/export', [\Keepnew\Admin\CashController::class, 'export']);
            $r->post('/cash/demarrer', [\Keepnew\Admin\CashController::class, 'start'], [CsrfMiddleware::class]);
            $r->post('/cash/seuil', [\Keepnew\Admin\CashController::class, 'threshold'], [CsrfMiddleware::class]);
            $r->post('/cash/mouvement', [\Keepnew\Admin\CashController::class, 'add'], [CsrfMiddleware::class]);
            $r->post('/cash/mouvement/{id}/annuler', [\Keepnew\Admin\CashController::class, 'cancel'], [CsrfMiddleware::class]);
            $r->get('/cash/justificatif/{id}', [\Keepnew\Admin\CashController::class, 'receipt']);
            $r->get('/cash/{holder}', [\Keepnew\Admin\CashController::class, 'show']);
            $r->post('/cash/{holder}/compter', [\Keepnew\Admin\CashController::class, 'count'], [CsrfMiddleware::class]);
            $r->post('/cash/{holder}/fond', [\Keepnew\Admin\CashController::class, 'setFloat'], [CsrfMiddleware::class]);

            // Factures & Peppol
            $r->get('/factures', [InvoiceController::class, 'index']);
            $r->get('/factures/journal', [InvoiceController::class, 'journal']);
            $r->get('/factures/recap-tickets', [InvoiceController::class, 'ticketRecap']);
            $r->get('/factures/pdf-du-mois', [InvoiceController::class, 'monthlyPdfs']);
            $r->post('/factures/commande/{bookingId}', [InvoiceController::class, 'generate'], [CsrfMiddleware::class]);
            $r->get('/factures/{id}/brouillon', [InvoiceController::class, 'draft']);
            $r->post('/factures/{id}/brouillon', [InvoiceController::class, 'saveDraft'], [CsrfMiddleware::class]);
            $r->post('/factures/{id}/brouillon/supprimer', [InvoiceController::class, 'deleteDraft'], [CsrfMiddleware::class]);
            $r->post('/factures/{id}/note-de-credit', [InvoiceController::class, 'creditAlone'], [CsrfMiddleware::class]);
            $r->post('/factures/{id}/payee', [InvoiceController::class, 'markPaid'], [CsrfMiddleware::class]);
            $r->get('/factures/{id}/paiement', [InvoiceController::class, 'paymentFixForm']);
            $r->post('/factures/{id}/paiement', [InvoiceController::class, 'paymentFix'], [CsrfMiddleware::class]);
            $r->post('/factures/{id}/envoyer', [InvoiceController::class, 'resend'], [CsrfMiddleware::class]);
            $r->post('/factures/{id}/accountable', [InvoiceController::class, 'pushAccountable'], [CsrfMiddleware::class]);
            $r->get('/factures/{id}/ubl', [InvoiceController::class, 'ubl']);
            $r->get('/factures/{id}', [InvoiceController::class, 'show']);
        });

        // ===== Lecture partagée (admin + dispatcher + comptable) =====
        $r->group('', [$opsAccounting], static function (Router $r): void {
            // Mes notifications (nom de la personne, en bas du menu)
            $r->get('/mes-notifications', [\Keepnew\Push\PushController::class, 'office']);

            // Clients (lecture ; l'édition est ajoutée en Phase D)
            $r->get('/clients', [CustomerController::class, 'index']);
            $r->get('/client/{id}', [CustomerController::class, 'show']);
            $r->get('/abonnements', [\Keepnew\Admin\SubscriptionController::class, 'index']);
            $r->get('/demandes', [\Keepnew\Admin\RequestController::class, 'index']);
            $r->get('/demande/photo/{id}', [\Keepnew\Admin\RequestController::class, 'photo']);
            $r->get('/demande/{id}', [\Keepnew\Admin\RequestController::class, 'show']);
            $r->get('/demande/{id}/devis/{quote}/pdf', [\Keepnew\Admin\RequestController::class, 'pdf']);
            $r->get('/abonnement/{id}', [\Keepnew\Admin\SubscriptionController::class, 'show']);
            $r->get('/series', [\Keepnew\Admin\SeriesController::class, 'index']);
            $r->get('/serie/{id}', [\Keepnew\Admin\SeriesController::class, 'show']);
            $r->get('/tapis', [\Keepnew\Admin\RugController::class, 'index']);
            $r->get('/tapis/commande/{id}', [\Keepnew\Admin\RugController::class, 'show']);
            $r->get('/tapis/photo/{id}', [\Keepnew\Admin\RugController::class, 'photo']);
            $r->get('/tapis/tournees', [\Keepnew\Admin\RugController::class, 'tours']);
            $r->get('/tapis/tournee/{id}', [\Keepnew\Admin\RugController::class, 'tour']);
            $r->get('/tapis/partenaire', [\Keepnew\Admin\RugController::class, 'partner']);
            $r->get('/tapis/reglages', [\Keepnew\Admin\RugController::class, 'settingsForm']);
            // Fiche job (lecture)
            $r->get('/job/{id}', [JobController::class, 'show']);
            // Prestations : toutes les interventions, recherche et onglets
            $r->get('/prestations', [\Keepnew\Admin\JobListController::class, 'index']);
            // Pastille « à planifier » du menu latéral
            $r->get('/nav-compteurs', [\Keepnew\Admin\HomeController::class, 'counters']);
            // Calendrier (lecture, mensuel / hebdomadaire, avec filtres)
            $r->get('/calendrier', [CalendarController::class, 'month']);
            $r->get('/calendrier/semaine', [CalendarController::class, 'week']);
        });
    });

    // --- App technicien (PWA, authentifiée) --------------------------------
    $router->group('/tech', [AuthMiddleware::class], static function (Router $r): void {
        $r->get('', [TechController::class, 'planning']);
        $r->get('/journee', [TechController::class, 'workDay']);
        $r->get('/notifications', [\Keepnew\Push\PushController::class, 'phone']);
        $r->post('/journee/{action}', [TechController::class, 'workDayPunch'], [CsrfMiddleware::class]);
        $r->get('/job/{id}', [TechController::class, 'job']);
        $r->get('/photo/{id}', [TechController::class, 'servePhoto']);
        $r->post('/job/{id}/pointer', [TechController::class, 'punch'], [CsrfMiddleware::class]);
        $r->post('/job/{id}/statut', [TechController::class, 'status'], [CsrfMiddleware::class]);
        $r->post('/job/{id}/photo', [TechController::class, 'photo'], [CsrfMiddleware::class]);
        $r->post('/job/{id}/signature', [TechController::class, 'signature'], [CsrfMiddleware::class]);
        $r->post('/job/{id}/encaisser', [TechController::class, 'collect'], [CsrfMiddleware::class]);
        $r->get('/job/{id}/fin', [TechController::class, 'finish']);
        $r->get('/job/{id}/termine', [TechController::class, 'done']);
        $r->get('/job/{id}/paiement', [\Keepnew\Tech\TechPaymentController::class, 'form']);
        $r->post('/job/{id}/paiement', [\Keepnew\Tech\TechPaymentController::class, 'save'], [CsrfMiddleware::class]);
        // Le client est-il satisfait ? (trois visages)
        $r->post('/job/{id}/satisfaction', [\Keepnew\Tech\TechSatisfactionController::class, 'rate'], [CsrfMiddleware::class]);
        $r->get('/tapis/arret/{id}/paiement', [\Keepnew\Tech\TechPaymentController::class, 'rugForm']);
        $r->post('/tapis/arret/{id}/paiement', [\Keepnew\Tech\TechPaymentController::class, 'rugSave'], [CsrfMiddleware::class]);
        $r->get('/cash', [TechController::class, 'myCash']);
        $r->get('/job/{id}/modifier', [TechController::class, 'editForm']);
        $r->post('/job/{id}/modifier', [TechController::class, 'applyEdit'], [CsrfMiddleware::class]);
        $r->post('/job/{id}/terminer', [TechController::class, 'complete'], [CsrfMiddleware::class]);
        // Agenda de l'équipe
        $r->get('/agenda', [\Keepnew\Tech\AgendaController::class, 'index']);
        $r->get('/agenda/mois', [\Keepnew\Tech\AgendaController::class, 'month']);
        $r->get('/agenda/rdv/{id}', [\Keepnew\Tech\AgendaController::class, 'sheet']);
        $r->get('/agenda/rdv/{id}/confier', [\Keepnew\Tech\AgendaController::class, 'assignForm']);
        $r->post('/agenda/rdv/{id}/confier', [\Keepnew\Tech\AgendaController::class, 'assign'], [CsrfMiddleware::class]);
        $r->post('/job/{id}/aujourdhui', [\Keepnew\Tech\AgendaController::class, 'today'], [CsrfMiddleware::class]);
        $r->get('/job/{id}/deplacer', [\Keepnew\Tech\AgendaController::class, 'moveForm']);
        $r->post('/job/{id}/deplacer', [\Keepnew\Tech\AgendaController::class, 'move'], [CsrfMiddleware::class]);
        // Tournées tapis
        // Tapis prêts dont le retour n'a pas de date (avant /tapis/{id})
        $r->get('/tapis/prets', [\Keepnew\Tech\TechRugController::class, 'ready']);
        $r->get('/tapis/commande/{id}', [\Keepnew\Tech\TechRugController::class, 'order']);
        $r->post('/tapis/commande/{id}/rendre', [\Keepnew\Tech\TechRugController::class, 'giveBackOrder'], [CsrfMiddleware::class]);
        $r->get('/tapis/{id}', [\Keepnew\Tech\TechRugController::class, 'tour']);
        $r->get('/tapis/arret/{id}', [\Keepnew\Tech\TechRugController::class, 'stop']);
        $r->get('/tapis/photo/{id}', [\Keepnew\Tech\TechRugController::class, 'photo']);
        $r->post('/tapis/arret/{id}/collecter', [\Keepnew\Tech\TechRugController::class, 'collect'], [CsrfMiddleware::class]);
        $r->post('/tapis/arret/{id}/rendre', [\Keepnew\Tech\TechRugController::class, 'giveBack'], [CsrfMiddleware::class]);
        $r->post('/tapis/arret/{id}/absent', [\Keepnew\Tech\TechRugController::class, 'absent'], [CsrfMiddleware::class]);
        $r->get('/tapis/rdv/{job}', [\Keepnew\Tech\TechRugController::class, 'visit']);
        $r->post('/tapis/rdv/{job}/emporter', [\Keepnew\Tech\TechRugController::class, 'visitCollect'], [CsrfMiddleware::class]);
        $r->post('/tapis/rdv/{job}/pas-emporte', [\Keepnew\Tech\TechRugController::class, 'visitNotTaken'], [CsrfMiddleware::class]);
        $r->post('/tapis/deposer', [\Keepnew\Tech\TechRugController::class, 'deposit'], [CsrfMiddleware::class]);
    });

    // --- API REST publique (widget) ----------------------------------------
    // Cross-origin par nature : pas de CSRF cookie ; endpoints sensibles
    // protégés par rate limiting. Le panier est authentifié par son token.
    $db = $container->get(Database::class);
    $availabilityLimit = new RateLimitMiddleware($db, 'api_availability', 40, 60);
    $bookingLimit = new RateLimitMiddleware($db, 'api_booking', 15, 60);
    $zoneCheckLimit = new RateLimitMiddleware($db, 'api_zone_check', 40, 60);
    // Écritures de panier et devis : seuil large (un tunnel actif en consomme
    // plusieurs par minute) mais non nul — créer un panier insère une ligne,
    // c'était jusqu'ici illimité.
    $cartLimit = new RateLimitMiddleware($db, 'api_cart', 60, 60);
    // Suggestions de rues : une requête par pause de frappe.
    $addressLimit = new RateLimitMiddleware($db, 'api_addresses', 120, 60);

    // Comptage anonyme : quelques envois par écran du formulaire.
    $funnelLimit = new RateLimitMiddleware($db, 'api_parcours', 120, 60);

    // API du site keepnew.be (serveur à serveur, signée HMAC avec
    // site.api_secret) : tarifs et créneaux tapis, dépôt des demandes.
    $siteLimit = new RateLimitMiddleware($db, 'api_site', 120, 60);
    $router->group('/api/site', [$siteLimit], static function (Router $r): void {
        $r->get('/tapis/tarifs', [\Keepnew\Http\Api\SiteApiController::class, 'rugPrices']);
        $r->get('/tapis/creneaux', [\Keepnew\Http\Api\SiteApiController::class, 'rugSlots']);
        $r->get('/tapis/etat', [\Keepnew\Http\Api\SiteApiController::class, 'rugStatus']);
        $r->post('/tapis', [\Keepnew\Http\Api\SiteApiController::class, 'rugCreate']);
        $r->post('/demandes', [\Keepnew\Http\Api\SiteApiController::class, 'requestCreate']);
    });

    $router->group('/api', [], static function (Router $r) use ($availabilityLimit, $bookingLimit, $zoneCheckLimit, $cartLimit, $addressLimit, $funnelLimit): void {
        // Catalogue (lecture)
        $r->get('/catalog', [CatalogApiController::class, 'index']);
        $r->get('/services/{id}', [CatalogApiController::class, 'service']);

        // Formulaire dynamique publié (intake)
        $r->get('/form', [FormApiController::class, 'published']);

        // Devis live (sans panier)
        $r->post('/quote', [CartApiController::class, 'quote'], [$cartLimit]);

        // Panier
        $r->post('/cart', [CartApiController::class, 'create'], [$cartLimit]);
        $r->get('/cart/{token}', [CartApiController::class, 'show']);
        $r->post('/cart/{token}/items', [CartApiController::class, 'addItem'], [$cartLimit]);
        $r->post('/cart/{token}/utilities', [CartApiController::class, 'utilities'], [$cartLimit]);
        $r->patch('/cart/{token}/items/{itemId}', [CartApiController::class, 'updateItem'], [$cartLimit]);
        $r->delete('/cart/{token}/items/{itemId}', [CartApiController::class, 'removeItem'], [$cartLimit]);
        $r->post('/cart/{token}/coupon', [CartApiController::class, 'setCoupon'], [$cartLimit]);
        $r->post('/cart/{token}/rugs', [CartApiController::class, 'setRugs'], [$cartLimit]);
        $r->get('/cart/{token}/rug-slots', [\Keepnew\Http\Api\RugCartApiController::class, 'slots'], [$cartLimit]);
        $r->post('/cart/{token}/contact', [CartApiController::class, 'contact'], [$cartLimit]);
        $r->get('/cart/{token}/resume', [CartApiController::class, 'resume'], [$cartLimit]);

        // Disponibilité (rate-limité : anti-énumération de créneaux)
        $r->post('/availability', [AvailabilityApiController::class, 'search'], [$availabilityLimit]);

        // Vérification de zone légère (étape 1 du tunnel, avant tout panier)
        $r->get('/zones/check', [ZoneCheckApiController::class, 'check'], [$zoneCheckLimit]);

        // Suggestions de rues (BeST Address) à l'étape Coordonnées
        $r->get('/addresses/streets', [\Keepnew\Http\Api\AddressApiController::class, 'streets'], [$addressLimit]);

        // Jusqu'où vont les visiteurs, sans cookie ni donnée personnelle
        $r->post('/parcours', [\Keepnew\Http\Api\FunnelApiController::class, 'form'], [$funnelLimit]);
        $r->post('/visite', [\Keepnew\Http\Api\FunnelApiController::class, 'visit'], [$funnelLimit]);

        // Réservation (rate-limité)
        $r->post('/bookings', [BookingApiController::class, 'create'], [$bookingLimit]);
        $r->get('/bookings/{token}', [BookingApiController::class, 'show']);
        $r->post('/bookings/{token}/schedule', [BookingApiController::class, 'schedule'], [$bookingLimit]);
        $r->post('/bookings/{token}/cancel', [BookingApiController::class, 'cancel'], [$bookingLimit]);
        // Lien « choisissez votre rendez-vous » (prestation préparée dans l'admin).
        $r->get('/bookings/{token}/link', [\Keepnew\Http\Api\BookingLinkApiController::class, 'show'], [$cartLimit]);
        $r->post('/bookings/{token}/link/utilities', [\Keepnew\Http\Api\BookingLinkApiController::class, 'utilities'], [$bookingLimit]);
        $r->post('/bookings/{token}/link/availability', [\Keepnew\Http\Api\BookingLinkApiController::class, 'availability'], [$availabilityLimit]);
        $r->post('/bookings/{token}/link/choose', [\Keepnew\Http\Api\BookingLinkApiController::class, 'choose'], [$bookingLimit]);
    });

    // --- Espace client self-service (page /rdv/{token}, sans compte) ------
    // Même origine que le back-office (page server-rendue classique) : CSRF
    // par jeton de session comme partout ailleurs dans l'admin, contrairement
    // au widget cross-site ci-dessus.
    $manageBookingLimit = new RateLimitMiddleware($db, 'manage_booking', 30, 60);
    $router->group('/rdv', [], static function (Router $r) use ($manageBookingLimit): void {
        $r->get('/{token}', [ManageBookingController::class, 'show'], [$manageBookingLimit]);
        $r->get('/{token}/creneaux/mois', [ManageBookingController::class, 'slotDates'], [$manageBookingLimit]);
        $r->get('/{token}/creneaux', [ManageBookingController::class, 'slotsForDate'], [$manageBookingLimit]);
        $r->post('/{token}/eau', [ManageBookingController::class, 'utilities'], [$manageBookingLimit, CsrfMiddleware::class]);
        $r->post('/{token}/replanifier', [ManageBookingController::class, 'reschedule'], [$manageBookingLimit, CsrfMiddleware::class]);
        $r->post('/{token}/annuler', [ManageBookingController::class, 'cancel'], [$manageBookingLimit, CsrfMiddleware::class]);
        $r->get('/{token}/agenda', [\Keepnew\Public\ShortLinkController::class, 'calendar'], [$manageBookingLimit]);
        $r->get('/{token}/choisir', [\Keepnew\Public\SlotChoiceController::class, 'show'], [$manageBookingLimit]);
        $r->post('/{token}/choisir', [\Keepnew\Public\SlotChoiceController::class, 'choose'], [$manageBookingLimit, CsrfMiddleware::class]);
    });

    // --- Espace client d'un abonnement (/abonnement/{token}, sans compte) ----
    $router->group('/abonnement', [], static function (Router $r) use ($manageBookingLimit): void {
        $P = \Keepnew\Public\SubscriptionPortalController::class;
        $r->get('/{token}', [$P, 'show'], [$manageBookingLimit]);
        $r->get('/{token}/agenda', [$P, 'calendar'], [$manageBookingLimit]);
        $r->get('/{token}/facture', [$P, 'invoice'], [$manageBookingLimit]);
        // Le bouton « Je renouvelle » des e-mails est un simple lien.
        $r->get('/{token}/renouveler', [$P, 'renew'], [$manageBookingLimit]);
        $r->post('/{token}/renouveler', [$P, 'renew'], [$manageBookingLimit, CsrfMiddleware::class]);
        $r->post('/{token}/planifier', [$P, 'plan'], [$manageBookingLimit, CsrfMiddleware::class]);
        $r->post('/{token}/passage/{booking}/voitures', [$P, 'cars'], [$manageBookingLimit, CsrfMiddleware::class]);
    });

    // --- Devis en ligne (/d/{token}, sans compte) ---------------------------
    $router->group('/d', [], static function (Router $r) use ($manageBookingLimit): void {
        $Q = \Keepnew\Public\QuotePageController::class;
        $r->get('/{token}', [$Q, 'show'], [$manageBookingLimit]);
        $r->get('/{token}/pdf', [$Q, 'download'], [$manageBookingLimit]);
        $r->post('/{token}/accepter', [$Q, 'accept'], [$manageBookingLimit, CsrfMiddleware::class]);
        $r->post('/{token}/refuser', [$Q, 'refuse'], [$manageBookingLimit, CsrfMiddleware::class]);
        $r->post('/{token}/question', [$Q, 'question'], [$manageBookingLimit, CsrfMiddleware::class]);
        $r->post('/{token}/preference', [$Q, 'preference'], [$manageBookingLimit, CsrfMiddleware::class]);
    });

    // --- Suivi des tapis côté client (/tapis/{token}, sans compte) ---------
    $router->get('/tapis/{token}', [\Keepnew\Public\RugPageController::class, 'show'], [$manageBookingLimit]);
    $router->post('/tapis/{token}/retour', [\Keepnew\Public\RugPageController::class, 'chooseReturn'], [$manageBookingLimit, CsrfMiddleware::class]);

    // --- Liens courts des SMS et relances (rdv.keepnew.be/7KQ2M) -----------
    // « /r/CODE » sur l'adresse de l'application ; « /CODE » quand un
    // sous-domaine dédié pointe ici (réglage company.short_link_base). Déclaré
    // en dernier : aucune autre page n'est masquée.
    $router->get('/r/{code}', [\Keepnew\Public\ShortLinkController::class, 'open'], [$manageBookingLimit]);
    $router->get('/{code}', [\Keepnew\Public\ShortLinkController::class, 'open'], [$manageBookingLimit]);

    // --- Emplacement réservé à la Phase 6 ----------------------------------
    // $router->group('/widget', [], function (Router $r) { ... });               // Widget public
};
