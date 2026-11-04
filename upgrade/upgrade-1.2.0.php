<?php
/**
 * Mise a jour 1.1.0 -> 1.2.0.
 *
 * Meme raison que `upgrade-1.1.0.php`, et le meme piege : les valeurs par defaut
 * vivent dans `install()`, qui ne s'execute QUE sur une premiere installation. Une
 * boutique deja equipee en 1.1.0 n'aurait donc pas de valeur pour la nature de
 * l'operation, `Configuration::get()` rendrait la chaine vide, et le repli du
 * constructeur de charge utile la ramenerait certes a « Livraison de biens » --
 * mais le champ apparaitrait VIDE dans le formulaire, et le marchand ne saurait
 * pas ce qui est reellement transmis. Un reglage qui commande une mention
 * obligatoire de facture ne doit pas s'afficher vide.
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
function upgrade_module_1_2_0($module)
{
    // Livraison de biens : le cas d'une boutique en ligne. Un marchand qui vend des
    // prestations le corrige en un clic, et son choix ne sera plus jamais touche.
    if (!Configuration::hasKey('MOBUPAY_OPERATION_TYPE')) {
        Configuration::updateValue('MOBUPAY_OPERATION_TYPE', 'GOODS');
    }

    return true;
}
