{* ZapX Reseller - client area overview block. Variables come from zapxreseller_ClientArea(). *}
<div class="zapx-reseller-overview" style="margin-top:15px;">
    {if $zapxError}
        <div class="alert alert-warning">{$zapxError|escape}</div>
    {elseif $zapxState eq 'pending'}
        <div class="alert alert-info">Your server is being set up. This usually takes a few minutes; refresh this page shortly.</div>
    {elseif $zapxState eq 'unlinked'}
        <div class="alert alert-warning">This service has not been provisioned yet.</div>
    {else}
        <div class="row">
            <div class="col-sm-6">
                <h4 style="margin-top:0;">{$zapxName|escape}
                    <span class="label {if $zapxTone eq 'ok'}label-success{elseif $zapxTone eq 'error'}label-danger{elseif $zapxTone eq 'busy'}label-warning{else}label-default{/if}" style="margin-left:6px;">{$zapxStatus|escape}</span>
                </h4>
                {if $zapxAddress}<p><strong>Address:</strong> <code>{$zapxAddress|escape}</code></p>{/if}
                {foreach from=$zapxDetails key=label item=value}
                <strong>{$label|escape}:</strong> {$value|escape}<br>
                {/foreach}
            </div>
            {if $zapxPower or $zapxPanel}
            <div class="col-sm-6 text-right">
                {if $zapxPanel}
                <a href="clientarea.php?action=productdetails&amp;id={$serviceid}&amp;dosinglesignon=1" target="_blank" rel="noopener" class="btn btn-primary btn-sm">Open Control Panel</a>
                {/if}
                {if $zapxPower}
                {foreach from=['start' => 'Start', 'stop' => 'Stop', 'restart' => 'Restart'] key=action item=label}
                <form method="post" action="clientarea.php?action=productdetails&amp;id={$serviceid}" style="display:inline-block;">
                    <input type="hidden" name="token" value="{$token}">
                    <input type="hidden" name="modop" value="custom">
                    <input type="hidden" name="a" value="{$action}">
                    <button type="submit" class="btn btn-default btn-sm">{$label}</button>
                </form>
                {/foreach}
                {/if}
            </div>
            {/if}
        </div>
    {/if}
</div>
