USE licensing_db;

CREATE TABLE IF NOT EXISTS licenses (
    license_key VARCHAR(100) PRIMARY KEY,
    service_id INT(11),
    status VARCHAR(20),
    valid_domain TEXT,
    valid_ip TEXT,
    support_updates VARCHAR(20),
    raw_xml LONGTEXT,
    last_sync DATETIME
);
