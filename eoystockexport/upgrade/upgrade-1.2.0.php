<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/** Valeur de vente : deux totaux, calculés pour les archives existantes d'après leur CSV (fichier inchangé). */
function upgrade_module_1_2_0($module)
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'eoystockexport';
    if (!EoyStockArchive::addSaleColumns()) {
        return false;
    }

    $rows = $db->executeS("SELECT id_export, id_shop, basis FROM `$table` WHERE sale_value_excl IS NULL", true, false);
    foreach ($rows ?: [] as $row) {
        try {
            $file = EoyStockArchive::getFile((int) $row['id_export'], (int) $row['id_shop']);
        } catch (RuntimeException $e) {
            // Une archive altérée ne doit pas bloquer la mise à jour : ses totaux restent vides.
            continue;
        }
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, substr($file['csv'], 3));
        rewind($stream);
        $columns = array_flip(fgetcsv($stream, 0, ';', '"', ''));
        $quantity = $columns[$row['basis'] === 'available' ? 'Quantité disponible' : 'Quantité physique'];
        $excl = $incl = 0.0;
        while ($line = fgetcsv($stream, 0, ';', '"', '')) {
            $counted = max(0, (int) $line[$quantity]);
            $excl += round($counted * (float) str_replace(',', '.', $line[$columns['Prix de vente HT']]), 2);
            $incl += round($counted * (float) str_replace(',', '.', $line[$columns['Prix de vente TTC']]), 2);
        }
        fclose($stream);
        if (!$db->execute("UPDATE `$table` SET sale_value_excl = " . number_format($excl, 2, '.', '')
            . ', sale_value_incl = ' . number_format($incl, 2, '.', '') . ' WHERE id_export = ' . (int) $row['id_export'])) {
            return false;
        }
    }

    return true;
}
