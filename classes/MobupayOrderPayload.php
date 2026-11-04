<?php
/**
 * Construit l'objet `order` envoye a l'API Mobupay depuis une commande PrestaShop.
 *
 * PLAN-598 lot C1. Le connecteur n'envoyait que `reference`, `amount` et `currency` :
 * le module Facturation ne pouvait donc produire qu'une facture a une seule ligne,
 * sans nom ni adresse de client, donc non conforme.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * CE FICHIER NE FAIT QUE LIRE UNE COMMANDE PRESTASHOP
 * ─────────────────────────────────────────────────────────────────────────────
 * Toute l'arithmetique vit dans `\Mobupay\OrderPayload` (SDK PHP, PLAN-598 lot C3) :
 * composer une ligne, faire tomber la somme sur le montant, poser un champ non vide,
 * convertir en unite mineure. Elle est partagee avec WooCommerce et Magento, parce
 * qu'une divergence sur ce calcul ne se voit pas en revue : elle se voit en
 * production, sous la forme d'un paiement refuse.
 *
 * Deux regles restent PROPRES a ce fichier, parce qu'elles portent sur la lecture
 * d'une commande PrestaShop et non sur le calcul :
 *
 * A. LES MONTANTS SE LISENT TAXE COMPRISE. PrestaShop expose les deux, on prend
 *    systematiquement les champs `_tax_incl` : l'API comprend les `unitPrice` comme
 *    des montants TTC et c'est le serveur qui en extrait le HT pour la facture.
 *
 * B. LES FRAIS DE PORT SONT UNE LIGNE D'ARTICLE. Le champ `delivery.fee` est purement
 *    descriptif : aucun calcul serveur ne le lit. Des frais qui n'apparaitraient que
 *    la produiraient une somme inferieure au montant, donc un refus
 *    `ORDER_AMOUNT_MISMATCH`. C'est aussi ce qui les fait figurer sur la facture, ce
 *    que le client attend.
 */
class MobupayOrderPayload
{
    /**
     * @param Order    $order
     * @param Currency $currency
     * @param bool     $withItems
     * @param bool     $withCustomer
     * @param string   $invoicing     'no' | 'yes' | 'yes_send'
     * @param string   $operationType 'GOODS' | 'SERVICES' | 'MIXED'
     *
     * @return array{order: array, degraded: bool, notes: array}
     */
    public static function build($order, $currency, $withItems, $withCustomer, $invoicing = 'no', $operationType = 'GOODS')
    {
        $iso = (string) $currency->iso_code;
        $amount = \Mobupay\OrderPayload::toMinorUnits($order->total_paid, $iso);
        $notes = array();
        $degraded = false;

        // Socle : ce que le connecteur envoyait deja, et qui ne doit jamais regresser
        // quoi qu'il arrive plus bas.
        $payload = array(
            'reference' => (string) $order->reference,
            'amount' => $amount,
            'currency' => $iso,
        );

        if ($withItems) {
            $built = self::buildItems($order, $iso);
            if ($built === null) {
                $degraded = true;
                $notes[] = 'items: aucune ligne exploitable, detail abandonne';
            } else {
                $reconciled = \Mobupay\OrderPayload::reconcile($built['items'], $built['discount'], $amount);
                if ($reconciled === null) {
                    $degraded = true;
                    $notes[] = 'items: reconciliation impossible, detail abandonne';
                } else {
                    $payload['items'] = $reconciled['items'];
                    if ($reconciled['discount'] > 0) {
                        $payload['discount'] = $reconciled['discount'];
                    }
                    if ($reconciled['adjusted']) {
                        $notes[] = 'items: ecart d\'arrondi resorbe';
                    }
                }
            }
        }

        if ($withCustomer) {
            $buyer = self::buildBuyer($order);
            if (!empty($buyer)) {
                $payload['buyer'] = $buyer;
            }
            $delivery = self::buildDelivery($order);
            if (!empty($delivery)) {
                $payload['delivery'] = $delivery;
            }
        }

        if ($invoicing === 'yes' || $invoicing === 'yes_send') {
            $payload['invoicing'] = array('enabled' => true);
            if ($invoicing === 'yes_send') {
                $payload['invoicing']['send'] = true;
            }
            // Mention obligatoire (decret 2022-1299) : sans elle, la facture est
            // creee en brouillon et n'est JAMAIS emise. On ne la devine pas, le
            // marchand la declare une fois dans les reglages.
            $payload['invoicing']['operationType'] = self::normalizeOperationType($operationType);
        }

        return array('order' => $payload, 'degraded' => $degraded, 'notes' => $notes);
    }

