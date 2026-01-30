-- Loung360 Bulk Order Assignment System
-- MySQL 8+ / InnoDB

CREATE DATABASE IF NOT EXISTS loung360
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_0900_ai_ci;

USE loung360;

-- Orders created by OMS. We assign only status=NEW/UNASSIGNED.
CREATE TABLE IF NOT EXISTS orders (
  order_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_date DATETIME NOT NULL,
  delivery_location VARCHAR(64) NOT NULL, -- e.g. "CITYZONE_A"
  order_value DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  status VARCHAR(16) NOT NULL DEFAULT 'NEW', -- NEW, ASSIGNED, UNASSIGNED
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (order_id),
  CONSTRAINT chk_orders_status CHECK (status IN ('NEW','ASSIGNED','UNASSIGNED'))
) ENGINE=InnoDB;

-- Couriers / agents that can deliver in one or more locations.
CREATE TABLE IF NOT EXISTS couriers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(128) NOT NULL,
  daily_capacity INT UNSIGNED NOT NULL DEFAULT 0,
  current_assigned_count INT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_couriers_active (is_active),
  KEY idx_couriers_capacity (is_active, daily_capacity, current_assigned_count)
) ENGINE=InnoDB;

-- Normalized serviceable locations (many-to-many)
CREATE TABLE IF NOT EXISTS courier_locations (
  courier_id BIGINT UNSIGNED NOT NULL,
  location VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (courier_id, location),
  KEY idx_courier_locations_location (location, courier_id),
  CONSTRAINT fk_courier_locations_courier
    FOREIGN KEY (courier_id) REFERENCES couriers(id)
    ON DELETE CASCADE
) ENGINE=InnoDB;

-- Assignment run metadata (auditable bulk jobs)
CREATE TABLE IF NOT EXISTS assignment_runs (
  run_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  requested_by VARCHAR(128) NULL,
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status VARCHAR(16) NOT NULL DEFAULT 'RUNNING', -- RUNNING, COMPLETED, FAILED
  location_filter VARCHAR(64) NULL,
  requested_limit INT UNSIGNED NULL,
  assigned_count INT UNSIGNED NOT NULL DEFAULT 0,
  unassigned_count INT UNSIGNED NOT NULL DEFAULT 0,
  error_message VARCHAR(1024) NULL,
  completed_at DATETIME NULL,
  PRIMARY KEY (run_id),
  KEY idx_assignment_runs_requested_at (requested_at),
  KEY idx_assignment_runs_status (status, requested_at),
  CONSTRAINT chk_assignment_runs_status CHECK (status IN ('RUNNING','COMPLETED','FAILED'))
) ENGINE=InnoDB;

-- Actual assignment records (immutable audit). We also enforce one assignment per order.
CREATE TABLE IF NOT EXISTS order_assignments (
  assignment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  courier_id BIGINT UNSIGNED NOT NULL,
  assignment_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (assignment_id),
  UNIQUE KEY uq_order_assignments_order (order_id),
  KEY idx_order_assignments_run (run_id),
  KEY idx_order_assignments_courier (courier_id, assignment_date),
  CONSTRAINT fk_order_assignments_run
    FOREIGN KEY (run_id) REFERENCES assignment_runs(run_id)
    ON DELETE CASCADE,
  CONSTRAINT fk_order_assignments_order
    FOREIGN KEY (order_id) REFERENCES orders(order_id)
    ON DELETE RESTRICT,
  CONSTRAINT fk_order_assignments_courier
    FOREIGN KEY (courier_id) REFERENCES couriers(id)
    ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Failures captured per run/order (for partial assignment transparency)
CREATE TABLE IF NOT EXISTS assignment_failures (
  failure_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  reason_code VARCHAR(64) NOT NULL, -- e.g. NO_COURIER, CAPACITY_EXHAUSTED, INTERNAL_ERROR
  message VARCHAR(1024) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (failure_id),
  KEY idx_assignment_failures_run (run_id),
  KEY idx_assignment_failures_order (order_id),
  CONSTRAINT fk_assignment_failures_run
    FOREIGN KEY (run_id) REFERENCES assignment_runs(run_id)
    ON DELETE CASCADE,
  CONSTRAINT fk_assignment_failures_order
    FOREIGN KEY (order_id) REFERENCES orders(order_id)
    ON DELETE CASCADE
) ENGINE=InnoDB;

-- High-signal performance indexes:
-- 1) Unassigned orders queries: by status, location, order_date pagination
CREATE INDEX idx_orders_status_location_date
  ON orders (status, delivery_location, order_date, order_id);

-- 2) New/unassigned fetch without location filter
CREATE INDEX idx_orders_status_date
  ON orders (status, order_date, order_id);

