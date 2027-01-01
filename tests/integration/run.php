<?php
/**
 * Tests d'intégration, à lancer dans une boutique de TEST où le module est installé :
 *   php tests/integration/run.php /var/www/html
 * Le script crée des produits et une commande, et vide les archives du module.
 */
$root = rtrim($argv[1] ?? '/var/www/html', '/');
define('_PS_ADMIN_DIR_', $root . '/admin-tests');
require $root . '/config/config.inc.php';
Context::getContext()->employee = new Employee(1);
// L'installation d'un module a besoin du noyau Symfony du back-office.
require_once $root . '/app/AppKernel.php';
if (is_file($root . '/app/AdminKernel.php')) {
    require_once $root . '/app/AdminKernel.php';
}
$kernelClass = class_exists('AdminKernel') ? 'AdminKernel' : 'AppKernel';
$kernel = new $kernelClass('prod', false);
$kernel->boot();

$failures = 0;
function check($label, $expected, $actual)
{
    global $failures;
    $ok = $expected === $actual;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok ? '' : ' : attendu ' . var_export($expected, true) . ', obtenu ' . var_export($actual, true)) . "\n";
}

function parseCsv($csv)
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, substr($csv, 3));
    rewind($stream);
    $header = fgetcsv($stream, 0, ';', '"', '');
    $rows = [];
    while (($line = fgetcsv($stream, 0, ';', '"', '')) !== false) {
        $rows[] = array_combine($header, $line);
    }

    return $rows;
}

function makeProduct($name, array $fields)
{
    $product = new Product();
    foreach (Language::getIDs(false) as $idLang) {
        $product->name[$idLang] = 'Produit de test';
        $product->link_rewrite[$idLang] = 'eoy-test';
    }
    $product->id_category_default = 2;
    $product->id_tax_rules_group = 0;
    foreach ($fields as $key => $value) {
        $product->$key = $value;
    }
    if (!$product->add()) {
        throw new RuntimeException('Création du produit impossible');
    }
    // Le nom exact est écrit en base : le formulaire refuse certains caractères, pas un import SQL.
    Db::getInstance()->execute('UPDATE ' . _DB_PREFIX_ . 'product_lang SET name = "' . pSQL($name) . '" WHERE id_product = ' . (int) $product->id);

    return $product;
}

$module = Module::getInstanceByName('eoystockexport');
check('module installé', true, $module && Module::isInstalled('eoystockexport'));
check('hook enregistré', true, (bool) $module->isRegisteredInHook('actionDispatcherBefore'));
check('onglet créé', true, Tab::getIdFromClassName('AdminEoyStockExport') > 0);

$db = Db::getInstance();
$db->execute('DELETE FROM `' . EoyStockArchive::table() . '`');
Configuration::updateGlobalValue(Eoystockexport::CONF_NOTIFY, '0');
Configuration::updateGlobalValue(Eoystockexport::CONF_BASIS, 'physical');
$run = uniqid();

// --- Jeu de données
$tax = new Tax();
$tax->rate = 20;
$tax->active = 1;
$taxRules = new TaxRulesGroup();
$taxRules->name = 'EOY ' . $run;
$taxRules->active = 1;
foreach (Language::getIDs(false) as $idLang) {
    $tax->name[$idLang] = 'EOY 20';
}
$tax->add();
$taxRules->add();
$taxRule = new TaxRule();
$taxRule->id_tax_rules_group = $taxRules->id;
$taxRule->id_country = (int) Configuration::get('PS_COUNTRY_DEFAULT');
$taxRule->id_tax = $tax->id;
$taxRule->zipcode_from = $taxRule->zipcode_to = 0;
$taxRule->behavior = 0;
$taxRule->add();
$taxGroup = (int) $taxRules->id;

$simple = makeProduct('Thé; "vert" ' . $run, [
    'reference' => 'S-' . $run, 'ean13' => '0123456789012', 'price' => 10, 'wholesale_price' => 4.125, 'id_tax_rules_group' => $taxGroup,
]);
StockAvailable::setQuantity($simple->id, 0, 7);

$combined = makeProduct('Pull ' . $run, ['reference' => 'P-' . $run, 'price' => 30, 'wholesale_price' => 12]);
$attributes = array_column($db->executeS('SELECT id_attribute FROM ' . _DB_PREFIX_ . 'attribute WHERE id_attribute_group = 1 ORDER BY id_attribute LIMIT 2'), 'id_attribute');
$combinationIds = [];
foreach ([[0, 0, 3], [15, 5, 2]] as $i => [$cost, $impact, $quantity]) {
    $combination = new Combination();
    $combination->id_product = $combined->id;
    $combination->reference = 'P-' . $run . '-' . $i;
    $combination->wholesale_price = $cost;
    $combination->price = $impact;
    $combination->minimal_quantity = 1;
    $combination->default_on = $i === 0 ? 1 : null;
    $combination->add();
    $combination->setAttributes([$attributes[$i]]);
    StockAvailable::setQuantity($combined->id, $combination->id, $quantity);
    $combinationIds[] = (int) $combination->id;
}

