# Mobupay pour PrestaShop

Module de paiement Mobupay pour PrestaShop. Modèle **redirect / page hébergée** : le client paie sur une page sécurisée Mobupay (widget Monext), la carte ne touche jamais votre serveur, et la commande est mise à jour par **webhook signé**.

## Compatibilité

- PrestaShop **1.7.6+** et **8.x**, PHP >= 7.4.
- Devises supportées : EUR, XPF (montants convertis en unité mineure : centimes EUR, XPF sans décimale).

## Prérequis

- Une clé API Mobupay (`sk_test_*` pour tester, `sk_live_*` en production), depuis votre espace marchand > Développeurs > Clés API. **C'est le seul secret à saisir** : le secret de signature des webhooks est récupéré automatiquement à l'enregistrement.

## Construction du paquet (bundle du SDK)

Le module dépend du SDK PHP `mobupay/mobupay-php`. À la construction :

```bash
cd connectors/prestashop/mobupay
composer install --no-dev --optimize-autoloader
```

`vendor/` (incluant le SDK) doit être inclus dans le zip distribué. Sans composer, copiez `sdk/php/` du dépôt dans `lib/mobupay-php/` (le module charge ce fallback automatiquement).

## Installation

1. Zipper le dossier `mobupay/` (avec `vendor/`).
2. PrestaShop > Modules > Gestionnaire de modules > Téléverser un module, puis installer.
3. Configurer le module (bouton **Configurer**).

## Configuration

| Champ | Valeur |
|---|---|
| Titre affiché au client | `Carte bancaire (Mobupay)` |
| Mode test (sandbox) | Oui pour démarrer (clé `sk_test_*`) |
| Clé API de test / production | Vos clés `sk_test_*` / `sk_live_*`. **Seul secret à saisir.** L'enregistrement vérifie la clé, récupère le secret de signature et vous dit dans quel environnement vous êtes |
| Détail de la commande | Oui par défaut. Articles, taxes par ligne, frais de port, remises |
| Coordonnées du client | Oui par défaut. Nom, adresse de facturation, téléphone, adresse de livraison. Nécessaire aux mentions obligatoires d'une facture |
| Facture Mobupay | Non par défaut. Si des mentions manquent, le paiement aboutit quand même et la facture reste en brouillon à compléter |
| Base API | `https://api.mobupay.nc` (ne modifier que sur instruction du support Mobupay) |

**URL de webhook (`notificationUrl`)** affichée en haut de la page de configuration
(`…/index.php?fc=module&module=mobupay&controller=webhook`). Elle est transmise
automatiquement à chaque paiement ; aucun enregistrement manuel n'est nécessaire côté Mobupay.

## Fonctionnement

1. Le client choisit « Carte bancaire (Mobupay) » et valide.
2. Le contrôleur `validation` crée la commande dans l'état **En attente du paiement Mobupay**, puis crée une session Mobupay (`reference` = référence de commande, `externalId` = id de commande, `Idempotency-Key` anti double-paiement) et redirige vers la page hébergée.
3. Le client paie. Mobupay envoie un **webhook signé** à `notificationUrl`.
4. Le contrôleur `webhook` **vérifie la signature** (`Webhook::verify`, V2 anti-rejeu + repli V1), rapproche la commande via `externalId`, puis :
   - `payment.captured` / `payment.authorized` → **Paiement accepté** (+ enregistrement de la transaction) si le montant confirmé, lu dans la devise de la commande (`grossAmount`, `originalCurrency`), égale son total ; sinon **Erreur de paiement** ;
   - `payment.failed` → **Erreur de paiement**, sauf si la commande est déjà payée (depuis la 1.3.1) ;
   - `payment.expired` / `payment.cancelled` → **Annulée** (si non payée) ;
   - `payment.refunded` → **Remboursée** ;
   - `payment.partially_refunded` → trace en historique.
5. Le statut est piloté par le **webhook**, jamais par le retour navigateur (non fiable). Idempotent côté receiver (déduplication par `event.id`, table `mobupay_webhook_event`).

## Remboursement

Depuis PrestaShop > Commandes > (commande) > **Avoir partiel / remboursement** :
la création d'un avoir déclenche `hookActionOrderSlipAdd`, qui appelle l'API Mobupay
(`refund`) pour le montant de l'avoir (total ou partiel) et passe la commande en **Remboursée**.

## Matrice de test (sandbox)

À exécuter avec une clé `sk_test_*` et une carte de test sandbox :

| Scénario | Attendu |
|---|---|
| Paiement réussi | Commande « En attente Mobupay » → « Paiement accepté » après `payment.captured` |
| Refus carte | `payment.failed` → « Erreur de paiement », sauf si la commande est déjà payée (alors inchangée) |
| Abandon / fermeture onglet | Pas de webhook capture ; à l'expiration, `payment.expired` → « Annulée » |
| Double soumission (même panier) | Idempotency-Key → un seul paiement |
| Rejeu de webhook (même `event.id`) | Ignoré (idempotence receiver) |
| Avoir total puis partiel | API refund OK, commande « Remboursée » |
| Signature invalide | Webhook rejeté (403), commande inchangée |

Tester sur PrestaShop 1.7.6+ et 8.x.
