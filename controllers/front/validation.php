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

        try {
            $session = $this->module->getClient()->createCheckoutSession(
                [
                    'reference' => $order->reference,
                    'amount' => $amount,
                    'currency' => $currency->iso_code,
                ],
                $redirectUrl,
                $notificationUrl,
                $opts,
                // Idempotency-Key stable : un rejeu reseau ne cree pas 2 paiements.
                'ps-' . $orderId . '-' . $cart->secure_key
            );
        } catch (\Mobupay\MobupayException $e) {
            PrestaShopLogger::addLog('Mobupay createCheckoutSession failed (order ' . $orderId . '): ' . $e->getMessage(), 3, null, 'Order', $orderId);
            $this->errors[] = $this->module->l('Le paiement n\'a pas pu être initialisé. Réessayez.', 'validation');
            $this->redirectWithErrors();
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

    private function redirectWithErrors()
    {
        $this->context->cookie->__set('mobupay_errors', implode(' ', $this->errors));
        Tools::redirect('index.php?controller=order&step=1');
    }
}
