<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Lit le stock et le met en forme en CSV (UTF-8 avec BOM, « ; », virgule décimale).
 */
class EoyStockCsvBuilder
{
    public const BASIS_PHYSICAL = 'physical';
    public const BASIS_AVAILABLE = 'available';

    public const HEADER = [
        'Référence',
        'EAN13',
        'Nom',
        'Déclinaison',
        'Quantité disponible',
        'Quantité réservée',
        'Quantité physique',
        'Prix d\'achat HT',
        'Valeur du stock HT',
        'Prix de vente HT',
        'Prix de vente TTC',
        'Valeur de vente HT',
        'Valeur de vente TTC',
        'Actif',
        'ID produit',
        'ID déclinaison',
    ];

    /** @var int */
    private $idShop;
    /** @var int */
    private $idLang;
    /** @var string */
    private $basis;
    /** @var array<int, float> */
    private $taxRates = [];

    public function __construct($idShop, $idLang, $basis)
    {
        $this->idShop = (int) $idShop;
        $this->idLang = (int) $idLang;
        $this->basis = $basis === self::BASIS_AVAILABLE ? self::BASIS_AVAILABLE : self::BASIS_PHYSICAL;
    }

    /**
     * @return array{csv: string, lines: int, quantity: int, value: float, sale_excl: float, sale_incl: float, missing_cost: int, negative: int}
     */
    public function build()
    {
        $rows = Db::getInstance()->executeS($this->getQuery());
        if (!is_array($rows)) {
            throw new RuntimeException('Lecture du stock impossible : ' . Db::getInstance()->getMsgError());
        }

        $useEcotax = (bool) Configuration::get('PS_USE_ECOTAX');
        $ecotaxRate = $useEcotax ? $this->getTaxRate((int) Configuration::get('PS_ECOTAX_TAX_RULES_GROUP_ID')) : 0.0;
        $result = ['lines' => 0, 'quantity' => 0, 'value' => 0.0, 'sale_excl' => 0.0, 'sale_incl' => 0.0, 'missing_cost' => 0, 'negative' => 0];

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "\xEF\xBB\xBF");
        $this->writeLine($stream, self::HEADER);

        foreach ($rows as $row) {
            $available = (int) $row['quantity'];
            $reserved = (int) $row['reserved'];
            $physical = $available + $reserved;
            $counted = $this->basis === self::BASIS_AVAILABLE ? $available : $physical;
            $cost = (float) $row['wholesale_price'];
            // Un stock négatif est une anomalie de saisie : il ne vient pas en déduction de l'inventaire.
            $value = round(max(0, $counted) * $cost, 2);
            $priceExcl = (float) $row['price'];
            $ecotax = $useEcotax ? (float) $row['ecotax'] : 0.0;
            $priceIncl = $priceExcl * (1 + $this->getTaxRate((int) $row['id_tax_rules_group']) / 100)
                + $ecotax * (1 + $ecotaxRate / 100);
            // Au prix catalogue, hors promotions ; le TTC part du prix unitaire arrondi, celui que paie le client.
            $saleExcl = round(max(0, $counted) * ($priceExcl + $ecotax), 2);
            $saleIncl = round(max(0, $counted) * round($priceIncl, 2), 2);

            $this->writeLine($stream, [
                self::text($row['reference']),
                self::text($row['ean13']),
                self::text($row['name']),
                self::text($row['combination']),
                $available,
                $reserved,
                $physical,
                self::decimal($cost, 6),
                self::decimal($value, 2),
                self::decimal($priceExcl + $ecotax, 6),
                self::decimal($priceIncl, 2),
                self::decimal($saleExcl, 2),
                self::decimal($saleIncl, 2),
                $row['active'] ? 'Oui' : 'Non',
                (int) $row['id_product'],
                (int) $row['id_product_attribute'],
            ]);

            ++$result['lines'];
            $result['quantity'] += max(0, $counted);
            $result['value'] += $value;
            $result['sale_excl'] += $saleExcl;
            $result['sale_incl'] += $saleIncl;
            $result['missing_cost'] += ($counted > 0 && $cost <= 0) ? 1 : 0;
            $result['negative'] += $counted < 0 ? 1 : 0;
        }

        rewind($stream);
        $result['csv'] = stream_get_contents($stream);
        foreach (['value', 'sale_excl', 'sale_incl'] as $key) {
            $result[$key] = round($result[$key], 2);
        }
        fclose($stream);

