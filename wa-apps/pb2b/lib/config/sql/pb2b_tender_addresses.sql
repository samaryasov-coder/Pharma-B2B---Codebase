CREATE TABLE IF NOT EXISTS pb2b_address (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type VARCHAR(32) NOT NULL,
    entity_id INT NOT NULL,
    postal_code VARCHAR(20) NULL DEFAULT NULL,
    country VARCHAR(100) NULL DEFAULT NULL,
    region VARCHAR(255) NULL DEFAULT NULL,
    locality VARCHAR(255) NULL DEFAULT NULL,
    street VARCHAR(255) NULL DEFAULT NULL,
    house VARCHAR(50) NULL DEFAULT NULL,
    building VARCHAR(50) NULL DEFAULT NULL,
    office VARCHAR(50) NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY ix_address_entity (entity_type, entity_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE pb2b_tender
    ADD COLUMN IF NOT EXISTS primary_address_id INT UNSIGNED NULL DEFAULT NULL AFTER delivery_terms;
