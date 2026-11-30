<?php
/* Copyright (C) 2026 Blokbay <mail@blokbay.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    lib/blokbay_gateway.lib.php
 * \ingroup blokbay
 * \brief   Blokbay as an online payment method of Dolibarr (public page /public/payment/newpayment.php, like Stripe or PayPal).
 *
 * "Pay in crypto" on the online payment page of a customer invoice or a sales order creates a Blokbay payment from the server
 * (POST /api/v1/payments, amount computed here from the invoice or the order, never taken from the page) and sends the customer to
 * the Blokbay payment page. When the customer comes back (public/return.php) and when the signed webhook payment.paid arrives
 * (public/webhook.php), the payment is read again from the API and registered once: on the invoice, or for an order on the invoice
 * created from the order (as Dolibarr does for online payments of orders).
 */

require_once __DIR__.'/blokbay.lib.php';

/** Sources of the online payment page handled by Blokbay. */
function blokbay_gw_sources()
{
	return array('invoice', 'order');
}

/**
 * True when the payment method is offered: module set up (key and webhook secret) and switched on in the settings.
 *
 * @return bool
 */
function blokbay_gw_enabled()
{
	return blokbay_is_configured() && trim(getDolGlobalString('BLOKBAY_WEBHOOK_SECRET')) !== '' && getDolGlobalInt('BLOKBAY_ONLINE_PAYMENT', 1);
}

/**
 * Invoice or order of the online payment page.
 *
 * @param DoliDB $db     Database
 * @param string $source invoice or order
 * @param string $ref    Reference
 * @param int    $id     Id (instead of the reference)
 * @return Facture|Commande|null
 */
function blokbay_gw_load($db, $source, $ref, $id = 0)
{
	if ($source === 'invoice') {
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		$obj = new Facture($db);
	} elseif ($source === 'order') {
		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		$obj = new Commande($db);
	} else {
		return null;
	}
	if ($obj->fetch((int) $id, $id ? '' : (string) $ref) <= 0) {
		return null;
	}
	$obj->fetch_thirdparty();
	return $obj;
}

/**
 * Amount to pay, computed from the object (never from the page): what is left to pay on an invoice, the total of an order.
 *
 * @param string           $source invoice or order
 * @param Facture|Commande $obj    Object
 * @return array{currency:string,mc:bool,dec:int,minor:int,error:string}
 */
function blokbay_gw_amount($source, $obj)
{
	list($currency, $mc) = blokbay_invoice_currency($obj);
	$cur = blokbay_currencies();
	if (!isset($cur[$currency])) {
		return array('currency' => $currency, 'mc' => $mc, 'dec' => 2, 'minor' => 0, 'error' => 'currency');
	}
	$dec = $cur[$currency];
	if ($source === 'invoice') {
		if ((int) $obj->status !== Facture::STATUS_VALIDATED || !empty($obj->paye) || !in_array((int) $obj->type, array(Facture::TYPE_STANDARD, Facture::TYPE_DEPOSIT, Facture::TYPE_SITUATION), true)) {
			return array('currency' => $currency, 'mc' => $mc, 'dec' => $dec, 'minor' => 0, 'error' => 'status');
		}
		$minor = blokbay_minor($obj->getRemainToPay($mc ? 1 : 0), $dec);
	} else {
		if ((int) $obj->status <= Commande::STATUS_DRAFT || (int) $obj->status === Commande::STATUS_CANCELED || !empty($obj->billed)) {
			return array('currency' => $currency, 'mc' => $mc, 'dec' => $dec, 'minor' => 0, 'error' => 'status');
		}
		$minor = blokbay_minor($mc ? $obj->multicurrency_total_ttc : $obj->total_ttc, $dec);
	}
	if ($minor <= 0) {
		return array('currency' => $currency, 'mc' => $mc, 'dec' => $dec, 'minor' => 0, 'error' => 'nothing');
	}
	if ($currency === 'USD' && $minor < 100) {
		return array('currency' => $currency, 'mc' => $mc, 'dec' => $dec, 'minor' => $minor, 'error' => 'amount');
	}
	return array('currency' => $currency, 'mc' => $mc, 'dec' => $dec, 'minor' => $minor, 'error' => '');
}

/**
 * Token of the return link of a row (the row ids are easy to guess).
 *
 * @param int $rowid Row id
 * @return string
 */
