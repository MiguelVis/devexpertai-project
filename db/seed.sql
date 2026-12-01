-- Seed data for the sample hotel (feature db-seed-data). Source of truth: docs/seed-data.md.
-- Supported command, from the repo root after db/schema.sql: php db/seed.php
-- The runner applies this file in one transaction and then stores each technician's
-- password_hash() computed from config/config.php (seed.technician_passwords).
-- Applying this file directly with the mysql client loads the reference data only: every
-- users.password_hash is the placeholder '!' (not a valid hash), so nobody can log in.
-- This file holds no password and no real hash. It names no database and never writes the
-- statuses or priorities lookup rows (only db/schema.sql does).
-- Ids are explicit so the data is deterministic. Priority ids: 1 LOW, 2 MEDIUM, 3 HIGH.
-- Format: full-line comments only, each statement ends with a semicolon at the end of a line,
-- no semicolon inside comments or string literals.

SET NAMES utf8mb4;

INSERT INTO location_types (id, name) VALUES
    (1, 'Habitación'),
    (2, 'Zona común'),
    (3, 'Establecimiento');

-- Rooms 101-120, 201-220, 301-320 (named by number only), then the common areas and the hotel.
INSERT INTO locations (id, name, location_type_id) VALUES
    (1, '101', 1),
    (2, '102', 1),
    (3, '103', 1),
    (4, '104', 1),
    (5, '105', 1),
    (6, '106', 1),
    (7, '107', 1),
    (8, '108', 1),
    (9, '109', 1),
    (10, '110', 1),
    (11, '111', 1),
    (12, '112', 1),
    (13, '113', 1),
    (14, '114', 1),
    (15, '115', 1),
    (16, '116', 1),
    (17, '117', 1),
    (18, '118', 1),
    (19, '119', 1),
    (20, '120', 1),
    (21, '201', 1),
    (22, '202', 1),
    (23, '203', 1),
    (24, '204', 1),
    (25, '205', 1),
    (26, '206', 1),
    (27, '207', 1),
    (28, '208', 1),
    (29, '209', 1),
    (30, '210', 1),
    (31, '211', 1),
    (32, '212', 1),
    (33, '213', 1),
    (34, '214', 1),
    (35, '215', 1),
    (36, '216', 1),
    (37, '217', 1),
    (38, '218', 1),
    (39, '219', 1),
    (40, '220', 1),
    (41, '301', 1),
    (42, '302', 1),
    (43, '303', 1),
    (44, '304', 1),
    (45, '305', 1),
    (46, '306', 1),
    (47, '307', 1),
    (48, '308', 1),
    (49, '309', 1),
    (50, '310', 1),
    (51, '311', 1),
    (52, '312', 1),
    (53, '313', 1),
    (54, '314', 1),
    (55, '315', 1),
    (56, '316', 1),
    (57, '317', 1),
    (58, '318', 1),
    (59, '319', 1),
    (60, '320', 1),
    (61, 'Piscina', 2),
    (62, 'Recepción', 2),
    (63, 'Restaurante', 2),
    (64, 'Gimnasio', 2),
    (65, 'SPA', 2),
    (66, 'Cocina', 2),
    (67, 'Demo Hotel', 3);

INSERT INTO level1_typologies (id, name) VALUES
    (1, 'Avería'),
    (2, 'Preventivo'),
    (3, 'Petición');

INSERT INTO level2_typologies (id, level1_typology_id, name) VALUES
    (1, 1, 'Climatización'),
    (2, 1, 'Fontanería'),
    (3, 1, 'Iluminación'),
    (4, 1, 'Pared'),
    (5, 1, 'Tecnología'),
    (6, 2, 'Habitación'),
    (7, 2, 'Piscina'),
    (8, 2, 'Cocina'),
    (9, 3, 'Menaje'),
    (10, 3, 'Aseo');

-- default_priority_id: 1 LOW, 2 MEDIUM, 3 HIGH (fixed ids of db/schema.sql).
INSERT INTO level3_typologies (id, level2_typology_id, name, default_priority_id) VALUES
    (1, 1, 'AC no enfría', 3),
    (2, 1, 'Ruido en el aire acondicionado', 2),
    (3, 2, 'Grifo gotea', 1),
    (4, 2, 'Atasco en el WC', 3),
    (5, 3, 'Luz principal no funciona', 3),
    (6, 3, 'Luz baño no funciona', 2),
    (7, 4, 'Pintura en mal estado', 1),
    (8, 4, 'Grieta', 2),
    (9, 4, 'Suciedad', 3),
    (10, 5, 'TV no funciona', 2),
    (11, 5, 'Wifi no funciona', 3),
    (12, 5, 'Chromecast no funciona', 3),
    (13, 6, 'Comprobación general', 2),
    (14, 7, 'Comprobación PH', 3),
    (15, 7, 'Vaciado', 1),
    (16, 7, 'Llenado', 1),
    (17, 7, 'Limpieza superficie', 3),
    (18, 8, 'Control de plagas', 3),
    (19, 8, 'Limpieza', 3),
    (20, 9, 'Secador de pelo', 1),
    (21, 10, 'Jabón de mano', 2),
    (22, 10, 'Gel de ducha', 3);

-- Technicians. password_hash '!' is a placeholder: php db/seed.php replaces it with
-- password_hash() of the password in config/config.php.
INSERT INTO users (id, username, password_hash, first_name, last_names) VALUES
    (1, 'jgarcia', '!', 'Juan', 'García Solo'),
    (2, 'jmartin', '!', 'Juan', 'Martín Ruiz'),
    (3, 'pvazquez', '!', 'Pablo', 'Vázquez González'),
    (4, 'srodriguez', '!', 'Sebastián', 'Rodríguez');
