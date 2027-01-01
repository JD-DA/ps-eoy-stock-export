# Export du stock de fin d'année pour PrestaShop

Module pour PrestaShop 8 et 9. Il archive le stock valorisé en CSV dans la nuit du 31 décembre au 1er janvier, ou à la demande, et garde tous les fichiers pour les télécharger à nouveau.

## Installation

1. Récupérez le ZIP du module dans l'onglet Releases du dépôt, ou créez-le avec `zip -r eoystockexport.zip eoystockexport`.
2. Dans le back-office : **Modules > Gestionnaire de modules > Installer un module**, puis déposez le ZIP.
3. Ouvrez **Catalogue > Export stock fin d'année** et cliquez sur **Exporter le stock maintenant** pour vérifier un premier fichier.
4. Vérifiez que l'**heure de la boutique** affichée est correcte. Sinon, corrigez-la dans International > Localisation.
5. Copiez la ligne de cron affichée sur cette page dans la crontab du serveur (`crontab -e`).
6. Pour tester, lancez sur le serveur la commande `curl` affichée, puis rechargez la page : **Dernier appel du cron** doit changer.

La ligne `*/5 0 1 1 *` appelle la boutique toutes les 5 minutes entre minuit et 1 h le 1er janvier, **à l'heure du serveur**. Vérifiez celle-ci avec la commande `date` : si le serveur est en UTC et la boutique à l'heure de Paris, utilisez `*/5 23 31 12 *`. Si PrestaShop tourne dans Docker, placez la ligne sur le serveur hôte.

## Fonctionnement de l'export automatique

- L'export est créé au premier appel reçu le 1er janvier, à l'heure de la boutique, et une seule fois par an.
- Si le cron ne passe pas, la première visite du site le 1er janvier déclenche l'export avant toute nouvelle commande.
- En cas d'échec, un e-mail d'alerte est envoyé et le cron réessaie toutes les 5 minutes pendant la première heure. Ensuite, les visites du site prennent le relais pendant la journée.

## Envoi par e-mail

Dans les réglages, indiquez une ou plusieurs adresses séparées par des virgules. Chaque destinataire reçoit son propre message, avec un lien vers le fichier :

- après l'export automatique, si la case correspondante est cochée ;
- à la demande, avec le bouton **Envoyer par e-mail** de l'historique.

Le lien fonctionne sans connexion pendant 30 jours. Il est signé et ne donne accès qu'à ce fichier, mais toute personne qui le reçoit peut l'ouvrir. Les mêmes adresses reçoivent les alertes en cas d'échec.

## Mise à jour

Déposez le nouveau ZIP dans **Modules > Gestionnaire de modules > Installer un module**, sans désinstaller l'ancienne version. Les archives, les réglages et l'adresse du cron sont conservés.

## Contenu du CSV

Une ligne par produit simple ou par déclinaison. Encodage UTF-8, séparateur « ; », virgule décimale : le fichier s'ouvre directement dans Excel en français.

| Colonne | Détail |
| --- | --- |
| Quantité disponible | Stock vendable affiché par PrestaShop |
| Quantité réservée | Articles commandés mais pas encore expédiés |
| Quantité physique | Disponible + réservée : ce qui est réellement en rayon |
| Prix d'achat HT | Prix de la déclinaison s'il est renseigné, sinon celui du produit |
| Valeur du stock HT | Quantité physique × prix d'achat (réglable sur la quantité disponible) |
| Prix de vente HT / TTC | Prix catalogue, sans les promotions ; TVA du pays par défaut |
| Valeur de vente HT / TTC | Même quantité que la valeur du stock × prix de vente |

- Les produits inactifs sont inclus.
- Les produits virtuels sont exclus, ainsi que les packs dont les composants sont déjà comptés.
- Un stock négatif est listé, mais compte pour zéro dans la valeur.
- Le back-office signale les lignes en stock sans prix d'achat et les stocks négatifs.

## Archives

Les fichiers sont conservés dans la base de données (table `ps_eoystockexport`), donc jamais accessibles par une URL publique et inclus dans les sauvegardes de la base. Une empreinte SHA-256 est vérifiée à chaque téléchargement. **Désinstaller le module ne supprime pas les archives.**

## Tests

GitHub Actions lance à chaque push les tests sur PrestaShop 8.2 et 9.0. En local, avec Docker et Node.js :

```bash
tests/ci/setup-shop.sh 8.2
docker exec -u www-data -e EOY_HTTP_BASE=http://127.0.0.1 eoy-shop php -d memory_limit=512M /tmp/integration/run.php /var/www/html
cd tests/e2e && npm ci && npx playwright install chromium && npm test
docker rm -f eoy-shop eoy-db && docker network rm eoy-net
```

Ne lancez jamais ces tests sur la boutique en production : ils créent des données et vident les archives.

## Publier une version

1. Augmentez `$this->version` dans `eoystockexport/eoystockexport.php` et poussez la modification.
2. Sur GitHub, publiez une release avec le tag correspondant, par exemple `v1.2.0` (ou poussez ce tag avec git).

Les tests sont relancés sur PrestaShop 8.2 et 9.0, puis `eoystockexport.zip` est joint à la release. Si les tests échouent ou si le tag ne correspond pas à la version du module, aucun ZIP n'est joint.
