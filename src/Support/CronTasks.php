<?php

declare(strict_types=1);

namespace Keepnew\Support;

use Keepnew\Booking\HoldService;
use Keepnew\Core\Container;
use Keepnew\Core\Database;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Notification\NotificationService;

/**
 * Tâches planifiées, partagées par le cron CLI (cron/cron.php) et par l'URL
 * de secours /cron/{clé} (hébergement sans cron à la minute : un service
 * externe comme cron-job.org l'appelle).
 *
 * Un verrou de fichier empêche deux exécutions simultanées (un appel HTTP qui
 * tombe pendant le cron CLI ne doit pas envoyer deux fois le même rappel).
 */
final class CronTasks
{
    public function __construct(private readonly Container $container)
    {
    }

    /**
     * @param callable(string):void $log
     * @return bool false si une autre exécution est en cours
     */
    public function run(callable $log): bool
    {
        $lockDir = dirname(__DIR__, 2) . '/storage';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0775, true);
        }
        $lock = @fopen($lockDir . '/cron.lock', 'c');
        if ($lock !== false && !flock($lock, LOCK_EX | LOCK_NB)) {
            $log('Une autre exécution est en cours : rien à faire.');
            fclose($lock);

            return false;
        }

        try {
            $container = $this->container;
            // 1. Rappels alignés sur le planning réel (créés, reprogrammés, ou
            //    écartés si le rendez-vous a bougé ou a été annulé), relance des
            //    paniers abandonnés, puis expédition de tout ce qui est dû.
            $notifications = $container->get(NotificationService::class);
            // Envois en pause (avant la mise en production) : aucun message
            // automatique n'est programmé ni expédié, Brevo compris. Les
            // tâches internes (tournées, holds, factures) tournent quand même.
            // Le mode test vaut pause : un rappel « envoyé » vers l'adresse de
            // test serait perdu pour le vrai client.
            $paused = \Keepnew\Notification\SendingPause::isPaused($container->get(Database::class))
                || \Keepnew\Notification\TestMode::isActive($container->get(Database::class));
            if ($paused) {
                $log('Envois aux clients EN PAUSE : rappels, relances et Brevo ne tournent pas');
            }
            if (!$paused) {
                $r = $notifications->reconcileReminders();
                $log("Rappels : {$r['created']} créés, {$r['updated']} reprogrammés, {$r['cancelled']} écartés");
                $carts = $notifications->remindAbandonedCarts();
                $log("Paniers relancés : {$carts}");
                $links = $notifications->remindBookingLinks();
                $log("Liens de rendez-vous relancés : {$links}");
                // Relances clients : entretien conseillé (délai par catégorie) et
                // client sans rendez-vous depuis longtemps. Une seule fois chacune.
                $care = $notifications->remindMaintenance();
                $back = $notifications->remindWinback();
                // Anciens clients relancés au lancement (Réglages → Lancement), étalés.
                $catch = $container->get(\Keepnew\Launch\FormerClients::class)->run();
                $log("Relances entretien : {$care} · longue durée : {$back} · anciens clients (lancement) : {$catch}");
                // Devis : relances à J+3 et J+10, « sans réponse » à J+17.
                if (\Keepnew\Request\RequestService::enabled($container->get(Database::class))) {
                    $q = $container->get(\Keepnew\Request\QuoteService::class)->remindDue($notifications);
                    $log("Devis : {$q['reminded']} relance(s), {$q['last']} dernière(s) relance(s), {$q['no_answer']} sans réponse");
                }
            }
            // E-mail de bienvenue (Réglages → Lancement) : ce qui n'est pas parti
            // pendant le clic. Envoi demandé à la main : la pause ne l'arrête pas.
            if (!\Keepnew\Notification\TestMode::isActive($container->get(Database::class))) {
                $hello = $container->get(\Keepnew\Launch\Welcome::class)->process();
                if ($hello > 0) {
                    $log("E-mails de bienvenue : {$hello}");
                }
            }
            // Rendez-vous récurrents « sans fin » : les 6 prochains mois restent
            // remplis. Sans e-mail : le rappel habituel part avant chaque date.
            $lastJob = (int) $container->get(Database::class)->scalar('SELECT COALESCE(MAX(id), 0) FROM jobs');
            try {
                $added = $container->get(\Keepnew\Booking\SeriesService::class)->extendEndless();
                $log("Rendez-vous récurrents : {$added} date(s) ajoutée(s)");
            } catch (\Throwable $e) {
                $log('Rendez-vous récurrents : ÉCHEC ' . $e->getMessage());
            }
            // Tapis : tournées des semaines à venir, fermeture J-2, rappel
            // « choisissez votre retour » aux clients qui n'ont pas répondu.
            if (\Keepnew\Rug\RugService::enabled($container->get(Database::class))) {
                $rugTours = $container->get(\Keepnew\Rug\RugTourService::class);
                $created = $rugTours->ensureTours();
                $closed = $rugTours->closeDue();
                $reminded = $paused ? 0 : $container->get(\Keepnew\Rug\RugService::class)->remindReturnDue();
                $log("Tapis : {$created} tournée(s) créée(s), {$closed} fermée(s), {$reminded} rappel(s) de retour");
            }
            if (!$paused) {
                $sent = $notifications->dispatchDue();
                $log("Notifications expédiées : {$sent}");
            }
            // Notifications de l'équipe (téléphone et cloche) : ce qui attendait la fin de
            // la nuit, le programme du lendemain, « terminez votre journée ».
            // Messages internes : la pause des envois aux clients ne les arrête pas.
            try {
                if ($container->get(\Keepnew\Push\PushDevices::class)->watching()) {
                    $watcher = $container->get(\Keepnew\Push\JobWatcher::class);
                    $watcher->absorb($lastJob);
                    $watcher->sweep(null, true);
                    $container->get(\Keepnew\Push\DailyPush::class)->run();
                    $queue = $container->get(\Keepnew\Push\PushQueue::class);
                    $push = $queue->flush();
                    $queue->prune();
                    $container->get(\Keepnew\Push\Bell::class)->prune();
                    $log("Notifications de l'équipe : {$push['sent']} envoyée(s), {$push['failed']} sans suite");
                }
            } catch (\Throwable $e) {
                $log('Notifications de l\'équipe : ÉCHEC ' . $e->getMessage());
            }
            // Dernier passage, affiché dans Messages aux clients : sans cron,
            // rappels, déplacements et demandes d'avis ne partent jamais.
            $container->get(Database::class)->run(
                "INSERT INTO settings (`key`, `value`, value_type, `group`, label)
                 VALUES ('cron.last_run_at', :v, 'string', 'system', 'Dernier passage de la tâche planifiée')
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
                ['v' => Clock::nowUtc()->format('Y-m-d H:i:s')],
            );

            // 1 bis. Brevo : fiches modifiées, relances arrivées à échéance,
            //        puis envoi de la file (contacts et événements).
            $brevo = $container->get(\Keepnew\Brevo\BrevoSync::class);
            if (!$paused && $brevo->enabled()) {
                try {
                    $changed = $brevo->collectChanges();
                    $rebook = $brevo->signalRebookings();
                    [$ok, $ko] = $brevo->process(100);
                    $log("Brevo : {$changed} fiche(s) à jour, {$rebook} relance(s) signalée(s), {$ok} envoi(s), {$ko} échec(s)");
                } catch (\Throwable $e) {
                    // Brevo ne doit pas empêcher la facturation qui suit.
                    $log('Brevo : ÉCHEC ' . $e->getMessage());
                }
            }

            // 1 ter. Derniers posts Instagram de l'écran de fin (toutes les 6 h).
            try {
                $instagram = $container->get(\Keepnew\Social\InstagramFeed::class);
                if ($instagram->due()) {
                    $ig = $instagram->sync();
                    $log($ig['error'] === null ? "Instagram : {$ig['posts']} post(s) récupéré(s)" : 'Instagram : ÉCHEC ' . $ig['error']);
                }
            } catch (\Throwable $e) {
                $log('Instagram : ÉCHEC ' . $e->getMessage());
            }

            // Parcours de réservation : la clé d'une ouverture du formulaire ne
            // survit pas au lendemain, il ne reste que des lignes anonymes.
            try {
                (new \Keepnew\Funnel\FunnelRecorder($container->get(Database::class)))->forgetKeys();
            } catch (\Throwable $e) {
                $log('Parcours : ÉCHEC ' . $e->getMessage());
            }

            // 1 quater. Positions enregistrées avant la vérification de la
            //           commune, puis distances de la page Trajets, mesurées
            //           d'avance.
            try {
                $places = $container->get(\Keepnew\Geo\AddressCheck::class)->run();
                if ($places !== null) {
                    $log("Adresses : {$places['checked']} contrôlée(s), {$places['moved']} replacée(s)");
                }
            } catch (\Throwable $e) {
                $log('Adresses : ÉCHEC ' . $e->getMessage());
            }
            try {
                $km = $container->get(\Keepnew\Travel\DistanceFiller::class)->run();
                if ($km !== null) {
                    $log("Trajets : {$km['left']} distance(s) à mesurer" . ($km['problem'] !== null ? ' (' . $km['problem'] . ')' : ''));
                }
            } catch (\Throwable $e) {
                $log('Trajets : ÉCHEC ' . $e->getMessage());
            }

            // 2. Purge des holds expirés. Hygiène seulement : le moteur de
            //    disponibilité filtre déjà `expires_at > now`, un hold périmé n'a
            //    jamais bloqué un créneau.
            $purged = $container->get(HoldService::class)->purgeExpired();
            $log("Holds purgés : {$purged}");
            // Compteurs anti-abus et limites de débit de plus de 8 jours.
            $pruned = \Keepnew\Security\AbuseGuard::prune($container->get(Database::class));
            $log("Compteurs anti-abus effacés : {$pruned}");

            // 2 bis. RGPD : coordonnées des paniers non terminés effacées
            //        7 jours après la relance (ou la saisie, sans relance).
            $forgotten = $container->get(\Keepnew\Booking\CartService::class)->forgetStaleContacts();
            if ($forgotten > 0) {
                $log("Paniers : coordonnées effacées sur {$forgotten} panier(s)");
            }

            // 3. Brouillons de facture des commandes terminées qui n'en ont pas
            //    encore (filet de sécurité : la fiche prestation et l'app
            //    technicien les préparent déjà à la clôture). Rien n'est émis
            //    ni envoyé : le bureau relit chaque facture avant de l'émettre.
            $db = $container->get(Database::class);
            $toDraft = $db->select(
                "SELECT b.id
                   FROM bookings b
                   LEFT JOIN invoices i ON i.booking_id = b.id
                  WHERE i.id IS NULL
                    -- Facture annulée par une note de crédit : le bureau
                    -- corrige puis refacture à la main (LEFT JOIN ci-dessus :
                    -- toute facture, même créditée, exclut la commande).
                    AND b.status = 'completed'
                    AND " . InvoiceService::billableSql($db) . "
                  LIMIT 100",
            );
            $drafted = 0;
            foreach ($toDraft as $row) {
                $container->get(InvoiceService::class)->draftFromBooking((int) $row['id']);
                $drafted++;
            }
            $log("Brouillons de facture préparés : {$drafted}");

            // 4. Accountable : factures complètes et notes de crédit pas encore
            //    transmises (nouvelles, ou envoi raté à retenter).
            try {
                $pushed = $container->get(\Keepnew\Invoice\AccountableBridge::class)->pushPending();
                $log("Accountable : {$pushed} facture(s) transmise(s)");
            } catch (\Throwable $e) {
                $log('Accountable : ÉCHEC ' . $e->getMessage());
            }
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return true;
    }
}
