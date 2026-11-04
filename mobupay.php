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
    // PLAN-598 lot C3 — noyau arithmetique de construction de l'objet `order`,
    // partage avec les autres connecteurs PHP.
    require_once __DIR__ . '/lib/mobupay-php/src/OrderPayload.php';
}

// PLAN-598 lot C1 — construction du detail de commande. PrestaShop n'autocharge pas
// les classes d'un module : on la requiert explicitement.
require_once __DIR__ . '/classes/MobupayOrderPayload.php';

class Mobupay extends PaymentModule
{
    /** Devises acceptees a l'affichage (montants toujours convertis en unite mineure). */
    const SUPPORTED_CURRENCIES = ['EUR', 'XPF'];

    public function __construct()
    {
        $this->name = 'mobupay';
        $this->tab = 'payments_gateways';
        $this->version = '1.3.0';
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
            && Configuration::updateValue('MOBUPAY_API_BASE', 'https://api.mobupay.nc')
            // PLAN-598 lot C1 — les deux transmissions sont ACTIVES par defaut. C'est
            // ce qui permet au module Facturation de fonctionner sans que le marchand
            // touche a quoi que ce soit : tout est deduit de la commande, il n'y a
            // aucun champ a remplir. Le marchand qui ne le souhaite pas peut couper.
            && Configuration::updateValue('MOBUPAY_SEND_ORDER_DETAILS', '1')
            && Configuration::updateValue('MOBUPAY_SEND_CUSTOMER_DETAILS', '1')
            && Configuration::updateValue('MOBUPAY_INVOICING', 'no')
            && Configuration::updateValue('MOBUPAY_OPERATION_TYPE', 'GOODS')
            && Configuration::updateValue('MOBUPAY_STORE_ID', '');
    }

