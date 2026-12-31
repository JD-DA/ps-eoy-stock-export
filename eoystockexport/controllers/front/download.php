<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/** Télécharge un export depuis le lien signé reçu par e-mail. */
class EoystockexportDownloadModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    public function init()
    {
        $idExport = (int) Tools::getValue('export');
        $expires = (int) Tools::getValue('expires');
        try {
            $export = EoyStockArchive::getSummary($idExport, (new EoyStockExporter($this->module))->getShopId());
            if (!$export || !EoyStockLink::isValid($idExport, $export['sha256'], $expires, Tools::getValue('signature'))) {
                $this->refuse(403, 'Ce lien n\'est pas valide.');
            }
            if ($expires < time()) {
                $this->refuse(410, 'Ce lien a expiré. Demandez-en un nouveau à la boutique.');
            }
            $file = EoyStockArchive::getFile($idExport, (int) $export['id_shop']);
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Export stock : ' . $e->getMessage(), 3, null, 'EoyStockExport', $idExport, true);
            $this->refuse(500, 'Le fichier est momentanément indisponible.');
        }
        EoyStockArchive::output($file);
    }

    private function refuse($code, $message)
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        exit($message . "\n");
    }
}
