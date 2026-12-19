# Kontaktní formulář / email

## Povinné env (kam se posílají zprávy)
- Primárně:
  ```
  CTVERO_OWNER_MAIL=
  ```
- Fallbacky (projekt je historicky používal):
  ```
  CTVERO_OWNER_EMAIL=
  OWNER_MAIL=
  ```

## Gmail SMTP nastavení (doporučený postup)
1. Vytvoř **App Password** v Google účtu.
   - Vlož bez mezer a bez uvozovek.
2. `.env`:
   ```
   MAIL_MAILER=smtp
   MAIL_HOST=smtp.gmail.com
   MAIL_PORT=587
   MAIL_ENCRYPTION=tls
   MAIL_USERNAME=
   MAIL_PASSWORD=
   MAIL_FROM_ADDRESS=
   MAIL_FROM_NAME="Čtyři roční období"

   CTVERO_OWNER_MAIL=
   ```

## reCAPTCHA

Pro registraci **4RO email** na InfinityFree používá aplikace reCAPTCHA v3.
Stávající dvojice `RECAPTCHA_SITE_KEY` a `RECAPTCHA_SECRET_KEY` funguje bez
úprav serveru, pokud nejsou definovány `CTVERO_RECAPTCHA_SITE_KEY` ani
`CTVERO_RECAPTCHA_SECRET`. I prázdné hodnoty těchto dvou proměnných mají
přednost. Do repozitáře ani do JavaScriptu nepatří tajný klíč.

Pro novou konfiguraci v3 používejte `CTVERO_RECAPTCHA_SITE_KEY` spolu
s `CTVERO_RECAPTCHA_SECRET`. Enterprise používá stejnou proměnnou pro
veřejný klíč a vyžaduje obě proměnné `CTVERO_RECAPTCHA_ENTERPRISE_PROJECT_ID`
a `CTVERO_RECAPTCHA_ENTERPRISE_API_KEY`. Při jejich současném vyplnění má
Enterprise přednost. Výchozí akce je `submit` a práh skóre je `0.5`.

Kontaktní formulář i soutěžní hlášení žádají o token při odeslání hostem.
Přihlášeným uživatelům se ověření nespouští. Při chybě načtení nebo ověření
v prohlížeči zůstane formulář vyplněný a uživatel může odeslání zopakovat.
Bez veřejného klíče aplikace reCAPTCHA přeskakuje.

Lokální testy bez připojení ke Googlu spustíte příkazy
`node --test tests/recaptcha.cjs` a `php tests/recaptcha-config.php`.