function blokbay_gw_token($rowid)
{
	global $conf, $dolibarr_main_instance_unique_id;
	$secret = (string) ($conf->file->instance_unique_id ?? '');
	if ($secret === '') {
		$secret = (string) ($dolibarr_main_instance_unique_id ?? '');
	}
	return substr(hash_hmac('sha256', 'blokbay-return:'.((int) $rowid), $secret.'|'.blokbay_secret_key()), 0, 32);
}

/**
 * Public URL of the return page of a row.
 *
 * @param int  $rowid  Row id
 * @param bool $cancel Cancel link
 * @return string
 */
function blokbay_gw_return_url($rowid, $cancel = false)
{
	global $conf;
	$url = dol_buildpath('/blokbay/public/return.php', 3).'?id='.((int) $rowid).'&k='.blokbay_gw_token($rowid);
	if (!empty($conf->entity) && (int) $conf->entity > 1) {
		$url .= '&entity='.((int) $conf->entity);
	}
	return $url.($cancel ? '&cancel=1' : '');
}

/**
 * Row of llx_blokbay_payment.
 *
 * @param DoliDB $db    Database
 * @param string $where SQL condition (already escaped)
 * @param bool   $lock  FOR UPDATE
 * @return object|null
 */
function blokbay_gw_row($db, $where, $lock = false)
{
	$sql = 'SELECT rowid, entity, source, fk_object, ref, gp_id, pay_url, amount, currency, status, attempt, fk_facture, fk_paiement, tx FROM '.$db->prefix().'blokbay_payment';
	$sql .= ' WHERE '.$where.' ORDER BY rowid DESC'.$db->plimit(1).($lock ? ' FOR UPDATE' : '');
	$res = $db->query($sql);
	if ($res && ($obj = $db->fetch_object($res))) {
		return $obj;
	}
	return null;
}

/**
 * True when the table of the online payments exists (created when the module is enabled; after an update from 1.0.0 the settings
 * page creates it).
 *
 * @param DoliDB $db Database
 * @return bool
 */
function blokbay_gw_table_ok($db)
{
	$res = $db->query('SELECT rowid FROM '.$db->prefix().'blokbay_payment'.$db->plimit(1));
	return (bool) $res;
}

/**
 * Start (or continue) the Blokbay payment of an invoice or an order: returns the URL of the Blokbay payment page.
 *
 * @param DoliDB           $db     Database
 * @param string           $source invoice or order
 * @param Facture|Commande $obj    Object
 * @param Translate        $langs  Translations
 * @return array{ok:bool,url:string,error:string,paid:bool}
 */
