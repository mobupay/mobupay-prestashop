<?php
/**
 * Controleur front « webhook » (PLAN-177 Phase 2).
 *
 * Recoit les events signes payment.* de Mobupay, verifie la signature (V2 anti-rejeu
 * + repli V1), rapproche la commande via externalId puis pilote son etat. C'est la
 * SOURCE DE VERITE du statut de paiement (jamais le retour navigateur).
 * Idempotent : un event deja traite (par event.id) est acquitte sans re-traitement.
 *
 * @author    Mobupay
 * @copyright 2026 Mobulia Payment Solutions
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MobupayWebhookModuleFrontController extends ModuleFrontController
{
    /** Pas d'authentification client requise pour un webhook serveur-a-serveur. */
    public $auth = false;
    public $ssl = true;

    public function postProcess()
    {
        $payload = file_get_contents('php://input'); // corps BRUT (ne pas ré-encoder)
        $secret = trim((string) Configuration::get('MOBUPAY_WEBHOOK_SECRET'));
        $headers = $this->requestHeaders();

        try {
            $event = \Mobupay\Webhook::verify((string) $payload, $headers, $secret);
        } catch (\Mobupay\MobupayException $e) {
            PrestaShopLogger::addLog('Mobupay webhook rejected: ' . $e->getMessage(), 2, null, 'Mobupay', 0);
            $this->respond(403);
        }

        $data = isset($event['data']) ? $event['data'] : [];
        $orderId = isset($data['externalId']) ? (int) $data['externalId'] : 0;
        $order = $orderId ? new Order($orderId) : null;

        if (!$order || !Validate::isLoadedObject($order)) {
            // Rien a rapprocher : on acquitte pour stopper les retries.
            $this->respond(200);
        }

        // Idempotence cote receiver. L'evenement est RESERVE avant traitement, et pas
        // seulement teste : verifier au debut puis enregistrer a la fin laisse une
        // fenetre grande comme tout le traitement, dans laquelle une seconde livraison
        // du meme evenement passe le test.
        $eventId = isset($event['id']) ? (string) $event['id'] : '';
        if ($eventId !== '' && !$this->claimEvent($eventId, $orderId)) {
            $this->respond(200);
        }

        // Verrou par COMMANDE. Le test d'idempotence ci-dessus ne protege que d'un
        // evenement rejoue : il ne protege pas de DEUX evenements DIFFERENTS qui
        // veulent tous deux marquer la commande payee. En capture automatique,
        // `payment.authorized` et `payment.captured` sont emis dans le meme souffle et
        // arrivent dans la meme seconde (mesure en recette le 2026-08-27 : deux POST
        // horodates 01:33:27). Les deux voyaient alors la commande « non payee », les
        // deux enregistraient un paiement, PrestaShop creait DEUX factures et
        // rattachait les lignes aux deux : six lignes de paiement pour une commande, et
        // un `total_paid_real` de 197,43 EUR sur une commande de 65,81 EUR.
        $lock = 'mobupay_order_' . (int) $order->id;
        Db::getInstance()->getValue('SELECT GET_LOCK("' . pSQL($lock) . '", 10)');

        // RELECTURE DE LA COMMANDE UNE FOIS LE VERROU OBTENU. L'objet charge plus haut
        // est une PHOTO prise avant l'attente : la livraison qui attendait le verrou
        // reprend avec des valeurs perimees, et `Order::setCurrentState()` reecrit
        // l'objet entier. C'est ainsi qu'un `total_paid_real` de 65,81 EUR, correctement
        // ecrit par la premiere livraison, retombait a 0,00 EUR quelques millisecondes
        // plus tard (mesure en recette le 2026-08-27) : la commande s'affichait « payee »
        // et « rien recu » a la fois. La relecture rend aussi `getCurrentState()` juste,
        // donc la garde d'etat cesse de laisser passer un second changement identique.
        $order = new Order((int) $order->id);

        $paymentId = isset($data['paymentId']) ? (string) $data['paymentId'] : '';
        if ($paymentId === '' && isset($data['id'])) {
            $paymentId = (string) $data['id'];
        }
        $type = isset($event['type']) ? (string) $event['type'] : '';

        try {
            $this->applyEvent($order, $type, $paymentId, $data);
        } catch (Exception $e) {
            // La reservation est rendue : sans cela, un echec transitoire condamnerait
            // l'evenement, que Mobupay ne pourrait plus rejouer.
            if ($eventId !== '') {
                $this->releaseEvent($eventId);
            }
            Db::getInstance()->getValue('SELECT RELEASE_LOCK("' . pSQL($lock) . '")');
            PrestaShopLogger::addLog('Mobupay webhook: traitement en echec: ' . $e->getMessage(), 3, null, 'Order', (int) $order->id);
            $this->respond(500);
        }

        Db::getInstance()->getValue('SELECT RELEASE_LOCK("' . pSQL($lock) . '")');

        $this->respond(200);
    }

    /**
     * Aiguille un evenement deja verifie, reserve et verrouille vers son effet sur la
     * commande. Appelee uniquement par postProcess(), apres claimEvent() et GET_LOCK.
     */
    private function applyEvent(Order $order, $type, $paymentId, array $data)
    {
        switch ($type) {
            case 'payment.captured':
            case 'payment.authorized':
                $this->markPaid($order, $paymentId, $data);
                break;
            case 'payment.failed':
                if (!$this->isPaid($order)) {
                    $this->setState($order, (int) Configuration::get('PS_OS_ERROR'));
                } else {
                    // Echec tardif ou rejoue (premiere tentative refusee, seconde
                    // aboutie) : une commande payee ne repasse jamais en erreur.
                    PrestaShopLogger::addLog('Mobupay webhook: payment.failed ignore, commande deja payee ' . (int) $order->id, 1, null, 'Order', (int) $order->id);
                }
                break;
            case 'payment.expired':
            case 'payment.cancelled':
                if (!$this->isPaid($order)) {
                    $this->setState($order, (int) Configuration::get('PS_OS_CANCELED'));
                }
                break;
            case 'payment.refunded':
                $this->setState($order, (int) Configuration::get('PS_OS_REFUND'));
                break;
            case 'payment.partially_refunded':
                // Remboursement partiel : l'etat de la commande ne change pas, mais il
                // en reste une TRACE, visible du marchand sur la commande (message
                // prive). PLAN-960 : plusieurs partiels sont possibles jusqu'au total ;
                // le message dit ce remboursement, le cumul et ce qui reste.
                $this->noteRemboursement($order, $data);
                break;
            default:
                break;
        }
    }

    /** Passe la commande en « paiement accepte » (idempotent) + enregistre le paiement. */
    private function markPaid(Order $order, $paymentId, $data = [])
    {
        if ($this->isPaid($order)) {
            return;
        }

        // Regle Addons modules de paiement : le montant qui declenche « paye »
        // vient du SYSTEME DE PAIEMENT (webhook signe), jamais du panier. Si le
        // montant confirme par Mobupay ne correspond pas au total de la commande,
        // on passe en erreur de paiement au lieu de valider.
        //
        // Le montant confirme est celui de la devise de la COMMANDE : `grossAmount`
        // et `originalCurrency` (francs XPF, centimes EUR). `amount` et `currency`
        // sont en centimes d'euro, quelle que soit la devise de la commande : on ne
        // s'y replie que si l'un des deux champs d'origine manque.
        $currency = new Currency((int) $order->id_currency);
        $expected = Mobupay::toMinorUnits((float) $order->total_paid, $currency->iso_code);
        $orderIso = self::isoCode($currency->iso_code);
        $confirmation = self::confirmedAmount($data, $currency->iso_code);
        if ($confirmation !== null) {
            list($confirmed, $confirmedCurrency) = $confirmation;
            if ($confirmed === null || $confirmedCurrency === null || $orderIso === null
                || $confirmed !== $expected || $confirmedCurrency !== $orderIso) {
                // Le journal ne recoit que des valeurs normalisees (entiers, code ISO),
                // jamais la valeur brute de l'evenement.
                PrestaShopLogger::addLog(
                    'Mobupay webhook: montant confirme (' . ($confirmed === null ? '?' : $confirmed) . ' ' . ($confirmedCurrency === null ? '?' : $confirmedCurrency) . ')'
                    . ' != total commande (' . $expected . ' ' . ($orderIso === null ? '?' : $orderIso) . ') pour la commande ' . (int) $order->id,
                    3,
                    null,
                    'Order',
                    (int) $order->id
                );
                $this->setState($order, (int) Configuration::get('PS_OS_ERROR'));

                return;
            }
        }

        // Deuxieme filet, independant de l'etat : une transaction deja enregistree ne
        // l'est pas une seconde fois. `isPaid()` seul ne suffit pas, l'etat pouvant
        // n'etre pas encore ecrit quand deux livraisons se croisent.
        if ($paymentId !== '' && $this->paymentAlreadyRecorded($order, $paymentId)) {
            $this->setState($order, (int) Configuration::get('PS_OS_PAYMENT'));

            return;
        }

        // Enregistre la transaction (id de paiement Mobupay) AVANT le changement
        // d'etat (ordre du coeur PrestaShop), avec la devise explicite : sans elle,
        // addOrderPayment echoue silencieusement (pas de ligne order_payment).
        $order->addOrderPayment(
            (float) $order->total_paid,
            $this->module->displayName,
            $paymentId !== '' ? $paymentId : null,
            new Currency((int) $order->id_currency)
        );

        $this->setState($order, (int) Configuration::get('PS_OS_PAYMENT'));
    }

    /**
     * Montant confirme par l'evenement, en unite mineure, et sa devise.
     *
     * Rend `null` si l'evenement ne porte aucun montant (aucun controle, comme en
     * 1.3.0). Sinon `[montant, devise]`, ou chaque element vaut `null` quand la
     * valeur recue est mal formee : c'est alors un ecart, jamais une absence.
     * `grossAmount` / `originalCurrency` d'abord ; `amount` / `currency` seulement si
     * l'un des deux est ABSENT (une devise absente vaut celle de la commande).
     */
    private static function confirmedAmount(array $data, $orderIso)
    {
        if (self::isPresent($data, 'grossAmount') && self::isPresent($data, 'originalCurrency')) {
            return [self::minorUnits($data['grossAmount']), self::isoCode($data['originalCurrency'])];
        }
        if (self::isPresent($data, 'amount')) {
            $devise = self::isPresent($data, 'currency') ? $data['currency'] : $orderIso;

            return [self::minorUnits($data['amount']), self::isoCode($devise)];
        }

        return null;
    }

    /** Champ present : cle presente, ni null ni chaine vide. Zero est PRESENT. */
    private static function isPresent(array $data, $key)
    {
        return array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '';
    }

    /** Entier >= 0, recu en entier ou en chaine de chiffres ; null sinon. */
    private static function minorUnits($value)
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    /** Code ISO 4217 normalise (trois lettres majuscules) ; null sinon. */
    private static function isoCode($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $iso = strtoupper(trim($value));

        return preg_match('/^[A-Z]{3}$/', $iso) ? $iso : null;
    }

    /**
     * Applique un changement d'etat de commande.
     *
     * On utilise la methode canonique `Order::setCurrentState()` : elle cree
     * l'historique ET synchronise `orders.current_state` (et envoie l'email).
     * Un `OrderHistory->changeIdOrderState((int) id, ...)` direct ajoute bien la
     * ligne d'historique mais ne met PAS a jour `orders.current_state` -> la
     * commande paraissait rester « en attente » (bug constate en test PLAN-177).
     */
    private function setState(Order $order, $newStateId)
    {
        if (!$newStateId || (int) $order->getCurrentState() === (int) $newStateId) {
            return;
        }

        $order->setCurrentState((int) $newStateId);
    }

    /**
     * Message PRIVE sur la commande pour un remboursement partiel Mobupay.
     *
     * Montants dans la devise d'ORIGINE (`refundOriginalAmount`, ...), jamais `amount`,
     * qui est en centimes d'euro internes. Aucun avoir n'est cree : un remboursement
     * lance depuis le back-office a deja le sien, et en creer un ici le compterait deux
     * fois.
     */
    private function noteRemboursement(Order $order, array $data)
    {
        $iso = Currency::getIsoCodeById((int) $order->id_currency);
        $fmt = function ($minor) use ($iso) {
            if ($minor === null || $minor === '') {
                return '?';
            }
            $valeur = strtoupper((string) $iso) === 'XPF' ? (float) $minor : ((float) $minor) / 100;
            return number_format($valeur, strtoupper((string) $iso) === 'XPF' ? 0 : 2, ',', ' ') . ' ' . $iso;
        };
        $message = new Message();
        $message->id_order = (int) $order->id;
        $message->private = 1;
        $message->message = sprintf(
            'Remboursement partiel Mobupay de %s. Total remboursé : %s, reste remboursable : %s.',
            $fmt($data['refundOriginalAmount'] ?? null),
            $fmt($data['totalRefundedOriginalAmount'] ?? null),
            $fmt($data['remainingOriginalAmount'] ?? null)
        );
        $message->add();
    }

    /** True si la commande est dans un etat « paye ». */
    private function isPaid(Order $order)
    {
        $state = $order->getCurrentOrderState();

        return $state && (bool) $state->paid;
    }

    /**
     * Reserve l'evenement. L'insertion EST le test : elle est atomique, la cle primaire
     * `event_id` tranchant entre deux livraisons simultanees. Rend `false` si un autre
     * appel l'a deja reserve.
     */
    private function claimEvent($eventId, $orderId)
    {
        Db::getInstance()->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'mobupay_webhook_event` (`event_id`, `id_order`, `received_at`)
             VALUES ("' . pSQL($eventId) . '", ' . (int) $orderId . ', NOW())'
        );

        return (int) Db::getInstance()->Affected_Rows() > 0;
    }

    private function releaseEvent($eventId)
    {
        Db::getInstance()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . 'mobupay_webhook_event` WHERE `event_id` = "' . pSQL($eventId) . '"'
        );
    }

    /** True si cette transaction Mobupay est deja enregistree sur la commande. */
    private function paymentAlreadyRecorded(Order $order, $paymentId)
    {
        return (bool) Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'order_payment`'
            . ' WHERE `order_reference` = "' . pSQL($order->reference) . '"'
            . ' AND `transaction_id` = "' . pSQL($paymentId) . '"'
        );
    }

    /** Recupere les headers de la requete entrante (compatibilite hors getallheaders). */
    private function requestHeaders()
    {
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                return $headers;
            }
        }
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (strpos($key, 'HTTP_') === 0) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /** Repond avec un code HTTP et coupe l'execution (pas de rendu de page). */
    private function respond($code)
    {
        http_response_code((int) $code);
        exit;
    }
}
