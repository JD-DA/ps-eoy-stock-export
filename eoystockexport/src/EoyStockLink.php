<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Liens de téléchargement sans connexion : signés, limités dans le temps et
 * valables pour un seul fichier.
 */
class EoyStockLink
{
    public const VALIDITY_DAYS = 30;

    /** @return array{url: string, expires: int} */
    public static function create($idExport, $sha256, $idShop, $expires = null)
    {
        $expires = $expires ?: time() + self::VALIDITY_DAYS * 86400;
        // Le contexte n'a pas encore d'objet Link quand l'export est déclenché par une visite.
        $link = Context::getContext()->link ?: new Link();

        return [
            'url' => $link->getModuleLink('eoystockexport', 'download', [
                'export' => (int) $idExport,
                'expires' => (int) $expires,
                'signature' => self::sign($idExport, $sha256, $expires),
            ], true, (int) Configuration::get('PS_LANG_DEFAULT'), (int) $idShop),
            'expires' => (int) $expires,
        ];
    }

    public static function isValid($idExport, $sha256, $expires, $signature)
    {
        return is_string($signature) && hash_equals(self::sign($idExport, $sha256, $expires), $signature);
    }

    private static function sign($idExport, $sha256, $expires)
    {
        $secret = (string) Configuration::getGlobalValue(Eoystockexport::CONF_TOKEN);
        if ($secret === '') {
            throw new RuntimeException('Jeton du module manquant : réinstallez le module.');
        }

        return hash_hmac('sha256', implode('|', ['download', (int) $idExport, $sha256, (int) $expires]), _COOKIE_KEY_ . $secret);
    }
}
