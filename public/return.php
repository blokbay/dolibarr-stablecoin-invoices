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
 * \file    public/return.php
 * \ingroup blokbay
 * \brief   Return page of the Blokbay payment page ("Pay in crypto" on the online payment page). The payment is read from the API at
 *          once, so the invoice or the order is paid even if the webhook has not arrived yet; nothing sent by the browser changes
 *          Dolibarr. Then the customer goes back to the Dolibarr online payment page, which shows the result.
 */

if (!defined('NOLOGIN')) {
	define('NOLOGIN', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOIPCHECK')) {
	define('NOIPCHECK', '1');
}
if (!defined('NOBROWSERNOTIF')) {
	define('NOBROWSERNOTIF', '1');
}
if (!defined('NOSESSION')) {
	define('NOSESSION', '1');
}
if (!defined('USESUFFIXINLOG')) {
	define('USESUFFIXINLOG', '_blokbay');
}
$entity = (!empty($_GET['entity']) ? (int) $_GET['entity'] : 1);
if ($entity > 0) {
	define('DOLENTITY', $entity);
}

$res = 0;
if (!$res && file_exists(__DIR__.'/../../main.inc.php')) {
	$res = @include __DIR__.'/../../main.inc.php';
}
if (!$res && file_exists(__DIR__.'/../../../main.inc.php')) {
	$res = @include __DIR__.'/../../../main.inc.php';
}
if (!$res) {
	http_response_code(500);
	die('Include of main fails');
}
require_once DOL_DOCUMENT_ROOT.'/core/lib/payments.lib.php';
require_once __DIR__.'/../lib/blokbay_gateway.lib.php';

$id = GETPOSTINT('id');
$key = GETPOST('k', 'aZ09');
if (!isModEnabled('blokbay') || $id <= 0 || !hash_equals(blokbay_gw_token($id), (string) $key)) {
	http_response_code(404);
	header('Content-Type: text/plain; charset=utf-8');
	print 'Not found';
	exit;
}
$row = blokbay_gw_row($db, 'rowid = '.((int) $id).' AND entity = '.((int) $conf->entity));
if (!$row) {
	http_response_code(404);
	header('Content-Type: text/plain; charset=utf-8');
	print 'Not found';
	exit;
}
$state = GETPOSTINT('cancel') ? 'cancel' : 'pending';
if ($row->status === 'paid') {
	$state = 'paid';
} elseif ($row->gp_id) {
	$fresh = blokbay_request('GET', '/api/v1/payments/'.rawurlencode($row->gp_id));
	$status = $fresh['data']['status'] ?? '';
	if ($fresh['status'] === 200 && ($fresh['data']['id'] ?? '') === $row->gp_id && $status === 'paid') {
		$user = blokbay_action_user($db);
		if ($user) {
			$langs->loadLangs(array('main', 'bills', 'banks', 'blokbay@blokbay'));
			blokbay_gw_apply($db, $fresh['data'], $user, $langs);
		}
		$state = 'paid';
	}
}
$url = getOnlinePaymentUrl(0, $row->source, $row->ref);
if ((int) $conf->entity > 1 && strpos($url, 'entity=') === false) {
	$url .= '&entity='.((int) $conf->entity);
}
header('Location: '.$url.($state === 'paid' ? '' : '&blokbay_status='.$state));
exit;
