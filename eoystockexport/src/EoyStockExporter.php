<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

class EoyStockExporter
{
    /** Délai avant un nouvel essai déclenché par une visite (le cron, lui, réessaie toujours). */
    private const RETRY_DELAY = 600;
    /** Une alerte d'échec au plus par heure. */
    private const ALERT_DELAY = 3600;

    /** @var Module */
    private $module;
    /** @var int */
    private $idShop;

    public function __construct(Module $module)
    {
        $this->module = $module;
        $this->idShop = (int) (Shop::getContextShopID() ?: Configuration::get('PS_SHOP_DEFAULT'));
    }

    public function getShopId()
    {
        return $this->idShop;
    }

    /** @return int identifiant de l'export */
    public function runManual($employee)
    {
        return $this->export(new DateTimeImmutable('now'), null, $employee);
    }

    /**
     * Export annuel, exécuté une seule fois, le 1er janvier à l'heure de la boutique.
     *
     * @return array{status: string, id_export?: int, year?: int}
     */
    public function runAutomatic(?DateTimeImmutable $now = null)
    {
        $now = $now ?: new DateTimeImmutable('now');
        if ($now->format('m-d') !== '01-01') {
            return ['status' => 'not_due'];
        }
        // L'export du 1er janvier 2027 clôture l'année 2026.
        $year = (int) $now->format('Y') - 1;
        if ($id = EoyStockArchive::findAutomatic($this->idShop, $year)) {
            return ['status' => 'exists', 'id_export' => $id, 'year' => $year];
        }

        $lock = 'eoystock_' . md5(_DB_NAME_ . _DB_PREFIX_ . $this->idShop);
        if (!Db::getInstance()->getValue('SELECT GET_LOCK("' . $lock . '", 0)', false)) {
            return ['status' => 'running', 'year' => $year];
        }
        try {
            // Un autre processus a pu terminer entre la vérification et le verrou.
            if ($id = EoyStockArchive::findAutomatic($this->idShop, $year)) {
                return ['status' => 'exists', 'id_export' => $id, 'year' => $year];
            }
            $id = $this->export($now, $year, '');
        } catch (Throwable $e) {
            $this->reportFailure($e);
            throw $e;
        } finally {
            Db::getInstance()->getValue('SELECT RELEASE_LOCK("' . $lock . '")', false);
        }
        $this->reportSuccess($id, $year);

        return ['status' => 'created', 'id_export' => $id, 'year' => $year];
    }

    public function failedRecently()
    {
        return time() - (int) Configuration::getGlobalValue(Eoystockexport::CONF_LAST_FAILURE) < self::RETRY_DELAY;
    }

    private function export(DateTimeImmutable $now, $autoYear, $employee)
    {
        @set_time_limit(300);
        $basis = (string) Configuration::get(Eoystockexport::CONF_BASIS);
        $basis = $basis === EoyStockCsvBuilder::BASIS_AVAILABLE ? $basis : EoyStockCsvBuilder::BASIS_PHYSICAL;
        $builder = new EoyStockCsvBuilder($this->idShop, (int) Configuration::get('PS_LANG_DEFAULT'), $basis);
        $filename = $autoYear === null
            ? 'stock-manuel-' . $now->format('Y-m-d-His') . '.csv'
            : 'stock-fin-annee-' . $autoYear . '.csv';

        return EoyStockArchive::add(
            $builder->build(),
            $this->idShop,
            $autoYear,
            $employee,
            $filename,
            $basis,
            $now->format('Y-m-d H:i:s')
        );
    }

    private function reportSuccess($id, $year)
    {
        PrestaShopLogger::addLog('Export du stock de fin d\'année ' . $year . ' réussi.', 1, null, 'EoyStockExport', $id, true);
        if (!Configuration::get(Eoystockexport::CONF_NOTIFY)) {
            return;
        }
        foreach (EoyStockArchive::getList($this->idShop) as $row) {
            if ((int) $row['id_export'] === $id) {
                $this->mail(
                    'Export du stock ' . $year . ' réussi',
                    'Le stock de fin d\'année ' . $year . ' a été archivé le ' . $row['date_add'] . '. '
                    . $row['line_count'] . ' lignes, ' . $row['total_quantity'] . ' articles, valeur : '
                    . EoyStockCsvBuilder::decimal($row['total_value'], 2) . ' HT. '
                    . 'Le fichier est à télécharger dans Catalogue > Export stock fin d\'année.'
                );
            }
        }
    }

    private function reportFailure(Throwable $e)
    {
        $previous = (int) Configuration::getGlobalValue(Eoystockexport::CONF_LAST_FAILURE);
        Configuration::updateGlobalValue(Eoystockexport::CONF_LAST_FAILURE, time());
        PrestaShopLogger::addLog('Export du stock de fin d\'année en échec : ' . $e->getMessage(), 3, null, 'EoyStockExport', null, true);
        if (time() - $previous >= self::ALERT_DELAY) {
            $this->mail(
                'ÉCHEC de l\'export du stock de fin d\'année',
                'L\'export automatique a échoué. Lancez un export manuel dès que possible dans '
                . 'Catalogue > Export stock fin d\'année. Erreur : ' . $e->getMessage()
            );
        }
    }

    /** Un problème d'e-mail ne doit jamais faire échouer l'export. */
    private function mail($subject, $message)
    {
        $to = (string) Configuration::get(Eoystockexport::CONF_EMAIL);
        if (!Validate::isEmail($to)) {
            return;
        }
        try {
            $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
            $sent = Mail::Send(
                $idLang,
                'eoystock_notice',
                $subject,
                ['{message}' => htmlspecialchars($message, ENT_NOQUOTES, 'UTF-8')],
                $to,
                null,
                null,
                null,
                null,
                null,
                _PS_MODULE_DIR_ . $this->module->name . '/mails/',
                false,
                $this->idShop
            );
            if (!$sent) {
                throw new RuntimeException('envoi refusé');
            }
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Export stock : e-mail non envoyé (' . $e->getMessage() . ').', 2, null, 'EoyStockExport', null, true);
        }
    }
}
