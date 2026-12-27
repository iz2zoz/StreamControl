'use strict';
document.querySelectorAll('form:has(input[name="action"][value="revoke"])').forEach(form => {
    form.addEventListener('submit', event => {
        if (!window.confirm('Revocare definitivamente la credenziale di questa regia? Per ricollegarla servirà un nuovo codice.')) event.preventDefault();
    });
});
// Non aggiornare mentre si copia un codice, si modifica un campo o si naviga altrove.
if (document.querySelector('.metrics') && !document.querySelector('.pairing-result')) {
    setInterval(() => {
        const input = document.activeElement;
        if (!document.hidden && (document.querySelector('input[name="label"]')?.value.trim() || '') === '' &&
            !['INPUT','TEXTAREA','BUTTON','A'].includes(input?.tagName) &&
            (window.getSelection()?.toString() || '') === '') location.replace('index.php?poll=1');
    }, 15000);
}

document.querySelectorAll('button[data-confirm]').forEach(button => {
  button.addEventListener('click', event => { if (!window.confirm(button.dataset.confirm)) event.preventDefault(); });
});

const obsPage=document.querySelector('[data-obs-refresh]');
if(obsPage) setInterval(()=>{
    if(!document.hidden && !['INPUT','TEXTAREA','BUTTON','A','SELECT'].includes(document.activeElement?.tagName)
       && (window.getSelection()?.toString()||'')==='') location.replace(obsPage.dataset.obsRefresh+'&poll=1');
},10000);
