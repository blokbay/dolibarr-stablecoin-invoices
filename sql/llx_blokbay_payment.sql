-- Copyright (C) 2026 Blokbay <mail@blokbay.com>
-- License GPL-3.0-or-later (https://www.gnu.org/licenses/gpl-3.0.html)
--
-- One row per Blokbay payment started from the Dolibarr online payment page (customer invoice or sales order).

CREATE TABLE llx_blokbay_payment(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	source varchar(16) NOT NULL,
	fk_object integer NOT NULL,
	ref varchar(128),
	gp_id varchar(64),
	pay_url varchar(255),
	amount varchar(32),
	currency varchar(3),
	status varchar(16),
	attempt integer DEFAULT 0 NOT NULL,
	fk_facture integer,
	fk_paiement integer,
	tx varchar(128),
	date_creation datetime,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
