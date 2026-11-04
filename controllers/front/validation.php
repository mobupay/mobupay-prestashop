<?php
/**
 * Controleur front « validation » (PLAN-177 Phase 2).
 *
 * Cree la commande PrestaShop dans l'etat « En attente du paiement Mobupay »,
 * cree une session de paiement via le SDK et redirige le client vers la page
 * hebergee Mobupay. Le statut final est pilote par le webhook (controleur webhook).
 *
 * @author    Mobupay
 * @copyright 2026 Mobulia Payment Solutions
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MobupayValidationModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        $cart = $this->context->cart;

        // Garde-fous standards du tunnel de commande.
        if ($cart->id_customer == 0 || $cart->id_address_delivery == 0 || $cart->id_address_invoice == 0 || !$this->module->active) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        // Verifie que Mobupay est bien un moyen de paiement autorise pour ce panier.
        $authorized = false;
        foreach (Module::getPaymentModules() as $paymentModule) {
            if ($paymentModule['name'] === $this->module->name) {
                $authorized = true;
                break;
            }
        }
        if (!$authorized) {
            $this->errors[] = $this->module->l('Mobupay n\'est pas disponible.', 'validation');
            $this->redirectWithErrors();
        }

        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        $currency = $this->context->currency;
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $awaitingState = (int) Configuration::get('MOBUPAY_OS_AWAITING');

        // Cree la commande en « attente paiement » : on dispose ainsi d'une reference
        // stable (= cle de rapprochement) AVANT de rediriger vers la page hebergee.
        $this->module->validateOrder(
            (int) $cart->id,
            $awaitingState,
            $total,
            $this->module->displayName,
            null,
            [],
            (int) $currency->id,
            false,
            $customer->secure_key
        );

        $orderId = (int) $this->module->currentOrder;
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            $this->errors[] = $this->module->l('La commande n\'a pas pu être créée.', 'validation');
            $this->redirectWithErrors();
        }

        $amount = Mobupay::toMinorUnits($total, $currency->iso_code);

        // Retour navigateur : page de confirmation de commande PrestaShop.
        $redirectUrl = $this->context->link->getPageLink('order-confirmation', true, (int) $this->context->language->id, [
            'id_cart' => (int) $cart->id,
            'id_module' => (int) $this->module->id,
            'id_order' => $orderId,
            'key' => $order->secure_key,
        ]);

        // notificationUrl : controleur webhook de ce module.
        $notificationUrl = $this->context->link->getModuleLink($this->module->name, 'webhook', [], true);

        $opts = ['externalId' => (string) $orderId]; // cle de rapprochement (= id commande)
        if ($customer->email) {
            $opts['email'] = $customer->email; // omis si absent (l'API n'accepte pas null)
        }

        // PLAN-621 — boutique emettrice. Champ de PREMIER NIVEAU : le SDK fusionne
        // `$opts` a la racine du corps. Dans `order`, une cle inconnue serait
        // supprimee en silence.
        $storeId = trim((string) Configuration::get('MOBUPAY_STORE_ID'));
        if ($storeId !== '') {
            $opts['storeId'] = $storeId;
        }

        // PLAN-598 lot C1 — detail complet de la commande : articles, taxes par ligne,
        // frais de port, remises, et coordonnees du client. Sans cela, le module
        // Facturation ne pouvait produire qu'une facture a une seule ligne, sans nom
        // ni adresse, donc non conforme.
        $built = MobupayOrderPayload::build(
            $order,
            $currency,
            (bool) Configuration::get('MOBUPAY_SEND_ORDER_DETAILS'),
            (bool) Configuration::get('MOBUPAY_SEND_CUSTOMER_DETAILS'),
            (string) Configuration::get('MOBUPAY_INVOICING'),
            (string) Configuration::get('MOBUPAY_OPERATION_TYPE')
        );
        foreach ($built['notes'] as $note) {
            PrestaShopLogger::addLog('Mobupay order payload (order ' . $orderId . '): ' . $note, 1, null, 'Order', $orderId);
        }

        $idempotencyKey = 'ps-' . $orderId . '-' . $cart->secure_key;

        try {
            $session = $this->module->getClient()->createCheckoutSession(
                $built['order'],
                $redirectUrl,
                $notificationUrl,
                $opts,
                // Idempotency-Key stable : un rejeu reseau ne cree pas 2 paiements.
                $idempotencyKey
            );
        } catch (\Mobupay\MobupayException $e) {
            // CEINTURE DE SECURITE. Depuis PLAN-598 lot A, le serveur n'oppose plus de
            // refus a un encaissement dont les mentions de facturation manquent : il
            // encaisse et laisse un brouillon a completer. Ce repli ne devrait donc
            // plus se declencher. On le garde pour les boutiques dont le serveur
            // Mobupay serait en retard d'une version, car un paiement ne doit JAMAIS
            // echouer pour un motif de facturation.
            $retried = null;
            if (self::isInvoicingError($e) && isset($built['order']['invoicing'])) {
                $fallback = $built['order'];
                unset($fallback['invoicing']);
                PrestaShopLogger::addLog('Mobupay: facturation refusee par l\'API, nouvelle tentative sans elle (order ' . $orderId . ')', 2, null, 'Order', $orderId);
                try {
                    $retried = $this->module->getClient()->createCheckoutSession(
                        $fallback,
                        $redirectUrl,
                        $notificationUrl,
                        $opts,
                        $idempotencyKey
                    );
                    PrestaShopLogger::addLog('Mobupay: paiement accepte, mais la facture n\'a pas pu etre demandee, coordonnees client incompletes (order ' . $orderId . ')', 2, null, 'Order', $orderId);
                } catch (\Mobupay\MobupayException $inner) {
                    PrestaShopLogger::addLog('Mobupay: nouvelle tentative sans facturation en echec (order ' . $orderId . '): ' . $inner->getMessage(), 3, null, 'Order', $orderId);
                }
            }

            if ($retried === null) {
                PrestaShopLogger::addLog('Mobupay createCheckoutSession failed (order ' . $orderId . '): ' . $e->getMessage(), 3, null, 'Order', $orderId);
                $this->errors[] = $this->module->l('Le paiement n\'a pas pu être initialisé. Réessayez.', 'validation');
                $this->redirectWithErrors();
            }
            $session = $retried;
        }

        // Memorise l'id de paiement Mobupay (pour le webhook et le refund).
        if (!empty($session['paymentId'])) {
            $this->module->storePaymentId($orderId, (string) $session['paymentId']);
        }

        if (!empty($session['checkoutUrl'])) {
            Tools::redirect($session['checkoutUrl']);
        }

        // Fallback : pas d'URL renvoyee, on renvoie vers la confirmation.
        Tools::redirect($redirectUrl);
    }

    /**
     * Vrai si le refus porte sur la FACTURATION et non sur le paiement. On teste le
     * CODE d'erreur, jamais le message : celui-ci est traduit et reformule, s'y fier
     * ferait rater le cas le jour ou il change d'un mot.
     */
    private static function isInvoicingError(\Mobupay\MobupayException $e)
    {
        $body = $e->getResponseBody();
        $code = is_array($body) && isset($body['code']) ? (string) $body['code'] : '';

        return $code !== '' && (strpos($code, 'INVOICING') !== false || strpos($code, 'BILLING') !== false);
    }

    private function redirectWithErrors()
    {
        $this->context->cookie->__set('mobupay_errors', implode(' ', $this->errors));
        Tools::redirect('index.php?controller=order&step=1');
    }
}
