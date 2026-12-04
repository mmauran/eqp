-- Phase 1. Idempotent: safe to run on every start. Datetimes are UTC.
CREATE TABLE IF NOT EXISTS wards (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL UNIQUE COLLATE NOCASE
);
CREATE TABLE IF NOT EXISTS categories (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL UNIQUE COLLATE NOCASE
);
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL,
    username TEXT NOT NULL UNIQUE COLLATE NOCASE,
    email TEXT UNIQUE COLLATE NOCASE,    -- optional; for reminders
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('admin','store','biomed','ward')),
    ward_id INTEGER REFERENCES wards(id),
    active INTEGER NOT NULL DEFAULT 1,
    failed_logins INTEGER NOT NULL DEFAULT 0,
    locked_until TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (role <> 'ward' OR ward_id IS NOT NULL)
);
CREATE TABLE IF NOT EXISTS equipment (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL,
    category_id INTEGER NOT NULL REFERENCES categories(id),
    make TEXT NOT NULL DEFAULT '',
    model TEXT NOT NULL DEFAULT '',
    serial_number TEXT NOT NULL DEFAULT '',
    asset_number TEXT NOT NULL UNIQUE COLLATE NOCASE,
    ward_id INTEGER NOT NULL REFERENCES wards(id),
    purchase_date TEXT,
    status TEXT NOT NULL CHECK (status IN ('in_service','under_repair','out_of_service','retired')),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS equipment_ward ON equipment(ward_id);
CREATE TABLE IF NOT EXISTS equipment_history (
    id INTEGER PRIMARY KEY,
    equipment_id INTEGER NOT NULL REFERENCES equipment(id),
    event TEXT NOT NULL,           -- registered | transfer | status | edited
    detail TEXT NOT NULL,          -- human readable, frozen at the time of the event
    note TEXT NOT NULL DEFAULT '',
    user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS audit_log (
    id INTEGER PRIMARY KEY,
    user_id INTEGER REFERENCES users(id),
    action TEXT NOT NULL,
    entity TEXT NOT NULL,
    entity_id INTEGER,
    changes TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Phase 2: spare parts. quantity only changes together with a part_movements row.
CREATE TABLE IF NOT EXISTS parts (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL,
    part_number TEXT NOT NULL UNIQUE COLLATE NOCASE,
    location TEXT NOT NULL DEFAULT '',
    quantity INTEGER NOT NULL DEFAULT 0 CHECK (quantity >= 0),
    min_quantity INTEGER NOT NULL DEFAULT 0 CHECK (min_quantity >= 0),
    active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
-- Compatibility is by equipment make + model, so one link covers every unit of that model.
CREATE TABLE IF NOT EXISTS part_models (
    part_id INTEGER NOT NULL REFERENCES parts(id),
    make TEXT NOT NULL COLLATE NOCASE,
    model TEXT NOT NULL COLLATE NOCASE,
    PRIMARY KEY (part_id, make, model)
);
CREATE TABLE IF NOT EXISTS part_movements (
    id INTEGER PRIMARY KEY,
    part_id INTEGER NOT NULL REFERENCES parts(id),
    type TEXT NOT NULL CHECK (type IN ('receipt','issue','use','adjustment')),
    change INTEGER NOT NULL,
    balance INTEGER NOT NULL,
    ward_id INTEGER REFERENCES wards(id),
    equipment_id INTEGER REFERENCES equipment(id),
    note TEXT NOT NULL DEFAULT '',
    user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS part_movements_part ON part_movements(part_id);

-- Phase 3: maintenance and calibration. Dates are local calendar dates (YYYY-MM-DD).
CREATE TABLE IF NOT EXISTS maintenance_plans (
    equipment_id INTEGER NOT NULL REFERENCES equipment(id),
    type TEXT NOT NULL CHECK (type IN ('service','calibration')),
    interval_months INTEGER NOT NULL CHECK (interval_months BETWEEN 1 AND 120),
    next_due TEXT NOT NULL,
    PRIMARY KEY (equipment_id, type)
);
CREATE TABLE IF NOT EXISTS maintenance_records (
    id INTEGER PRIMARY KEY,
    equipment_id INTEGER NOT NULL REFERENCES equipment(id),
    type TEXT NOT NULL CHECK (type IN ('service','calibration')),
    done_on TEXT NOT NULL,
    performed_by TEXT NOT NULL,
    result TEXT NOT NULL CHECK (result IN ('passed','remarks','failed')),
    work TEXT NOT NULL,
    next_due TEXT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS maintenance_records_equipment ON maintenance_records(equipment_id);
CREATE TABLE IF NOT EXISTS maintenance_parts (
    record_id INTEGER NOT NULL REFERENCES maintenance_records(id),
    part_id INTEGER NOT NULL REFERENCES parts(id),
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    PRIMARY KEY (record_id, part_id)
);
CREATE TABLE IF NOT EXISTS app_settings (
    name TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

-- Phase 4: warranties and service contracts. One contract may cover several items.
CREATE TABLE IF NOT EXISTS contracts (
    id INTEGER PRIMARY KEY,
    type TEXT NOT NULL CHECK (type IN ('warranty','service')),
    vendor TEXT NOT NULL,
    reference TEXT NOT NULL DEFAULT '',
    start_date TEXT NOT NULL,
    expiry_date TEXT NOT NULL CHECK (expiry_date >= start_date),
    cost_cents INTEGER CHECK (cost_cents >= 0),
    notes TEXT NOT NULL DEFAULT '',
    closed INTEGER NOT NULL DEFAULT 0,   -- renewed or ended: no more alerts
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS contract_equipment (
    contract_id INTEGER NOT NULL REFERENCES contracts(id),
    equipment_id INTEGER NOT NULL REFERENCES equipment(id),
    PRIMARY KEY (contract_id, equipment_id)
);
CREATE INDEX IF NOT EXISTS contract_equipment_item ON contract_equipment(equipment_id);
