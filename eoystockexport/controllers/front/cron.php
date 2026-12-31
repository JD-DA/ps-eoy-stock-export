<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * URL appelée par le cron. Peut être appelée aussi souvent que voulu :
 * l'export n'est créé qu'une fois, le 1er janvier à l'heure de la boutique.
 */
class EoystockexportCronModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    public function init()
    {
        // Répond avant l'initialisation du thème : fonctionne aussi en mode maintenance.
        $token = (string) Configuration::getGlobalValue(Eoystockexport::CONF_TOKEN);
        $given = Tools::getValue('token');
        if ($token === '' || !is_string($given) || !hash_equals($token, $given)) {
            $this->respond(403, ['status' => 'forbidden']);
        }

        $now = new DateTimeImmutable('now');
        Configuration::updateGlobalValue(Eoystockexport::CONF_LAST_CRON, $now->format('Y-m-d H:i:s'));
        try {
            $result = (new EoyStockExporter($this->module))->runAutomatic($now);
        } catch (Throwable $e) {
            $this->respond(500, ['status' => 'error', 'message' => 'Export en échec, voir les journaux PrestaShop.']);
        }
        $this->respond(200, $result + ['shop_time' => $now->format('c')]);
    }

    private function respond($code, array $data)
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        exit(json_encode($data) . "\n");
    }
}
