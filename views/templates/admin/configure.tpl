{*
 * Growth Contour — налаштування модуля (PrestaShop 1.7.7+, 8, 9)
 *}
<form method="post" action="{$gc.action|escape:'html':'UTF-8'}" class="defaultForm form-horizontal" id="gc-form">
<input type="hidden" name="gc_tab" id="gc-tab" value="{$gc.tab|escape:'html':'UTF-8'}">
<div class="panel">
	<div class="panel-heading"><i class="icon-cogs"></i> {l s='Growth Contour' mod='growthcontour'} <span class="badge">{$gc.version|escape:'html':'UTF-8'}</span></div>
	<ul class="nav nav-tabs" role="tablist">
		<li{if $gc.tab == 'gc-settings'} class="active"{/if}><a href="#gc-settings" role="tab" data-toggle="tab">{l s='Settings' mod='growthcontour'}</a></li>
		<li{if $gc.tab == 'gc-orders'} class="active"{/if}><a href="#gc-orders" role="tab" data-toggle="tab">{l s='Orders' mod='growthcontour'}</a></li>
		<li{if $gc.tab == 'gc-carts'} class="active"{/if}><a href="#gc-carts" role="tab" data-toggle="tab">{l s='Abandoned carts' mod='growthcontour'}</a></li>
		<li{if $gc.tab == 'gc-catalog'} class="active"{/if}><a href="#gc-catalog" role="tab" data-toggle="tab">{l s='Catalog' mod='growthcontour'}</a></li>
		<li{if $gc.tab == 'gc-logs'} class="active"{/if}><a href="#gc-logs" role="tab" data-toggle="tab">{l s='Log' mod='growthcontour'}</a></li>
		<li{if $gc.tab == 'gc-support'} class="active"{/if}><a href="#gc-support" role="tab" data-toggle="tab">{l s='Support' mod='growthcontour'}</a></li>
	</ul>
	<div class="tab-content" style="padding-top:15px">

		<div class="tab-pane{if $gc.tab == 'gc-settings'} active{/if}" id="gc-settings">
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Module enabled' mod='growthcontour'}</label>
				<div class="col-lg-9"><input type="checkbox" name="GC_STATUS" value="1" {if $gc.status}checked{/if}></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='System address' mod='growthcontour'}</label>
				<div class="col-lg-9"><input type="text" name="GC_DOMAIN" value="{$gc.domain|escape:'html':'UTF-8'}" placeholder="https://crm.example.com"><p class="help-block">{l s='Address of your Growth Contour system.' mod='growthcontour'}</p></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='System API key' mod='growthcontour'}</label>
				<div class="col-lg-9"><input type="text" name="GC_TOKEN" value="{$gc.token|escape:'html':'UTF-8'}" autocomplete="off"><p class="help-block">{l s='System → Settings → Integrations → your shop → API keys.' mod='growthcontour'}</p></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Integration ID' mod='growthcontour'}</label>
				<div class="col-lg-3"><input type="number" min="0" name="GC_INTEGRATION_ID" value="{$gc.integration_id|intval}"></div>
			</div>
			<hr>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Module address (for the system)' mod='growthcontour'}</label>
				<div class="col-lg-9"><input type="text" readonly value="{$gc.api_url|escape:'html':'UTF-8'}" onclick="this.select()"><p class="help-block">{l s='Paste into the system: integration → "Module address".' mod='growthcontour'}</p></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Module access key' mod='growthcontour'}</label>
				<div class="col-lg-9">
					<input type="text" readonly value="{$gc.inbound|escape:'html':'UTF-8'}" onclick="this.select()">
					<p class="help-block">{l s='Paste into the system: integration → "Module access key".' mod='growthcontour'}</p>
					<button type="submit" name="gc_regenerate" class="btn btn-default"><i class="icon-refresh"></i> {l s='New key' mod='growthcontour'}</button>
					{if $gc.inbound_old}<button type="submit" name="gc_revoke_old" class="btn btn-default"><i class="icon-remove"></i> {l s='Revoke previous key' mod='growthcontour'}</button>{/if}
				</div>
			</div>
			<div class="form-group">
				<div class="col-lg-9 col-lg-offset-3">
					<button type="submit" name="gc_check" class="btn btn-default"><i class="icon-signal"></i> {l s='Check connection' mod='growthcontour'}</button>
				</div>
			</div>
		</div>

		<div class="tab-pane{if $gc.tab == 'gc-orders'} active{/if}" id="gc-orders">
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Send orders to the system' mod='growthcontour'}</label>
				<div class="col-lg-9"><input type="checkbox" name="GC_ORDERS" value="1" {if $gc.orders}checked{/if}><p class="help-block">{l s='New orders and every status change are sent automatically, with the order source (UTM).' mod='growthcontour'}</p></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Paid statuses' mod='growthcontour'}</label>
				<div class="col-lg-9">
					{foreach from=$gc.ps_statuses item=s}
						<label class="checkbox-inline" style="margin-right:12px"><input type="checkbox" name="GC_PAID_STATUSES[]" value="{$s.id_order_state|intval}" {if in_array($s.id_order_state, $gc.paid)}checked{/if}> {$s.name|escape:'html':'UTF-8'}</label>
					{/foreach}
					<p class="help-block">{l s='Statuses with the "paid" flag are always treated as paid.' mod='growthcontour'}</p>
				</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Show to the customer in the order' mod='growthcontour'}</label>
				<div class="col-lg-9">
					<label class="checkbox-inline" style="margin-right:12px"><input type="checkbox" name="GC_SHOW_INFO[]" value="payment" {if in_array('payment', $gc.show_info)}checked{/if}> {l s='Payment state' mod='growthcontour'}</label>
					<label class="checkbox-inline" style="margin-right:12px"><input type="checkbox" name="GC_SHOW_INFO[]" value="shipments" {if in_array('shipments', $gc.show_info)}checked{/if}> {l s='Tracking number and parcel state' mod='growthcontour'}</label>
					<label class="checkbox-inline" style="margin-right:12px"><input type="checkbox" name="GC_SHOW_INFO[]" value="serials" {if in_array('serials', $gc.show_info)}checked{/if}> {l s='Serial numbers, IMEI' mod='growthcontour'}</label>
					<p class="help-block">{l s='The system sends the payment state, tracking numbers and serial numbers (IMEI) of the order. The ticked items appear on the order page in the customer account. In the admin panel all of them are always visible on the order page. In the system, turn on the sending of order changes to the site in the settings of the integration.' mod='growthcontour'}</p>
				</div>
			</div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='System status → shop status' mod='growthcontour'}</label>
				<div class="col-lg-9">
					<button type="submit" name="gc_pull" class="btn btn-default"><i class="icon-download"></i> {l s='Load statuses from the system' mod='growthcontour'}</button>
					{if $gc.crm_statuses}
						<table class="table" style="margin-top:10px">
							<thead><tr><th>{l s='System status' mod='growthcontour'}</th><th>{l s='Shop status' mod='growthcontour'}</th></tr></thead>
							<tbody>
							{foreach from=$gc.crm_statuses item=c}
								<tr>
									<td>{$c.name|escape:'html':'UTF-8'}</td>
									<td><select name="GC_STATUS_MAP_IN[{$c.id|intval}]">
										<option value="">{l s='— do not change —' mod='growthcontour'}</option>
										{foreach from=$gc.ps_statuses item=s}
											<option value="{$s.id_order_state|intval}" {if isset($gc.map_in[$c.id]) && $gc.map_in[$c.id] == $s.id_order_state}selected{/if}>{$s.name|escape:'html':'UTF-8'}</option>
										{/foreach}
									</select></td>
								</tr>
							{/foreach}
							</tbody>
						</table>
					{/if}
					<p class="help-block">{l s='When the status changes in the system, the shop order gets the selected status (customer emails of that status are sent).' mod='growthcontour'}</p>
				</div>
			</div>
			<hr>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Send manually' mod='growthcontour'}</label>
				<div class="col-lg-9 form-inline">
					<input type="number" min="1" name="gc_order_id" class="form-control" style="width:140px" placeholder="{l s='Order ID' mod='growthcontour'}">
					<button type="submit" name="gc_send_one" class="btn btn-default">{l s='Send order' mod='growthcontour'}</button>
				</div>
			</div>
			<div class="form-group" id="gc-orders-export" data-url="{$gc.action|escape:'html':'UTF-8'}">
				<label class="control-label col-lg-3">{l s='All orders of the shop' mod='growthcontour'}</label>
				<div class="col-lg-9">
					<button type="button" class="btn btn-primary" data-do="start">{l s='Send all orders' mod='growthcontour'}</button>
					<button type="button" class="btn btn-default" data-do="resume" style="display:none">{l s='Resume' mod='growthcontour'}</button>
					<button type="button" class="btn btn-default" data-do="stop" style="display:none">{l s='Pause' mod='growthcontour'}</button>
					<div class="progress" style="margin:10px 0 5px;display:none"><div class="progress-bar" role="progressbar" style="width:0"></div></div>
					<p class="form-control-static gc-export-text"></p>
					<p class="text-danger gc-export-error"></p>
					<p class="help-block">{l s='All orders that are visible in the order list of the shop, from the oldest to the newest.' mod='growthcontour'}</p>
				</div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Transfer queue' mod='growthcontour'}</label>
				<div class="col-lg-9">
					<p class="form-control-static">{l s='Waiting to be sent:' mod='growthcontour'} <b>{$gc.queue.waiting|intval}</b></p>
					{if $gc.queue.rejected}<p class="text-danger">{l s='Rejected by the system (see the log for the reason, then send them again):' mod='growthcontour'} {$gc.queue.rejected|escape:'html':'UTF-8'}</p>{/if}
					<p class="help-block">{l s='If the system is not available, orders stay here and are sent again automatically.' mod='growthcontour'}</p>
				</div>
			</div>
		</div>

		<div class="tab-pane{if $gc.tab == 'gc-carts'} active{/if}" id="gc-carts">
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Send abandoned carts' mod='growthcontour'}</label>
				<div class="col-lg-9">
					<input type="checkbox" name="GC_CARTS" value="1" {if $gc.carts}checked{/if}>
					<p class="help-block">{l s='Carts of customers and guests with an email, inactive for 15+ minutes during the last 7 days and not turned into an order. The system starts the exchange itself every 10 minutes — no cron on the site is needed.' mod='growthcontour'}</p>
					<p class="help-block">{l s='Restore link for customers is created by the system and opens this shop with the cart filled in.' mod='growthcontour'}</p>
				</div>
			</div>
		</div>

		<div class="tab-pane{if $gc.tab == 'gc-catalog'} active{/if}" id="gc-catalog" data-url="{$gc.action|escape:'html':'UTF-8'}">
			<p class="help-block" style="margin-top:0">{l s='The system sends its catalog to the shop. Changes are sent by the system itself within minutes; the schedule below is for an additional full exchange.' mod='growthcontour'}</p>
			<div class="table-responsive">
			<table class="table">
				<thead><tr>
					<th>{l s='Section' mod='growthcontour'}</th>
					<th class="text-center">{l s='Exchange' mod='growthcontour'}</th>
					<th>{l s='Matching' mod='growthcontour'}</th>
					<th class="text-center">{l s='Create new' mod='growthcontour'}</th>
					<th class="text-center">{l s='Update existing' mod='growthcontour'}</th>
					<th>{l s='Missing from the system' mod='growthcontour'}</th>
					<th>{l s='Full exchange' mod='growthcontour'}</th>
				</tr></thead>
				<tbody>
				{foreach from=$gc.sections key=e item=s}
					<tr>
						<td><strong>{$gc.labels.section[$e]|escape:'html':'UTF-8'}</strong></td>
						<td class="text-center"><input type="checkbox" name="{$s.key}" value="1" {if $s.on}checked{/if} {if $e == 'reviews' && !$gc.reviews_ready}disabled{/if}></td>
						<td><select name="{$s.key}_MATCH">{foreach from=$s.match item=m}<option value="{$m}" {if $s.match_now == $m}selected{/if}>{$gc.labels.match[$m]|escape:'html':'UTF-8'}</option>{/foreach}</select></td>
						<td class="text-center"><input type="checkbox" name="{$s.key}_CREATE" value="1" {if $s.create}checked{/if}></td>
						<td class="text-center"><input type="checkbox" name="{$s.key}_UPDATE" value="1" {if $s.update}checked{/if}></td>
						<td><select name="{$s.key}_MISSING">{foreach from=$s.missing item=m}<option value="{$m}" {if $s.missing_now == $m}selected{/if}>{$gc.labels.missing[$m]|escape:'html':'UTF-8'}</option>{/foreach}</select></td>
						<td><select name="{$s.key}_AUTO">{foreach from=$gc.intervals item=m}<option value="{$m}" {if $s.auto == $m}selected{/if}>{$gc.labels.interval[$m]|escape:'html':'UTF-8'}</option>{/foreach}</select></td>
					</tr>
				{/foreach}
				</tbody>
			</table>
			</div>
			{if !$gc.reviews_ready}<p class="help-block">{l s='Reviews need the official "Product Comments" module installed in the shop.' mod='growthcontour'}</p>{/if}
			<p class="help-block">{l s='"Missing from the system" applies to records previously received from the system that are no longer there, and only after a full exchange without errors.' mod='growthcontour'}</p>
			<hr>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Fields to update in existing products' mod='growthcontour'}</label>
				<div class="col-lg-9">
					{foreach from=$gc.product_fields item=f}
						<div class="checkbox"><label><input type="checkbox" name="GC_SYNC_PRODUCTS_FIELDS[]" value="{$f}" {if in_array($f, $gc.fields_on)}checked{/if}> {$gc.labels.field[$f]|escape:'html':'UTF-8'}</label></div>
					{/foreach}
					<p class="help-block">{l s='New products and "Full overwrite" always receive all data.' mod='growthcontour'}</p>
				</div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Shop field with the SKU' mod='growthcontour'}</label>
				<div class="col-lg-4"><select name="GC_SYNC_PRODUCTS_SKU">
					<option value="reference" {if $gc.sku == 'reference'}selected{/if}>{l s='Reference' mod='growthcontour'}</option>
					<option value="supplier_reference" {if $gc.sku == 'supplier_reference'}selected{/if}>{l s='Supplier reference' mod='growthcontour'}</option>
					<option value="mpn" {if $gc.sku == 'mpn'}selected{/if}>MPN</option>
				</select></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Prices in the system include tax' mod='growthcontour'}</label>
				<div class="col-lg-9"><input type="checkbox" name="GC_SYNC_PRICE_TAX" value="1" {if $gc.price_tax}checked{/if}><p class="help-block">{l s='The shop stores prices without tax: the tax of the product tax rule is subtracted when prices arrive and added when products are imported into the system.' mod='growthcontour'}</p></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Tax rule for new products' mod='growthcontour'}</label>
				<div class="col-lg-4"><select name="GC_SYNC_TAX_GROUP">
					<option value="0">{l s='No tax' mod='growthcontour'}</option>
					{foreach from=$gc.tax_groups item=t}<option value="{$t.id_tax_rules_group|intval}" {if $gc.tax_group == $t.id_tax_rules_group}selected{/if}>{$t.name|escape:'html':'UTF-8'}</option>{/foreach}
				</select></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Review moderation from the system' mod='growthcontour'}</label>
				<div class="col-lg-9"><input type="checkbox" name="GC_SYNC_REVIEWS_MODERATION" value="1" {if $gc.moderation}checked{/if}><p class="help-block">{l s='Approving, rejecting or deleting a review in the system shows or hides it in the shop.' mod='growthcontour'}</p></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Records per request' mod='growthcontour'}</label>
				<div class="col-lg-2"><input type="number" min="10" max="500" name="GC_SYNC_BATCH" value="{$gc.batch|intval}"></div>
				<div class="col-lg-7"><p class="help-block">{l s='From 10 to 500. Use a smaller value on weak hosting.' mod='growthcontour'}</p></div>
			</div>
			<div class="form-group">
				<label class="control-label col-lg-3">{l s='Scheduler address' mod='growthcontour'}</label>
				<div class="col-lg-9"><input type="text" readonly value="{$gc.cron_url|escape:'html':'UTF-8'}" onclick="this.select()"><p class="help-block">{l s='Needed only for the "Full exchange" column: add this address to the hosting scheduler (cron), every 5 minutes. It contains the access key, do not publish it.' mod='growthcontour'}</p></div>
			</div>

			<hr>
			<h4>{l s='Run the exchange' mod='growthcontour'}</h4>
			<p class="help-block">{l s='Uses the saved settings: after changes click "Save" first.' mod='growthcontour'}</p>
			<div class="alert alert-danger" id="gc-run-error" style="display:none"></div>
			<div class="table-responsive">
			<table class="table" id="gc-jobs">
				<thead><tr>
					<th>{l s='Section' mod='growthcontour'}</th>
					<th class="text-right">{l s='In the shop' mod='growthcontour'}</th>
					<th style="min-width:220px">{l s='Progress' mod='growthcontour'}</th>
					<th>{l s='Result' mod='growthcontour'}</th>
					<th></th>
				</tr></thead>
				<tbody>
				{foreach from=$gc.sections key=e item=s}
					<tr data-entity="{$e}">
						<td><strong>{$gc.labels.section[$e]|escape:'html':'UTF-8'}</strong></td>
						<td class="text-right gc-count">…</td>
						<td class="gc-progress"></td>
						<td class="gc-result"></td>
						<td class="text-right" style="white-space:nowrap">
							<button type="button" class="btn btn-default btn-sm gc-run" {if !$s.on}disabled{/if}><i class="icon-play"></i> {l s='Start' mod='growthcontour'}</button>
							<button type="button" class="btn btn-default btn-sm gc-resume" style="display:none"><i class="icon-forward"></i> {l s='Resume' mod='growthcontour'}</button>
							<button type="button" class="btn btn-default btn-sm gc-cancel" style="display:none"><i class="icon-stop"></i> {l s='Cancel' mod='growthcontour'}</button>
							<button type="button" class="btn btn-danger btn-sm gc-wipe" title="{l s='Delete all records of this section from the shop' mod='growthcontour'}"><i class="icon-trash"></i></button>
						</td>
					</tr>
				{/foreach}
				</tbody>
			</table>
			</div>
			<div class="checkbox"><label><input type="checkbox" id="gc-force"> {l s='Full overwrite: send all data again, even if nothing changed' mod='growthcontour'}</label></div>
			<button type="button" class="btn btn-default" id="gc-run-all"><i class="icon-refresh"></i> {l s='Start all enabled sections' mod='growthcontour'}</button>
			<span id="gc-images" class="text-muted" style="margin-left:12px"></span>
			<script type="application/json" id="gc-texts">{$gc.texts nofilter}</script>
		</div>

		<div class="tab-pane{if $gc.tab == 'gc-logs'} active{/if}" id="gc-logs">
			<button type="submit" name="gc_clear_log" class="btn btn-default pull-right"><i class="icon-trash"></i> {l s='Clear log' mod='growthcontour'}</button>
			<table class="table">
				<thead><tr><th>{l s='Time' mod='growthcontour'}</th><th>{l s='Event' mod='growthcontour'}</th><th>{l s='Order' mod='growthcontour'}</th><th>HTTP</th><th>{l s='Result' mod='growthcontour'}</th></tr></thead>
				<tbody>
				{foreach from=$gc.logs item=e}
					<tr>
						<td>{$e.ts|escape:'html':'UTF-8'}</td>
						<td>{$e.event|escape:'html':'UTF-8'}</td>
						<td>{if $e.order_id}#{$e.order_id|intval}{/if}</td>
						<td>{$e.http_code|intval}</td>
						<td><span class="label label-{if $e.result == 'success'}success{elseif $e.result == 'duplicate'}warning{else}danger{/if}">{$e.result|escape:'html':'UTF-8'}</span> {$e.message|escape:'html':'UTF-8'}</td>
					</tr>
				{foreachelse}
					<tr><td colspan="5" class="text-muted">{l s='No records yet' mod='growthcontour'}</td></tr>
				{/foreach}
				</tbody>
			</table>
		</div>

		<div class="tab-pane{if $gc.tab == 'gc-support'} active{/if}" id="gc-support">
			<p>{l s='Growth Contour connects the shop to the system: orders, statuses, abandoned carts, order source, catalog, reviews and customers.' mod='growthcontour'}</p>
			<p>{l s='Website:' mod='growthcontour'} <a href="https://growthcontour.com" target="_blank" rel="noopener">growthcontour.com</a></p>
			<p>{l s='Module version:' mod='growthcontour'} {$gc.version|escape:'html':'UTF-8'} · PrestaShop {$smarty.const._PS_VERSION_|escape:'html':'UTF-8'}</p>
		</div>
	</div>
	<div class="panel-footer">
		<button type="submit" name="gc_save" class="btn btn-default pull-right"><i class="process-icon-save"></i> {l s='Save' mod='growthcontour'}</button>
	</div>
</div>
</form>
<script src="{$gc.js|escape:'html':'UTF-8'}"></script>