    /**
     * Nature de l'operation, bornee aux trois valeurs que l'API accepte.
     *
     * Une valeur inconnue -- reglage jamais enregistre depuis la mise a jour --
     * retombe sur la livraison de biens, qui est le cas d'une boutique en ligne.
     * Envoyer une valeur hors domaine ferait refuser la charge utile, donc perdre
     * la vente.
     *
     * @param string $value
     *
     * @return string
     */
    private static function normalizeOperationType($value)
    {
        $value = Tools::strtoupper(trim((string) $value));

        return in_array($value, array('GOODS', 'SERVICES', 'MIXED'), true) ? $value : 'GOODS';
    }

    /**
     * Articles, frais de port, emballage cadeau.
     *
     * Les remises de commande (bons de reduction) ne peuvent pas devenir une ligne,
     * `unitPrice` n'acceptant pas de negatif : elles sont cumulees dans la remise de
     * niveau commande.
     *
     * @return array{items: array, discount: int}|null
     */
    private static function buildItems($order, $iso)
    {
        $items = array();
        $labels = self::taxLabels($order);

        foreach ($order->getProducts() as $row) {
            $qty = isset($row['product_quantity']) ? (float) $row['product_quantity'] : 1.0;
            // Le total de ligne PrestaShop est DEJA net de la remise de ligne. Le brut
            // se reconstitue en y rajoutant `reduction_amount_tax_incl`, sans quoi la
            // remise n'apparaitrait nulle part sur la facture.
            $netTtc = \Mobupay\OrderPayload::toMinorUnits(
                isset($row['total_price_tax_incl']) ? $row['total_price_tax_incl'] : 0,
                $iso
            );
            $reduction = \Mobupay\OrderPayload::toMinorUnits(
                isset($row['reduction_amount_tax_incl']) ? $row['reduction_amount_tax_incl'] : 0,
                $iso
            );
            $grossTtc = $netTtc + max(0, $reduction) * (int) max(1, round($qty));

            $line = \Mobupay\OrderPayload::composeLine(
                isset($row['product_name']) ? (string) $row['product_name'] : 'Article',
                $qty,
                $grossTtc,
                $netTtc,
                self::rowTax($row, $labels)
            );
            if ($line !== null) {
                $items[] = $line;
            }
        }

        // Frais de port : une ligne comme une autre, avec son propre taux (regle 2).
        $shipping = \Mobupay\OrderPayload::toMinorUnits($order->total_shipping_tax_incl, $iso);
        if ($shipping > 0) {
            $rate = isset($order->carrier_tax_rate) ? (float) $order->carrier_tax_rate : 0.0;
            $line = \Mobupay\OrderPayload::composeLine(
                'Frais de livraison',
                1.0,
                $shipping,
                $shipping,
                \Mobupay\OrderPayload::percentTax($rate, self::rateLabel($labels, $rate))
            );
            if ($line !== null) {
                $items[] = $line;
            }
        }

        // Emballage cadeau : meme traitement, il figure sur la facture du client.
        $wrapping = \Mobupay\OrderPayload::toMinorUnits(
            isset($order->total_wrapping_tax_incl) ? $order->total_wrapping_tax_incl : 0,
            $iso
        );
        if ($wrapping > 0) {
            $line = \Mobupay\OrderPayload::composeLine('Emballage cadeau', 1.0, $wrapping, $wrapping, array());
            if ($line !== null) {
                $items[] = $line;
            }
        }

        if (empty($items)) {
            return null;
        }

        $discount = \Mobupay\OrderPayload::toMinorUnits(
            isset($order->total_discounts_tax_incl) ? $order->total_discounts_tax_incl : 0,
            $iso
        );

        return array('items' => $items, 'discount' => max(0, $discount));
    }

