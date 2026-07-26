# Mobupay pour PrestaShop : guide d'installation marchand

> Source du guide PDF exigé par PrestaShop Addons à la soumission (PLAN-291, lot 4.A).
> Générer le PDF avec : `docker run --rm -v "$PWD:/data" pandoc/latex GUIDE-MARCHAND.md -o GUIDE-MARCHAND.pdf`

## 1. Prérequis

- PrestaShop 1.7.6 ou supérieur (compatible 8.x et 9.x).
- PHP 7.4 ou supérieur.
- Un compte marchand Mobupay : inscription sur [mobupay.nc](https://mobupay.nc).
- Vos clés depuis l'espace marchand Mobupay (menu Développeurs) :
  - une clé API de test (`sk_test_...`) et, une fois votre dossier approuvé, une clé de production (`sk_live_...`) ;
  - votre secret de signature des webhooks (`whsec_...`).

## 2. Installation

1. Dans le back-office PrestaShop : Modules > Gestionnaire de modules > Installer un module.
2. Téléversez le fichier zip du module Mobupay, puis cliquez sur Installer.
3. Ouvrez la configuration du module (bouton Configurer).

## 3. Configuration

| Champ | Valeur |
|---|---|
| Mode test (sandbox) | Activé pour démarrer |
| Clé API de test | Votre clé `sk_test_...` |
| Clé API de production | Votre clé `sk_live_...` |
| Secret de signature des webhooks | Votre `whsec_...` |
| Titre affiché au client | « Carte bancaire (Mobupay) » (personnalisable) |

Aucune configuration d'URL de webhook n'est nécessaire côté Mobupay : le module transmet automatiquement son adresse de notification à chaque paiement.

## 4. Fonctionnement

1. Au moment de payer, votre client choisit « Carte bancaire (Mobupay) ».
2. Il est redirigé vers une page de paiement sécurisée hébergée par Mobupay. Les données de carte ne transitent jamais par votre boutique.
3. Une fois le paiement confirmé, Mobupay notifie votre boutique par un message signé : la commande passe automatiquement en « Paiement accepté ».
4. En cas de refus, d'abandon ou d'expiration, la commande passe dans l'état correspondant.

Le statut de la commande est toujours piloté par la notification signée, jamais par le retour navigateur du client.

## 5. Remboursements

Depuis la commande dans le back-office, créez un avoir (remboursement standard PrestaShop) : le module transmet automatiquement la demande de remboursement (total ou partiel) à Mobupay.

## 6. Passage en production

1. Décochez « Mode test ».
2. Vérifiez que votre clé `sk_live_...` est renseignée.
3. Effectuez une commande de faible montant pour valider le parcours complet.

## 7. Assistance

- Documentation : [mobupay.nc](https://mobupay.nc)
- Support : support@mobupay.nc
