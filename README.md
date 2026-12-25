# Čtvero ročních období (CB soutěž) / The Four Seasons (CB Contest)

[Pro vývojáře externích aplikací – předvyplnění hlášení odkazem, ze schránky nebo ze souboru JSON](docs/diary-import.md)

[Testovací odeslání bez uložení i mimo soutěž](docs/diary-import.md#testovací-režim-bez-uložení)

## This Application

[![Test](https://github.com/Podly27/CB-soutez-4RO/actions/workflows/test.yml/badge.svg)](https://github.com/Podly27/CB-soutez-4RO/actions/workflows/test.yml)
[![Prod](https://github.com/Podly27/CB-soutez-4RO/actions/workflows/prod.yml/badge.svg)](https://github.com/Podly27/CB-soutez-4RO/actions/workflows/prod.yml)

### Development and Testing

Providing you have `docker` and `docker-compose` installed, clone the repository and run:

```
UID_GID="$(id -u):$(id -g)" docker-compose up db lumen
```

On first start Docker runs `php docker/init-local.php` to create a private
`.env` from `.env.example` with fresh local application and admin keys.
Run the same command for a new checkout without Docker. Existing files are
left untouched. Keep local credentials out of Git. reCAPTCHA is off locally
unless you configure your own development keys. Never deploy this file.

Then check your browser at <http://localhost:8000>.

In a separate console tab/window, you may attach to the running containers and perform various actions:

```
docker exec -it ctvero-lumen sh  # for the app server, then run e.g.: composer, artisan...
docker exec -it ctvero-db sh  # for the db server
```

Run only against a disposable local database. The suite creates and deletes test records.
The HTML validator runs locally. OAuth callbacks and remote diary downloads use test
fixtures. To run the tests with the development containers above, use

```
docker compose --profile test up -d validator
docker exec ctvero-lumen vendor/bin/phpunit --fail-on-skipped --fail-on-risky
docker exec ctvero-lumen php tests/recaptcha-config.php
node --test tests/recaptcha.cjs
```

## Architektura aplikace (stručně)

- **Frontend:** formuláře, login a validační UI v browseru.  
- **Backend:** Laravel aplikace (routing + controllers + služby).
- **Integrace:**  
  - OAuth (Facebook, Google, X).  
  - CBPMR import (sdílené deníky přes veřejné share linky).  

## Přehled hlavních funkcí

- Přihlášení uživatelů (OAuth).  
- Odesílání deníků.  
- Import deníku z CBPMR přes veřejný share link.  
- Admin rozhraní (správa závodů, deníků).  

## CBPMR Import – jak to funguje

**1) Uživatel vloží URL**  
- `/share/<token>`  
- nebo `/share/portable/<id>`  

**2) Backend**  
- `CbpmrShareService::fetch()`  
  - následuje redirect  
  - ukládá `final_url`, `http_code`, `body`  
- `CbpmrShareService::parsePortable()`  
  - parsuje HTML  
  - získá:  
    - portable_id  
    - locator, place  
    - počet QSO  
    - seznam spojení (time, name, locator, km, note)  

**3) SubmissionController**  
- validuje vstup  
- mapuje parsed data do interní DB struktury  
- uloží deník + QSO  

```
CBPMR share URL
     |
     v
CbpmrShareService::fetch()
     |
     v
CbpmrShareService::parsePortable()
     |
     v
SubmissionController (validate + map + store)
```

## Debug & Diagnostics

Podrobnosti viz [docs/debug.md](docs/debug.md).

### DIAG_TOKEN (povinný pro debug)
- Debug endpointy **vždy vyžadují token** v query parametru (`DIAG_TOKEN` v `.env`).  
- Příklady:
  - `/diag?token=<DIAG_TOKEN>`
  - `/_debug/cbpmr-parse?token=<DIAG_TOKEN>&url=<encoded>`

### Debug endpointy
- `/_debug/ping-json?token=...`  
  → ověření, že routing + JSON odpověď fungují  
  - Úspěch: `{"ok": true, "ts": "...ISO8601..."}`  
- `/_debug/trace?token=...`  
  → ověření, že controller + middleware jsou funkční  
  - Úspěch: `{"ok": true, "hit": "DebugCbpmrController@trace", "app_env": "...", "php": "...", "has_diag_token": true}`  
- `/_debug/cbpmr-parse?token=...&url=...`  
  → kompletní fetch + parse CBPMR  
  - Úspěch: `{"ok": true, "stage": "return_ok", "final_url": "...", "portable_id": "...", "rows_found": 123, "first_rows": [...]}`  
  - Typická chyba: `{"ok": false, "error": "missing_token|missing_url|invalid_host|http_error|no_rows_found|exception", "stage": "..."}`  
- `/_debug/cbpmr-fetch?token=...&url=...`  
  → raw fetch + preview HTML  

### last_exception.txt
- Root výjimky se zapisují do `storage/logs/last_exception.txt` (jen přes `/diag`).  
- **Nikdy** nesmí být veřejně dostupný přes webserver.  
- Pro `QueryException` hledej `sql` + `bindings` pro diagnostiku schema/encoding problémů.  

## Import providers

Detailní popis viz [docs/providers.md](docs/providers.md).

Podporované zdroje deníků:
- `cbdx.cz` (OK)
- `cbpmr.cz` (OK)
- `cbpmr.info` (OK)

Poznámky pro `cbpmr.info`:
- Redirect `/share/{id}` → `/share/portable/{id}`.  
- Parsuje se: `title`, `place`, `my_locator`, `qso_count_header`, `rows`.  
- Importní payload se **neukládá** do tabulky `diary` jako JSON (schema nemá `meta/options`).  

## DB Schema constraints

- Tabulka `diary` **nemá** sloupce `options`/`meta`.  
  - Importní payload patří do session nebo do samostatné tabulky (pokud bude potřeba).  
- `score_points` existuje a používá se při soutěžích, které mají criterion `score_points`.  

## Runbook: když něco nejde uložit

1. Zreprodukuj problém na `/submission` (step=2).  
2. Otevři `/diag?token=...`.  
3. Zkontroluj `last_exception.txt`:  
   - `QueryException` → schema/constraint/encoding  
   - `ViewException` → typy ve view (`count/foreach`) → použij `$safeCount/$asArray`  
   - `Missing column` → DB schema mismatch  
4. Fix **minimálně** v `SubmissionController::submit()` (step=2) – zásada: nehrabat do middleware.  
5. Po změně Blade šablon smaž `storage/framework/views/*.php`.  

## Nasazení na InfinityFree

[Postup nasazení a návratu](docs/INFINITYFREE.md) popisuje oddělená vydání Laravelu 13,
sdílené úložiště a návratovou adresu Google přes HTTPS.

## Dokumentace prostředí (ENV)

Podrobný seznam proměnných najdeš v [docs/env.md](docs/env.md).

## Co se může rozbít časem

- změna HTML struktury CBPMR  
- změny OAuth API (Facebook/X/Google)  
- PHP/Laravel upgrade

Doporučení:  
- používat debug endpointy  
- testovat import při každé větší změně  

## Analýza projektu (aktuální stav)

- **Technologie a běh aplikace:** Laravel aplikace s definovanými routami v `routes/web.php`, včetně `/health` endpointu s kontrolou DB a vracením `APP_URL`.
- **Konfigurace:** `APP_URL` se čte z prostředí a používá se v konfiguraci aplikace. Další provozní odkazy (repo, issues, Mapbox, reCAPTCHA) jsou řízeny přes `.env` klíče v `config/ctvero.php`.  
- **Autentizace:** OAuth callbacky pro Facebook/Google/Twitter jsou definovány v `config/services.php` a jejich hodnoty se čtou z `.env`.  
- **CI/CD:**  
  - `test.yml` spouští PHPUnit na PHP 8.3 a 8.4 s dočasnou MariaDB a lokálním validátorem HTML.
  - `security-audit.yml` spouští `composer audit` (včetně pravidelného plánování).  
  - Zápis do `main` spouští testy. Workflow InfinityFree se spouští ručně a ve výchozím stavu jen připraví balíčky.

## Návrhy úprav / zlepšení

1. **Udržet konzistentní verze závislostí**  
   - Používejte `composer install` s verzemi z `composer.lock`. Před nasazením ověřte PHP a migrace na kopii databáze.
2. **Standardizovat konfiguraci domén a služeb**  
   - Doplnit do dokumentace seznam `.env` klíčů, které jsou vázané na doménu: `APP_URL`, OAuth callbacky (Facebook/Google/Twitter), reCAPTCHA site key a případně `CTVERO_REPOSITORY_URL` / `CTVERO_ISSUES_REPORT_URL`.  
3. **Přidat kontrolní checklist pro provoz**  
   - Krátký checklist pro post-deploy (health endpoint, OAuth login, kontakt/formuláře, statická aktiva) sníží riziko regresí.  
4. **Průběžná bezpečnostní hygiena**  
   - Už existuje `security-audit.yml`, ale doporučuji navázat proces: řešit výstupy pravidelně a plánovat aktualizace závislostí (např. 1× měsíčně).  
5. **Upgrade frameworku v menších krocích**  
   - Pokud je Laravel starší, plánovat upgrade postupně (composer update → testy → staging → prod).

## Postup / návod pro migraci na novou doménu

Níže je doporučený, bezpečný postup s jasnými kontrolami:

1. **Příprava DNS a certifikátu**  
   - Připravte nové DNS záznamy (A/AAAA/CNAME) a snižte TTL pro rychlé přepnutí.  
   - Vystavte TLS certifikát pro novou doménu (např. Let’s Encrypt).  
2. **Aktualizace `.env`/secrets**  
   - Změňte `APP_URL` v produkčním `.env`.
   - Upravte OAuth callback URL (`FACEBOOK_REDIRECT_URI`, `GOOGLE_REDIRECT_URI`, `TWITTER_REDIRECT_URI`).
   - Zkontrolujte doménové klíče služeb: reCAPTCHA (site key), Mapbox, případně `CTVERO_REPOSITORY_URL` a `CTVERO_ISSUES_REPORT_URL`.  
3. **Aplikace a API migrace**  
   - Ověřte `/health`. Workflow žádné produkční migrace nespouští.
4. **Webserver / reverse proxy**  
   - Upravte v hostingu konfiguraci virtuálního hostu (Apache/Nginx) na novou doménu.  
5. **Přesměrování (301)**  
   - Nastavte 301 redirect ze staré domény na novou kvůli SEO i zachování odkazů.  
6. **Testovací checklist po migraci**  
   - Ověřte homepage, formulář pro zprávu, přihlášení přes OAuth, endpointy API a statická aktiva.  
   - Sledujte logy a chybovost v prvních hodinách po přepnutí.  

### License

This app is open-sourced software under the *Ham Spirit Transferred into IT* license :-).

## Laravel 13

Aplikace vyžaduje PHP 8.3 nebo novější kompatibilní verzi podle `composer.lock`.
Testy běží s PHP 8.3 a 8.4. Při přechodu zachovejte stávající `APP_KEY`, nastavení
relací, prefix tabulek a adresy pro návrat z OAuth. Neměňte produkční `.env`.
Adresář `bootstrap/cache` a podadresáře `storage/framework` musí být zapisovatelné.
Před nasazením ověřte `php artisan migrate:status` na kopii stávající databáze.
Samotný přechod na Laravel nepřidává databázovou migraci.

[Dokumentace Laravelu 13](https://laravel.com/docs/13.x) · [Licence MIT](https://opensource.org/licenses/MIT)

## Provozní poznámky

### APP_URL / doména

- **Lokální vývoj:** nastavuje se v `.env` (soubor není commitovaný).  
- **Produkce:** hodnota je ve sdíleném `htdocs/.env` na hostingu.
- Změna `APP_URL` ovlivňuje generované odkazy (např. `route()`, URL helpery, odkazy v e-mailech).  

### Healthcheck endpoint

- `/health` vrací JSON se stavem aplikace a připojením na DB (200/500 podle stavu DB).  
- Hodí se jako jednoduchý základ pro monitoring (uptime check, load balancer healthcheck).  

### Logování

- Doporučená je rotace logů buď na hostu (`logrotate`), nebo přes Docker log driver (např. `json-file` s limity).  
