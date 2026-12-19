<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>4RO – kontrola reCAPTCHA</title>
</head>
<body>
    <h1>4RO – kontrola reCAPTCHA</h1>
    <p>Ověřuji prázdný kontaktní formulář. Žádná zpráva se neodešle.</p>
    <x-recaptcha formId="contact-form"/>
    <form method="post" id="contact-form" action="{{ route('captchaCheckFinish', ['release' => $release]) }}" autocomplete="off">
        @csrf
        <input type="hidden" name="_csrf" value="{{ Utilities::getCsrfToken() }}">
    </form>
    <script>
        window.addEventListener('load', () => {
            const form = document.getElementById('contact-form');
            if (document.querySelector('script[data-form="contact-form"]') && window.grecaptcha) {
                form.requestSubmit();
            } else {
                form.textContent = 'Načtení reCAPTCHA se nezdařilo.';
            }
        }, { once: true });
    </script>
</body>
</html>
