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
                <strong>Name:</strong> {$zapxName|escape}<br>
                <strong>Status:</strong> {$zapxStatus|escape}<br>
                {if $zapxAddress}<strong>Address:</strong> {$zapxAddress|escape}<br>{/if}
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
