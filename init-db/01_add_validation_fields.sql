ALTER TABLE licenses ADD COLUMN IF NOT EXISTS local_valid_domain TEXT;
ALTER TABLE licenses ADD COLUMN IF NOT EXISTS local_valid_ip TEXT;
ALTER TABLE licenses ADD COLUMN IF NOT EXISTS local_valid_directory TEXT;
ALTER TABLE licenses ADD COLUMN IF NOT EXISTS local_status VARCHAR(50) DEFAULT 'Active';
