# Seed Data

Source of truth for the sample hotel loaded by `php db/seed.php` (feature `db-seed-data`; the data itself is in `db/seed.sql`). Names are Spanish because they are UI and domain text (`CONTEXT.md`). Default priorities use the priority codes of `db/schema.sql` (`LOW`, `MEDIUM`, `HIGH`). The evaluation set for AI Prefill must only name locations, typologies and technicians from this file, plus deliberate non-matches.

Provided by the user on 2026-11-30.

## Typologies (L1 → L2 → L3, default priority)

- Avería
  - Climatización
    - AC no enfría — HIGH
    - Ruido en el aire acondicionado — MEDIUM
  - Fontanería
    - Grifo gotea — LOW
    - Atasco en el WC — HIGH
  - Iluminación
    - Luz principal no funciona — HIGH
    - Luz baño no funciona — MEDIUM
  - Pared
    - Pintura en mal estado — LOW
    - Grieta — MEDIUM
    - Suciedad — HIGH
  - Tecnología
    - TV no funciona — MEDIUM
    - Wifi no funciona — HIGH
    - Chromecast no funciona — HIGH
- Preventivo
  - Habitación
    - Comprobación general — MEDIUM
  - Piscina
    - Comprobación PH — HIGH
    - Vaciado — LOW
    - Llenado — LOW
    - Limpieza superficie — HIGH
  - Cocina
    - Control de plagas — HIGH
    - Limpieza — HIGH
- Petición
  - Menaje
    - Secador de pelo — LOW
  - Aseo
    - Jabón de mano — MEDIUM
    - Gel de ducha — HIGH

Totals: 3 L1, 10 L2, 22 L3.

## Locations

| Location type | Locations |
| --- | --- |
| Habitación | 101–120, 201–220, 301–320 (60 rooms) |
| Zona común | Piscina, Recepción, Restaurante, Gimnasio, SPA, Cocina |
| Establecimiento | Demo Hotel |

Totals: 67 locations. Rooms are named by their number only ("101" … "320"); their type is Habitación.

## Users (technicians)

| username | first name | last names |
| --- | --- | --- |
| jgarcia | Juan | García Solo |
| jmartin | Juan | Martín Ruiz |
| pvazquez | Pablo | Vázquez González |
| srodriguez | Sebastián | Rodríguez |

The two Juans are deliberate: they exercise the ambiguous-name rule of AI Prefill.

## Passwords

Each technician has an individual password for local testing. The passwords are secrets: they live only in the git-ignored `config/config.php` (key `seed.technician_passwords`, `username => password`), never in this file, `db/seed.sql` or git. `php db/seed.php` stores only `password_hash()` values and refuses to run while a password is missing, empty or `CHANGE_ME`.