    public function uninstall()
    {
        foreach ([
            'MOBUPAY_TITLE', 'MOBUPAY_TEST_MODE', 'MOBUPAY_TEST_API_KEY',
            'MOBUPAY_LIVE_API_KEY', 'MOBUPAY_WEBHOOK_SECRET', 'MOBUPAY_API_BASE',
            'MOBUPAY_OS_AWAITING',
            'MOBUPAY_SEND_ORDER_DETAILS', 'MOBUPAY_SEND_CUSTOMER_DETAILS', 'MOBUPAY_INVOICING',
            'MOBUPAY_OPERATION_TYPE', 'MOBUPAY_STORE_ID',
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

            // « Rembourse » est un etat TERMINAL : il annonce au marchand que la
            // commande entiere est revenue au client. Le poser sur un avoir PARTIEL
            // ment sur la somme restant acquise -- constate en recette le 2026-08-27,
            // un avoir de 10,00 EUR sur une commande de 65,81 EUR affichait la commande
            // « Remboursee ». C'est d'ailleurs la politique que le webhook du module
            // applique deja : `payment.partially_refunded` ne change pas l'etat, seul
            // `payment.refunded` le fait.
            //
            // On compare donc le CUMUL des avoirs au total de la commande, et non le
            // seul avoir courant : trois avoirs partiels qui soldent la commande
            // doivent bien la faire basculer.
            $refunded = (float) Db::getInstance()->getValue(
                'SELECT SUM(`total_products_tax_incl` + `total_shipping_tax_incl`)'
                . ' FROM `' . _DB_PREFIX_ . 'order_slip` WHERE `id_order` = ' . (int) $order->id
            );
            if ($refunded + 0.005 >= (float) $order->total_paid) {
                // PLAN-960 — Le webhook `payment.refunded` du MEME remboursement peut
                // arriver pendant l'appel ci-dessus et poser cet etat le premier : sans
                // relecture, la commande recevait deux lignes « Remboursee » et le client
                // deux courriels. Meme verrou que le webhook, et etat RELU apres lui.
                $lock = 'mobupay_order_' . (int) $order->id;
                Db::getInstance()->getValue('SELECT GET_LOCK("' . pSQL($lock) . '", 10)');
                try {
                    $relue = new Order((int) $order->id);
                    $rembourse = (int) Configuration::get('PS_OS_REFUND');
                    if ((int) $relue->getCurrentState() !== $rembourse) {
                        $relue->setCurrentState($rembourse);
                    }
                } finally {
                    Db::getInstance()->getValue('SELECT RELEASE_LOCK("' . pSQL($lock) . '")');
                }
            } else {
                PrestaShopLogger::addLog(
                    'Mobupay: remboursement partiel de ' . $amount . ' (cumul ' . $refunded
                    . ' sur ' . (float) $order->total_paid . ') pour la commande ' . (int) $order->id
                    . ' : etat de commande inchange.',
                    1,
                    null,
                    'Order',
                    (int) $order->id
                );
            }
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
            Configuration::updateValue('MOBUPAY_API_BASE', rtrim(trim((string) Tools::getValue('MOBUPAY_API_BASE')), '/'));
            Configuration::updateValue('MOBUPAY_SEND_ORDER_DETAILS', (string) Tools::getValue('MOBUPAY_SEND_ORDER_DETAILS'));
            Configuration::updateValue('MOBUPAY_SEND_CUSTOMER_DETAILS', (string) Tools::getValue('MOBUPAY_SEND_CUSTOMER_DETAILS'));
            Configuration::updateValue('MOBUPAY_INVOICING', (string) Tools::getValue('MOBUPAY_INVOICING'));
            Configuration::updateValue('MOBUPAY_OPERATION_TYPE', (string) Tools::getValue('MOBUPAY_OPERATION_TYPE'));
            Configuration::updateValue('MOBUPAY_STORE_ID', trim((string) Tools::getValue('MOBUPAY_STORE_ID')));
            $output .= $this->displayConfirmation($this->l('Configuration enregistrée.'));
            $output .= $this->verifyConnection();
        }

        return $output . $this->renderForm();
    }

    /**
     * PLAN-598 lot B — recupere le secret de signature TOUT SEUL, avec la cle qui
     * vient d'etre saisie, et annonce l'environnement.
     *
     * Le marchand devait auparavant aller chercher ce secret dans son espace et le
     * coller ici : deux secrets a saisir au lieu d'un, et une source d'erreur
     * silencieuse (un secret absent ou mal copie ne se voit qu'au premier paiement,
     * quand le webhook part en 403 et que la commande reste en attente).
     *
     * L'appel sert deux choses d'un coup : il pose le secret, et il PROUVE que la cle
     * est valide. Un marchand qui colle une cle de test en croyant etre en production
     * l'apprend maintenant plutot qu'a sa premiere vente.
     *
     * Un echec ne bloque JAMAIS l'enregistrement : les reglages sont deja ecrits.
     */
    private function verifyConnection()
    {
        if ($this->getApiKey() === '') {
            return $this->displayWarning($this->isTestMode()
                ? $this->l('Aucune clé API de test renseignée : la boutique ne pourra pas encaisser en mode test.')
                : $this->l('Aucune clé API de production renseignée : la boutique ne pourra pas encaisser.'));
        }

        try {
            $secret = $this->getClient()->getSigningSecret();
        } catch (\Mobupay\MobupayException $e) {
            PrestaShopLogger::addLog('Mobupay signing secret fetch failed: ' . $e->getMessage(), 2);

            return $this->displayWarning($this->l('Réglages enregistrés, mais Mobupay n\'a pas pu être contacté pour vérifier votre clé. Vérifiez la clé et réenregistrez.'));
        }

        if ($secret === '') {
            return $this->displayWarning($this->l('Réglages enregistrés, mais aucun secret de signature n\'a été renvoyé. Les paiements fonctionneront, mais les confirmations ne pourront pas être vérifiées.'));
        }

        Configuration::updateValue('MOBUPAY_WEBHOOK_SECRET', $secret);

        return $this->displayConfirmation($this->isTestMode()
            ? $this->l('Connexion à Mobupay vérifiée. Vous êtes en environnement de TEST : aucun paiement réel ne sera encaissé.')
            : $this->l('Connexion à Mobupay vérifiée. Vous êtes en environnement de PRODUCTION : les paiements seront réels.'));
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
                    // PLAN-598 lot B — le champ « Secret de signature des webhooks » a
                    // ETE RETIRE : il est recupere automatiquement a l'enregistrement.
                    // La cle API y donnait deja acces, aucun droit nouveau n'est
                    // accorde. Il reste stocke sous la meme cle de configuration, donc
                    // aucune migration : une boutique deja configuree continue de
                    // fonctionner et le prochain enregistrement le rafraichit.
                    [
                        'type' => 'text',
                        'label' => $this->l('Base API'),
                        'name' => 'MOBUPAY_API_BASE',
                        'desc' => $this->l('Avancé. Production : https://api.mobupay.nc'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Détail de la commande'),
                        'name' => 'MOBUPAY_SEND_ORDER_DETAILS',
                        'desc' => $this->l('Transmettre les articles, les taxes, les frais de port et les remises. Le client voit le récapitulatif de son panier sur la page de paiement, et vos factures Mobupay détaillent chaque ligne.'),
                        'values' => [
                            ['id' => 'items_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'items_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Coordonnées du client'),
                        'name' => 'MOBUPAY_SEND_CUSTOMER_DETAILS',
                        'desc' => $this->l('Transmettre nom, adresse de facturation, téléphone et adresse de livraison. Nécessaire pour qu\'une facture porte les mentions obligatoires.'),
                        'values' => [
                            ['id' => 'cust_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'cust_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Facture Mobupay'),
                        'name' => 'MOBUPAY_INVOICING',
                        'desc' => $this->l('Établir une facture Mobupay pour chaque encaissement. Si des mentions obligatoires manquent, le paiement aboutit quand même et la facture reste en brouillon, à compléter depuis votre espace marchand.'),
                        'options' => [
                            'query' => [
                                ['id' => 'no', 'name' => $this->l('Ne pas établir de facture')],
                                ['id' => 'yes', 'name' => $this->l('Établir une facture pour chaque paiement')],
                                ['id' => 'yes_send', 'name' => $this->l('Établir et envoyer la facture au client')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    // Mention obligatoire de la facture (decret 2022-1299). Mobupay
                    // ne la devine pas : biens et services ne portent pas les memes
                    // mentions, et une facture emise ne se corrige que par un avoir.
                    // Sans ce reglage, toute facture demandee restait un brouillon.
                    [
                        'type' => 'select',
                        'label' => $this->l('Nature de l\'opération'),
                        'name' => 'MOBUPAY_OPERATION_TYPE',
                        'desc' => $this->l('Mention obligatoire de la facture. Une boutique qui vend des produits laisse « Livraison de biens ». Choisissez « Les deux » si vos commandes mêlent produits et prestations.'),
                        'options' => [
                            'query' => [
                                ['id' => 'GOODS', 'name' => $this->l('Livraison de biens')],
                                ['id' => 'SERVICES', 'name' => $this->l('Prestation de services')],
                                ['id' => 'MIXED', 'name' => $this->l('Les deux')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    // PLAN-621 — multi-boutique. Facultatif, et il doit le rester :
                    // la voie RECOMMANDEE est de rattacher la cle API a sa boutique
                    // depuis l'espace marchand, auquel cas ce champ reste vide et le
                    // site est reconnu tout seul.
                    [
                        'type' => 'text',
                        'label' => $this->l('Boutique Mobupay'),
                        'name' => 'MOBUPAY_STORE_ID',
                        'desc' => $this->l('Code de la boutique Mobupay a laquelle rattacher les paiements de ce site (par exemple PAITA). A remplir uniquement si la meme cle API equipe plusieurs sites : sinon, rattachez la cle a sa boutique depuis votre espace marchand et laissez ce champ vide.'),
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
            'MOBUPAY_API_BASE' => Configuration::get('MOBUPAY_API_BASE'),
            'MOBUPAY_SEND_ORDER_DETAILS' => Configuration::get('MOBUPAY_SEND_ORDER_DETAILS'),
            'MOBUPAY_SEND_CUSTOMER_DETAILS' => Configuration::get('MOBUPAY_SEND_CUSTOMER_DETAILS'),
            'MOBUPAY_INVOICING' => Configuration::get('MOBUPAY_INVOICING'),
            'MOBUPAY_OPERATION_TYPE' => Configuration::get('MOBUPAY_OPERATION_TYPE'),
            'MOBUPAY_STORE_ID' => Configuration::get('MOBUPAY_STORE_ID'),
        ];

        return $helper->generateForm([$fields_form]);
    }
}
