<div class="crm-block crm-content-block">
{if $nonProduction}
  <div class="messages status no-popup crm-amalfiwebhook-nonproduction"><p><strong>{ts domain='org.amalfination.webhook' 1=$nonProduction}This site's environment is "%1", not Production: the scheduled job does not send the queue.{/ts}</strong> {ts domain='org.amalfination.webhook'}Changes are still queued. This is deliberate, so a test copy of a live CRM never sends to a real campaign. On a test site that should send, add <code>runInNonProductionEnvironment=1</code> to the parameters of the scheduled job "Send Amalfination webhook queue", or send by hand with the API action AmalfiWebhook.run.{/ts}</p></div>
{/if}
  <p>{ts domain='org.amalfination.webhook' 1=$counts.pending 2=$counts.failed}%1 pending, %2 failed.{/ts}
     <a href="{$settingsUrl}">{ts domain='org.amalfination.webhook'}Settings{/ts}</a></p>
  <p class="description">{ts domain='org.amalfination.webhook'}Failed items are not retried on their own. To send them again use the API action AmalfiWebhook.retry; to discard them, AmalfiWebhook.purge (API Explorer v4).{/ts}</p>

  <h3>{ts domain='org.amalfination.webhook'}Failed{/ts}</h3>
  {if $failed}
  <table class="display">
    <thead><tr><th>{ts}ID{/ts}</th><th>{ts}Entity{/ts}</th><th>{ts}Row{/ts}</th><th>{ts}Action{/ts}</th><th>{ts}Queued (UTC){/ts}</th><th>{ts}Attempts{/ts}</th><th>{ts}Last HTTP status{/ts}</th><th>{ts}Reason{/ts}</th></tr></thead>
    <tbody>
    {foreach from=$failed item=row}
      <tr><td>{$row.id}</td><td>{$row.entity}</td><td>{$row.entity_key}</td><td>{$row.action}</td><td>{$row.queued_at}</td><td>{$row.attempts}</td><td>{$row.last_status}</td><td>{$row.last_error|escape}</td></tr>
    {/foreach}
    </tbody>
  </table>
  {else}<p>{ts domain='org.amalfination.webhook'}None.{/ts}</p>{/if}

  <h3>{ts domain='org.amalfination.webhook'}Pending{/ts}</h3>
  {if $pending}
  <table class="display">
    <thead><tr><th>{ts}ID{/ts}</th><th>{ts}Entity{/ts}</th><th>{ts}Row{/ts}</th><th>{ts}Action{/ts}</th><th>{ts}Queued (UTC){/ts}</th><th>{ts}Next attempt (UTC){/ts}</th><th>{ts}Attempts{/ts}</th><th>{ts}Last result{/ts}</th></tr></thead>
    <tbody>
    {foreach from=$pending item=row}
      <tr><td>{$row.id}</td><td>{$row.entity}</td><td>{$row.entity_key}</td><td>{$row.action}</td><td>{$row.queued_at}</td><td>{$row.next_attempt_at}</td><td>{$row.attempts}</td><td>{$row.last_error|escape}</td></tr>
    {/foreach}
    </tbody>
  </table>
  {else}<p>{ts domain='org.amalfination.webhook'}None.{/ts}</p>{/if}
</div>
