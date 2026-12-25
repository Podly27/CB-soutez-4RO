# Odesílání deníků do 4RO přes API v1

Aplikace odešle jedno soutěžní hlášení stejně jako při ručním vyplnění formuláře. Deník se ihned objeví v běžné evidenci a v administraci. API přijímá celkový počet spojení a volitelný veřejný odkaz. Jednotlivá spojení ani soubory nepřenáší. Body přiděluje pořadatel. E-mail slouží jako kontakt, nezakládá účet ani nepřiřazuje deník uživateli.

## Příprava webu

1. Na kopii databáze ověřte migrace. Po záloze nasaďte kód a závislosti z `composer.lock` a spusťte `php artisan migrate --force`. [Nová migrace](../database/migrations/2026_12_25_000000_create_diary_api_keys.php) přidává pouze tabulku `diary_api_keys` s nastaveným prefixem. Workflow InfinityFree migrace v produkci nespouští.
2. Zajistěte HTTPS a předávání hlavičky `Authorization` do PHP. [Bezplatný InfinityFree vyžaduje JavaScript a cookies](https://forum.infinityfree.com/t/why-isnt-api-access-working-on-my-website/115198/1). Pro přímé volání z aplikací použijte hosting, který dovoluje požadavky API. Před předáním klíče vyzkoušejte první příklad bez hlavičky Authorization. Očekávejte JSON a HTTP 401. HTML výzva místo JSON znamená, že požadavek k API nedorazil.
3. V **Administrace → API klíče pro deníky** (`/admin/api-keys`) zadejte název aplikace a klikněte na **Vytvořit klíč**. Klíč zkopírujte hned. Později uvidíte jeho ID, název, čas vytvoření, poslední použití a stav.

Každé integraci přidělte vlastní klíč. Uložte ho v úložišti tajných údajů na serveru. Nevkládejte ho do URL, veřejného kódu ani distribuované aplikace. Pro výměnu vytvořte nový klíč, ověřte ho v aplikaci a u původního klikněte na **Odvolat**. Při úniku klíč odvolejte ihned. Klíč neopravňuje ke správě webu, čtení deníků ani změně výsledků.

## 1. Zjistěte otevřená kola a kategorie

Nastavte `BASE_URL` na adresu webu bez koncového lomítka. Proměnnou `API_KEY` načtěte z bezpečného úložiště. Přihlášení v prohlížeči ani reCAPTCHA nejsou potřeba.

```sh
curl -i "$BASE_URL/api/v1/options" \
  -H "Authorization: Bearer $API_KEY" \
  -H 'Accept: application/json'
```

Příklad odpovědi HTTP 200

```json
{"contests":["Zima 2026"],"categories":["Pěšák"]}
```

Použijte přesné názvy z odpovědi včetně diakritiky. Prázdné pole `contests` znamená, že žádné kolo právě nepřijímá deníky.

## 2. Odešlete hlášení

```sh
curl -i "$BASE_URL/api/v1/diaries" \
  -H "Authorization: Bearer $API_KEY" \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  --data '{
    "contest": "Zima 2026",
    "category": "Pěšák",
    "callSign": "Expedice Morava",
    "qthName": "Brno",
    "qthLocator": "JN89HE",
    "qsoCount": 12,
    "email": "operator@example.org",
    "diaryUrl": "https://example.org/deniky/123"
  }'
```

Všechna pole kromě `diaryUrl` jsou povinná. Volačka, místo, e-mail a odkaz mají nejvýše 255 znaků. Lokátor má dvě písmena A–R, dvě číslice a dvě písmena A–X. Server převede malá písmena na velká a dopočítá souřadnice. Počet spojení je celé číslo od 1 do 2147483647 bez uvozovek. Odkaz HTTP nebo HTTPS musí být jedinečný. Server ho uloží bez stahování obsahu.

Úspěch vrátí **HTTP 201** a například `{"id":123}`. ID si uložte. Bez odkazu může opakované odeslání vytvořit druhý záznam. Po výpadku spojení před opakováním ověřte u pořadatele, zda deník dorazil.

| HTTP | Jak postupovat |
| --- | --- |
| 400 | Opravte syntaxi JSON. |
| 401 | Zkontrolujte hlavičku Bearer a platnost klíče. |
| 409 | Odkaz již existuje. Původní záznam zůstal beze změny. |
| 415 | Nastavte Content-Type na application/json. |
| 422 | Opravte pole uvedená v objektu `errors`. U kola a kategorie znovu načtěte možnosti. |
| 429 | Počkejte počet sekund z hlavičky `Retry-After`. Obě cesty sdílejí limit 60 požadavků za minutu z jedné IP adresy. |

## Jak postupovat na bezplatném InfinityFree

**Pro okamžitý zápis doporučujeme přenést web i databázi společně.** Administrace, API a formulář tak používají jedinou databázi i stejná pravidla uzávěrky. [Podle provozovatele](https://forum.infinityfree.com/t/why-isnt-api-access-working-on-my-website/115198/1) lze použít placený tarif nebo jiný hosting, který přijímá strojová volání. Samotná změna adresy API na stejném bezplatném účtu problém nevyřeší.

1. Na zkušební adrese s HTTPS připravte PHP 8.3, MariaDB, zápis do složek Laravelu a kořen webu v adresáři `public`. Ověřte podporu hlavičky Authorization. Produkční tajné údaje ponechte mimo Git.
2. Obnovte kopii databáze, zachovejte prefix tabulek a aplikační klíč. Nainstalujte závislosti a spusťte migraci. Pro novou doménu upravte návratové adresy OAuth a povolené domény reCAPTCHA.
3. Na kopii vyzkoušejte požadavek bez klíče (401), načtení možností (200), testovací zápis (201), zobrazení deníku v administraci a odvolání klíče (401). Ověřte také původní formulář a přihlášení.
4. Přechod naplánujte mimo příjem deníků. Pozastavte zápisy na starém webu, přeneste aktuální data, zopakujte migraci a ověřte počty deníků. Teprve poté zveřejněte novou adresu a vydejte ostré klíče. Před případným návratem přeneste zpět i nové zápisy.

### Když web musí zůstat na bezplatném účtu

Možným rozšířením je externí fronta. Tato varianta vyžaduje samostatnou službu a další vývoj.

- Aplikace by odeslala hlášení na externí službu, která ověří klíč a vrátí HTTP 202 s potvrzením přijetí do fronty. Zápis do soutěže by potvrdila až po importu.
- Správce by v administraci spustil import. Laravel by odchozím HTTPS požadavkem načetl čekající hlášení, ověřil je a uložil. Každé hlášení by mělo jedinečné ID, aby opakování importu nevytvořilo duplicity.
- Před implementací je potřeba ověřit odchozí spojení s vybranou službou, zajistit synchronizaci odvolaných klíčů a otevřených kol, omezit dobu uchovávání kontaktních údajů a určit, zda pro uzávěrku platí čas přijetí do fronty, nebo čas importu.
