<div class="crm-block crm-form-block">
{if $nonProduction}
  <div class="messages status no-popup crm-amalfiwebhook-nonproduction"><p><strong>{ts domain='org.amalfination.webhook' 1=$nonProduction}This site's environment is "%1", not Production: the scheduled job does not send the queue.{/ts}</strong> {ts domain='org.amalfination.webhook'}Changes are still queued. This is deliberate, so a test copy of a live CRM never sends to a real campaign. On a test site that should send, add <code>runInNonProductionEnvironment=1</code> to the parameters of the scheduled job "Send Amalfination webhook queue", or send by hand with the API action AmalfiWebhook.run.{/ts}</p></div>
{/if}
  <p>{ts domain='org.amalfination.webhook'}Changes are queued when they are saved and sent by the scheduled job "Send Amalfination webhook queue" on each cron run. Nothing is sent from inside a save.{/ts}</p>
  <table class="form-layout-compressed">
    <tr>
      <td class="label">{$form.enabled.label}</td>
      <td>{$form.enabled.html}</td>
    </tr>
    <tr>
      <td class="label">{$form.url.label}</td>
      <td>{$form.url.html}<br/><span class="description">{ts domain='org.amalfination.webhook'}https only (http is accepted for localhost). One destination.{/ts}</span></td>
    </tr>
    <tr>
      <td class="label">{$form.secret.label}</td>
      <td>{* Written by hand, never {$form.secret.html}: QuickForm puts a submitted password back into value="" when it re-displays the form. *}<input type="password" name="secret" id="secret" class="huge crm-form-text" autocomplete="new-password" value="" /><br/><span class="description">{ts domain='org.amalfination.webhook' 1=$secretState}Currently %1. Leave empty to keep it. At least 32 characters. It is never shown again.{/ts}</span></td>
    </tr>
    <tr>
      <td class="label">{$form.entities.label}</td>
      <td>{$form.entities.html}<br/><span class="description">{ts domain='org.amalfination.webhook'}Only rows about Individuals are sent. Activity and Relationship are off by default.{/ts}</span></td>
    </tr>
  </table>
  <p><a href="{$queueUrl}">{ts domain='org.amalfination.webhook' 1=$counts.pending 2=$counts.failed}Queue: %1 pending, %2 failed{/ts}</a></p>
  <div class="crm-submit-buttons">{include file="CRM/common/formButtons.tpl" location="bottom"}</div>
</div>
