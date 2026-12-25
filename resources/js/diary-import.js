(() => {
    'use strict';

    // Consume the fragment before analytics and the site's anchor scrolling code.
    const prefix = '#4ro=';
    const encoded = location.hash.startsWith(prefix) ? location.hash.slice(prefix.length) : null;
    if (encoded !== null) {
        history.replaceState(history.state, '', location.pathname + location.search + '#scroll');
    }

    const limit = 16 * 1024;
    const tooLarge = 'Hlášení je větší než 16 KiB. Exportujte pouze souhrn bez jednotlivých spojení.';

    function parse(text) {
        if (new TextEncoder().encode(text).length > limit) throw Error(tooLarge);
        let data;
        try {
            data = JSON.parse(text.trim());
        } catch {
            throw Error('Neplatný JSON. Zkopírujte celé hlášení z aplikace.');
        }
        if (data?.version !== 1) throw Error('Očekáváme hlášení ve formátu 4RO s číselnou verzí 1.');

        for (const key of ['callSign', 'qthName', 'qthLocator', 'email', 'diaryUrl', 'contest', 'category']) {
            const value = data[key] ?? '';
            if (typeof value !== 'string' || value.length > 255 || /[\x00-\x1f]/.test(value)) {
                throw Error('Neplatné pole ' + key + '. Použijte text do 255 znaků na jednom řádku.');
            }
            data[key] = value.trim();
        }
        if (!data.callSign || !data.qthName) throw Error('Chybí volačka nebo místo vysílání.');
        if (!/^[a-r]{2}[0-9]{2}[a-x]{2}$/i.test(data.qthLocator)) {
            throw Error('Neplatný lokátor. Správný tvar je například JN89HE.');
        }
        data.qthLocator = data.qthLocator.toUpperCase();
        if (!Number.isInteger(data.qsoCount) || data.qsoCount < 1 || data.qsoCount > 2147483647) {
            throw Error('Počet spojení musí být kladné celé číslo bez uvozovek.');
        }
        if (data.diaryUrl) {
            try {
                if (!/^https?:\/\//i.test(data.diaryUrl)) throw Error();
                new URL(data.diaryUrl);
            } catch {
                throw Error('Odkaz na deník musí být platná adresa HTTP nebo HTTPS.');
            }
        }
        return data;
    }

    document.addEventListener('DOMContentLoaded', () => {
        const panel = document.getElementById('diary-import');
        if (!panel) return; // No open contest.
        const fields = document.getElementById('submission-form').elements;
        const status = document.getElementById('import-status');
        const text = document.getElementById('import-text');
        const file = document.getElementById('import-file');
        const drop = document.getElementById('import-drop');

        function message(kind, content) {
            status.className = 'alert alert-' + kind;
            status.textContent = content;
            status.hidden = false;
            panel.open = kind === 'danger';
        }

        function apply(raw) {
            const data = parse(raw);
            const missing = [];
            for (const [key, label] of [['contest', 'soutěž'], ['category', 'kategorii']]) {
                const select = fields.namedItem(key);
                if (select.readOnly) continue; // The test route always uses TEST.
                const choices = Array.from(select.options).filter(option => option.value);
                const choice = data[key] ? choices.find(option => option.value === data[key])
                    : choices.length === 1 ? choices[0] : null;
                select.value = choice?.value ?? '';
                if (!choice) missing.push(label);
            }
            // Never copy arbitrary JSON properties into form controls or hidden tokens.
            for (const key of ['callSign', 'qthName', 'qthLocator', 'qsoCount', 'diaryUrl', 'email']) {
                fields.namedItem(key).value = data[key];
            }
            fields.namedItem('diaryOptions').value = '';
            if (!data.email || !fields.namedItem('email').validity.valid) missing.push('e-mail');
            text.value = '';
            const hint = missing.length ? ' Doplňte ' + missing.join(', ') + '.' : '';
            message(missing.length ? 'warning' : 'success',
                'Hlášení je předvyplněné.' + hint + ' Před odesláním zkontrolujte údaje.');
        }

        document.getElementById('import-apply').addEventListener('click', () => {
            try { apply(text.value); } catch (error) { message('danger', error.message); }
        });

        async function read(files) {
            if (files.length !== 1 || !/\.json$/i.test(files[0].name)) {
                return message('danger', 'Vyberte právě jeden soubor s příponou .json.');
            }
            if (files[0].size > limit) return message('danger', tooLarge);
            let raw;
            try { raw = await files[0].text(); }
            catch { return message('danger', 'Soubor se nepodařilo přečíst. Zkuste vložit JSON ručně.'); }
            try { apply(raw); } catch (error) { message('danger', error.message); }
        }

        file.addEventListener('change', () => {
            if (file.files.length) read(file.files);
            file.value = '';
        });
        drop.addEventListener('dragover', event => {
            event.preventDefault();
            drop.classList.add('border-primary');
        });
        drop.addEventListener('dragleave', () => drop.classList.remove('border-primary'));
        drop.addEventListener('drop', event => {
            event.preventDefault();
            drop.classList.remove('border-primary');
            read(event.dataTransfer.files);
        });

        if (encoded !== null) {
            try {
                if (encoded.length > limit * 3) throw Error(tooLarge);
                apply(decodeURIComponent(encoded));
            } catch (error) {
                message('danger', error instanceof URIError
                    ? 'Odkaz je poškozený. Vložte JSON nebo vyberte soubor.' : error.message);
            }
        }
    });
})();
