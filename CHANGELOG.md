# Changelog

## 1.1.0 — 2026-08-27

- **Un seul secret à saisir.** Le champ « Secret de signature des webhooks » est retiré de la configuration : le module le récupère lui-même à partir de la clé API, qui y donnait déjà accès. L'enregistrement vérifie du même coup la validité de la clé et annonce l'environnement, test ou production, pour qu'une boutique ne parte pas en production avec une clé de test sans le savoir. Aucune migration : la clé de configuration ne change pas.
- **Détail complet de la commande transmis** : articles au prix taxe comprise, taxe par ligne avec son libellé réel tel que la boutique le déclare (« TGC » pour une boutique calédonienne, « TVA » pour une française), frais de port en ligne distincte, emballage cadeau, remises de ligne et de commande. Le client voit le récapitulatif de son panier sur la page de paiement, et les factures Mobupay détaillent chaque ligne au lieu d'afficher une ligne unique.
- **Coordonnées du client transmises** : acheteur, adresse de facturation, adresse de livraison, pays en code ISO. Nécessaire pour qu'une facture porte les mentions obligatoires. Tout est déduit de la commande, aucun champ à remplir.
- Nouveau réglage « Facture Mobupay » pour établir une facture à chaque encaissement, éventuellement envoyée au client. Inactif par défaut. Les deux autres réglages nouveaux, détail de commande et coordonnées, sont actifs par défaut.
- **Un paiement n'est jamais refusé pour un motif de facturation.** S'il manque des mentions obligatoires, le paiement aboutit, la facture est créée en brouillon avec tout le détail de la commande, et elle indique ce qu'il reste à compléter.
- Les montants sont réconciliés à l'unité avant envoi : les écarts d'arrondi entre les réglages de taxe de PrestaShop ne peuvent plus faire refuser un paiement.
- **Correction, un avoir partiel ne marque plus la commande « Remboursée ».** Depuis la 1.0.0, tout avoir, même de quelques euros, faisait passer la commande à l'état « Remboursée », qui annonce au marchand que la totalité est revenue au client. L'état ne change désormais que lorsque le cumul des avoirs solde la commande.
- **Correction, une commande payée ne comptait plus le paiement, ou le comptait plusieurs fois.** En capture automatique, Mobupay émet la confirmation d'autorisation et celle d'encaissement dans le même souffle : les deux arrivaient dans la même seconde, chacune enregistrait un paiement et créait sa facture. Une commande de 65,81 EUR portait six lignes de paiement et un total reçu de 197,43 EUR ; dans une autre séquence, la seconde confirmation réécrivait le total reçu à 0,00 EUR sur une commande affichée « Paiement accepté ». Le traitement est désormais sérialisé par commande, la transaction n'est enregistrée qu'une fois, et la commande est relue avant écriture.
- **Correction, le libellé de taxe envoyé était « deprecated ».** PrestaShop ne renseigne plus la colonne `tax_name` des lignes de commande depuis la 1.7 : elle contient littéralement ce mot, qui partait tel quel sur la page de paiement et sur la facture Mobupay. Le libellé réel est maintenant lu là où PrestaShop le tient à jour.
- Le SDK PHP embarqué passe en 1.1.0, ce qui corrige les **remboursements partiels** : le montant partait sous un nom de champ ignoré par l'API, et un remboursement partiel remboursait donc la totalité de la commande.

## 1.0.0 — 2026-07-22

Première version publique.

- Module de paiement pour PrestaShop 1.7.6+ et 8.x, PHP 7.4 ou plus récent.
- Modèle redirect avec page hébergée : l'acheteur paie sur une page sécurisée Mobupay, les données de carte ne transitent jamais par le serveur du marchand.
- Mise à jour de la commande par webhook signé.
- Devises EUR et XPF, montants convertis en unité mineure : centimes pour l'euro, pas de décimale pour le franc pacifique.
- Le SDK PHP `mobupay/mobupay-php` est embarqué dans l'archive distribuée, le marchand n'a donc pas besoin de Composer.
