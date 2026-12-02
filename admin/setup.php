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
 * \file    admin/setup.php
 * \ingroup blokbay
 * \brief   Settings of the Blokbay module: "Connect with Blokbay" (one click), status panel, bank account and the API keys by hand
 *          (Advanced settings).
 */

$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
	$res = @include $_SERVER['CONTEXT_DOCUMENT_ROOT'].'/main.inc.php';
}
if (!$res && file_exists(__DIR__.'/../../main.inc.php')) {
	$res = @include __DIR__.'/../../main.inc.php';
}
if (!$res && file_exists(__DIR__.'/../../../main.inc.php')) {
	$res = @include __DIR__.'/../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/security2.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once __DIR__.'/../lib/blokbay.lib.php';
require_once __DIR__.'/../lib/blokbay_gateway.lib.php';
require_once __DIR__.'/../lib/blokbay_connect.lib.php';

$langs->loadLangs(array('admin', 'banks', 'bills', 'blokbay@blokbay'));

if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$form = new Form($db);
$error = 0;

// Online payment page: links that cannot be guessed. Dolibarr adds a key to the online payment links when PAYMENT_SECURITY_TOKEN is
// set (normally in the settings of the Stripe or PayPal modules); without one, it is created here once.
if (!getDolGlobalString('PAYMENT_SECURITY_TOKEN')) {
	dolibarr_set_const($db, 'PAYMENT_SECURITY_TOKEN', getRandomPassword(true), 'chaine', 0, '', $conf->entity);
}

// Update from 1.0.0: the table of the online payments is created by enabling the module again (same as Dolibarr does).
if (!blokbay_gw_table_ok($db)) {
	require_once __DIR__.'/../core/modules/modBlokbay.class.php';
	$mod = new modBlokbay($db);
	if ($mod->init() > 0) {
		setEventMessages($langs->trans('BlokbayTablesUpdated'), null, 'mesgs');
	}
}

// One-click connection ("Connect with Blokbay" and "start with just a wallet"). Administrators only (checked above) and, for the start and
// the wallet-only form, the Dolibarr CSRF token. The return from Blokbay is a GET without token: it is accepted only with the
// one-time random state saved in the session of this administrator (deleted before the check, 30 minutes).
$connect = new BlokbayConnect(blokbay_api_base(), (string) $langs->defaultlang);
$sitePart = parse_url(blokbay_webhook_url());
$siteHost = $sitePart['host'].(empty($sitePart['port']) ? '' : ':'.$sitePart['port']);
$siteUrl = $sitePart['scheme'].'://'.$siteHost;
$tokenOk = GETPOST('token', 'alphanohtml') !== '' && hash_equals((string) currentToken(), (string) GETPOST('token', 'alphanohtml'));
$connectBack = function ($result) {
	header('Location: '.$_SERVER['PHP_SELF'].'?blokbay_result='.rawurlencode($result));
	exit;
};
$connectSave = function ($keys, $via) use ($db, $conf) {
	dolibarr_set_const($db, 'BLOKBAY_SECRET_KEY', $keys['secret_key'], 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'BLOKBAY_WEBHOOK_SECRET', $keys['webhook_secret'], 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'BLOKBAY_CONNECTED', json_encode(array('email' => $keys['email'], 'via' => $via, 'time' => time())), 'chaine', 0, '', $conf->entity);
	dolibarr_del_const($db, 'BLOKBAY_WEBHOOK_SEEN', $conf->entity);
};
if ($action === 'connectstart' && $tokenOk) {
	$state = BlokbayConnect::newState() + array('user' => (int) $user->id);
	$_SESSION['blokbay_connect'] = $state;
	header('Location: '.$connect->connectUrl(array(
		'site' => $siteUrl,
		'return' => dol_buildpath('/blokbay/admin/setup.php', 3).'?blokbay_connect=return',
		'webhook' => blokbay_webhook_url(),
		'platform' => 'dolibarr',
		'state' => $state['state'],
		'verifier' => $state['verifier'],
	)));
	exit;
}
if (GETPOST('blokbay_connect', 'aZ09') === 'return' && $_SERVER['REQUEST_METHOD'] === 'GET') {
	$savedState = isset($_SESSION['blokbay_connect']) ? $_SESSION['blokbay_connect'] : null;
	unset($_SESSION['blokbay_connect']);
	if (is_array($savedState) && (int) (isset($savedState['user']) ? $savedState['user'] : 0) !== (int) $user->id) {
		$savedState = null;
	}
	$check = BlokbayConnect::checkReturn($savedState, GETPOST('state', 'alphanohtml'), GETPOST('code', 'alphanohtml'), GETPOST('error', 'alphanohtml'));
	if ($check !== 'ok') {
		$connectBack($check);
	}
	$res = $connect->token(GETPOST('code', 'alphanohtml'), (string) $savedState['verifier']);
	if (empty($res['secret_key'])) {
		$connectBack('failed');
	}
	$connectSave($res, 'connect');
	$connectBack('connected');
}
if ($action === 'connectexpress' && $tokenOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$res = $connect->express(array(
		'site' => $siteUrl,
		'email' => trim(GETPOST('blokbay_email', 'alphanohtml')),
		'wallet' => trim(GETPOST('blokbay_wallet', 'alphanohtml')),
		'platform' => 'dolibarr',
		'webhook' => blokbay_webhook_url(),
	));
	if (empty($res['secret_key'])) {
		$connectBack(isset($res['error']) ? $res['error'] : 'failed');
	}
	$connectSave($res, 'express');
	$connectBack('activated');
}
if ($action === 'connectstart' || $action === 'connectexpress') {
	$connectBack('state'); // no valid CSRF token: nothing is started
}

if ($action === 'save' && $tokenOk) {
	$apiUrl = trim(GETPOST('BLOKBAY_API_URL', 'alphanohtml'));
	$key = trim(GETPOST('BLOKBAY_SECRET_KEY', 'password'));
	$whsec = trim(GETPOST('BLOKBAY_WEBHOOK_SECRET', 'password'));
	if ($apiUrl === '') {
		$apiUrl = 'https://blokbay.com';
	}
	if (!preg_match('~^https?://[^\s/?#]+(:\d+)?(/[^\s?#]*)?$~i', $apiUrl)) {
		setEventMessages($langs->trans('BlokbayErrorApiUrl'), null, 'errors');
		$error++;
	}
	if ($key !== '' && !preg_match('/^sk_live_[A-Za-z0-9]{24,64}$/', $key)) {
		setEventMessages($langs->trans('BlokbayErrorKeyFormat'), null, 'errors');
		$error++;
	}
	if ($whsec !== '' && !preg_match('/^whsec_[A-Za-z0-9_-]{16,200}$/', $whsec)) {
		setEventMessages($langs->trans('BlokbayErrorSecretFormat'), null, 'errors');
		$error++;
	}
	if (!$error) {
		dolibarr_set_const($db, 'BLOKBAY_API_URL', rtrim($apiUrl, '/'), 'chaine', 0, '', $conf->entity);
		if ($key !== '') {
			dolibarr_set_const($db, 'BLOKBAY_SECRET_KEY', $key, 'chaine', 0, '', $conf->entity);
		}
		if ($whsec !== '') {
			dolibarr_set_const($db, 'BLOKBAY_WEBHOOK_SECRET', $whsec, 'chaine', 0, '', $conf->entity);
		}
		dolibarr_set_const($db, 'BLOKBAY_BANK_ACCOUNT', (string) GETPOSTINT('BLOKBAY_BANK_ACCOUNT'), 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'BLOKBAY_PAYMENT_MODE', GETPOST('BLOKBAY_PAYMENT_MODE', 'aZ09') ?: 'VIR', 'chaine', 0, '', $conf->entity);
		$uid = GETPOSTINT('BLOKBAY_USER_ACCOUNT_FOR_ACTIONS');
		dolibarr_set_const($db, 'BLOKBAY_USER_ACCOUNT_FOR_ACTIONS', (string) ($uid > 0 ? $uid : $user->id), 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'BLOKBAY_ADD_TO_PDF', GETPOSTINT('BLOKBAY_ADD_TO_PDF') ? '1' : '0', 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'BLOKBAY_ADD_TO_EMAIL', GETPOSTINT('BLOKBAY_ADD_TO_EMAIL') ? '1' : '0', 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'BLOKBAY_ONLINE_PAYMENT', GETPOSTINT('BLOKBAY_ONLINE_PAYMENT') ? '1' : '0', 'chaine', 0, '', $conf->entity);
		setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}
}
if ($action === 'test' && $tokenOk) {
	$r = blokbay_request('GET', '/api/v1/invoices?external_ref='.rawurlencode('dolibarr:connection-test'));
	if ($r['status'] === 200) {
		setEventMessages($langs->trans('BlokbayTestOk'), null, 'mesgs');
	} elseif ($r['status'] === 401) {
		setEventMessages($langs->trans('BlokbayErrorKey'), null, 'errors');
	} else {
		setEventMessages($langs->trans('BlokbayErrorApi', $r['status'], dol_escape_htmltag($r['message'] ?: $r['error'])), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

$saved = function ($value, $prefixLen) use ($langs) {
	if ($value === '') {
		return '<span class="opacitymedium">'.dol_escape_htmltag($langs->trans('BlokbayNotSaved')).'</span>';
	}
	return '<span class="badge badge-status4" id="'.($prefixLen === 8 ? 'blokbay-key-saved' : 'blokbay-secret-saved').'">'.dol_escape_htmltag($langs->trans('BlokbaySavedEnding', substr($value, -4))).'</span>';
};

llxHeader('', $langs->trans('BlokbaySetup'), '', '', 0, 0, '', '', '', 'mod-blokbay page-admin-setup');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($langs->trans('BlokbaySetup'), $linkback, 'blokbay@blokbay');

// Server switch of the connection (kept in the session: 6 hours when on, 15 minutes when off or unreachable).
$cached = isset($_SESSION['blokbay_connect_status']) ? $_SESSION['blokbay_connect_status'] : null;
if (is_array($cached) && isset($cached['base'], $cached['t']) && $cached['base'] === $connect->base() && (int) $cached['t'] > time() - (!empty($cached['connect']) ? 21600 : 900)) {
	$cstatus = $cached;
} else {
	$cstatus = $connect->status() + array('base' => $connect->base(), 't' => time());
	$_SESSION['blokbay_connect_status'] = $cstatus;
}
$startUrl = $_SERVER['PHP_SELF'].'?action=connectstart&token='.newToken();
$sk = blokbay_secret_key();
if ($sk !== '') {
	$acc = $connect->account($sk);
	if (isset($acc['_code']) && 200 === (int) $acc['_code']) {
		dolibarr_set_const($db, 'BLOKBAY_COINS', json_encode(BlokbayConnect::coins($acc)), 'chaine', 0, '', $conf->entity);
	}
	print $connect->statusPanel($acc, (int) getDolGlobalString('BLOKBAY_WEBHOOK_SEEN'), $siteHost, !empty($cstatus['connect']) ? $startUrl : $connect->base().'/dashboard/gateway#keys');
}
$info = json_decode(getDolGlobalString('BLOKBAY_CONNECTED'), true);
$resultCode = GETPOST('blokbay_result', 'aZ09');
print $connect->box($sk !== '', (is_array($info) && !empty($info['email'])) ? (string) $info['email'] : '', $cstatus, $startUrl, array(
	'action' => $_SERVER['PHP_SELF'],
	'fields' => '<input type="hidden" name="token" value="'.dol_escape_htmltag(newToken()).'"><input type="hidden" name="action" value="connectexpress">',
	'email' => (string) $user->email,
), preg_match('/^[a-z_]{1,20}$/', $resultCode) ? $resultCode : '');
list($advancedTitle, $advancedNote) = $connect->advanced();

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" autocomplete="off">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td class="titlefieldcreate">'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';

print '<tr class="oddeven"><td class="fieldrequired">'.$langs->trans('BlokbayBankAccount').'</td><td>';
print $form->select_comptes(getDolGlobalInt('BLOKBAY_BANK_ACCOUNT'), 'BLOKBAY_BANK_ACCOUNT', 0, '', 1, '', 1, 'minwidth300', 1);
print '<br><span class="opacitymedium small">'.$langs->trans('BlokbayBankAccountHelp').'</span></td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('BlokbayPaymentMode').'</td><td>';
print $form->select_types_paiements(getDolGlobalString('BLOKBAY_PAYMENT_MODE', 'VIR'), 'BLOKBAY_PAYMENT_MODE', 'CRDT', 2, 0, 1, 0, 1, 'minwidth200', 1);
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('BlokbayUserForActions').'</td><td>';
print $form->select_dolusers(getDolGlobalInt('BLOKBAY_USER_ACCOUNT_FOR_ACTIONS', $user->id), 'BLOKBAY_USER_ACCOUNT_FOR_ACTIONS', 0, null, 0, '', '', '0', 0, 0, '', 0, '', 'minwidth200');
print '<br><span class="opacitymedium small">'.$langs->trans('BlokbayUserForActionsHelp').'</span></td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('BlokbayAddToPdf').'</td><td>'.$form->selectyesno('BLOKBAY_ADD_TO_PDF', getDolGlobalInt('BLOKBAY_ADD_TO_PDF', 1), 1).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BlokbayAddToEmail').'</td><td>'.$form->selectyesno('BLOKBAY_ADD_TO_EMAIL', getDolGlobalInt('BLOKBAY_ADD_TO_EMAIL', 1), 1);
print '<br><span class="opacitymedium small">'.$langs->trans('BlokbaySubstitutionHelp').'</span></td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('BlokbayOnlinePayment').'</td><td>'.$form->selectyesno('BLOKBAY_ONLINE_PAYMENT', getDolGlobalInt('BLOKBAY_ONLINE_PAYMENT', 1), 1);
print '<br><span class="opacitymedium small">'.$langs->trans('BlokbayOnlinePaymentHelp').'</span></td></tr>';

// Advanced settings: the API keys by hand (filled in automatically by the connection).
print '<tr class="liste_titre" id="blokbay-advanced"><td colspan="2">'.dol_escape_htmltag($advancedTitle).'<br><span class="opacitymedium small">'.dol_escape_htmltag($advancedNote).'</span></td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('BlokbayApiUrl').'</td><td><input type="url" class="minwidth300" name="BLOKBAY_API_URL" value="'.dol_escape_htmltag(blokbay_api_base()).'"><br><span class="opacitymedium small">'.$langs->trans('BlokbayApiUrlHelp').'</span></td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('BlokbaySecretKey').'</td><td><input type="password" class="minwidth300" name="BLOKBAY_SECRET_KEY" value="" placeholder="sk_live_..." autocomplete="new-password"> '.$saved(blokbay_secret_key(), 8);
print '<br><span class="opacitymedium small">'.$langs->trans('BlokbaySecretKeyHelp').'</span></td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('BlokbayWebhookSecret').'</td><td><input type="password" class="minwidth300" name="BLOKBAY_WEBHOOK_SECRET" value="" placeholder="whsec_..." autocomplete="new-password"> '.$saved(trim(getDolGlobalString('BLOKBAY_WEBHOOK_SECRET')), 6);
print '<br><span class="opacitymedium small">'.$langs->trans('BlokbayWebhookSecretHelp').'</span></td></tr>';

$hook = blokbay_webhook_url();
print '<tr class="oddeven"><td>'.$langs->trans('BlokbayWebhookUrl').'</td><td><input type="text" class="minwidth500" id="blokbay-webhook-url" readonly value="'.dol_escape_htmltag($hook).'" onclick="this.select()"> '.showValueWithClipboardCPButton($hook, 0, 'none');
print '<br><span class="opacitymedium small">'.$langs->trans('BlokbayWebhookUrlHelp').'</span></td></tr>';

print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('Save')).'"></div>';
print '</form>';

if (blokbay_is_configured()) {
	print '<br><div class="center"><a class="butAction" id="blokbay-test" href="'.$_SERVER['PHP_SELF'].'?action=test&token='.newToken().'">'.$langs->trans('BlokbayTestConnection').'</a></div>';
}
print '<br><span class="opacitymedium">'.$langs->trans('BlokbayDocs').' <a href="https://blokbay.com/docs/api#invoices" target="_blank" rel="noopener">https://blokbay.com/docs/api#invoices</a></span>';

llxFooter();
$db->close();
