# 4RO na InfinityFree

## Nasazení přes ZIP na stávající hosting

Zápis do `main` sám nic nenasazuje. Spusťte **Actions → InfinityFree → Run workflow** z větve `main`. S vypnutým `publish` proběhnou testy na PHP 8.3 a 8.4 a vznikne artefakt s `application.zip` a `entry.zip`. Tento režim se k hostingu nepřipojuje.

### Ostré vydání

1. Ověřte aktuální zálohu webu a databáze, volné místo i počet dostupných souborů. Poznamenejte si aktivní vydání a uložte kopii `htdocs/public/index.php` pro návrat. Připravte si přístup do správce souborů účtu 4RO.
2. Zapněte `publish`. Po testech a sestavení přenese GitHub přes FTPS ochranný `.htaccess`, ZIP, seznam kontrolních součtů, soubor s průběhem a dočasnou PHP stránku. Používá ověřený certifikát a tajné hodnoty `FTP_HOST`, `FTP_USERNAME`, `FTP_PASSWORD`. Výchozí port je 21 a kořen je `/htdocs`.
3. Ponechte zapnuté `auto_confirm` (výchozí volba). Po přenosu GitHub spustí Chrome v samostatné relaci. Na dočasné stránce 4RO ověří adresu, identifikátor vydání a náhodný kód formuláře. Potvrdí rozbalení a ponechá stránku otevřenou až do ukončení kontroly. Pokud se v logu objeví `Manual confirmation required`, pokračujte podle oddílu **Ruční potvrzení**.
4. PHP zpracuje soubory po dávkách v nové chráněné složce. Ověří SHA-256 archivu a seznamu a ve druhém průchodu znovu přečte a ověří každý rozbalený soubor. Stránka nepřijímá vlastní archivy ani cesty a nemůže přepnout web. Ověření souborů ještě neznamená dokončené nasazení.
5. GitHub zkontroluje nový vstupní soubor, aktuálnost `main` a nezměněný živý vstupní soubor. Pak přejmenuje připravený soubor na `public/index.php`, ověří jeho obsah a potvrdí přepnutí dočasné stránce. Ta automaticky ověří aplikaci a provede úklid. GitHub zaznamená výsledek, odstraní pomocné soubory a dočasnou stránku. Vyčkejte na výsledek v Actions.
6. Zkontrolujte výsledek kroku **Verify live Google sign-in screen and reCAPTCHA as guest**. Při zapnutém `verify_google_login` dokončete také kontrolu správce popsanou níže. Ověřte také [stav aplikace](https://4ro.infinityfreeapp.com/health) a výsledky.

### Kontroly Googlu a reCAPTCHA po nasazení

Po úspěšném přenosu a přepnutí spustí GitHub samostatný Chrome bez osobního profilu a bez přihlašovacích údajů FTPS. Kontroly probíhají i při ručním potvrzení ZIPu. S vypnutým `publish` se zkouší jen místní simulace s testovacími hodnotami.

- **Google** – kontrola najde odkaz na `/login/google`, ověří přesměrování přes `/auth/google`, doménu Googlu, identifikátor klienta, parametry OAuth včetně `state` a přesnou adresu `https://4ro.infinityfreeapp.com/auth/google/callback`. Vyžaduje zobrazení přihlašovacího pole na Googlu. Nezadává e-mail, heslo ani souhlas. Návrat uživatele a přihlášení existujícího účtu ověřuje před nasazením `AuthTest` se simulovanou odpovědí Googlu v dočasné databázi.
- **reCAPTCHA** – prohlížeč jako host jednou odešle prázdný kontakt s tokenem reCAPTCHA a oběma tokeny CSRF. Vyplněné nebo neočekávané položky zablokuje. Aplikace vrátí hlavičku `X-4RO-Recaptcha: verified` jen při ověřeném tokenu a prázdných polích. Kontrola vyžaduje i čtyři chyby povinných polí. Tím skončí zpracování před odesláním e-mailu nebo uložením zprávy.
- **Nízké skóre** – pokud Google rozpozná token pro správný web a akci, ale skóre nedosáhne prahu, aplikace prázdný formulář odmítne s hlavičkou `X-4RO-Recaptcha: rejected-score`. Po ověření chybového hlášení workflow vydá varování. Následuje automatická kontrola v běžném prohlížeči popsaná níže.
- **Neúspěch** – chybějící potvrzení označí běh jako neúspěšný. Vydání zůstává aktivní. Google může odmítnout automatizovaný prohlížeč. Ověřte uvedenou funkci v běžném prohlížeči. Automatický návrat zůstává navázaný na interní kontrolu aplikace při přepnutí.

### reCAPTCHA v běžném prohlížeči při nízkém skóre

Po spuštění nasazení spusťte na počítači s přihlášeným GitHub CLI z aktuální kopie projektu `python3 deploy/infinityfree/open_google_check.py CISLO_BEHU`. Stačí jedno spuštění pro obě kontroly. Skript nechte běžet do dokončení workflow. Funguje i při vypnutém `verify_google_login`. GitHub Actions sám nemá přístup k místnímu prohlížeči.

Jen při potvrzeném nízkém skóre úlohy `guest` připraví GitHub úlohu `reCAPTCHA (release attempt …)`. Skript v kroku **Wait for regular browser reCAPTCHA** jednou otevře ověřovací stránku ve výchozím prohlížeči. Bez skriptu otevřete do deseti minut odkaz z **Prepare regular browser reCAPTCHA**. Stačí otevřít stránku, nic nevyplňujte. Při chybě konfigurace, chybějícím tokenu nebo neznámé příčině odmítnutí se druhá kontrola nespustí.

Stránka spustí stejnou komponentu jako kontaktní formulář. Odešle jen dva tokeny CSRF a token reCAPTCHA. Kontrola používá samostatnou relaci hosta a databázi jen pro čtení. Požadavek s dalšími poli odmítne. Pro úspěch musí server ověřit token a vrátit všechny čtyři chyby povinných polí. Zprávu neuloží ani neodešle.

Výsledek si GitHub přečte přes FTPS ze souboru `.4ro-recaptcha-check` v chráněném adresáři vydání a soubor odstraní. Opětovné odmítnutí nebo vypršení deseti minut znamená neúspěšnou kontrolu. Přihlášení správce běží nezávisle. Úlohu reCAPTCHA lze zopakovat samostatně bez přepnutí vydání.

### Opakování kontroly bez nového nasazení

Po úspěšném nasazení běží úlohy `guest` a `Google login (release attempt …)` souběžně. Pokud kontrola reCAPTCHA selže, dokončete přihlášení správce ve stejném běhu. Chyba hosta zůstane ve výsledku viditelná. Samotné varování o nízkém skóre běh nezastaví.

Pokud selhala jen kontrola hosta, v GitHub Actions zvolte **Re-run failed jobs** nebo zopakujte přímo úlohu `guest`. ZIP se znovu nepřenáší, web se nepřepíná a úklid se neopakuje. Kontrola hosta ověřuje právě dostupný web. Při opakování kontroly správce otevřete odkaz z nového kroku **Prepare read-only Google login** nebo znovu spusťte místní skript. Automat ověří, že původní vydání je stále aktivní. Volba **Re-run all jobs** by zopakovala i nasazení.

### Skutečné přihlášení správce přes Google

Volba `verify_google_login` je ve výchozím stavu zapnutá. Kontrola se spustí jen při `publish=true` po úspěšném dokončení úlohy `release`. Pro nasazení bez dostupného prohlížeče správce lze tuto volbu vypnout. Kontroly hosta přesto proběhnou.

1. V běžném prohlížeči se přihlaste ke Googlu stávajícím účtem správce 4RO. GitHub Actions nemá přístup k této relaci.
2. Po spuštění nasazení zkopírujte číslo běhu z konce adresy GitHub Actions. Pro automatické otevření ve výchozím prohlížeči spusťte v místní kopii projektu `python3 deploy/infinityfree/open_google_check.py CISLO_BEHU` s přihlášeným GitHub CLI. Skript sleduje zadaný běh až do dokončení. Otevře stránku 4RO při kroku **Wait for read-only Google login** a při nízkém skóre také samostatnou kontrolu reCAPTCHA. Druhou možností je otevřít odkaz z výpisu **Prepare read-only Google login** ručně.
3. Pokud Google požádá o výběr účtu nebo souhlas, dokončete jej do deseti minut od přípravy kontroly. Do GitHubu nevkládejte heslo, kód, token ani cookies. Při výběru nesprávného účtu můžete do vypršení platnosti znovu otevřít stejný odkaz.
4. Výsledek vyhodnotí GitHub automaticky. Chybějící potvrzení, nesprávné vydání nebo vypršení času znamenají chybu kontroly. Aktivní vydání zůstane na webu. Samotné zobrazení přihlašovací obrazovky nestačí.

Laravel používá oddělenou souborovou relaci a stejnou adresu návratu jako běžné přihlášení. Pro každý požadavek kontroly nejdřív nastaví a ověří databázové spojení jen pro čtení a povolí jen dotazy SELECT. Socialite ověří stav OAuth a vymění autorizační kód u Googlu. Aplikace načte již propojený účet podle identifikátoru Googlu, i když se změnil e-mail. Nevytváří uživatele ani nepřepisuje profil. Po přihlášení ověří v dalším požadavku běžnou kontrolu oprávnění správce a zruší testovací relaci.

GitHub kontroluje přes FTPS shodu aktivního vydání a jednorázového potvrzení v chráněném souboru `.4ro-google-check`. Ten neobsahuje údaje účtu ani tokeny Googlu. Po čekání se odstraní. Při přerušení běhu platnost výzvy vyprší a soubor může odstranit úklid starého vydání.

### Jak funguje automatické potvrzení

Při `publish=false` a zapnutém `auto_confirm` se Chrome zkouší pouze na `127.0.0.1` s dočasnou PHP stránkou a testovacími daty. Krok ověřuje i odmítnutí nesprávného kódu. Selhání této zkoušky zastaví běh před přenosem.

Při ostrém vydání prohlížeč dostane adresu a kód přes standardní vstup. Nedostane přístupové údaje FTPS ani token GitHubu. Potvrzení je vázáno na konkrétní formulář a přesnou cestu na HTTPS doméně 4RO. O přepnutí dál rozhoduje nasazovací skript podle výsledku ověření souborů a předchozí verze přes FTPS.

[Ochrana bezplatného hostingu](https://forum.infinityfree.com/t/browser-security-system-features-and-limitations/49353) může automatizovaný přístup odmítnout. Chrome používá běžný JavaScript a cookies. Workflow nevytváří ověřovací cookies za poskytovatele ani nevypíná ochranu. Úspěšný místní test nezaručuje dostupnost z IP adresy GitHubu.

### Ruční potvrzení

Pro původní postup vypněte `auto_confirm` při spuštění. Pokud již běží automatický pokus, vyčkejte na výzvu v kroku **Upload ZIP over FTPS**. Při ukončení prohlížeče nebo zastavení průběhu přibližně na 90 sekund workflow nabídne ruční potvrzení. Původní časový limit běží dál.

Obnovte ve správci souborů výpis `/htdocs`. Zkopírujte název právě vytvořeného `unpack-<náhodný řetězec>.php` a připojte jej za `https://4ro.infinityfreeapp.com/`. Odkaz nesdílejte. Otevřete jej v běžném prohlížeči, porovnejte identifikátor vydání s výpisem běhu a klikněte na **Rozbalit a ověřit vydání 4RO**. Nechte kartu otevřenou až do dokončení kontroly aplikace a úklidu. Na potvrzení a celé rozbalení je dohromady 20 minut.

### Automatický úklid

Při `publish=false` se návrat i úklid zkouší pouze v dočasných místních adresářích. Při ostrém vydání se spouští bez dalšího kliknutí až po potvrzení přepnutí přes FTPS. Dočasná stránka ověří obsah živého `public/index.php` a zavolá v novém Laravelu interně `GET /health` s relací v paměti. Vyžaduje úspěšnou odpověď, připojení k databázi, přítomnost závislostí a zapisovatelná úložiště, protokoly i cache. Na dokončení po přepnutí čeká workflow přibližně čtyři minuty.

- Vždy se ponechá nové vydání a přesná verze načtená z `public/index.php` před přepnutím. Pokud u záložní verze chybí základní soubory, ochrana adresáře nebo potvrzení předchozí úspěšné kontroly, úklid se přeskočí. V logu je její název u `Keeping rollback`.
- K odstranění jsou způsobilá jen starší vydání a starší nedokončené pokusy s odpovídajícím názvem, ochranou a inventářem `.4ro-release.json`. Úspěšnou kontrolu označuje `.4ro-healthy`. Pro dvě původní ověřená vydání `59edf1a` a `f37334d` se místo inventáře při mazání kontroluje otisk seznamu cest z archivů.
- Neznámé složky, symbolické odkazy, neočekávané soubory a sdílená data se nemažou. Počet odstraněných a přeskočených vydání je v logu. Při potížích s úklidem zkontrolujte varování a místo na hostingu.

### Automatický návrat

Před přepnutím musí původní vydání projít kontrolou souborů a interním požadavkem na `/health`. GitHub uloží a ověří kopii původního vstupního souboru v chráněné složce nového vydání. Pokud některá kontrola selže, původní web zůstane aktivní.

- Když nová aplikace neprojde kontrolou nebo se výsledek nepodaří potvrdit (například po zavření karty a přibližně čtyřech minutách čekání), GitHub se přes FTPS pokusí obnovit původní `public/index.php`. Znovu ověří záložní soubor, ochranu a základní soubory předchozího vydání. Pokud už je aktivní jiné vydání, nepřepíše ho.
- Po návratu GitHub znovu přečte a porovná obsah `public/index.php`. Zpráva `Restored` uvádí obnovené vydání. Běh zůstane červený, protože nasazení selhalo. Ověřte dostupnost webu. Návrat nemění databázi, konfiguraci ani sdílená data.
- Při hlášení `unconfirmed`, nedostupnosti FTPS nebo přerušení běhu ověřte aktivní vydání ručně podle oddílu **Rozložení a návrat**. Neodstraňujte záložní složku.
- Po potvrzení funkčnosti nové aplikace už chyba ani časový limit úklidu návrat nespustí.

### Omezení a přerušení

[InfinityFree omezuje soubory](https://forum.infinityfree.com/t/file-size-and-upload-limits/49308) a [vyžaduje prohlížeč s JavaScriptem a cookies](https://forum.infinityfree.com/t/why-isnt-api-access-working-on-my-website/115198). Před přenosem se kontroluje limit ZIPu 10 000 000 bajtů a limity rozbalených souborů. Rozbalení využívá PHP `gzinflate` ze zlib, nikoli rozšíření ZipArchive. Při selhání rozbalení nebo chybějícím potvrzení rozbalení workflow nepřepne web. Nespouštějte ručně `entry.zip` nad částečným vydáním.

Dočasné chyby FTPS se opakují nejvýše pětkrát s prodlevami 2, 4, 8, 16 a 32 sekund. Přerušený ZIP se přenese znovu od začátku. Po výpadku během přepnutí se nejprve ověří aktivní soubor. Při chybě nebo zrušení běhu zkontrolujte `public/index.php`. Po vynuceném ukončení může zůstat neaktivní složka a dočasná stránka, která po 25 minutách odmítá další požadavky. Před úklidem ověřte, že jde o neaktivní vydání daného pokusu. Další pokus používá novou složku a vlastní artefakt.

## Rozložení a návrat

- Vydání používají `release<krátký SHA>-<běh>-<pokus>`. Každé obsahuje vlastní `vendor` a zapisovatelnou složku `bootstrap/cache`.
- Sdílené `htdocs/.env`, `htdocs/storage` včetně obsahu webu, původní kořenový směrovač a veřejné soubory mimo `public/index.php` zůstávají na místě. Případné změny statických souborů nebo obsahu vyžadují samostatnou kontrolu a přenos. Artefakt není úplnou zálohou webu.
- Šablona `deploy/infinityfree/index.php.in` nastavuje pro tento hosting `https://4ro.infinityfreeapp.com/auth/google/callback` před načtením prostředí. Při změně domény upravte i šablonu a registraci u Googlu. Lokální vývoj používá běžný `public/index.php`.
- Automatické migrace běží pouze v dočasné testovací databázi. Změny schématu předem ověřte na kopii. Nasazení nepřenáší `.env` ani nespouští migrace na hostingu.
- Pro ruční návrat obnovte uložený `htdocs/public/index.php` předchozího vydání, jehož složka je stále přítomná. Ověřte web a přihlášení. Databázi ani sdílená data neobnovujte kvůli výměně kódu.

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
