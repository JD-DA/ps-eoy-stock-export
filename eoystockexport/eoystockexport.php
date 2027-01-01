<?php
/**
 * Export du stock de fin d'année pour PrestaShop 8 et 9.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/src/EoyStockCsvBuilder.php';
require_once __DIR__ . '/src/EoyStockArchive.php';
require_once __DIR__ . '/src/EoyStockLink.php';
require_once __DIR__ . '/src/EoyStockExporter.php';

class Eoystockexport extends Module
{
    public const CONF_TOKEN = 'EOYSTOCK_TOKEN';
    public const CONF_EMAIL = 'EOYSTOCK_EMAIL';
    public const CONF_NOTIFY = 'EOYSTOCK_NOTIFY';
    public const CONF_BASIS = 'EOYSTOCK_BASIS';
    public const CONF_LAST_CRON = 'EOYSTOCK_LAST_CRON';
    public const CONF_LAST_FAILURE = 'EOYSTOCK_LAST_FAILURE';

    public function __construct()
    {
        $this->name = 'eoystockexport';
        $this->tab = 'administration';
        $this->version = '1.2.1';
        $this->author = 'JD-DA';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.99.99'];
        $this->tabs = [[
            'class_name' => 'AdminEoyStockExport',
            'name' => 'Export stock fin d\'année',
            'parent_class_name' => 'AdminCatalog',
            'visible' => true,
        ]];

        parent::__construct();

        $this->displayName = 'Export du stock de fin d\'année';
        $this->description = 'Archive le stock valorisé en CSV dans la nuit du 31 décembre au 1er janvier, ou à la demande.';
        $this->confirmUninstall = 'Désinstaller le module ? Les exports archivés restent dans la base de données et réapparaîtront si vous le réinstallez.';
    }

    public function install()
    {
        return parent::install()
            && EoyStockArchive::createTable()
            && $this->registerHook('actionDispatcherBefore')
            && $this->installConfiguration();
    }

    private function installConfiguration()
    {
        $defaults = [
            self::CONF_TOKEN => bin2hex(random_bytes(24)),
            self::CONF_EMAIL => (string) Configuration::get('PS_SHOP_EMAIL'),
            self::CONF_NOTIFY => '1',
            self::CONF_BASIS => EoyStockCsvBuilder::BASIS_PHYSICAL,
        ];
        foreach ($defaults as $key => $value) {
            if (!Configuration::hasKey($key) && !Configuration::updateGlobalValue($key, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * La table des archives est volontairement conservée : ce sont des pièces
     * comptables. Le jeton est conservé aussi, pour que le cron reste valable
     * après une réinitialisation du module.
     */
    public function uninstall()
    {
        return parent::uninstall();
    }

    public function getContent()
    {
        Tools::redirectAdmin($this->context->link->getAdminLink('AdminEoyStockExport'));
    }

    /**
     * Filet de sécurité si le cron n'est pas passé : la première visite du
     * 1er janvier déclenche l'export, avant toute nouvelle commande.
     */
    public function hookActionDispatcherBefore()
    {
        if (date('m-d') !== '01-01') {
            return;
        }
        try {
            $exporter = new EoyStockExporter($this);
            if (!$exporter->failedRecently()) {
                $exporter->runAutomatic();
            }
        } catch (Throwable $e) {
            // Ne jamais bloquer la boutique ; l'erreur est journalisée par l'exporteur.
        }
    }
}
