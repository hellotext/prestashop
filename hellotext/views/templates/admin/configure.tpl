{*
 * Hellotext configuration page: connection, diagnostics and actions.
 *
 * @license Hellotext Module License (see LICENSE)
 *}
{if $hellotext.notice}
  <div class="alert alert-{if $hellotext.notice.type == 'success'}success{else}danger{/if}">{$hellotext.notice.message|escape:'html':'UTF-8'}</div>
{/if}

<div class="panel">
  <div class="panel-heading"><i class="icon-link"></i> {l s='Hellotext' mod='hellotext'}</div>

  {if $hellotext.multistore_all}
    <div class="alert alert-warning">{l s='Select a single shop in the multistore menu to connect it. Each shop connects separately.' mod='hellotext'}</div>
  {elseif $hellotext.connected}
    <p class="lead">{l s='Your shop is connected to Hellotext.' mod='hellotext'}</p>
    {if $hellotext.approved}
      <p>{l s='Customers, products and orders sync automatically, and Hellotext runs on your storefront.' mod='hellotext'}</p>
    {else}
      <div class="alert alert-info">{l s='Customers, products and orders are syncing. Approve the shop in Hellotext, under Settings → Integrations, to start sending messages and load Hellotext on your storefront.' mod='hellotext'}</div>
    {/if}
    <p>
      {if $hellotext.settings_url}
        <a class="btn btn-primary" href="{$hellotext.settings_url|escape:'html':'UTF-8'}" target="_blank" rel="noopener">{l s='Open in Hellotext' mod='hellotext'}</a>
      {/if}
    </p>
    <p class="help-block">{l s='Import your existing customers and follow the connection from Hellotext, in Settings → Integrations.' mod='hellotext'}</p>
  {else}
    <p class="lead">{l s='Connect this shop to Hellotext' mod='hellotext'}</p>
    <ol>
      <li>{l s='Click Connect to Hellotext.' mod='hellotext'}</li>
      <li>{l s='Sign in to Hellotext and confirm the business that receives this shop.' mod='hellotext'}</li>
      <li>{l s='You come back here, connected. You never share your PrestaShop password.' mod='hellotext'}</li>
    </ol>
    {if !$hellotext.https}
      <div class="alert alert-warning">{l s='Your shop is not served over HTTPS. Hellotext only connects shops that use HTTPS.' mod='hellotext'}</div>
    {/if}
    <p><strong>{$hellotext.shop_name|escape:'html':'UTF-8'}</strong> · {$hellotext.shop_url|escape:'html':'UTF-8'}</p>
    <a class="btn btn-primary btn-lg" href="{$hellotext.connect_url|escape:'html':'UTF-8'}">{l s='Connect to Hellotext' mod='hellotext'}</a>
  {/if}
</div>

{if $hellotext.connected}
  <div class="panel">
    <div class="panel-heading"><i class="icon-stethoscope"></i> {l s='Diagnostics' mod='hellotext'}</div>
    <p class="help-block">{l s='If something looks wrong, share this table with Hellotext Support. It contains no passwords or keys.' mod='hellotext'}</p>
    <table class="table">
      <tbody>
        <tr><th>{l s='Shop' mod='hellotext'}</th><td>{$hellotext.shop_url|escape:'html':'UTF-8'}</td></tr>
        <tr><th>{l s='Business' mod='hellotext'}</th><td><code>{$hellotext.diagnostics.business_id|escape:'html':'UTF-8'}</code></td></tr>
        <tr><th>{l s='Installation' mod='hellotext'}</th><td><code>{$hellotext.diagnostics.installation_key|escape:'html':'UTF-8'}</code></td></tr>
        <tr><th>{l s='Versions' mod='hellotext'}</th><td>{l s='Module' mod='hellotext'} {$hellotext.diagnostics.module_version|escape:'html':'UTF-8'} · PrestaShop {$hellotext.diagnostics.prestashop_version|escape:'html':'UTF-8'} · PHP {$hellotext.diagnostics.php_version|escape:'html':'UTF-8'}</td></tr>
        <tr>
          <th>{l s='Hooks' mod='hellotext'}</th>
          <td>
            {if $hellotext.diagnostics.missing_hooks}
              <span class="text-danger">{l s='Missing:' mod='hellotext'} {', '|implode:$hellotext.diagnostics.missing_hooks|escape:'html':'UTF-8'}. {l s='Reset the module to register them again.' mod='hellotext'}</span>
            {else}
              <span class="text-success">{l s='All registered' mod='hellotext'}</span>
            {/if}
          </td>
        </tr>
        <tr>
          <th>{l s='Last notice sent to Hellotext' mod='hellotext'}</th>
          <td>
            {if $hellotext.diagnostics.last_delivery}
              {$hellotext.diagnostics.last_delivery.at|escape:'html':'UTF-8'} · {$hellotext.diagnostics.last_delivery.topic|escape:'html':'UTF-8'} ·
              {if $hellotext.diagnostics.last_delivery.ok}<span class="text-success">{l s='accepted' mod='hellotext'}</span>{else}<span class="text-danger">{l s='failed' mod='hellotext'} ({$hellotext.diagnostics.last_delivery.status|intval})</span>{/if}
            {else}
              {l s='None yet' mod='hellotext'}
            {/if}
          </td>
        </tr>
        <tr><th>{l s='Last read by Hellotext' mod='hellotext'}</th><td>{if $hellotext.diagnostics.last_read_at}{$hellotext.diagnostics.last_read_at|escape:'html':'UTF-8'}{else}{l s='None yet' mod='hellotext'}{/if}</td></tr>
      </tbody>
    </table>

    <form method="post" action="{$hellotext.action_url|escape:'html':'UTF-8'}" class="form-inline">
      <button type="submit" name="hellotextTest" class="btn btn-default"><i class="icon-refresh"></i> {l s='Test connection' mod='hellotext'}</button>
      <button type="submit" name="hellotextDisconnect" class="btn btn-default" onclick="return confirm('{l s='Hellotext will stop receiving activity from this shop. Continue?' mod='hellotext' js=1}');"><i class="icon-unlink"></i> {l s='Disconnect' mod='hellotext'}</button>
    </form>
  </div>
{/if}
