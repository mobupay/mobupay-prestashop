# Changelog

## 1.0.0 — 2026-07-22

Première version publique.

- Module de paiement pour PrestaShop 1.7.6+ et 8.x, PHP 7.4 ou plus récent.
- Modèle redirect avec page hébergée : l'acheteur paie sur une page sécurisée Mobupay, les données de carte ne transitent jamais par le serveur du marchand.
- Mise à jour de la commande par webhook signé.
- Devises EUR et XPF, montants convertis en unité mineure : centimes pour l'euro, pas de décimale pour le franc pacifique.
- Le SDK PHP `mobupay/mobupay-php` est embarqué dans l'archive distribuée, le marchand n'a donc pas besoin de Composer.
