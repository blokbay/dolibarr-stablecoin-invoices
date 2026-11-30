-- Copyright (C) 2026 Blokbay <mail@blokbay.com>
-- License GPL-3.0-or-later (https://www.gnu.org/licenses/gpl-3.0.html)

ALTER TABLE llx_blokbay_payment ADD UNIQUE INDEX uk_blokbay_payment_gp (gp_id);
ALTER TABLE llx_blokbay_payment ADD INDEX idx_blokbay_payment_object (entity, source, fk_object);
