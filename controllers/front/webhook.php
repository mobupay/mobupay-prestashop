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

        // Idempotence cote receiver : ignore un event deja traite.
        $eventId = isset($event['id']) ? (string) $event['id'] : '';
        if ($eventId !== '' && $this->alreadyProcessed($eventId)) {
            $this->respond(200);
        }

        $paymentId = isset($data['paymentId']) ? (string) $data['paymentId'] : '';
        $type = isset($event['type']) ? (string) $event['type'] : '';

        switch ($type) {
            case 'payment.captured':
            case 'payment.authorized':
                $this->markPaid($order, $paymentId, $data);
                break;
            case 'payment.failed':
                $this->setState($order, (int) Configuration::get('PS_OS_ERROR'));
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
                // Remboursement partiel : trace en historique sans changer l'etat global.
                break;
            default:
                break;
        }

        if ($eventId !== '') {
            $this->recordProcessed($eventId, $orderId);
        }

        $this->respond(200);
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
        $currency = new Currency((int) $order->id_currency);
        $expected = Mobupay::toMinorUnits((float) $order->total_paid, $currency->iso_code);
        $confirmed = isset($data['amount']) ? (int) $data['amount'] : null;
        $confirmedCurrency = isset($data['currency']) ? strtoupper((string) $data['currency']) : $currency->iso_code;
        if ($confirmed !== null && ($confirmed !== $expected || $confirmedCurrency !== strtoupper($currency->iso_code))) {
            PrestaShopLogger::addLog(
                'Mobupay webhook: montant confirme (' . $confirmed . ') != total commande (' . $expected . ') pour la commande ' . (int) $order->id,
                3,
                null,
                'Order',
                (int) $order->id
            );
            $this->setState($order, (int) Configuration::get('PS_OS_ERROR'));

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

    /** True si la commande est dans un etat « paye ». */
    private function isPaid(Order $order)
    {
        $state = $order->getCurrentOrderState();

        return $state && (bool) $state->paid;
    }

    private function alreadyProcessed($eventId)
    {
        return (bool) Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'mobupay_webhook_event` WHERE `event_id` = "' . pSQL($eventId) . '"'
        );
    }

    private function recordProcessed($eventId, $orderId)
    {
        Db::getInstance()->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'mobupay_webhook_event` (`event_id`, `id_order`, `received_at`)
             VALUES ("' . pSQL($eventId) . '", ' . (int) $orderId . ', NOW())'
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
