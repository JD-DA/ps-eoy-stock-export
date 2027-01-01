<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Archives des exports. Le CSV est stocké compressé en base : il n'est jamais
 * accessible par une URL publique, et il suit les sauvegardes de la boutique.
 */
class EoyStockArchive
{
    public static function table()
    {
        return _DB_PREFIX_ . 'eoystockexport';
    }

    public static function createTable()
    {
        // La clé unique (id_shop, auto_year) garantit un seul export automatique par an ;
        // auto_year est NULL pour les exports manuels.
        $created = Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . self::table() . '` (
            `id_export` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_shop` INT UNSIGNED NOT NULL,
            `auto_year` SMALLINT UNSIGNED NULL,
            `employee` VARCHAR(255) NOT NULL DEFAULT "",
            `filename` VARCHAR(128) NOT NULL,
            `basis` VARCHAR(16) NOT NULL,
            `line_count` INT UNSIGNED NOT NULL,
            `total_quantity` BIGINT NOT NULL,
            `total_value` DECIMAL(20,2) NOT NULL,
            `sale_value_excl` DECIMAL(20,2) NULL,
            `sale_value_incl` DECIMAL(20,2) NULL,
            `missing_cost` INT UNSIGNED NOT NULL,
            `negative_stock` INT UNSIGNED NOT NULL,
            `sha256` CHAR(64) NOT NULL,
            `content` LONGBLOB NOT NULL,
            `date_add` DATETIME NOT NULL,
            PRIMARY KEY (`id_export`),
            UNIQUE KEY `auto_once` (`id_shop`, `auto_year`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        // La table survit à la désinstallation : elle peut dater d'une version antérieure à la 1.2.
        return $created && self::addSaleColumns();
    }

    /** Ajoute les totaux de vente à une table créée avant la version 1.2. */
    public static function addSaleColumns()
    {
        $db = Db::getInstance();
        foreach (['sale_value_excl' => 'total_value', 'sale_value_incl' => 'sale_value_excl'] as $column => $after) {
            if (!$db->executeS('SHOW COLUMNS FROM `' . self::table() . "` LIKE '$column'", true, false)
                && !$db->execute('ALTER TABLE `' . self::table() . "` ADD `$column` DECIMAL(20,2) NULL AFTER `$after`")) {
                return false;
            }
        }

        return true;
    }

    public static function add(array $build, $idShop, $autoYear, $employee, $filename, $basis, $date)
    {
        $ok = Db::getInstance()->execute('INSERT INTO `' . self::table() . '`
            (id_shop, auto_year, employee, filename, basis, line_count, total_quantity, total_value,
             sale_value_excl, sale_value_incl, missing_cost, negative_stock, sha256, content, date_add)
            VALUES (' . (int) $idShop . ', ' . ($autoYear === null ? 'NULL' : (int) $autoYear) . ',
            "' . pSQL($employee) . '", "' . pSQL($filename) . '", "' . pSQL($basis) . '",
            ' . (int) $build['lines'] . ', ' . (int) $build['quantity'] . ',
            ' . number_format($build['value'], 2, '.', '') . ',
            ' . number_format($build['sale_excl'], 2, '.', '') . ',
            ' . number_format($build['sale_incl'], 2, '.', '') . ',
            ' . (int) $build['missing_cost'] . ', ' . (int) $build['negative'] . ',
            "' . hash('sha256', $build['csv']) . '",
            UNHEX("' . bin2hex(gzencode($build['csv'], 9)) . '"), "' . pSQL($date) . '")');
        if (!$ok) {
            throw new RuntimeException('Enregistrement de l\'export impossible : ' . Db::getInstance()->getMsgError());
        }

        return (int) Db::getInstance()->Insert_ID();
    }

    /** Liste sans le contenu, la plus récente en premier. */
    public static function getList($idShop)
    {
        return Db::getInstance()->executeS('SELECT id_export, auto_year, employee, filename, basis, line_count,
            total_quantity, total_value, sale_value_excl, sale_value_incl, missing_cost, negative_stock, sha256, date_add
            FROM `' . self::table() . '` WHERE id_shop = ' . (int) $idShop . ' ORDER BY id_export DESC') ?: [];
    }

    public static function findAutomatic($idShop, $year)
    {
        // Sans cache SQL : la réponse doit refléter l'état réel.
        return (int) Db::getInstance()->getValue('SELECT id_export FROM `' . self::table() . '`
            WHERE id_shop = ' . (int) $idShop . ' AND auto_year = ' . (int) $year, false);
    }

    /** @return array|null l'export, sans son contenu */
    public static function getSummary($idExport, $idShop)
    {
        return Db::getInstance()->getRow('SELECT id_export, id_shop, auto_year, filename, line_count, total_quantity,
            total_value, sale_value_excl, sale_value_incl, sha256, date_add FROM `' . self::table() . '`
            WHERE id_export = ' . (int) $idExport . ' AND id_shop = ' . (int) $idShop, false) ?: null;
    }

    /** Envoie le fichier au navigateur et termine la requête. */
    public static function output(array $file)
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
        header('Content-Length: ' . strlen($file['csv']));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex');
        exit($file['csv']);
    }

    /** @return array{filename: string, csv: string}|null */
    public static function getFile($idExport, $idShop)
    {
        $row = Db::getInstance()->getRow('SELECT filename, sha256, HEX(content) AS content FROM `' . self::table() . '`
            WHERE id_export = ' . (int) $idExport . ' AND id_shop = ' . (int) $idShop, false);
        if (!$row) {
            return null;
        }
        $csv = gzdecode(hex2bin($row['content']));
        if ($csv === false || !hash_equals($row['sha256'], hash('sha256', $csv))) {
            throw new RuntimeException('L\'archive est altérée : son empreinte ne correspond plus.');
        }

        return ['filename' => $row['filename'], 'csv' => $csv];
    }
}