$negative = makeProduct('=1+1 ' . $run, ['reference' => 'N-' . $run, 'price' => 1, 'wholesale_price' => 5, 'active' => 0]);
StockAvailable::setQuantity($negative->id, 0, -4);
$noCost = makeProduct('Sans coût ' . $run, ['reference' => 'Z-' . $run, 'price' => 1]);
StockAvailable::setQuantity($noCost->id, 0, 1);
$virtual = makeProduct('Virtuel ' . $run, ['reference' => 'V-' . $run, 'price' => 1, 'is_virtual' => 1, 'product_type' => 'virtual']);
$packs = [];
foreach (['components' => Pack::STOCK_TYPE_PRODUCTS_ONLY, 'own' => Pack::STOCK_TYPE_PACK_ONLY] as $key => $type) {
    $pack = makeProduct('Pack ' . $key . $run, ['reference' => 'K-' . $key . $run, 'price' => 1, 'pack_stock_type' => $type, 'product_type' => 'pack']);
    Pack::addItem($pack->id, $simple->id, 2);
    $db->execute('UPDATE ' . _DB_PREFIX_ . 'product SET cache_is_pack = 1 WHERE id_product = ' . (int) $pack->id);
    $packs[$key] = $pack->id;
}

// Deux exemplaires vendus, non expédiés ; une commande annulée est ignorée.
foreach ([(int) Configuration::get('PS_OS_PAYMENT') => 2, (int) Configuration::get('PS_OS_CANCELED') => 5] as $state => $quantity) {
    $order = $db->getRow('SELECT * FROM ' . _DB_PREFIX_ . 'orders ORDER BY id_order');
    unset($order['id_order']);
    $order['reference'] = 'EOYTEST';
    $order['current_state'] = $state;
    $order['valid'] = $state === (int) Configuration::get('PS_OS_PAYMENT') ? 1 : 0;
    $db->insert('orders', array_map(static function ($v) { return pSQL((string) $v); }, $order));
    $idOrder = (int) $db->Insert_ID();
    $detail = $db->getRow('SELECT * FROM ' . _DB_PREFIX_ . 'order_detail ORDER BY id_order_detail');
    unset($detail['id_order_detail']);
    $detail = array_merge($detail, [
        'id_order' => $idOrder, 'product_id' => $simple->id, 'product_attribute_id' => 0,
        'product_quantity' => $quantity, 'product_quantity_refunded' => 0,
    ]);
    $db->insert('order_detail', array_map(static function ($v) { return pSQL((string) $v); }, $detail));
}

// --- Export manuel
$exporter = new EoyStockExporter($module);
$id = $exporter->runManual('Test');
$file = EoyStockArchive::getFile($id, $exporter->getShopId());
check('BOM UTF-8', "\xEF\xBB\xBF", substr($file['csv'], 0, 3));
$rows = parseCsv($file['csv']);
$byProduct = [];
foreach ($rows as $row) {
    $byProduct[$row['ID produit']][$row['ID déclinaison']] = $row;
}

$row = $byProduct[$simple->id][0];
check('nom avec séparateur et guillemets', 'Thé; "vert" ' . $run, $row['Nom']);
check('EAN avec zéro initial', '0123456789012', $row['EAN13']);
check('disponible / réservé / physique', ['7', '2', '9'], [$row['Quantité disponible'], $row['Quantité réservée'], $row['Quantité physique']]);
check('prix d\'achat', '4,125', $row['Prix d\'achat HT']);
check('valeur sur stock physique', '37,13', $row['Valeur du stock HT']);
check('prix de vente HT', '10,00', $row['Prix de vente HT']);
check('prix de vente TTC', '12,00', $row['Prix de vente TTC']);
check('valeur de vente HT et TTC', ['90,00', '108,00'], [$row['Valeur de vente HT'], $row['Valeur de vente TTC']]);

check('deux lignes, sans la ligne de total du produit', $combinationIds, array_keys($byProduct[$combined->id]));
[$first, $second] = array_values($byProduct[$combined->id]);
check('prix d\'achat hérité du produit', ['12,00', '36,00'], [$first['Prix d\'achat HT'], $first['Valeur du stock HT']]);
check('prix d\'achat propre à la déclinaison', ['15,00', '30,00', '35,00'], [$second['Prix d\'achat HT'], $second['Valeur du stock HT'], $second['Prix de vente HT']]);
check('libellé de déclinaison', true, strpos($first['Déclinaison'], ' : ') !== false);