function blokbay_gw_start($db, $source, $obj, $langs)
{
	global $conf, $mysoc;
	$fail = function ($msg) {
		return array('ok' => false, 'url' => '', 'error' => $msg, 'paid' => false);
	};
	if (!blokbay_gw_enabled() || !in_array($source, blokbay_gw_sources(), true)) {
		return $fail($langs->trans('BlokbayErrorNotConfigured'));
	}
	$a = blokbay_gw_amount($source, $obj);
	if ($a['error'] === 'currency') {
		return $fail($langs->trans('BlokbayErrorCurrency', $a['currency'], implode(', ', array_keys(blokbay_currencies()))));
	}
	if ($a['error'] === 'amount') {
		return $fail($langs->trans('BlokbayErrorAmount'));
	}
	if ($a['error'] !== '') {
		return $fail($langs->trans('BlokbayErrorNothingToPay'));
	}
	$amount = blokbay_fmt($a['minor'], $a['dec']);
	$table = $db->prefix().'blokbay_payment';
	$base = 'entity = '.((int) $conf->entity)." AND source = '".$db->escape($source)."' AND fk_object = ".((int) $obj->id);

	// A payment already started for the same amount: the same page while it is open (the customer can come back to it).
	$last = blokbay_gw_row($db, $base);
	if ($last && $last->gp_id && $last->status === 'pending' && $last->amount === $amount && $last->currency === $a['currency']) {
		$cur = blokbay_request('GET', '/api/v1/payments/'.rawurlencode($last->gp_id));
		$st = $cur['data']['status'] ?? '';
		if ($cur['status'] === 200 && $st === 'pending' && blokbay_gw_valid_payment($cur['data'], $last->gp_id)) {
			return array('ok' => true, 'url' => $cur['data']['url'], 'error' => '', 'paid' => false);
		}
		if ($cur['status'] === 200 && $st === 'paid') {
			return array('ok' => true, 'url' => '', 'error' => '', 'paid' => true);
		}
		if ($cur['status'] === 200 && $st === 'expired') {
			$db->query('UPDATE '.$table." SET status = 'expired' WHERE rowid = ".((int) $last->rowid)." AND status = 'pending'");
		}
	}
	$attempt = ($last ? (int) $last->attempt : 0) + 1;
	$ok = $db->query('INSERT INTO '.$table.' (entity, source, fk_object, ref, amount, currency, status, attempt, date_creation) VALUES ('
		.((int) $conf->entity).", '".$db->escape($source)."', ".((int) $obj->id).", '".$db->escape(substr((string) $obj->ref, 0, 128))."', '"
		.$db->escape($amount)."', '".$db->escape($a['currency'])."', 'new', ".$attempt.", '".$db->idate(dol_now())."')");
	if (!$ok) {
		return $fail($db->lasterror());
	}
	$rowid = (int) $db->last_insert_id($table);
	$label = $source === 'invoice' ? $langs->transnoentitiesnoconv('BlokbayInvoiceLine', $obj->ref) : $langs->transnoentitiesnoconv('BlokbayOrderLine', $obj->ref);
	$issuer = blokbay_clean_text($mysoc->name, 80, true);
	$payload = array(
		'amount' => $amount,
		'currency' => $a['currency'],
		'reference' => substr('dolibarr:'.$source.':'.$obj->ref, 0, 100),
		'description' => blokbay_clean_text($label.($issuer !== '' ? ' - '.$issuer : ''), 200, true),
		'url_success' => blokbay_gw_return_url($rowid),
		'url_cancel' => blokbay_gw_return_url($rowid, true),
	);
	$soc = $obj->thirdparty ?? null;
	if (is_object($soc) && isValidEmail((string) $soc->email)) {
		$payload['customer_email'] = dol_trunc((string) $soc->email, 200, 'right', 'UTF-8', 1);
	}
	$instance = substr(hash('sha256', (string) ($conf->file->instance_unique_id ?? '').'|'.DOL_MAIN_URL_ROOT), 0, 16);
	$idem = 'dolibarr-pay:'.$instance.':'.((int) $conf->entity).':'.$source.':'.((int) $obj->id).':'.$attempt;
	$res = blokbay_request('POST', '/api/v1/payments', $payload, $idem);
	if ($res['status'] < 200 || $res['status'] >= 300 || !blokbay_gw_valid_payment($res['data'], (string) ($res['data']['id'] ?? ''))) {
		$db->query('DELETE FROM '.$table.' WHERE rowid = '.$rowid);
		$map = array('no_wallet' => 'BlokbayErrorNoWallet', 'amount' => 'BlokbayErrorAmount', 'currency' => 'BlokbayErrorCurrencyApi', 'network' => 'BlokbayErrorNetwork');
		if (isset($map[$res['error']])) {
			return $fail($langs->trans($map[$res['error']]));
		}
		return $fail($res['status'] >= 200 && $res['status'] < 300 ? $langs->trans('BlokbayErrorAnswer') : $langs->trans('BlokbayErrorApi', $res['status'], dol_escape_htmltag($res['message'] ?: $res['error'])));
	}
	$p = $res['data'];
	$db->query('UPDATE '.$table." SET gp_id = '".$db->escape($p['id'])."', pay_url = '".$db->escape($p['url'])."', status = 'pending' WHERE rowid = ".$rowid);
	return array('ok' => true, 'url' => $p['url'], 'error' => '', 'paid' => false);
}

/**
 * Payment object from the API: id gp_ and payment page <configured API URL>/pay/<id>.
 *
 * @param array  $p  Payment
 * @param string $id Expected id
 * @return bool
 */
function blokbay_gw_valid_payment($p, $id)
{
	return is_array($p) && preg_match('/^gp_[a-z0-9]{6,40}$/', $id) && ($p['id'] ?? '') === $id
		&& ($p['url'] ?? '') === blokbay_api_base().'/pay/'.$id;
}

/**
 * User for the automatic actions (webhook, return page): the one chosen in the settings, otherwise the first active administrator.
 *
 * @param DoliDB $db Database
 * @return User|null
 */
