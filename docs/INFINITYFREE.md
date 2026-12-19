# 4RO na InfinityFree

## Nasazení na stávající hosting

Zápis do `main` spouští testy a audit. Nasazení vyžaduje ruční spuštění **Actions → InfinityFree → Run workflow** z větve `main`.

1. Zkontrolujte aktuální zálohu webu a databáze, volné místo i počet dostupných souborů. Poznamenejte si aktivní vydání a uložte kopii `htdocs/public/index.php` pro návrat.
2. Pro zkoušku ponechte `publish` vypnuté. Po testech na PHP 8.3 a 8.4 se na PHP 8.4 vytvoří artefakt se soubory `application.zip` a `entry.zip`. Tento režim se k hostingu nepřipojuje.
3. Pro skutečné nasazení spusťte workflow se zapnutým `publish`. Vznikne nová dvojice archivů se společným identifikátorem. Přenos používá FTPS s ověřením certifikátu a tajné hodnoty `FTP_HOST`, `FTP_USERNAME`, `FTP_PASSWORD`. Výchozí port je 21 a kořen je `/htdocs`. Zkontrolujte, že údaje patří webu 4RO.
4. Přenos vyžaduje aktivní vstupní soubor odpovídající šabloně. Workflow založí novou složku, nejprve uloží ochranný `.htaccess`, ověří velikosti nahraných souborů a obsah nového vstupního souboru. Před přepnutím znovu zkontroluje stav větve a aktivní soubor. Nakonec přejmenuje připravený soubor na `public/index.php`. Staré vydání zůstává na serveru.
5. Ověřte [stav aplikace](https://4ro.infinityfreeapp.com/health), úvodní stránku, výsledky, profil a administraci. Vyzkoušejte přihlášení Google a reCAPTCHA jako host. Prázdný kontakt musí po ověření vrátit chyby povinných polí bez odeslání e-mailu.

Při výpadku spojení, dočasné chybě FTP nebo nesprávné velikosti souboru se workflow znovu připojí přes FTPS. Každou takovou operaci zopakuje nejvýše pětkrát s prodlevami 2, 4, 8, 16 a 32 sekund. Přerušený soubor nahraje od začátku. Po ztrátě potvrzení přepnutí nejdřív přečte aktivní soubor. Pokud už obsahuje nové vydání, přejmenování neopakuje. Chybný certifikát nebo odmítnuté přihlašovací údaje (530) běh zastaví.

Každý nový pokus o spuštění úlohy používá vlastní složku a artefakt podle revize, čísla běhu a čísla pokusu. Před opakováním zkontrolujte volné místo i po neúplném přenosu. Workflow staré složky nemaže.

Pokud FTPS selže, zkontrolujte aktivní vstupní soubor. Workflow jej před přejmenováním nemaže. Při ručním nasazení přes správce souborů rozbalte v `htdocs` nejprve `application.zip` z nového běhu do dosud nepoužitého vydání. Po ověření obsahu rozbalte ve stejném kořeni `entry.zip` ze stejného běhu. Neúplný přenos nepřepínejte.

## Rozložení a návrat

- Výchozí vydání je `htdocs/release4c8a0121`. Nová vydání používají `release<krátký SHA>-<běh>-<pokus>`. Každé obsahuje vlastní `vendor` a zapisovatelnou složku `bootstrap/cache`.
- Sdílené `htdocs/.env`, `htdocs/storage` včetně obsahu webu, původní kořenový směrovač a veřejné soubory mimo `public/index.php` zůstávají na místě. Případné změny statických souborů nebo obsahu vyžadují samostatnou kontrolu a přenos. Artefakt není úplnou zálohou webu.
- Šablona `deploy/infinityfree/index.php.in` nastavuje pro tento hosting `https://4ro.infinityfreeapp.com/auth/google/callback` před načtením prostředí. Při změně domény upravte i šablonu a registraci u Googlu. Lokální vývoj používá běžný `public/index.php`.
- Automatické migrace běží pouze v dočasné testovací databázi. Změny schématu předem ověřte na kopii. Nasazení nepřenáší `.env` ani nespouští migrace na hostingu.
- Pro návrat obnovte uložený `htdocs/public/index.php` předchozího vydání, jehož složka je stále přítomná. Ověřte web a přihlášení. Databázi ani sdílená data neobnovujte kvůli výměně kódu.

## První konfigurace databáze na novém účtu
### 1) Vytvoření DB v InfinityFree
1. Přihlas se do klientské zóny InfinityFree.
2. Otevři **MySQL Databases**.
3. Vytvoř databázi a uživatele (UI ti ukáže):
   - **DB Name** (např. `if0_XXXXXXX_dbname`)
   - **DB User** (např. `if0_XXXXXXX`)
   - **DB Host** (např. `sqlXXX.infinityfree.com`)
   - **DB Password** (heslo, které nastavíš).

### 2) `.env` proměnné DB_*
V `.env` na serveru nastav minimálně:
```
DB_CONNECTION=mysql
DB_HOST=sqlXXX.infinityfree.com
DB_PORT=3306
DB_DATABASE=if0_XXXXXXX_dbname
DB_USERNAME=if0_XXXXXXX
DB_PASSWORD=YOUR_PASSWORD
```

### 3) Jednorázové migrace přes /_setup/migrate
1. Do `.env` dočasně přidej silný token:
   ```
   SETUP_TOKEN=nahodne_dlouhe_heslo
   ```
2. Zavolej v prohlížeči:
   ```
   https://4ro.infinityfreeapp.com/_setup/migrate?token=nahodne_dlouhe_heslo
   ```
3. Po úspěchu se vytvoří marker `storage/app/setup_done` a endpoint vrátí **410 Gone** při dalším pokusu.
4. **Po dokončení smaž `SETUP_TOKEN` z `.env`.**

## Diagnostika
- **/health**
  - Vrací JSON pouze se základními informacemi o konfiguraci a stavu (bez citlivých hodnot).
  - Je bezpečný pro veřejné použití.
- **/diag?token=...**
  - Jen pro admina (DIAG_TOKEN z `.env`).
  - Obsahuje detailnější diagnostiku posledních chyb.
  - Doporučení: **DIAG_TOKEN držet mimo git**.
  - Logy ze `storage/logs` nikdy nevystavovat veřejně (blokovat přes `.htaccess`/webserver).

## Admin rozhraní
- Admin rozhraní je dostupné na **/admin** (odkaz se zobrazuje jen adminům).
- Admini jsou definovaní v `.env` pomocí e-mailu uživatele:
  - `ADMIN_EMAILS="mail1@x.cz,mail2@y.cz"` (CSV seznam, mezery se ignorují).
  - fallback `ADMIN_EMAIL="mail@x.cz"` pro jeden účet.
- Admin může upravovat:
  - Soutěže (název + termíny).
  - Deníky (základní údaje, contest/kategorie, možnost smazání).

## F) Časté chyby a řešení
- **500 kvůli chybějícímu `bootstrap/cache/`**
  - Vytvoř adresář a nastav práva (writable).
- **500 kvůli chybějícímu `vendor/`**
  - InfinityFree nemá Composer, nahraj `vendor/` z lokálního buildu.
- **500 kvůli špatné PHP verzi / composer.lock mismatch**
  - Nastav PHP 8.3 nebo 8.4 a přegeneruj `vendor/` pro odpovídající verzi.

## Co je potřeba po deployi nastavit v `.env`
- `APP_URL` na HTTPS doménu.
- `APP_KEY` (vygeneruj lokálně: `php artisan key:generate --show`).
- `DIAG_TOKEN` (pro admin diagnostiku).
- `SETUP_TOKEN` **jen dočasně** pro jednorázové migrace (pak smazat).
- `DB_*` proměnné (viz sekce C).
- OAuth proměnné (viz `docs/OAUTH.md`).
- Mail & kontakt (viz `docs/CONTACT.md`).
- reCAPTCHA (pokud je zapnutá, viz `docs/CONTACT.md`).
- `ADMIN_EMAILS` / `ADMIN_EMAIL` pro admin rozhraní (viz sekce E).