        return $result;
    }

    /**
     * Une ligne par produit simple ou par déclinaison. Sont exclus :
     * - les produits virtuels (pas de stock) ;
     * - les packs dont les composants sont déjà comptés (sinon double comptage).
     *
     * La quantité réservée suit le même calcul que le cœur de PrestaShop
     * (StockManager::updateReservedProductQuantity), refait ici pour ne pas
     * dépendre d'une valeur en cache.
     */
    private function getQuery()
    {
        $p = _DB_PREFIX_;
        $shop = $this->idShop;
        $lang = $this->idLang;
        $packOnly = (int) Pack::STOCK_TYPE_PACK_ONLY;
        $packDefault = (int) Pack::STOCK_TYPE_DEFAULT;
        $shopPackType = (int) Configuration::get('PS_PACK_STOCK_TYPE');
        $excludedStates = implode(',', [
            (int) Configuration::get('PS_OS_ERROR'),
            (int) Configuration::get('PS_OS_CANCELED'),
        ]);
        $stockShop = StockAvailable::addSqlShopRestriction(null, $shop, 'sa');

        return "SELECT p.id_product, IFNULL(pa.id_product_attribute, 0) AS id_product_attribute,
                IF(pa.reference IS NULL OR pa.reference = '', p.reference, pa.reference) AS reference,
                IF(pa.id_product_attribute IS NULL, p.ean13, pa.ean13) AS ean13,
                pl.name, ps.active, ps.id_tax_rules_group,
                ps.price + IFNULL(pas.price, 0) AS price,
                IF(IFNULL(pas.ecotax, 0) > 0, pas.ecotax, ps.ecotax) AS ecotax,
                IF(IFNULL(pas.wholesale_price, 0) > 0, pas.wholesale_price, ps.wholesale_price) AS wholesale_price,
                IFNULL(sa.quantity, 0) AS quantity,
                IFNULL(res.reserved, 0) AS reserved,
                (SELECT GROUP_CONCAT(CONCAT(agl.name, ' : ', al.name) ORDER BY ag.position, ag.id_attribute_group SEPARATOR ', ')
                    FROM {$p}product_attribute_combination pac
                    INNER JOIN {$p}attribute a ON a.id_attribute = pac.id_attribute
                    INNER JOIN {$p}attribute_group ag ON ag.id_attribute_group = a.id_attribute_group
                    INNER JOIN {$p}attribute_lang al ON al.id_attribute = a.id_attribute AND al.id_lang = $lang
                    INNER JOIN {$p}attribute_group_lang agl ON agl.id_attribute_group = ag.id_attribute_group AND agl.id_lang = $lang
                    WHERE pac.id_product_attribute = pa.id_product_attribute) AS combination
            FROM {$p}product p
            INNER JOIN {$p}product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = $shop
            LEFT JOIN {$p}product_lang pl ON pl.id_product = p.id_product AND pl.id_shop = $shop AND pl.id_lang = $lang
            LEFT JOIN ({$p}product_attribute pa
                INNER JOIN {$p}product_attribute_shop pas
                    ON pas.id_product_attribute = pa.id_product_attribute AND pas.id_shop = $shop
            ) ON pa.id_product = p.id_product
            LEFT JOIN {$p}stock_available sa ON sa.id_product = p.id_product
                AND sa.id_product_attribute = IFNULL(pa.id_product_attribute, 0) $stockShop
            LEFT JOIN (
                SELECT od.product_id, od.product_attribute_id,
                    SUM(od.product_quantity - od.product_quantity_refunded) AS reserved
                FROM {$p}orders o
                INNER JOIN {$p}order_detail od ON od.id_order = o.id_order
                INNER JOIN {$p}order_state os ON os.id_order_state = o.current_state
                WHERE o.id_shop = $shop AND os.shipped != 1
                    AND (o.valid = 1 OR os.id_order_state NOT IN ($excludedStates))
                GROUP BY od.product_id, od.product_attribute_id
            ) res ON res.product_id = p.id_product
                AND res.product_attribute_id = IFNULL(pa.id_product_attribute, 0)
            WHERE p.state = 1 AND p.is_virtual = 0
                AND (p.cache_is_pack = 0
                    OR IF(p.pack_stock_type = $packDefault, $shopPackType, p.pack_stock_type) = $packOnly)
            ORDER BY p.id_product, pa.id_product_attribute";
    }

    /** Taux de TVA du pays par défaut de la boutique. */
    private function getTaxRate($idTaxRulesGroup)
    {
        if (!$idTaxRulesGroup || !Configuration::get('PS_TAX')) {
            return 0.0;
        }
        if (!isset($this->taxRates[$idTaxRulesGroup])) {
            $address = new Address();
            $address->id_country = (int) Configuration::get('PS_COUNTRY_DEFAULT');
            $address->id_state = 0;
            $address->postcode = '0';
            $this->taxRates[$idTaxRulesGroup] = (float) TaxManagerFactory::getManager($address, $idTaxRulesGroup)
                ->getTaxCalculator()
                ->getTotalRate();
        }

        return $this->taxRates[$idTaxRulesGroup];
    }

    private function writeLine($stream, array $cells)
    {
        $encoded = array_map(static function ($cell) {
            $cell = (string) $cell;

            return strpbrk($cell, ";\"\r\n") === false ? $cell : '"' . str_replace('"', '""', $cell) . '"';
        }, $cells);
        if (fwrite($stream, implode(';', $encoded) . "\r\n") === false) {
            throw new RuntimeException('Écriture du CSV impossible.');
        }
    }

    /** Neutralise les textes qu'un tableur interpréterait comme une formule. */
    public static function text($value)
    {
        $value = trim((string) $value);

        return $value !== '' && strpos('=+-@', $value[0]) !== false ? "'" . $value : $value;
    }

    /** Au moins deux décimales, sans zéros inutiles au-delà. */
    public static function decimal($value, $precision)
    {
        $formatted = number_format((float) $value, $precision, ',', '');
        while ($precision > 2 && substr($formatted, -1) === '0') {
            $formatted = substr($formatted, 0, -1);
            --$precision;
        }

        return $formatted;
    }
}
