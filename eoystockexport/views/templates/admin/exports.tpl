<div class="panel">
  <h3><i class="icon-download"></i> Exports du stock</h3>
  <form method="post" action="{$eoy_action|escape:'html':'UTF-8'}">
    <button type="submit" name="submitManualExport" value="1" class="btn btn-primary">
      <i class="icon-plus"></i> Exporter le stock maintenant
    </button>
  </form>
  <br>
  {if $eoy_exports}
    <div class="table-responsive">
    <table class="table" id="eoy-exports">
      <thead>
        <tr>
          <th>Date du stock</th><th>Type</th><th>Fichier</th><th class="text-right">Lignes</th>
          <th class="text-right">Articles</th><th class="text-right">Valeur d'achat HT</th><th class="text-right">Valeur de vente HT</th><th class="text-right">Valeur de vente TTC</th><th>Points à vérifier</th><th></th>
        </tr>
      </thead>
      <tbody>
        {foreach from=$eoy_exports item=export}
          <tr>
            <td>{$export.date|escape:'html':'UTF-8'}</td>
            <td>{if $export.auto_year}Automatique {$export.auto_year|intval}{else}Manuel{if $export.employee} ({$export.employee|escape:'html':'UTF-8'}){/if}{/if}</td>
            <td><span title="SHA-256 : {$export.sha256|escape:'html':'UTF-8'}">{$export.filename|escape:'html':'UTF-8'}</span></td>
            <td class="text-right">{$export.line_count|intval}</td>
            <td class="text-right">{$export.total_quantity|intval}</td>
            <td class="text-right">{$export.value|escape:'html':'UTF-8'}<br><small>{if $export.basis == 'available'}stock disponible{else}stock physique{/if}</small></td>
            <td class="text-right">{$export.sale_excl|escape:'html':'UTF-8'}</td>
            <td class="text-right">{$export.sale_incl|escape:'html':'UTF-8'}</td>
            <td>
              {if $export.missing_cost}<span class="label label-warning">{$export.missing_cost|intval} sans prix d'achat</span>{/if}
              {if $export.negative_stock}<span class="label label-warning">{$export.negative_stock|intval} en stock négatif</span>{/if}
            </td>
            <td class="text-right">
              <a class="btn btn-default" href="{$eoy_action|escape:'html':'UTF-8'}&amp;downloadExport={$export.id_export|intval}">
                <i class="icon-download"></i> Télécharger
              </a>
              <form method="post" action="{$eoy_action|escape:'html':'UTF-8'}" style="display:inline-block">
                <button type="submit" name="sendExport" value="{$export.id_export|intval}" class="btn btn-default">
                  <i class="icon-envelope"></i> Envoyer par e-mail
                </button>
              </form>
            </td>
          </tr>
        {/foreach}
      </tbody>
    </table>
    </div>
  {else}
    <p>Aucun export pour le moment.</p>
  {/if}
</div>

<div class="panel">
  <h3><i class="icon-time"></i> Export automatique du 1er janvier</h3>
  <p>Heure de la boutique : <strong>{$eoy_now|escape:'html':'UTF-8'}</strong> ({$eoy_timezone|escape:'html':'UTF-8'}).
     L'export se fait au premier appel après minuit, à cette heure-là.</p>
  <p id="eoy-last-cron">Dernier appel du cron :
    {if $eoy_last_cron}<strong>{$eoy_last_cron|escape:'html':'UTF-8'}</strong>{else}<strong>jamais</strong>{/if}
  </p>
  <p>Ligne à ajouter à la crontab du serveur :</p>
  <pre id="eoy-cron">{$eoy_cron_line|escape:'html':'UTF-8'}</pre>
  <p>Le cron appelle la boutique toutes les 5 minutes entre minuit et 1 h le 1er janvier, à l'heure du serveur (commande <code>date</code>).
    {if $eoy_cron_utc}Si le serveur est en UTC, commencez la ligne par <code id="eoy-cron-utc">{$eoy_cron_utc|escape:'html':'UTF-8'}</code>.{/if}</p>
  <p>Pour tester l'adresse à tout moment, lancez cette commande sur le serveur, puis rechargez la page : « Dernier appel du cron » doit changer.</p>
  <pre>{$eoy_cron_test|escape:'html':'UTF-8'}</pre>
  <p class="help-block">Cette adresse contient un jeton secret. Si le cron ne passe pas, la première visite du site le 1er janvier déclenche l'export.</p>
</div>

<form method="post" action="{$eoy_action|escape:'html':'UTF-8'}" class="form-horizontal panel">
  <h3><i class="icon-cogs"></i> Réglages</h3>
  <div class="form-group">
    <label class="control-label col-lg-3" for="eoy-basis">Quantité valorisée</label>
    <div class="col-lg-6">
      <select name="basis" id="eoy-basis">
        <option value="physical"{if $eoy_basis != 'available'} selected{/if}>Stock physique (avec les commandes non expédiées)</option>
        <option value="available"{if $eoy_basis == 'available'} selected{/if}>Stock disponible à la vente</option>
      </select>
      <p class="help-block">Les deux quantités figurent toujours dans le CSV. Ce choix détermine les colonnes « Valeur du stock » et « Valeur de vente ». La vente est au prix catalogue, hors promotions.</p>
    </div>
  </div>
  <div class="form-group">
    <label class="control-label col-lg-3" for="eoy-email">Adresses e-mail</label>
    <div class="col-lg-6"><input type="text" name="email" id="eoy-email" value="{$eoy_email|escape:'html':'UTF-8'}">
      <p class="help-block">Séparez les adresses par des virgules. Chacune reçoit un lien qui télécharge le fichier sans connexion pendant {$eoy_link_days|intval} jours, et les alertes en cas d'échec.</p></div>
  </div>
  <div class="form-group">
    <div class="col-lg-6 col-lg-offset-3">
      <label><input type="checkbox" name="notify" value="1"{if $eoy_notify} checked{/if}> Envoyer le lien par e-mail dès que l'export automatique est créé</label>
    </div>
  </div>
  <div class="panel-footer">
    <button type="submit" name="submitSettings" value="1" class="btn btn-default pull-right"><i class="process-icon-save"></i> Enregistrer</button>
  </div>
</form>
