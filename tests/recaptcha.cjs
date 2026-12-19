const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('resources/views/components/recaptcha.blade.php','utf8');
const code = source.match(/<script data-form=[^>]+>([\s\S]*?)<\/script>/)[1];
for (const formId of ['contact-form','submission-form']) {
    for (const mode of ['v3','enterprise']) {
        for (const loading of [true,false]) {
            test(formId+' '+mode+' '+(loading?'before':'after')+' DOM',async () => {
                let ready, submit, sent=0, token, warning, timeout, response;
                const form = {
                    addEventListener(name, callback) { assert.equal(name,'submit'); submit=callback; },
                    querySelector() { return token; },
                    appendChild(el) { if(el.name==='g-recaptcha-response') token=el; else warning=el; }
                };
                const document = {
                    currentScript:{dataset:{form:formId,mode,site:'test',action:'submit'}},
                    readyState:loading?'loading':'complete',
                    getElementById(id) { return id===formId && this.readyState!=='loading'?form:null; },
                    addEventListener(name,cb) { assert.equal(name,'DOMContentLoaded');ready=cb; },
                    createElement() { return {setAttribute(){}}; }
                };
                const window={};
                const HTMLFormElement={prototype:{submit(){assert.equal(this,form);sent++;}}};
                vm.runInNewContext(code,{document,window,HTMLFormElement,setTimeout(cb){timeout=cb;},clearTimeout(){}});
                if(loading) {assert.equal(submit,undefined);document.readyState='interactive';ready();}
                const event={preventDefault(){this.cancelled=true;}};
                await submit(event);
                assert.ok(event.cancelled);
                assert.equal(warning.hidden,false);
                assert.equal(sent,0);
                const api={ready(cb){cb();},execute(site,opts){
                    assert.equal(site,'test');assert.equal(opts.action,'submit');return response;
                }};
                window.grecaptcha=mode==='enterprise'?{enterprise:api}:api;
                response=Promise.reject(new Error('test failure'));
                await submit(event);
                assert.equal(sent,0);
                response=new Promise(()=>{});
                const wait=submit(event);timeout();await wait;
                assert.equal(sent,0);
                response='token';
                await Promise.all([submit(event),submit(event)]);
                assert.equal(sent,1);
                assert.equal(token.value,'token');
                assert.equal(warning.hidden,true);
            });
        }
    }
}
