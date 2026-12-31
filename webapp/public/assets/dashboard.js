'use strict';
document.querySelectorAll('form:has(input[name="action"][value="revoke"])').forEach(form => {
    form.addEventListener('submit', event => {
        if (!window.confirm('Revocare definitivamente la credenziale di questa regia? Per ricollegarla servirà un nuovo codice.')) event.preventDefault();
    });
});
// Non aggiornare mentre si copia un codice, si modifica un campo o si naviga altrove.
if (document.querySelector('.metrics:not(.alert-metrics)') && !document.querySelector('.pairing-result')) {
    setInterval(() => {
        const input = document.activeElement;
        if (!document.hidden && !document.querySelector('.app-topbar details[open], .app-topbar.nav-mobile-open') && (document.querySelector('input[name="label"]')?.value.trim() || '') === '' &&
            !['INPUT','TEXTAREA','BUTTON','A'].includes(input?.tagName) &&
            (window.getSelection()?.toString() || '') === '') location.replace('index.php?poll=1');
    }, 15000);
}

document.querySelectorAll('button[data-confirm]').forEach(button => {
  button.addEventListener('click', event => { if (!window.confirm(button.dataset.confirm)) event.preventDefault(); });
});

const obsPage=document.querySelector('[data-obs-refresh]');
if(obsPage) setInterval(()=>{
    if(!document.hidden && !document.querySelector('.app-topbar details[open], .app-topbar.nav-mobile-open') && !['INPUT','TEXTAREA','BUTTON','A','SELECT'].includes(document.activeElement?.tagName)
       && (window.getSelection()?.toString()||'')==='') location.replace(obsPage.dataset.obsRefresh+'&poll=1');
},10000);

// Prefill the title/profile only when an operator explicitly selects a YouTube template.
document.addEventListener('change', function(event){
    var select=event.target;
    if(select.id!=='youtube-template')return;
    var o=select.options[select.selectedIndex];
    if(!o || !o.value)return;
    var title=document.getElementById('schedule-title'), profile=document.getElementById('schedule-profile');
    if(title && !title.value)title.value=o.dataset.title||'';
    if(profile)profile.value=o.dataset.profile||'';
});

// Copy the stable public watch URL; the readonly field is also usable without Clipboard API.
document.querySelectorAll('button[data-copy-link]').forEach(button=>{
    button.addEventListener('click',async ()=>{
        try{
            await navigator.clipboard.writeText(button.dataset.copyLink);
            button.textContent='Link copiato';
        }catch{
            const field=button.closest('.yt-share')?.querySelector('input');
            if(field){field.focus();field.select();}
            button.textContent='Copia manualmente';
        }
    });
});
