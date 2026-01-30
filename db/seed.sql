USE loung360;

-- Sample couriers
INSERT INTO couriers (name, daily_capacity, current_assigned_count, is_active)
VALUES
  ('Courier A', 10, 0, 1),
  ('Courier B', 5, 0, 1),
  ('Courier C', 8, 0, 1);

-- Serviceable locations
INSERT INTO courier_locations (courier_id, location)
VALUES
  (1, 'CITYZONE_A'),
  (1, 'CITYZONE_B'),
  (2, 'CITYZONE_A'),
  (3, 'CITYZONE_B');

-- Sample orders
INSERT INTO orders (order_date, delivery_location, order_value, status)
VALUES
  (NOW(), 'CITYZONE_A', 120.50, 'NEW'),
  (NOW(), 'CITYZONE_A', 75.00, 'NEW'),
  (NOW(), 'CITYZONE_B', 200.00, 'NEW'),
  (NOW(), 'CITYZONE_B', 15.00, 'NEW'),
  (NOW(), 'CITYZONE_C', 60.00, 'NEW'); -- no courier => should become UNASSIGNED with NO_COURIER

