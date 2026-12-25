# Předání deníku z externí aplikace do 4RO

Do své aplikace přidejte tlačítko **Předat do 4RO**. Otevře uživateli předvyplněné hlášení v prohlížeči. Uživatel může údaje opravit a uloží je až tlačítkem **Odeslat**. Výsledek uvidí na webu 4RO. Aplikace nedostane potvrzení o uložení, po otevření prohlížeče proto zobrazte jen „Hlášení předáno k vyplnění“.

Všechny tři způsoby používají stejný JSON. Nepotřebujete klíč ani přímý HTTP požadavek na server. Web používá běžnou relaci, kontrolu formuláře a reCAPTCHA. Pokud chce uživatel přiřadit hlášení ke svému účtu, měl by se přihlásit ve stejném prohlížeči před importem.

## Testovací režim bez uložení

[Otevřít testovací formulář 4RO](https://4ro.infinityfreeapp.com/submission/test#scroll) můžete kdykoliv, i mimo příjem soutěžních hlášení. Na webu vede stejný odkaz ze stránky **Odeslat hlášení**. Použijte fiktivní kontaktní údaje.

1. V aplikaci použijte pro test adresu `https://4ro.infinityfreeapp.com/submission/test`. Formát JSON zůstává stejný. Pro první pokus můžete také přetáhnout [ukázkový soubor](denik.4ro.json) do testovacího formuláře nebo vložit jeho obsah.
2. Ověřte, že stránka ukazuje **Testovací režim pro vývojáře** a soutěž **TEST**. Import na této stránce ignoruje skutečný název kola. Výběr kategorie, platnost polí a jedinečnost odkazu kontroluje server stejně jako při běžném odeslání.
3. Klikněte na **Odeslat test bez uložení**. Předvyplnění samo o sobě nepotvrzuje příjem. Teprve odpověď **Test proběhl úspěšně** (HTTP 200) potvrzuje, že server údaje přijal a ověřil. Při chybě (HTTP 422) opravte označené údaje a odešlete test znovu.

Testovací formulář nepřidává deník do databáze, výsledků ani profilu. Při chybě se zadané hodnoty vrátí přímo ve stránce k opravě. Test neověřuje otevření konkrétní soutěže. O režimu rozhoduje adresa stránky, nikoliv pole v JSON. Pro ostré hlášení používejte běžnou adresu formuláře níže.

## Formát 4RO v1

[Ukázkový soubor denik.4ro.json](denik.4ro.json) můžete stáhnout přes **Download raw file**. Jde o souhrn jednoho deníku v UTF-8 do 16 KiB (16 384 bajtů). Jednotlivá spojení se nepřenášejí. Pro test předvyplnění stačí následující příklad.

```js
const hlaseni = {
  version: 1,
  callSign: "Expedice Morava",
  qthName: "Praděd",
  qthLocator: "JO80OB",
  qsoCount: 127,
  category: "Pěšák"
};
const json = JSON.stringify(hlaseni);
const testovaciRezim = true; // Pro skutečný závod nastavte na false.
const formular = testovaciRezim
  ? "https://4ro.infinityfreeapp.com/submission/test"
  : "https://4ro.infinityfreeapp.com/submission?step=2&import=1";
```

| Pole | Povinné při importu | Hodnota |
| --- | --- | --- |
| `version` | ano | Číslo 1 |
| `callSign` | ano | Volačka nebo název expedice |
| `qthName` | ano | Místo vysílání |
| `qthLocator` | ano | Dvě písmena A–R, dvě číslice, dvě písmena A–X. Malá písmena se převedou na velká. |
| `qsoCount` | ano | Celé číslo od 1 do 2147483647 bez uvozovek |
| `contest` | ne | Přesná hodnota otevřeného kola z pole `contest`. Při neznámém názvu ji vynechte. |
| `category` | ne | Přesná hodnota kategorie, např. `Pěšák` nebo `Mobil` |
| `email` | ne | Kontaktní e-mail. Před odesláním je povinný. |
| `diaryUrl` | ne | Jedinečný veřejný odkaz HTTP nebo HTTPS, který se uloží bez stahování obsahu |
| `source` | ne | Informativní označení aplikace. Web ho stejně jako další neznámá pole ignoruje. |

Texty polí formuláře zadávejte na jednom řádku do 255 znaků. U výběrů rozhoduje hodnota `option.value`, která se může lišit od překladu na stránce. Pokud název vynecháte a existuje jediná možnost, vybere se automaticky. Při více možnostech nebo neshodě vybere uživatel platnou položku sám. Mimo období příjmu hlášení je dostupné pouze testovací odeslání.

## 1. Automatické předvyplnění odkazem

Pro první návštěvu na InfinityFree použijte parametr `prefill`. Při kliknutí na tlačítko aplikace otevřete nový odkaz v systémovém prohlížeči. Ukázka navazuje na proměnné výše.

```js
function odkazPro4RO(formular, hlaseni) {
  // Do adresy patří pouze údaje určené ke zveřejnění.
  const { version, callSign, qthName, qthLocator, qsoCount, category, contest } = hlaseni;
  const text = JSON.stringify({ version, callSign, qthName, qthLocator, qsoCount, category, contest });
  const bytes = new TextEncoder().encode(text);
  if (bytes.length > 1350) throw new Error("Pro dlouhé hlášení použijte soubor JSON.");
  const data = btoa(String.fromCharCode(...bytes))
    .replaceAll("+", "-").replaceAll("/", "_").replace(/=+$/, "");
  const url = new URL(formular);
  url.searchParams.set("prefill", data);
  return url.href;
}
window.open(odkazPro4RO(formular, hlaseni), "_blank", "noopener,noreferrer");
```

Jiné jazyky použijí UTF-8 a Base64URL bez koncového `=`. Limit parametru je 1800 znaků (1350 bajtů před zakódováním). Pro test je cílem `/submission/test?prefill=…`, pro soutěž `/submission?step=2&import=1&prefill=…`. Import pouze vyplní formulář.

**Soukromí** — Base64URL není šifrování. Adresa může zůstat v historii prohlížeče nebo v přístupových protokolech hostingu. Do odkazu nevkládejte e-mail, neveřejné odkazy ani jiné soukromé údaje. E-mail uživatel doplní před odesláním. Pro přenos kompletního hlášení včetně kontaktu doporučujeme schránku nebo soubor.

Při první návštěvě může hosting přidat `i=1`. Web převede `prefill` na fragment a odstraní jej před spuštěním analytiky. Dřívější formát `#4ro=` s procentově zakódovaným JSON zůstává podporovaný, ale první přesměrování hostingu jej může zahodit. Pro spolehlivé první otevření aktualizujte generování odkazů v aplikaci.

## 2. Schránka

Na HTTPS stránce volejte kopírování při kliknutí uživatele. Pokud prohlížeč přístup nepovolí, nabídněte označitelný text nebo soubor.

```js
async function kopirovat() {
  await navigator.clipboard.writeText(json);
}
```

Uživatel otevře [testovací formulář](https://4ro.infinityfreeapp.com/submission/test#scroll) nebo [soutěžní formulář pro import](https://4ro.infinityfreeapp.com/submission?step=2&import=1#scroll), vloží původní JSON do pole **JSON** a stiskne **Načíst vložený JSON**. Web sám nečte obsah schránky.

## 3. Soubor

```js
function ulozitSoubor() {
  const blob = new Blob([json], { type: "application/json;charset=utf-8" });
  const a = document.createElement("a");
  a.href = URL.createObjectURL(blob);
  a.download = "denik.4ro.json";
  a.click();
  setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
```

Na webu zvolte **Odeslat hlášení → Importovat JSON ze schránky nebo souboru**. Vyberte jeden soubor s příponou `.json` nebo ho přetáhněte do vyznačeného pole. Web přečte soubor v prohlížeči. Po potvrzení odešle jen pole formuláře.

## Ověření integrace

V testovacím režimu ověřte diakritiku, lokátor, počet spojení a výběr kategorie. Poškozený JSON má zobrazit chybu a zachovat dosavadní hodnoty. Nový platný import nahrazuje předchozí údaje. Ukázková data nikdy neodesílejte do skutečné soutěže.

Pro automatický test spusťte místní web na `http://127.0.0.1:8413` s testovací databází, jedním otevřeným kolem a výchozími kategoriemi. V kořeni projektu spusťte následující příkazy.

```sh
npm ci --prefix deploy/infinityfree
deploy/infinityfree/node_modules/.bin/playwright-core install chromium
NODE_PATH="$PWD/deploy/infinityfree/node_modules" node --test tests/diary-import.cjs
```
