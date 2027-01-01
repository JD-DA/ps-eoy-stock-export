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
            } elseif (Tools::isSubmit('sendExport')) {
                $this->sendExport((int) Tools::getValue('sendExport'));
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

    private function sendExport($idExport)
    {
        if (!$this->access('edit')) {
            $this->errors[] = 'Vous n\'avez pas le droit d\'envoyer un export.';

            return;
        }
        $result = (new EoyStockExporter($this->module))->sendFile($idExport);
        if ($result['sent']) {
            $this->confirmations[] = 'E-mail envoyé à : ' . Tools::safeOutput(implode(', ', $result['sent']));
        }
        if ($result['failed'] || !$result['sent']) {
            $this->errors[] = $result['failed']
                ? 'E-mail non envoyé à : ' . Tools::safeOutput(implode(', ', $result['failed'])) . '. Vérifiez Paramètres avancés > E-mail.'
                : 'Aucune adresse e-mail n\'est enregistrée dans les réglages.';
        }
    }

    private function saveSettings()
    {
        if (!$this->access('edit')) {
            $this->errors[] = 'Vous n\'avez pas le droit de modifier les réglages.';

            return;
        }
        $emails = EoyStockExporter::splitEmails(Tools::getValue('email'));
        $invalid = array_filter($emails, static function ($email) {
            return !Validate::isEmail($email);
        });
        if (!$emails || $invalid) {
            $this->errors[] = $invalid
                ? 'Adresse e-mail non valide : ' . Tools::safeOutput(implode(', ', $invalid))
                : 'Indiquez au moins une adresse e-mail.';

            return;
        }
        $basis = Tools::getValue('basis') === EoyStockCsvBuilder::BASIS_AVAILABLE
            ? EoyStockCsvBuilder::BASIS_AVAILABLE
            : EoyStockCsvBuilder::BASIS_PHYSICAL;
        Configuration::updateGlobalValue(Eoystockexport::CONF_EMAIL, implode(', ', $emails));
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
        EoyStockArchive::output($file);
    }

    /** Horaire équivalent à minuit dans la boutique pour un serveur réglé en UTC, vide s'il est identique. */
    private function getUtcSchedule()
    {
        $midnight = (new DateTimeImmutable('first day of January next year midnight'))->setTimezone(new DateTimeZone('UTC'));
        $schedule = '*/5 ' . $midnight->format('G j n') . ' *';

        return $schedule === '*/5 0 1 1 *' ? '' : $schedule;
    }

    public function initContent()
    {
        $exports = EoyStockArchive::getList((new EoyStockExporter($this->module))->getShopId());
        foreach ($exports as &$export) {
            $export['value'] = number_format((float) $export['total_value'], 2, ',', ' ');
            foreach (['sale_excl' => 'sale_value_excl', 'sale_incl' => 'sale_value_incl'] as $key => $column) {
                $export[$key] = $export[$column] === null ? '—' : number_format((float) $export[$column], 2, ',', ' ');
            }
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
            'eoy_cron_line' => '*/5 0 1 1 * curl -fsSL "' . $cronUrl . '" >/dev/null',
            'eoy_cron_utc' => $this->getUtcSchedule(),
            'eoy_cron_test' => 'curl -fsSL "' . $cronUrl . '"',
            'eoy_last_cron' => $lastCron ? date('d/m/Y H:i:s', strtotime($lastCron)) : '',
            'eoy_now' => date('d/m/Y H:i:s'),
            'eoy_timezone' => date_default_timezone_get(),
            'eoy_email' => (string) Configuration::getGlobalValue(Eoystockexport::CONF_EMAIL),
            'eoy_notify' => (bool) Configuration::getGlobalValue(Eoystockexport::CONF_NOTIFY),
            'eoy_link_days' => EoyStockLink::VALIDITY_DAYS,
            'eoy_basis' => (string) Configuration::getGlobalValue(Eoystockexport::CONF_BASIS),
        ]);
        $this->content .= $this->context->smarty->fetch(
            _PS_MODULE_DIR_ . 'eoystockexport/views/templates/admin/exports.tpl'
        );
        parent::initContent();
    }
}