    /**
     * Taxe d'une ligne de produit, en CENTIEMES DE POURCENT (convention unique du
     * depot : 1 % = 100, donc une TGC a 11 % vaut 1100 et une TVA a 5,5 % vaut 550).
     */
    private static function rowTax($row, array $labels)
    {
        $rate = isset($row['tax_rate']) ? (float) $row['tax_rate'] : 0.0;

        $id = isset($row['id_order_detail']) ? (int) $row['id_order_detail'] : 0;
        if ($id > 0 && isset($labels['byDetail'][$id])) {
            return \Mobupay\OrderPayload::percentTax($rate, $labels['byDetail'][$id]);
        }

        // `tax_name` de `order_detail` vaut litteralement la chaine « deprecated »
        // depuis PrestaShop 1.7 : la colonne est conservee pour compatibilite et n'est
        // PLUS renseignee. La lire telle quelle envoyait « deprecated » comme libelle
        // de taxe jusque sur la facture du client (constate en recette le 2026-08-27,
        // PrestaShop 9.1.4). Elle n'est donc gardee que comme repli, et seulement si
        // elle porte autre chose que ce marqueur.
        $legacy = isset($row['tax_name']) ? trim((string) $row['tax_name']) : '';
        if ($legacy !== '' && strtolower($legacy) !== 'deprecated') {
            return \Mobupay\OrderPayload::percentTax($rate, $legacy);
        }

        return \Mobupay\OrderPayload::percentTax($rate, self::rateLabel($labels, $rate));
    }

    /**
     * Libelles de taxe reels de la commande.
     *
     * Deux index, du plus sur au moins sur :
     *   - `byDetail` : le libelle EXACT applique a une ligne, via `order_detail_tax`,
     *     seule source qui reste renseignee par PrestaShop ;
     *   - `byRate` : libelle par taux, pour ce qui n'a pas de ligne de detail (frais
     *     de port, emballage). Deux taxes de meme taux et de noms differents sont
     *     possibles ; c'est un repli, pas une verite.
     *
     * Toute erreur SQL rend des index vides : on retombe alors sur « Taxe », jamais
     * sur une exception. Le detail ne doit jamais faire echouer un paiement (regle 4).
     *
     * @return array{byDetail: array<int,string>, byRate: array<string,string>}
     */
    private static function taxLabels($order)
    {
        $out = array('byDetail' => array(), 'byRate' => array());
        $lang = (int) (isset($order->id_lang) ? $order->id_lang : 0);

        try {
            $rows = Db::getInstance()->executeS(
                'SELECT odt.id_order_detail, tl.name, t.rate'
                . ' FROM ' . _DB_PREFIX_ . 'order_detail_tax odt'
                . ' INNER JOIN ' . _DB_PREFIX_ . 'order_detail od ON od.id_order_detail = odt.id_order_detail'
                . ' INNER JOIN ' . _DB_PREFIX_ . 'tax t ON t.id_tax = odt.id_tax'
                . ' INNER JOIN ' . _DB_PREFIX_ . 'tax_lang tl ON tl.id_tax = t.id_tax AND tl.id_lang = ' . $lang
                . ' WHERE od.id_order = ' . (int) $order->id
            );
        } catch (Exception $e) {
            $rows = false;
        }

        if (is_array($rows)) {
            foreach ($rows as $r) {
                $name = trim((string) $r['name']);
                if ($name === '') {
                    continue;
                }
                $out['byDetail'][(int) $r['id_order_detail']] = $name;
                $out['byRate'][self::rateKey((float) $r['rate'])] = $name;
            }
        }

        try {
            $all = Db::getInstance()->executeS(
                'SELECT t.rate, tl.name FROM ' . _DB_PREFIX_ . 'tax t'
                . ' INNER JOIN ' . _DB_PREFIX_ . 'tax_lang tl ON tl.id_tax = t.id_tax AND tl.id_lang = ' . $lang
                . ' WHERE t.active = 1 AND t.deleted = 0'
            );
        } catch (Exception $e) {
            $all = false;
        }

        if (is_array($all)) {
            foreach ($all as $r) {
                $key = self::rateKey((float) $r['rate']);
                $name = trim((string) $r['name']);
                if ($name !== '' && !isset($out['byRate'][$key])) {
                    $out['byRate'][$key] = $name;
                }
            }
        }

        return $out;
    }