$row = $byProduct[$negative->id][0];
check('stock négatif valorisé à zéro', ['-4', '0,00', '0,00'], [$row['Quantité disponible'], $row['Valeur du stock HT'], $row['Valeur de vente TTC']]);
check('formule neutralisée', "'=1+1 " . $run, $row['Nom']);
check('produit inactif inclus', 'Non', $row['Actif']);
check('produit virtuel exclu', false, isset($byProduct[$virtual->id]));
check('pack compté par ses composants exclu', false, isset($byProduct[$packs['components']]));
check('pack avec son propre stock inclus', true, isset($byProduct[$packs['own']]));

$summary = EoyStockArchive::getList($exporter->getShopId())[0];
$sum = 0;
foreach ($rows as $row) {
    $sum += (int) round(100 * (float) str_replace(',', '.', $row['Valeur du stock HT']));
}
check('total égal à la somme des lignes', $sum, (int) round(100 * $summary['total_value']));
check('nombre de lignes', count($rows), (int) $summary['line_count']);
check('anomalies signalées', [true, true], [$summary['missing_cost'] >= 1, $summary['negative_stock'] >= 1]);

Configuration::updateGlobalValue(Eoystockexport::CONF_BASIS, 'available');
$id2 = $exporter->runManual('Test');
$available = parseCsv(EoyStockArchive::getFile($id2, $exporter->getShopId())['csv']);
foreach ($available as $row) {
    if ($row['ID produit'] == $simple->id) {
        check('valeurs sur stock disponible', ['28,88', '70,00', '84,00'], [$row['Valeur du stock HT'], $row['Valeur de vente HT'], $row['Valeur de vente TTC']]);
    }
}
Configuration::updateGlobalValue(Eoystockexport::CONF_BASIS, 'physical');

// --- L'archive ne change pas quand le stock change
StockAvailable::setQuantity($simple->id, 0, 999);
check('archive inchangée', $file['csv'], EoyStockArchive::getFile($id, $exporter->getShopId())['csv']);

// --- Export automatique
check('31 décembre 23:59:59 : rien', 'not_due', $exporter->runAutomatic(new DateTimeImmutable('2026-12-31 23:59:59'))['status']);
$auto = $exporter->runAutomatic(new DateTimeImmutable('2027-01-01 00:00:00'));
check('1er janvier 00:00:00 : export de 2026', ['created', 2026], [$auto['status'], $auto['year']]);
$again = $exporter->runAutomatic(new DateTimeImmutable('2027-01-01 00:05:00'));
check('second appel : pas de doublon', ['exists', $auto['id_export']], [$again['status'], $again['id_export']]);
check('2 janvier : rien', 'not_due', $exporter->runAutomatic(new DateTimeImmutable('2027-01-02 00:00:00'))['status']);
check('année suivante : nouvel export', 'created', $exporter->runAutomatic(new DateTimeImmutable('2028-01-01 00:00:00'))['status']);
$name = EoyStockArchive::getFile($auto['id_export'], $exporter->getShopId())['filename'];
check('nom du fichier', 'stock-fin-annee-2026.csv', $name);

$other = new PDO('mysql:host=' . strtok(_DB_SERVER_, ':') . ';dbname=' . _DB_NAME_, _DB_USER_, _DB_PASSWD_);
$lock = 'eoystock_' . md5(_DB_NAME_ . _DB_PREFIX_ . $exporter->getShopId());
$other->query("SELECT GET_LOCK('$lock', 0)")->fetchAll();
check('exécution simultanée bloquée', 'running', $exporter->runAutomatic(new DateTimeImmutable('2029-01-01 00:00:00'))['status']);
$other = null;

// --- Échec puis reprise
$table = EoyStockArchive::table();
$db->execute("ALTER TABLE `$table` CHANGE sha256 sha256_x CHAR(64) NOT NULL");
$failed = false;
try {
    $exporter->runAutomatic(new DateTimeImmutable('2030-01-01 00:00:00'));
} catch (Throwable $e) {
    $failed = true;
}
$db->execute("ALTER TABLE `$table` CHANGE sha256_x sha256 CHAR(64) NOT NULL");
check('échec remonté et mémorisé', [true, true], [$failed, $exporter->failedRecently()]);
check('reprise après échec', 'created', $exporter->runAutomatic(new DateTimeImmutable('2030-01-01 00:05:00'))['status']);
Configuration::updateGlobalValue(Eoystockexport::CONF_LAST_FAILURE, 0);

