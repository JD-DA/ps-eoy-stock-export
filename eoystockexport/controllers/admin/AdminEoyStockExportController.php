<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

class AdminEoyStockExportController extends ModuleAdminController
{
    public function __construct()
    {
        $this->bootstrap = true;
        parent::__construct();
        $this->meta_title = 'Export stock fin d\'année';
    }

    public function initPageHeaderToolbar()
    {
        $this->page_header_toolbar_title = 'Export du stock de fin d\'année';
        parent::initPageHeaderToolbar();
    }

    public function postProcess()
    {
        try {
            if (Tools::isSubmit('downloadExport')) {
                $this->download((int) Tools::getValue('downloadExport'));
            } elseif (Tools::isSubmit('submitManualExport')) {
                $this->createManualExport();
            } elseif (Tools::isSubmit('submitSettings')) {
                $this->saveSettings();
            }
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Export stock : ' . $e->getMessage(), 3, null, 'EoyStockExport', null, true);
            $this->errors[] = Tools::safeOutput($e->getMessage());
        }

        return parent::postProcess();
    }

    private function createManualExport()
    {
        if (!$this->access('add')) {
            $this->errors[] = 'Vous n\'avez pas le droit de créer un export.';

            return;
        }
        $employee = $this->context->employee;
        (new EoyStockExporter($this->module))->runManual($employee->firstname . ' ' . $employee->lastname);
        $this->confirmations[] = 'Export créé. Il est en tête de la liste ci-dessous.';
    }

    private function saveSettings()
    {
        if (!$this->access('edit')) {
            $this->errors[] = 'Vous n\'avez pas le droit de modifier les réglages.';

            return;
        }
        $email = trim((string) Tools::getValue('email'));
        if (!Validate::isEmail($email)) {
            $this->errors[] = 'L\'adresse e-mail n\'est pas valide.';

            return;
        }
        $basis = Tools::getValue('basis') === EoyStockCsvBuilder::BASIS_AVAILABLE
            ? EoyStockCsvBuilder::BASIS_AVAILABLE
            : EoyStockCsvBuilder::BASIS_PHYSICAL;
        Configuration::updateGlobalValue(Eoystockexport::CONF_EMAIL, $email);
        Configuration::updateGlobalValue(Eoystockexport::CONF_BASIS, $basis);
        Configuration::updateGlobalValue(Eoystockexport::CONF_NOTIFY, Tools::getValue('notify') ? '1' : '0');
        $this->confirmations[] = 'Réglages enregistrés.';
    }

    private function download($idExport)
    {
        if (!$this->access('view')) {
            $this->errors[] = 'Vous n\'avez pas le droit de télécharger cet export.';

            return;
        }
        $file = EoyStockArchive::getFile($idExport, (new EoyStockExporter($this->module))->getShopId());
        if (!$file) {
            $this->errors[] = 'Cet export n\'existe pas.';

            return;
        }
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
        header('Content-Length: ' . strlen($file['csv']));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        exit($file['csv']);
    }

    public function initContent()
    {
        $exports = EoyStockArchive::getList((new EoyStockExporter($this->module))->getShopId());
        foreach ($exports as &$export) {
            $export['value'] = number_format((float) $export['total_value'], 2, ',', ' ');
            $export['date'] = date('d/m/Y H:i:s', strtotime($export['date_add']));
        }
        unset($export);

        $lastCron = (string) Configuration::getGlobalValue(Eoystockexport::CONF_LAST_CRON);
        $cronUrl = $this->context->link->getModuleLink('eoystockexport', 'cron', [
            'token' => Configuration::getGlobalValue(Eoystockexport::CONF_TOKEN),
        ], true);
        $this->context->smarty->assign([
            'eoy_action' => $this->context->link->getAdminLink('AdminEoyStockExport'),
            'eoy_exports' => $exports,
            'eoy_cron_url' => $cronUrl,
            'eoy_cron_line' => '*/5 * 1,31 1,12 * curl -fsSL "' . $cronUrl . '" >/dev/null',
            'eoy_last_cron' => $lastCron ? date('d/m/Y H:i:s', strtotime($lastCron)) : '',
            'eoy_now' => date('d/m/Y H:i:s'),
            'eoy_timezone' => date_default_timezone_get(),
            'eoy_email' => (string) Configuration::getGlobalValue(Eoystockexport::CONF_EMAIL),
            'eoy_notify' => (bool) Configuration::getGlobalValue(Eoystockexport::CONF_NOTIFY),
            'eoy_basis' => (string) Configuration::getGlobalValue(Eoystockexport::CONF_BASIS),
        ]);
        $this->content .= $this->context->smarty->fetch(
            _PS_MODULE_DIR_ . 'eoystockexport/views/templates/admin/exports.tpl'
        );
        parent::initContent();
    }
}
