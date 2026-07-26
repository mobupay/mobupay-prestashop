<?php
/**
 * Mobupay pour PrestaShop (PLAN-177 Phase 2).
 *
 * Modele redirect / page hebergee, identique au connecteur WooCommerce :
 *  - hookPaymentOptions ajoute l'option « Carte bancaire (Mobupay) » au tunnel ;
 *  - le controleur front `validation` cree la commande (etat « en attente Mobupay »),
 *    cree une session de paiement via le SDK PHP (mobupay/mobupay-php) puis redirige
 *    le client vers la page hebergee (widget Monext) ;
 *  - le controleur front `webhook` recoit les events signes payment.* et pilote
 *    l'etat de la commande (SOURCE DE VERITE, jamais le retour navigateur) ;
 *  - hookActionOrderSlipAdd mappe la creation d'un avoir (BO) sur l'API refund.
 *
 * La carte ne touche jamais le serveur du marchand.
 *
 * @author    Mobupay
 * @copyright 2026 Mobulia Payment Solutions
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

// Autoload du SDK PHP Mobupay (mobupay/mobupay-php), bundle dans vendor/ a la
// construction du module (composer install). Fallback : SDK copie dans lib/.
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} elseif (file_exists(__DIR__ . '/lib/mobupay-php/src/MobupayClient.php')) {
    require_once __DIR__ . '/lib/mobupay-php/src/MobupayException.php';
    require_once __DIR__ . '/lib/mobupay-php/src/HttpTransportInterface.php';
    require_once __DIR__ . '/lib/mobupay-php/src/CurlTransport.php';
    require_once __DIR__ . '/lib/mobupay-php/src/MobupayClient.php';
    require_once __DIR__ . '/lib/mobupay-php/src/Webhook.php';
}

class Mobupay extends PaymentModule
{
    /** Devises acceptees a l'affichage (montants toujours convertis en unite mineure). */
    const SUPPORTED_CURRENCIES = ['EUR', 'XPF'];

    public function __construct()
    {
        $this->name = 'mobupay';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.0';
        $this->author = 'Mobupay';
        $this->controllers = ['validation', 'webhook'];
        $this->is_eu_compatible = 1;
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->ps_versions_compliancy = ['min' => '1.7.6.0', 'max' => _PS_VERSION_];
        $this->bootstrap = true;
        // Cle Addons : generee depuis le compte vendeur PrestaShop Addons a la
        // soumission (PLAN-291, lot 4.A). Vide hors marketplace (sans effet).
        $this->module_key = '';

        parent::__construct();

        $this->displayName = $this->l('Mobupay');
        $this->description = $this->l('Acceptez les paiements par carte via Mobupay. Le client paie sur une page hébergée sécurisée (widget Monext), votre commande est mise à jour par webhook signé.');
        $this->confirmUninstall = $this->l('Désinstaller Mobupay ? La configuration (clés API, secret webhook) sera supprimée.');
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('paymentReturn')
            && $this->registerHook('actionOrderSlipAdd')
            && $this->installOrderState()
            && $this->installDb()
            && Configuration::updateValue('MOBUPAY_TITLE', 'Carte bancaire (Mobupay)')
            && Configuration::updateValue('MOBUPAY_TEST_MODE', '1')
            && Configuration::updateValue('MOBUPAY_API_BASE', 'https://api.mobupay.nc');
    }

    public function uninstall()
    {
        foreach ([
            'MOBUPAY_TITLE', 'MOBUPAY_TEST_MODE', 'MOBUPAY_TEST_API_KEY',
            'MOBUPAY_LIVE_API_KEY', 'MOBUPAY_WEBHOOK_SECRET', 'MOBUPAY_API_BASE',
            'MOBUPAY_OS_AWAITING',
        ] as $key) {
            Configuration::deleteByName($key);
        }
        $this->uninstallDb();

        return parent::uninstall();
    }

    /**
     * Cree l'etat de commande « En attente du paiement Mobupay » (idempotent).
     */
    private function installOrderState()
    {
        if (Configuration::get('MOBUPAY_OS_AWAITING')
            && Validate::isLoadedObject(new OrderState((int) Configuration::get('MOBUPAY_OS_AWAITING')))) {
            return true;
        }

        $state = new OrderState();
        $state->name = [];
        foreach (Language::getLanguages(false) as $lang) {
            $state->name[(int) $lang['id_lang']] = 'En attente du paiement Mobupay';
        }
        $state->send_email = false;
        $state->color = '#FF8C00';
        $state->hidden = false;
        $state->delivery = false;
        $state->logable = false;
        $state->invoice = false;
        $state->module_name = $this->name;
        $state->unremovable = false;

        if (!$state->add()) {
            return false;
        }

        return Configuration::updateValue('MOBUPAY_OS_AWAITING', (int) $state->id);
    }

    private function installDb()
    {
        $sql = [];
        // Rapprochement commande PrestaShop -> id de paiement Mobupay (pour le refund).
        $sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mobupay_order` (
            `id_order` INT UNSIGNED NOT NULL,
            `payment_id` VARCHAR(64) NOT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id_order`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';
        // Deduplication des webhooks (idempotence cote receiver) par event.id.
        $sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mobupay_webhook_event` (
            `event_id` VARCHAR(64) NOT NULL,
            `id_order` INT UNSIGNED NOT NULL,
            `received_at` DATETIME NOT NULL,
            PRIMARY KEY (`event_id`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

        foreach ($sql as $query) {
            if (!Db::getInstance()->execute($query)) {
                return false;
            }
        }

        return true;
    }

    private function uninstallDb()
    {
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mobupay_order`');
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mobupay_webhook_event`');

        return true;
    }

    // ── Configuration helpers ─────────────────────────────────────────────

    public function isTestMode()
    {
        return (bool) Configuration::get('MOBUPAY_TEST_MODE');
    }

    public function getApiKey()
    {
        return trim((string) Configuration::get($this->isTestMode() ? 'MOBUPAY_TEST_API_KEY' : 'MOBUPAY_LIVE_API_KEY'));
    }

    public function getApiBase()
    {
        return rtrim((string) Configuration::get('MOBUPAY_API_BASE') ?: 'https://api.mobupay.nc', '/');
    }

    /**
     * Instancie le client SDK Mobupay avec la cle active.
     *
     * @return \Mobupay\MobupayClient
     */
    public function getClient()
    {
        return new \Mobupay\MobupayClient($this->getApiKey(), $this->getApiBase());
    }

    /**
     * Convertit un montant decimal en unite mineure attendue par l'API
     * (centimes pour EUR ; XPF sans decimale).
     */
    public static function toMinorUnits($amount, $currencyIso)
    {
        $factor = strtoupper((string) $currencyIso) === 'XPF' ? 1 : 100;

        return (int) round((float) $amount * $factor);
    }

    /** Memorise l'id de paiement Mobupay pour une commande. */
    public function storePaymentId($idOrder, $paymentId)
    {
        return Db::getInstance()->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'mobupay_order` (`id_order`, `payment_id`, `created_at`)
             VALUES (' . (int) $idOrder . ', "' . pSQL($paymentId) . '", NOW())
             ON DUPLICATE KEY UPDATE `payment_id` = "' . pSQL($paymentId) . '"'
        );
    }

    /** Recupere l'id de paiement Mobupay d'une commande (ou '' si absent). */
    public function getPaymentId($idOrder)
    {
        $value = Db::getInstance()->getValue(
            'SELECT `payment_id` FROM `' . _DB_PREFIX_ . 'mobupay_order` WHERE `id_order` = ' . (int) $idOrder
        );

        return (string) ($value ?: '');
    }

    // ── Hooks ─────────────────────────────────────────────────────────────

    /**
     * Ajoute l'option de paiement Mobupay au tunnel de commande (PS 1.7+).
     *
     * @param array $params
     * @return array|void
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return;
        }
        if (!$this->checkCurrency($params['cart'])) {
            return;
        }
        if ($this->getApiKey() === '') {
            return; // pas de cle configuree : on n'affiche pas l'option
        }

        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText((string) (Configuration::get('MOBUPAY_TITLE') ?: $this->l('Carte bancaire (Mobupay)')))
            ->setAction($this->context->link->getModuleLink($this->name, 'validation', [], true))
            ->setAdditionalInformation($this->l('Vous serez redirigé vers une page sécurisée pour payer par carte.'));

        return [$option];
    }

    /**
     * Page de confirmation : le statut reel est pilote par le webhook, on n'affiche
     * qu'un message « paiement en cours de confirmation » tant qu'il n'est pas paye.
     *
     * @param array $params
     * @return string
     */
    public function hookPaymentReturn($params)
    {
        if (!$this->active) {
            return '';
        }

        return $this->display(__FILE__, 'views/templates/hook/payment_return.tpl');
    }

    /**
     * Remboursement depuis le back-office : a la creation d'un avoir, on repercute
     * le montant sur l'API Mobupay (total ou partiel).
     *
     * @param array $params
     */
    public function hookActionOrderSlipAdd($params)
    {
        if (empty($params['order']) || !Validate::isLoadedObject($params['order'])) {
            return;
        }
        /** @var Order $order */
        $order = $params['order'];
        if ($order->module !== $this->name) {
            return;
        }

        $paymentId = $this->getPaymentId((int) $order->id);
        if ($paymentId === '') {
            return;
        }

        // L'avoir vient d'etre cree : on lit le dernier OrderSlip de la commande.
        $slip = Db::getInstance()->getRow(
            'SELECT `total_products_tax_incl`, `total_shipping_tax_incl`
             FROM `' . _DB_PREFIX_ . 'order_slip`
             WHERE `id_order` = ' . (int) $order->id . '
             ORDER BY `id_order_slip` DESC'
        );
        if (!$slip) {
            return;
        }

        $amount = (float) $slip['total_products_tax_incl'] + (float) $slip['total_shipping_tax_incl'];
        if ($amount <= 0) {
            return;
        }

        $currency = new Currency((int) $order->id_currency);
        $minor = self::toMinorUnits($amount, $currency->iso_code);

        try {
            $this->getClient()->refund($paymentId, $minor);
            $order->setCurrentState((int) Configuration::get('PS_OS_REFUND'));
        } catch (\Mobupay\MobupayException $e) {
            PrestaShopLogger::addLog('Mobupay refund failed (order ' . (int) $order->id . '): ' . $e->getMessage(), 3, null, 'Order', (int) $order->id);
        }
    }

    /** Verifie que la devise du panier est supportee. */
    public function checkCurrency($cart)
    {
        $currency = new Currency((int) $cart->id_currency);

        return in_array(strtoupper($currency->iso_code), self::SUPPORTED_CURRENCIES, true);
    }

    // ── Page de configuration (BO) ────────────────────────────────────────

    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submitMobupay')) {
            Configuration::updateValue('MOBUPAY_TITLE', (string) Tools::getValue('MOBUPAY_TITLE'));
            Configuration::updateValue('MOBUPAY_TEST_MODE', (string) Tools::getValue('MOBUPAY_TEST_MODE'));
            Configuration::updateValue('MOBUPAY_TEST_API_KEY', trim((string) Tools::getValue('MOBUPAY_TEST_API_KEY')));
            Configuration::updateValue('MOBUPAY_LIVE_API_KEY', trim((string) Tools::getValue('MOBUPAY_LIVE_API_KEY')));
            Configuration::updateValue('MOBUPAY_WEBHOOK_SECRET', trim((string) Tools::getValue('MOBUPAY_WEBHOOK_SECRET')));
            Configuration::updateValue('MOBUPAY_API_BASE', rtrim(trim((string) Tools::getValue('MOBUPAY_API_BASE')), '/'));
            $output .= $this->displayConfirmation($this->l('Configuration enregistrée.'));
        }

        $webhookUrl = $this->context->link->getModuleLink($this->name, 'webhook', [], true);
        $output .= $this->displayInformation(sprintf(
            $this->l('URL de webhook à renseigner côté Mobupay (notificationUrl) : %s'),
            '<code>' . htmlspecialchars($webhookUrl) . '</code>'
        ));

        return $output . $this->renderForm();
    }

    private function renderForm()
    {
        $fields_form = [
            'form' => [
                'legend' => ['title' => $this->l('Paramètres Mobupay'), 'icon' => 'icon-cogs'],
                'input' => [
                    [
                        'type' => 'text',
                        'label' => $this->l('Titre affiché au client'),
                        'name' => 'MOBUPAY_TITLE',
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Mode test (sandbox)'),
                        'name' => 'MOBUPAY_TEST_MODE',
                        'desc' => $this->l('En mode test, aucun paiement réel n\'est encaissé (clé sk_test_*).'),
                        'values' => [
                            ['id' => 'test_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'test_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Clé API de test'),
                        'name' => 'MOBUPAY_TEST_API_KEY',
                        'desc' => $this->l('Clé sk_test_* (espace marchand > Développeurs > Clés API).'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Clé API de production'),
                        'name' => 'MOBUPAY_LIVE_API_KEY',
                        'desc' => $this->l('Clé sk_live_* (disponible une fois votre dossier approuvé).'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Secret de signature des webhooks'),
                        'name' => 'MOBUPAY_WEBHOOK_SECRET',
                        'desc' => $this->l('Secret whsec_* pour vérifier les webhooks (GET /api/v1/webhooks/signing-secret).'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Base API'),
                        'name' => 'MOBUPAY_API_BASE',
                        'desc' => $this->l('Avancé. Production : https://api.mobupay.nc'),
                    ],
                ],
                'submit' => ['title' => $this->l('Enregistrer')],
            ],
        ];

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->submit_action = 'submitMobupay';
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->fields_value = [
            'MOBUPAY_TITLE' => Configuration::get('MOBUPAY_TITLE'),
            'MOBUPAY_TEST_MODE' => Configuration::get('MOBUPAY_TEST_MODE'),
            'MOBUPAY_TEST_API_KEY' => Configuration::get('MOBUPAY_TEST_API_KEY'),
            'MOBUPAY_LIVE_API_KEY' => Configuration::get('MOBUPAY_LIVE_API_KEY'),
            'MOBUPAY_WEBHOOK_SECRET' => Configuration::get('MOBUPAY_WEBHOOK_SECRET'),
            'MOBUPAY_API_BASE' => Configuration::get('MOBUPAY_API_BASE'),
        ];

        return $helper->generateForm([$fields_form]);
    }
}