// --- Mise à jour depuis la 1.1 : totaux recalculés, fichiers inchangés
$table = EoyStockArchive::table();
$totals = static function () use ($db, $table) {
    return $db->executeS("SELECT id_export, sale_value_excl, sale_value_incl, sha256 FROM `$table` ORDER BY id_export", true, false);
};
$before = $totals();
$cents = 0;
foreach ($rows as $row) {
    $cents += (int) round(100 * (float) str_replace(',', '.', $row['Valeur de vente TTC']));
}
$stored = array_column($before, 'sale_value_incl', 'id_export')[$id];
check('total de vente égal à la somme des lignes', $cents, (int) round(100 * $stored));
require_once _PS_MODULE_DIR_ . 'eoystockexport/upgrade/upgrade-1.2.0.php';
$db->execute("ALTER TABLE `$table` DROP sale_value_excl, DROP sale_value_incl");
check('mise à jour 1.2.0', true, upgrade_module_1_2_0($module));
check('totaux de vente recalculés à l\'identique', $before, $totals());
check('mise à jour rejouable', true, upgrade_module_1_2_0($module));

// --- Adresses et liens de téléchargement
check('adresses multiples', ['a@x.fr', 'b@x.fr', 'c@x.fr'], EoyStockExporter::splitEmails(" a@x.fr, b@x.fr;c@x.fr\na@x.fr "));
$summary = EoyStockArchive::getSummary($id, $exporter->getShopId());
$link = EoyStockLink::create($id, $summary['sha256'], $exporter->getShopId());
parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);
check('lien valide 30 jours', true, abs($link['expires'] - time() - 30 * 86400) < 5);
check('signature acceptée', true, EoyStockLink::isValid($id, $summary['sha256'], $query['expires'], $query['signature']));
check('autre fichier refusé', false, EoyStockLink::isValid($id2, $summary['sha256'], $query['expires'], $query['signature']));
check('date prolongée refusée', false, EoyStockLink::isValid($id, $summary['sha256'], $query['expires'] + 1, $query['signature']));
if ($base = getenv('EOY_HTTP_BASE')) {
    // Appels HTTP réels, depuis le conteneur de la boutique.
    $fetch = static function ($url) use ($base) {
        $curl = curl_init($base . parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY));
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: ' . parse_url($url, PHP_URL_HOST) . ':' . parse_url($url, PHP_URL_PORT)]]);
        $body = curl_exec($curl);

        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
    };
    check('téléchargement par le lien', [200, $file['csv']], $fetch($link['url']));
    check('lien falsifié', 403, $fetch(str_replace('export=' . $id, 'export=' . $id2, $link['url']))[0]);
    $old = EoyStockLink::create($id, $summary['sha256'], $exporter->getShopId(), time() - 10);
    check('lien expiré', 410, $fetch($old['url'])[0]);
}

// --- Archive altérée
$db->execute("UPDATE `$table` SET sha256 = REPEAT('0', 64) WHERE id_export = " . (int) $id2);
$detected = false;
try {
    EoyStockArchive::getFile($id2, $exporter->getShopId());
} catch (RuntimeException $e) {
    $detected = true;
}
check('altération détectée', true, $detected);
$db->execute("DELETE FROM `$table` WHERE id_export = " . (int) $id2);

// --- La désinstallation conserve les archives et le jeton
$token = Configuration::getGlobalValue(Eoystockexport::CONF_TOKEN);
$count = count(EoyStockArchive::getList($exporter->getShopId()));
$db->execute("ALTER TABLE `$table` DROP sale_value_excl, DROP sale_value_incl");
check('réinstallation sur une table 1.1', [true, true], [$module->uninstall(), $module->install()]);
check('export possible après réinstallation', true, $exporter->runManual('Test') > 0);
$db->execute("DELETE FROM `$table` ORDER BY id_export DESC LIMIT 1");
check('archives conservées', $count, count(EoyStockArchive::getList($exporter->getShopId())));
check('jeton conservé', $token, Configuration::getGlobalValue(Eoystockexport::CONF_TOKEN));

// --- Nettoyage
$taxRule->delete();
$taxRules->delete();
$tax->delete();
foreach ([$simple->id, $combined->id, $negative->id, $noCost->id, $virtual->id, $packs['components'], $packs['own']] as $idProduct) {
    (new Product($idProduct))->delete();
}
$db->execute('DELETE od, o FROM ' . _DB_PREFIX_ . 'orders o INNER JOIN ' . _DB_PREFIX_ . 'order_detail od ON od.id_order = o.id_order WHERE o.reference = "EOYTEST"');

echo $failures ? "\n$failures échec(s)\n" : "\nTous les tests passent.\n";
exit($failures ? 1 : 0);