    private static function rateKey($rate)
    {
        return number_format((float) $rate, 3, '.', '');
    }

    private static function rateLabel(array $labels, $rate)
    {
        $key = self::rateKey($rate);

        return isset($labels['byRate'][$key]) ? $labels['byRate'][$key] : 'Taxe';
    }




    /**
     * Coordonnees de l'acheteur, depuis l'adresse de FACTURATION : c'est elle qui
     * porte les mentions obligatoires, pas l'adresse de livraison.
     *
     * Tous les champs sont facultatifs cote PrestaShop : on envoie ce qui existe et
     * on omet le reste, sans jamais envoyer de chaine vide (l'API distingue
     * « absent » de « vide »).
     *
     * Le telephone part tel que saisi : le serveur le normalise en E.164 (regle 19),
     * y compris les numeros caledoniens a six chiffres sans indicatif.
     *
     * @return array
     */
    private static function buildBuyer($order)
    {
        $buyer = array();

        if ((int) $order->id_customer > 0) {
            $buyer['id'] = (string) (int) $order->id_customer;
        }

        $customer = new Customer((int) $order->id_customer);
        if (Validate::isLoadedObject($customer)) {
            \Mobupay\OrderPayload::put($buyer, 'email', $customer->email);
            \Mobupay\OrderPayload::put($buyer, 'firstName', $customer->firstname);
            \Mobupay\OrderPayload::put($buyer, 'lastName', $customer->lastname);
        }

        $address = new Address((int) $order->id_address_invoice);
        if (Validate::isLoadedObject($address)) {
            // `phone_mobile` d'abord : c'est celui qu'on peut joindre.
            \Mobupay\OrderPayload::put($buyer, 'phone', $address->phone_mobile ? $address->phone_mobile : $address->phone);
            if (empty($buyer['firstName'])) {
                \Mobupay\OrderPayload::put($buyer, 'firstName', $address->firstname);
            }
            if (empty($buyer['lastName'])) {
                \Mobupay\OrderPayload::put($buyer, 'lastName', $address->lastname);
            }
            $composed = self::composeAddress($address);
            if (!empty($composed)) {
                $buyer['billingAddress'] = $composed;
            }
        }

        return $buyer;
    }

    /**
     * Livraison : le mode et l'adresse, JAMAIS le montant (regle 2, il est deja une
     * ligne d'article et le compter deux fois ferait echouer la coherence).
     *
     * @return array
     */
    private static function buildDelivery($order)
    {
        $delivery = array();

        $carrier = new Carrier((int) $order->id_carrier);
        if (Validate::isLoadedObject($carrier)) {
            // `mode`, PAS `method` : c'est la cle que `OrderDeliverySchema` definit.
            // Un `method` aurait ete supprime en silence par la validation, et le
            // transporteur n'aurait figure nulle part.
            \Mobupay\OrderPayload::put($delivery, 'mode', $carrier->name);
        }

        $address = new Address((int) $order->id_address_delivery);
        if (Validate::isLoadedObject($address)) {
            $composed = self::composeAddress($address);
            if (!empty($composed)) {
                $delivery['address'] = $composed;
            }
        }

        return $delivery;
    }

    /**
     * Adresse PrestaShop vers le format de l'API. La mise en forme est faite par le
     * SDK ; ce qui est propre a PrestaShop, c'est la resolution du CODE PAYS, qui
     * n'est pas porte par l'adresse mais par une table liee.
     */
    private static function composeAddress($address)
    {
        $iso = Country::getIsoById((int) $address->id_country);

        return \Mobupay\OrderPayload::composeAddress(array(
            'street' => (string) $address->address1,
            // `address2` est un COMPLEMENT d'adresse, pas une seconde voie : il part
            // donc en `complement`, seule cle que le schema definisse. Un `street2`
            // aurait ete supprime en silence par la validation.
            'complement' => (string) $address->address2,
            'city' => (string) $address->city,
            'postalCode' => (string) $address->postcode,
            'country' => $iso ? (string) $iso : '',
            'company' => (string) $address->company,
        ));
    }


}