function blokbay_action_user($db)
{
	global $conf;
	require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
	$u = new User($db);
	$uid = getDolGlobalInt('BLOKBAY_USER_ACCOUNT_FOR_ACTIONS');
	if (!$uid) {
		$r = $db->query('SELECT rowid FROM '.$db->prefix().'user WHERE admin = 1 AND statut = 1 AND entity IN (0, '.((int) $conf->entity).') ORDER BY rowid'.$db->plimit(1));
		if ($r && ($o = $db->fetch_object($r))) {
			$uid = (int) $o->rowid;
		}
	}
	if ($uid <= 0 || $u->fetch($uid) <= 0) {
		return null;
	}
	$u->loadRights();
	return $u;
}

/**
 * Apply a payment read again from the API (never data sent by the browser or the webhook body): paid registers the payment once,
 * expired closes the row (the customer can start a new payment from the same online payment link).
 *
 * @param DoliDB    $db    Database
 * @param array     $p     Payment from GET /api/v1/payments/<id>
 * @param User      $user  User for the actions
 * @param Translate $langs Translations
 * @return string paid, expired, pending, duplicate, unknown payment, retry
 */
function blokbay_gw_apply($db, $p, $user, $langs)
{
	global $conf;
	$id = (string) ($p['id'] ?? '');
	$status = (string) ($p['status'] ?? '');
	$table = $db->prefix().'blokbay_payment';
	$where = "gp_id = '".$db->escape($id)."' AND entity = ".((int) $conf->entity);
	if (!preg_match('/^gp_[a-z0-9]{6,40}$/', $id) || !blokbay_gw_row($db, $where)) {
		return 'unknown payment';
	}
	if ($status === 'pending') {
		return 'pending';
	}
	if ($status !== 'paid' && $status !== 'expired') {
		return 'ignored';
	}
	if (in_array($db->type, array('mysql', 'mysqli'), true)) {
		$db->query('SET SESSION innodb_lock_wait_timeout = 5');
	}
	$db->begin();
	if ($db->type === 'pgsql') {
		$db->query("SET LOCAL lock_timeout = '5s'");
	}
	$row = blokbay_gw_row($db, $where, true);
	if (!$row) {
		$db->rollback();
		return 'retry';
	}
	if ($status === 'expired') {
		if ($row->status !== 'pending') {
			$db->rollback();
			return 'duplicate';
		}
		$db->query('UPDATE '.$table." SET status = 'expired' WHERE rowid = ".((int) $row->rowid));
		$db->commit();
		return 'expired';
	}
	if ($row->status === 'paid') {
		$db->rollback();
		return 'duplicate';
	}
	$obj = blokbay_gw_load($db, $row->source, '', (int) $row->fk_object);
	$tx = substr(preg_replace('/[^0-9A-Za-z]/', '', (string) ($p['tx'] ?? '')), 0, 128);
	$note = $langs->transnoentitiesnoconv('BlokbayPaidNote', (string) ($p['amount'] ?? ''), (string) ($p['currency'] ?? ''), (string) ($p['coin'] ?? ''), (string) ($p['network'] ?? ''), $tx);
	$warning = '';
	if (!$obj) {
		$warning = 'object deleted';
	} elseif (($p['reference'] ?? '') !== substr('dolibarr:'.$row->source.':'.$row->ref, 0, 100)) {
		$warning = 'reference';
	} elseif (strtoupper((string) ($p['currency'] ?? '')) !== $row->currency || (string) ($p['amount'] ?? '') !== $row->amount) {
		$warning = 'amount';
	}
	$invoice = null;
	$paiementId = 0;
	if ($warning === '') {
		$r = blokbay_gw_target_invoice($db, $row->source, $obj, $user);
		$invoice = $r['invoice'];
		$warning = $r['warning'];
	}
	if ($warning === '' && $invoice) {
		list($currency, $mc) = blokbay_invoice_currency($invoice);
		$remain = (float) $invoice->getRemainToPay($mc ? 1 : 0);
		if (!empty($invoice->paye) || $remain <= 0) {
			$warning = 'already paid';
		} elseif ($currency !== $row->currency) {
			$warning = 'currency';
		} else {
			$bank = getDolGlobalInt('BLOKBAY_BANK_ACCOUNT');
			$amount = (float) price2num(min($remain, (float) price2num($row->amount, 'MT')), 'MT');
			$when = (string) ($p['paid_at'] ?? '');
			$paiement = new Paiement($db);
			$paiement->datepaye = ($when !== '' && ($ts = strtotime($when)) !== false) ? $ts : dol_now();
			if ($mc) {
				$paiement->multicurrency_amounts = array($invoice->id => $amount);
			} else {
				$paiement->amounts = array($invoice->id => $amount);
			}
			$paiement->multicurrency_code = array($invoice->id => (string) $invoice->multicurrency_code);
			$paiement->multicurrency_tx = array($invoice->id => (float) $invoice->multicurrency_tx);
			$paiement->paiementid = (int) dol_getIdFromCode($db, getDolGlobalString('BLOKBAY_PAYMENT_MODE', 'VIR'), 'c_paiement', 'code', 'id', 1);
			$paiement->paiementcode = getDolGlobalString('BLOKBAY_PAYMENT_MODE', 'VIR');
			$paiement->num_payment = dol_trunc($tx, 50, 'right', 'UTF-8', 1);
			$paiement->note_public = $note;
			$paiement->note_private = $note;
			$paiement->ext_payment_id = $id.($tx !== '' ? ':'.$tx : '');
			$paiement->ext_payment_site = 'Blokbay';
			// No blokbay_processing flag here: an open "Pay with Blokbay" invoice link of the same invoice is cancelled by the trigger.
			$paiementId = $paiement->create($user, 1);
			if ($paiementId > 0 && $bank > 0) {
				if ($paiement->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $bank, '', '') <= 0) {
					$paiementId = -1;
					$warning = $paiement->error;
				}
			} elseif ($paiementId > 0) {
				$warning = 'no bank account';
			}
			if ($paiementId <= 0) {
				$db->rollback();
				dol_syslog('Blokbay: unable to register the online payment '.$id.': '.$paiement->error.' '.implode(' ', (array) $paiement->errors).' '.$warning, LOG_ERR);
				return 'retry';
			}
		}
	}
	$db->query('UPDATE '.$table." SET status = 'paid', tx = '".$db->escape($tx)."', fk_paiement = ".($paiementId > 0 ? (int) $paiementId : 'NULL')
		.', fk_facture = '.($invoice ? (int) $invoice->id : 'NULL').' WHERE rowid = '.((int) $row->rowid));
	$db->commit();
	if ($warning !== '') {
		$note .= ' '.$langs->transnoentitiesnoconv('BlokbayPaidByHand', $warning);
		dol_syslog('Blokbay: online payment '.$id.' needs a check by hand: '.$warning, LOG_WARNING);
	}
	if ($invoice) {
		blokbay_event($db, $invoice, $user, $langs->transnoentitiesnoconv('BlokbayEventGwPaid', $invoice->ref), $note);
	} elseif ($obj && $row->source === 'invoice') {
		blokbay_event($db, $obj, $user, $langs->transnoentitiesnoconv('BlokbayEventGwPaid', $obj->ref), $note);
	}
	return 'paid';
}

