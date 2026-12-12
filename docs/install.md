# Installing and configuring the application

How to set up the hotel maintenance PoC on a Windows machine with XAMPP, from a fresh clone to a working login.
For how the pieces fit together, see `ARCHITECTURE.md` and the diagrams `docs/architecture-overview.png` and `docs/architecture.png`.

## 1. Requirements

| Need | Version / note |
| --- | --- |
| Windows with [XAMPP](https://www.apachefriends.org/) | Apache, PHP and MariaDB. Tested with PHP 8.2 and MariaDB 10.4. |
| PHP | 8.0 or newer, with the extensions `pdo_mysql`, `curl`, `mbstring`, `openssl` and `json` (all enabled in a default XAMPP). |
| Git for Windows | Provides Git Bash, which runs `./init.sh` and the commands below. |
| An LLM API key | For AI Prefill: Anthropic and/or DevExpert. The rest of the app works without one. |
| Node.js | Optional. Only some frontend tests use it; they are skipped when `node` is not on PATH. |

There is nothing else to install: no Composer, no npm packages, no CDN. W3.CSS and the fonts are already in `public/assets/vendor/`.

Put PHP on PATH (for example `C:\xampp\php`) and check it from Git Bash:

```bash
php -v
php -m | grep -E "pdo_mysql|curl|mbstring|openssl"
```

All commands below are run from Git Bash, in the repository root.

## 2. Start MariaDB

Open the XAMPP Control Panel and start **MySQL**. Start **Apache** too if you will use step 7b.

## 3. Create the database and its user

The app never uses the MariaDB `root` account. It uses a dedicated user, `hm_app`, that can only touch `hotel_maintenance` and the disposable `hm_*` databases used by tests and feature work.

Run this once as `root` (XAMPP's `root` has no password by default; add `-p` if yours has one). Pick your own password and keep it: it goes into the config files in step 4.

```bash
/c/xampp/mysql/bin/mysql.exe -u root -e "
CREATE DATABASE IF NOT EXISTS hotel_maintenance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'hm_app'@'localhost' IDENTIFIED BY 'choose-a-password';
GRANT ALL PRIVILEGES ON \`hotel\_maintenance\`.* TO 'hm_app'@'localhost';
GRANT ALL PRIVILEGES ON \`hm\_%\`.* TO 'hm_app'@'localhost';
FLUSH PRIVILEGES;"
```

## 4. Configuration files

Two local files hold every secret. Both are git-ignored: never commit them, and never put secrets anywhere else.

### config/mysql.cnf (login for the mysql command-line client)

```bash
cp config/mysql.cnf.example config/mysql.cnf
```

Fill in `password=` with the `hm_app` password. Check it:

```bash
/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "SELECT CURRENT_USER();"
```

It must print `hm_app@localhost`. `--defaults-extra-file` must always be the first option.

### config/config.php (the application's settings)

```bash
cp config/config.example.php config/config.php
```

Edit it:

| Key | What to put |
| --- | --- |
| `db.name` | `hotel_maintenance` |
| `db.user`, `db.password` | `hm_app` and its password |
| `db.host`, `db.port` | Leave `127.0.0.1` and `3306` unless your MariaDB differs |
| `llm.default_provider` | `anthropic` or `devexpert`: the provider AI Prefill uses |
| `llm.providers.anthropic.api_key`, `.model` | Your Anthropic key and a model id, for example `claude-haiku-5-5` (the model used in the evaluation) |
| `llm.providers.devexpert.api_key` | Your DevExpert key (the model `chat` is already set) |
| `auth.token_ttl_hours` | How long a login lasts; default 8 |
| `seed.technician_passwords` | A password for each of the four seeded technicians; these are the passwords they log in with |

You only need the key of the provider you use. A provider left at `CHANGE_ME` is rejected only when AI Prefill tries to use it.

## 5. Create the tables and load the sample hotel

```bash
/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hotel_maintenance < db/schema.sql
php db/seed.php
```

- `db/schema.sql` drops and recreates every table, **deleting all rows**. Re-run it only to start over.
- `db/seed.php` loads the sample hotel (`docs/seed-data.md`): 67 locations, the typology tree and four technicians. It stores only password hashes. It refuses to run while a password is `CHANGE_ME`, and on a database that already has data: run the schema first.

## 6. Check the installation

```bash
./init.sh
```

It checks the PHP syntax of every file and runs the test suite. It must end with `== Gate passed ==`. It never calls an LLM.

With `db.name` set to `hotel_maintenance`, the tests that write to the database are **skipped**, so your data is safe. They only run against a disposable `hm_*` database, which they wipe each time; that is how feature work is tested (see `AGENTS.md`).

## 7. Run the application

Choose one way to serve it. Both serve the same `public/` folder.

### 7a. PHP built-in server (simplest)

```bash
php -S 127.0.0.1:8080 -t public
```

Open <http://127.0.0.1:8080/>. Stop it with Ctrl+C.

### 7b. XAMPP Apache

This serves the app at <http://localhost/devexpertai/>. It changes the shared XAMPP configuration, so do it by hand:

1. `cp config/apache.conf.example config/apache.conf`.
2. In `config/apache.conf`, replace `<PROJECT_ROOT>` with the repository path, using forward slashes (for example `C:/Users/<you>/projects/devexpertai-project`).
3. At the end of `C:/xampp/apache/conf/extra/httpd-vhosts.conf`, add:
   `Include "<PROJECT_ROOT>/config/apache.conf"`
4. Check the syntax: `/c/xampp/apache/bin/httpd.exe -t`.
5. Restart Apache from the XAMPP Control Panel.
6. Open <http://localhost/devexpertai/>.

The API needs `mod_rewrite`, which XAMPP loads by default. Check it with:

```bash
curl -s -X POST -d '{}' http://localhost/devexpertai/api/
```

It must answer `{"error":{"code":"NOT_FOUND","message":"Endpoint no encontrado."}}`.

The snippet only allows requests from the same machine (`Require local`).

## 8. First login

There is no sign-up and no admin account. Log in as one of the seeded technicians, with the password you set in `seed.technician_passwords`:

| Username | Name |
| --- | --- |
| `jgarcia` | Juan García Solo |
| `jmartin` | Juan Martín Ruiz |
| `pvazquez` | Pablo Vázquez González |
| `srodriguez` | Sebastián Rodríguez |

To change a password: edit it in `config/config.php`, then re-run step 5. This deletes all work orders.

## 9. Optional: connect an MCP client

The project includes a read-only MCP server, `mcp/server.php`, that lets an AI assistant query locations, typologies, technicians and work orders. It cannot change anything. It reads the database named in `config/config.php`, so MariaDB must be running.

**Claude Code:**

```bash
claude mcp add hotel-maintenance -- C:/xampp/php/php.exe <PROJECT_ROOT>/mcp/server.php
```

**Claude Desktop:** open *Settings > Developer > Edit Config* and add, inside `mcpServers`:

```json
"hotel-maintenance": {
  "command": "C:/xampp/php/php.exe",
  "args": ["<PROJECT_ROOT>/mcp/server.php"]
}
```

Then quit Claude Desktop completely (from the tray icon) and open it again.

- **Which file to edit.** Use the *Edit Config* button rather than a path from the web: the Microsoft Store version of Claude Desktop keeps its config in a different folder from the one most guides give.
- **Logs.** If the server does not appear, look at `mcp-server-hotel-maintenance.log` in Claude Desktop's logs folder.

The server has no password of its own: anyone who can run it on this machine can read the hotel data. Whatever it returns is sent to the AI client's model provider.

## 10. Optional: measure AI Prefill

See `docs/evaluation/README.md`. A run calls the real LLM and uses provider quota.

## Troubleshooting

| Symptom | Likely cause and fix |
| --- | --- |
| `php: command not found` | PHP is not on PATH: add `C:\xampp\php` and open a new Git Bash. |
| `Access denied for user 'hm_app'` | Wrong password in `config/mysql.cnf` or `config/config.php`, or step 3 not done. |
| `Unknown database` | The database named in `db.name` does not exist: create it (step 3). |
| `db/seed.php` refuses to run | A technician password is still `CHANGE_ME`, or the database already has data: run `db/schema.sql` first (step 5). |
| Login fails with correct-looking passwords | The seed was not run after changing passwords, or the tables were recreated without re-seeding: re-run step 5. |
| AI Prefill shows an error | Missing or wrong API key or model for `llm.default_provider`, quota exhausted, or no internet access. |
| `/devexpertai/` gives 404 or 403 | The `Include` line is missing, `<PROJECT_ROOT>` is wrong, or Apache was not restarted (step 7b). |
| API calls under Apache give 404 | `mod_rewrite` is not loaded, or `AllowOverride All` is missing from the snippet. |
| The MCP server does not appear in Claude Desktop | Claude Desktop was not fully restarted, or the wrong config file was edited (step 9). |
