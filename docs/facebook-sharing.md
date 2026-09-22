# Obrázky při sdílení na Facebooku

Stránka poskytuje fotografie ze záhlaví v metadatech Open Graph.
Pod záhlavím není žádný ovládací prvek pro výběr náhledu.

Kvůli zachování funkčnosti dříve vytvořených odkazů zůstává podporován
parametr `share_image` (1–9 nebo 11). Server vloží vybranou
fotografii jako první `og:image` a zachová parametr také v `og:url`, aby
jednotlivé varianty měly vlastní identitu náhledu. Ostatní fotografie jsou
uvedeny jako další obrázky Open Graph; nabídku přepínání přímo na Facebooku
nelze vynutit. Bez platného výběru se použije fotografie 2 (krajina bez sněhu).
Seznam fotografií a výchozí volba jsou v `config/ctvero.php`.

Po nasazení vymažte zkompilované Blade šablony podle postupu v README.
Pokud Facebook ukazuje starý náhled, vložte přesný sdílený odkaz včetně
`share_image` do [Sharing Debuggeru](https://developers.facebook.com/tools/debug/)
a nechte jej znovu načíst. Konečné zobrazení ověřte na veřejně dostupném webu.
