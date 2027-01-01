#!/usr/bin/env bash
# Démarre une boutique PrestaShop jetable avec le module installé.
# Usage : tests/ci/setup-shop.sh 8.2|9.0   (nécessite Docker ; boutique sur http://localhost:8080)
set -euo pipefail
version="$1"
cd "$(dirname "$0")/../.."

docker network create eoy-net >/dev/null
docker run -d --name eoy-db --network eoy-net -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=prestashop mariadb:10.11 >/dev/null
docker run -d --name eoy-shop --network eoy-net -p 8080:80 \
  -e DB_SERVER=eoy-db -e DB_NAME=prestashop -e DB_PASSWD=root -e PS_DOMAIN=localhost:8080 \
  -e PS_INSTALL_AUTO=1 -e PS_LANGUAGE=fr -e PS_COUNTRY=FR \
  -e PS_FOLDER_ADMIN=admin-dev -e PS_FOLDER_INSTALL=install-dev \
  -e ADMIN_MAIL=demo@example.com -e ADMIN_PASSWD=Demo_pass_2026 \
  "prestashop/prestashop:${version}-apache" >/dev/null

for _ in $(seq 1 100); do
  if curl -fsS -o /dev/null http://localhost:8080/ 2>/dev/null; then ready=1; break; fi
  sleep 3
done
if [ -z "${ready:-}" ]; then
  docker logs eoy-shop
  echo "La boutique n'a pas démarré." >&2
  exit 1
fi

docker cp -q eoystockexport eoy-shop:/var/www/html/modules/
docker cp -q tests/integration eoy-shop:/tmp/integration
docker exec eoy-shop chown -R www-data:www-data /var/www/html/modules/eoystockexport
docker exec -u www-data eoy-shop php -d memory_limit=512M bin/console prestashop:module install eoystockexport
# Les tests supposent une boutique à l'heure de Paris.
docker exec eoy-db mariadb -uroot -proot prestashop -e "UPDATE ps_configuration SET value = 'Europe/Paris' WHERE name = 'PS_TIMEZONE'"
