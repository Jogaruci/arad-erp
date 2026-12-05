-- Manufacturer numbers of the old system. Several numbers can point to one
-- manufacturer (the old system had duplicates such as "Xnrusemi" / "XNRUsemi").
CREATE TABLE inv_manufacturer_legacy_ids (
    legacy_id       text   PRIMARY KEY,
    manufacturer_id bigint NOT NULL REFERENCES inv_manufacturers (id) ON DELETE CASCADE
);
CREATE INDEX inv_manufacturer_legacy_ids_manufacturer ON inv_manufacturer_legacy_ids (manufacturer_id);
CREATE TRIGGER inv_manufacturer_legacy_ids_audit AFTER INSERT OR UPDATE OR DELETE ON inv_manufacturer_legacy_ids FOR EACH ROW EXECUTE FUNCTION erp_audit();

INSERT INTO inv_manufacturer_legacy_ids (legacy_id, manufacturer_id)
SELECT legacy_id, id FROM inv_manufacturers WHERE legacy_id IS NOT NULL;