/**
 * Invoice that receives the payment: the invoice itself, or for an order the invoice created from the order (an invoice already
 * linked to the order and not paid yet is used instead of creating a second one).
 *
 * @param DoliDB           $db     Database
 * @param string           $source invoice or order
 * @param Facture|Commande $obj    Object
 * @param User             $user   User
 * @return array{invoice:Facture|null,warning:string}
 */
function blokbay_gw_target_invoice($db, $source, $obj, $user)
{
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
	if ($source === 'invoice') {
		return array('invoice' => $obj, 'warning' => '');
	}
	if (!isModEnabled('invoice') && !isModEnabled('facture')) {
		return array('invoice' => null, 'warning' => 'invoices module disabled');
	}
	$obj->fetchObjectLinked(null, '', null, 'facture');
	foreach ((array) ($obj->linkedObjects['facture'] ?? array()) as $linked) {
		if ((int) $linked->status === Facture::STATUS_VALIDATED && empty($linked->paye)) {
			return array('invoice' => $linked, 'warning' => '');
		}
	}
	if (!empty($obj->billed)) {
		return array('invoice' => null, 'warning' => 'order already billed');
	}
	$invoice = new Facture($db);
	if ($invoice->createFromOrder($obj, $user) <= 0) {
		return array('invoice' => null, 'warning' => 'invoice not created from the order: '.$invoice->error);
	}
	$obj->classifyBilled($user);
	if ($invoice->validate($user) <= 0) {
		return array('invoice' => null, 'warning' => 'invoice '.$invoice->ref.' not validated: '.$invoice->error);
	}
	$invoice->fetch($invoice->id);
	return array('invoice' => $invoice, 'warning' => '');
}
