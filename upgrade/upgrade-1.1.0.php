<?php
/**
 * Mise a jour 1.0.0 -> 1.1.0.
 *
 * POURQUOI CE FICHIER EXISTE. Les valeurs par defaut des reglages sont posees dans
 * `install()`, qui ne s'execute QUE sur une premiere installation. Une boutique deja
 * equipee en 1.0.0 passe donc a 1.1.0 sans ces cles, et
 * `(bool) Configuration::get('MOBUPAY_SEND_ORDER_DETAILS')` rend `false` : le detail de
 * commande et les coordonnees du client, actifs par defaut sur une installation neuve,
 * seraient INACTIFS chez tous les marchands existants. Autrement dit, l'apport meme de
 * la 1.1.0 aurait ete inerte la ou il est le plus attendu, et les factures Mobupay
 * seraient restees a une ligne unique.
 *
 * Le defaut ne se voit pas en recette : un harnais installe toujours a neuf, donc il
 * passe par `install()` et ne rencontre jamais ce chemin. Magento n'a pas le probleme,
 * ses valeurs par defaut vivant dans `etc/config.xml`, que la plateforme applique aussi
 * aux mises a jour ; WooCommerce non plus, ses lectures portant leur defaut
 * (`get_option('send_order_details', 'yes')`).
 *
 * `hasKey` plutot qu'une ecriture inconditionnelle : une valeur deja choisie par le
 * marchand ne doit jamais etre ecrasee par une mise a jour. La fonction est donc
 * idempotente, et rejouable sans effet de bord.
 *
 * @author    Mobupay
 * @copyright 2026 Mobulia Payment Solutions
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param Mobupay $module
 *
 * @return bool
 */
function upgrade_module_1_1_0($module)
{
    $defaults = [
        // Actifs par defaut : c'est ce qui alimente le detail des factures Mobupay.
        'MOBUPAY_SEND_ORDER_DETAILS' => '1',
        'MOBUPAY_SEND_CUSTOMER_DETAILS' => '1',
        // Inactive par defaut : etablir une facture est un acte, jamais un effet de bord
        // d'une mise a jour.
        'MOBUPAY_INVOICING' => 'no',
    ];

    foreach ($defaults as $key => $value) {
        if (!Configuration::hasKey($key)) {
            Configuration::updateValue($key, $value);
        }
    }

    // Le champ « Secret de signature des webhooks » a disparu de la configuration : le
    // secret est desormais recupere a partir de la cle API. La valeur deja stockee est
    // CONSERVEE, elle sert de repli tant que la premiere recuperation n'a pas eu lieu.

    return true;
}
