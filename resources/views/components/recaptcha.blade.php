@if (! Auth::check() && config('ctvero.recaptchaSiteKey'))
    @php
        $siteKey = trim((string) config('ctvero.recaptchaSiteKey'));
        $enterprise = trim((string) config('ctvero.recaptchaEnterpriseProjectId')) !== ''
            && trim((string) config('ctvero.recaptchaEnterpriseApiKey')) !== '';
    @endphp
    <script defer src="https://www.google.com/recaptcha/{{ $enterprise ? 'enterprise' : 'api' }}.js?render={{ rawurlencode($siteKey) }}"></script>
    <script data-form="{{ $formId }}" data-site="{{ $siteKey }}" data-mode="{{ $enterprise ? 'enterprise' : 'v3' }}"
            data-action="{{ $enterprise ? config('ctvero.recaptchaExpectedAction', 'submit') : 'submit' }}">
        (function (options) {
            // Both the contact and submission views render this component before the form.
            function bind() {
                const form = document.getElementById(options.form);
                if (!form) return;

                let pending = false;
                let warning;
                form.addEventListener('submit', async function (event) {
                    if (event.defaultPrevented) return;
                    event.preventDefault();
                    if (pending) return;
                    pending = true;
                    if (warning) warning.hidden = true;

                    let timer;
                    try {
                        const api = options.mode === 'enterprise' ? window.grecaptcha?.enterprise : window.grecaptcha;
                        const token = await new Promise(function (resolve, reject) {
                            timer = setTimeout(reject, 15000);
                            api.ready(async function () {
                                try {
                                    resolve(await api.execute(options.site, { action: options.action }));
                                } catch (error) {
                                    reject(error);
                                }
                            });
                        });
                        if (!token) throw new Error('Empty reCAPTCHA token');

                        let input = form.querySelector('input[name="g-recaptcha-response"]');
                        if (!input) {
                            input = document.createElement('input');
                            input.type = 'hidden';
                            input.name = 'g-recaptcha-response';
                            form.appendChild(input);
                        }
                        input.value = token;
                        HTMLFormElement.prototype.submit.call(form);
                    } catch (error) {
                        pending = false;
                        if (!warning) {
                            warning = document.createElement('p');
                            warning.setAttribute('role', 'alert');
                            warning.textContent = 'Ověření reCAPTCHA se nezdařilo. Zkuste formulář odeslat znovu.';
                            form.appendChild(warning);
                        }
                        warning.hidden = false;
                    } finally {
                        clearTimeout(timer);
                    }
                });
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', bind, { once: true });
            } else {
                bind();
            }
        })(document.currentScript.dataset);
    </script>
@endif
