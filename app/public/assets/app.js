'use strict';

// ZUSTAND – kommt vollständig vom Server
let games=[],host=null,user='',power={status:'unset'};
let page='login',currentId,loggedIn=false;
const resources=['cpu','ram','disk','net'];
const names=['CPU','RAM','Speicher','Netzwerk'];
const units=[' %',' GB',' GB',' Mbit/s'];
const labels={online:'Online',starting:'Startet',stopping:'Stoppt',offline:'Offline'};
const rank={online:0,starting:1,stopping:2,offline:3};
const powerLabels={online:'Läuft',starting:'Startet',stopping:'Fährt herunter',offline:'Aus'};

const visible=()=>games.filter(g=>g.enabled);
const current=()=>games.find(g=>g.id===currentId);
const running=g=>g.servers.filter(s=>s.status!=='offline');
const active=g=>g.servers.filter(s=>s.status==='online').length;
const state=g=>active(g)?'online':g.servers.map(s=>s.status).sort((a,b)=>rank[a]-rank[b])[0]||'offline';
const sum=list=>resources.map(k=>{
 const known=list.map(s=>s.usage[k]).filter(v=>v!==null);
 return known.length?known.reduce((a,b)=>a+b,0):null;
});
const fmt=(v,i)=>v===null?'–':v.toLocaleString('de-DE',{maximumFractionDigits:i===1||(i!==2&&v<10)?1:0})+units[i];
function duration(seconds){
 if(seconds===null)return '–';
 const m=Math.floor(seconds/60),h=Math.floor(m/60),d=Math.floor(h/24);
 if(m<1)return '< 1 Min.';
 return d?`${d} Tg. ${h%24} Std.`:h?`${h} Std. ${m%60} Min.`:`${m} Min.`;
}

// VERBINDUNG
async function api(path,body){
 let response;
 try{
  response=await fetch('/api/'+path,body===undefined?{}:{method:'POST',headers:{'Content-Type':'application/json','X-NodeDeck':'1'},body:JSON.stringify(body)});
 }catch{throw new Error('Keine Verbindung zum Panel.')}
 const data=await response.json().catch(()=>({error:'Das Panel antwortet nicht richtig.'}));
 if(response.ok)return data;
 const error=new Error(data.error);
 if(response.status===401&&loggedIn){leave();error.silent=true}
 throw error;
}
function accept(data){
 const before=new Map(games.flatMap(g=>g.servers).map(s=>[s.id,s.status]));
 ({games,host,user,power}=data);
 const changed=games.flatMap(g=>g.servers).filter(s=>before.has(s.id)&&before.get(s.id)!==s.status);
 if(changed.length)document.querySelector('#live').textContent=changed.map(s=>s.name+': '+labels[s.status]).join(', ');
}
// Es läuft immer nur eine Abfrage. Aktionen haben Vorrang und verwerfen eine ältere Antwort.
let request=0,busy=0;
async function update(path,body){
 if(busy&&body===undefined)return;
 const id=++request;
 busy++;
 try{
  const data=await api(path,body);
  if(id!==request||!loggedIn)return;
  accept(data);notice('');render(false);
 }catch(error){
  if(!error.silent)notice(error.message,body!==undefined);
 }finally{busy--}
}
let noticeTimer;
function notice(text,brief=false){
 const box=document.querySelector('#notice');
 // Eine Abfrage im Hintergrund räumt kurze Hinweise nicht vorzeitig weg
 if(!text&&box.dataset.brief)return;
 clearTimeout(noticeTimer);
 box.textContent=text;box.hidden=!text;
 if(brief)box.dataset.brief='1';else delete box.dataset.brief;
 if(brief)noticeTimer=setTimeout(()=>{delete box.dataset.brief;notice('')},6000);
}
function leave(){
 loggedIn=false;games=[];host=null;user='';power={status:'unset'};
 if(dialog.open)dialog.close();
 go('login',undefined,'replaceState');
}

// NAVIGATION mit Verlauf, damit die Zurück-Taste im Panel bleibt
function go(target,game,mode='pushState'){
 if(mode==='pushState'&&target===page&&game===currentId){window.scrollTo(0,0);return}
 if(mode==='pushState')history.replaceState({...history.state,y:window.scrollY},'');
 history[mode]({page:target,game},'');
 page=target;currentId=game;render();
}
history.scrollRestoration='manual';
window.addEventListener('popstate',e=>{
 const to=e.state;
 if(!loggedIn||!to||to.page==='login')return;
 if(dialog.open)dialog.close();
 page=to.page;currentId=to.game;render();
 window.scrollTo(0,to.y||0);
});

// Stopp und Neustart nur nach Rückfrage, wenn Spieler betroffen sein können
const dialog=document.querySelector('dialog');
let pending;
function ask(s,action){
 const run=()=>update(`servers/${s.id}/${action}`,{});
 if(action==='start'||s.status!=='online'||s.players===0)return run();
 pending=run;
 dialog.querySelector('h2').textContent=`„${s.name}“ ${action==='stop'?'stoppen':'neu starten'}?`;
 dialog.querySelector('p').textContent=s.players===null?'Verbundene Spieler werden getrennt.':s.players===1?'1 Spieler ist gerade verbunden und wird getrennt.':`${s.players} Spieler sind gerade verbunden und werden getrennt.`;
 dialog.querySelector('[data-answer=yes]').textContent=action==='stop'?'Stoppen':'Neu starten';
 dialog.showModal();
}

function askPower(action){
 const run=()=>update('power/'+action,{});
 if(action!=='shutdown')return run();
 pending=run;
 dialog.querySelector('h2').textContent='Gameserver-Rechner herunterfahren?';
 dialog.querySelector('p').textContent='Alle Gameserver darauf werden beendet. Danach schaltet Home Assistant die Steckdose ab, starten kannst du ihn hier wieder.';
 dialog.querySelector('[data-answer=yes]').textContent='Herunterfahren';
 dialog.showModal();
}

// DARSTELLUNG
const app=document.querySelector('#app');
// Alle Namen und Texte laufen hier durch, damit eingegebenes HTML nie ausgeführt wird
const esc=v=>String(v).replace(/[&<>"']/g,c=>'&#'+c.charCodeAt(0)+';');
const paths={
 games:'M7 6h10q3 0 4 5l1 6q0 5-4 2l-3-3H9l-3 3q-4 3-4-2l1-6q1-5 4-5Z M6 11h4m-2-2v4m8-3h.1m2 2h.1',
 host:'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
 settings:'M10 2h4l.7 2.7 2 .9 2.5-1.1 2.1 3.6-2 2.1v3.6l2 2.1-2.1 3.6-2.5-1.1-2 .9L14 22h-4l-.7-2.7-2-.9-2.5 1.1-2.1-3.6 2-2.1v-3.6l-2-2.1 2.1-3.6 2.5 1.1 2-.9Z M15.5 12a3.5 3.5 0 1 1-7 0 3.5 3.5 0 1 1 7 0',
 logout:'M10 3H4v18h6m-1-9h13m-5-5 5 5-5 5',
 arrow:'M4 12h16m-7-7 7 7-7 7',
 user:'M16 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0 M4 21q0-6 8-6t8 6',
 lock:'M5 10h14v11H5z M8 10V7a4 4 0 0 1 8 0v3 M12 14v3',
 rack:'M3 3h18v7H3z M3 14h18v7H3z M7 6.5h1M7 17.5h1',
 start:'M6 4v16l13-8Z',stop:'M5 5h14v14H5Z',restart:'M3 4v6h6M3 10a9 9 0 1 1 1 7',
 power:'M12 2v9 M6.3 5.7a8 8 0 1 0 11.4 0',copy:'M8 8h12v12H8z M4 16V4h12',
 cpu:'M5 5h14v14H5z M9 9h6v6H9z M9 2v3m6-3v3M9 19v3m6-3v3M2 9h3m-3 6h3M19 9h3m-3 6h3',
 ram:'M2 6h20v11H2z M6 10v3m4-3v3m4-3v3m4-3v3M6 17v2m6-2v2m6-2v2',
 disk:'M2 14l4-10h12l4 10v6H2zM2 14h20m-5 3h1',
 net:'M7 20V4L2 9m5-5 5 5m5-5v16l-5-5m5 5 5-5'
};
const icon=k=>'<svg aria-hidden="true" viewBox="0 0 24 24"><path d="'+paths[k]+'"/></svg>';
const brand='<div class="brand"><svg viewBox="0 0 36 36" aria-hidden="true"><path d="M1 10 18 1l17 9-17 9ZM1 15l17 9 17-9v6l-17 9L1 21Z M1 26l17 9 17-9v3l-17 9L1 29Z"/></svg>NodeDeck</div>';
const cover=(g,css='')=>g.cover?`<img ${css} alt="" src="${esc(g.cover)}" style="object-position:50% ${Number(g.focus)}%">`:'';
const tag=status=>`<span class="tag ${status}">${labels[status]}</span>`;
const toggle=(key,on,title,shown=false)=>`<button class="switch" role="switch" data-toggle="${esc(key)}" aria-checked="${on}" aria-label="${esc(title)}">${shown?esc(title):''}<i></i></button>`;
function loginView(){
 const art=JSON.parse(document.body.dataset.art);
 return `<div class="login"><form data-form="login">${brand}<h1>Willkommen zurück</h1><p>Melde dich bei deinem Serverpanel an.</p>
 <label>Benutzername<span class="field">${icon('user')}<input name="username" autocomplete="username" autocapitalize="none" required placeholder="Dein Benutzername"></span></label>
 <label>Passwort<span class="field">${icon('lock')}<input name="password" type="password" autocomplete="current-password" required placeholder="Dein Passwort"></span></label>
 <button class="primary">Anmelden ${icon('arrow')}</button><p class="error" role="alert"></p></form>
 <div class="art">${art.map(g=>'<div class="slice">'+cover(g)+'</div>').join('')}</div></div>`;
}
function nav(){
 return '<nav>'+brand+Object.entries({games:'Spiele',host:'Übersicht',settings:'Einstellungen',logout:'Abmelden'}).map(([k,t])=>`<button data-page="${k}" ${(page==='detail'?'games':page)===k?'aria-current="page"':''}>${icon(k)}${t}</button>`).join('')+'</nav>';
}
const empty=()=>`<div class="box empty">${icon('games')}<h2>Noch keine Spiele eingebunden</h2><p>Wähle in den Einstellungen deine Spiele aus.</p><button class="primary" data-page="settings">Spiele auswählen</button></div>`;
function home(){
 const demo=games.filter(g=>g.demo),list=visible();
 return `<header class="between"><h1>Meine Spiele</h1>${demo.length?toggle('*',demo.some(g=>g.enabled),'Demo · Beispielspiele',true):''}</header>`+
 (list.length?`<div class="grid">${list.map(g=>`<button class="cover" data-key="${esc(g.id)}" data-game="${esc(g.id)}">${cover(g)}${tag(state(g))}
 <span class="caption between"><span><strong>${esc(g.name)}</strong><span class="row">${icon('rack')}${active(g)} aktive${active(g)===1?'r':''} Server</span></span><span class="circle">${icon('arrow')}</span></span></button>`).join('')}</div>`:empty());
}
function metrics(keys,values){
 return '<div class="metrics">'+keys.map((k,i)=>`<div><small>${k}</small><b>${values[i]}</b></div>`).join('')+'</div>';
}
function players(s){
 if(s.players===null)return s.slots===null?'–':'– / '+s.slots;
 return s.players+(s.slots===null?'':' / '+s.slots);
}
function address(g,s){
 if(!s.port)return '';
 const target=esc(location.hostname+':'+s.port);
 return `<p class="address">Adresse: ${g.id==='testserver'&&s.status==='online'?`<a href="http://${target}" target="_blank" rel="noopener">${target}</a>`:target}</p>`;
}
const buttons={offline:['start'],starting:['stop'],stopping:[],online:['stop','restart']};
function detail(){
 const g=current();
 if(!g)return empty();
 return `<button class="back" data-page="games">${icon('arrow')}Alle Spiele</button><div class="hero">${cover(g)}<h1>${esc(g.name)}</h1><p>${esc(g.description)}</p></div>
 <h2 class="section">Server (${g.servers.length})</h2><div class="stack">`+
 [...g.servers].sort((a,b)=>rank[a.status]-rank[b.status]).map(s=>`<article class="server box" tabindex="-1" data-key="${s.id}"><div class="between"><h3>${esc(s.name)}</h3>${tag(s.status)}</div>
 ${metrics(['Spieler','CPU','RAM','Laufzeit'],[players(s),fmt(s.usage.cpu,0),fmt(s.usage.ram,1),duration(s.uptime)])}${address(g,s)}${s.error?`<p class="error">${esc(s.error)}</p>`:''}
 <div class="actions">${buttons[s.status].map(a=>`<button data-server="${s.id}" data-action="${a}">${icon(a)}${{start:'Start',stop:'Stopp',restart:'Neustart'}[a]}</button>`).join('')}</div></article>`).join('')+'</div>';
}
function gameTitle(g){
 return `<div class="row">${cover(g,'class="thumb"')}<h3>${esc(g.name)}</h3></div>`;
}
function hostView(){
 const list=visible().filter(g=>running(g).length);
 const usage=servers=>metrics(names,sum(servers).map(fmt));
 const values=host?[host.cpu,host.ram,host.disk,host.net]:[null,null,null,null];
 const capacity=host?[100,host.ram_total,host.disk_total,null]:[null,null,null,null];
 return `<header><h1>Übersicht</h1></header>${powerBox()}<h2 class="section">Auslastung des Hosts</h2>${host?'':'<p class="error">Der Agent meldet sich nicht. Echte Server lassen sich gerade nicht steuern.</p>'}<div class="host">${values.map((v,i)=>`<div class="box meter"><div class="row">${icon(resources[i])}${names[i]}</div><b>${fmt(v,i)}</b>${i===3?'':`<div class="bar"><i style="width:${capacity[i]?Math.min(100,100*v/capacity[i]).toFixed(1):0}%"></i></div>`}<small>${i===3?'alle Gameserver':capacity[i]?'von '+fmt(capacity[i],i===1?2:i):'–'}</small></div>`).join('')}</div>
 ${list.some(g=>g.demo)?'<p>Beispielspiele sind simuliert und zählen hier nicht mit.</p>':''}
 <h2 class="section">Laufende Server</h2><div class="stack">${list.map(g=>`<article class="box" data-key="${esc(g.id)}"><div class="between">${gameTitle(g)}<small>${g.demo?'Demo · ':''}Gesamt</small></div>${usage(running(g))}${running(g).map(s=>`<div class="line" data-key="${s.id}"><div class="between"><b>${esc(s.name)}</b>${tag(s.status)}</div>${usage([s])}</div>`).join('')}</article>`).join('')||'<div class="box muted">Derzeit läuft kein Server.</div>'}</div>`;
}
function powerBox(){
 const p=power;
 if(p.status==='unset')return `<h2 class="section">Gameserver-Rechner</h2><div class="box muted between">Noch nicht eingerichtet.<button class="ghost" data-page="settings">${icon('settings')}Einrichten</button></div>`;
 const actions={offline:p.webhook?['start']:[],online:['shutdown'],starting:[],stopping:[]}[p.status];
 return `<h2 class="section">Gameserver-Rechner</h2><article class="box" data-key="power"><div class="between"><h3>${esc(p.host)}</h3><span class="tag ${p.status}">${powerLabels[p.status]}</span></div>
 ${p.error?`<p class="error">${esc(p.error)}</p>`:''}${p.status==='offline'&&!p.webhook?'<p>Zum Starten fehlt in den Einstellungen die Webhook-Adresse.</p>':''}
 ${actions.length?`<div class="actions">${actions.map(a=>`<button data-power="${a}">${icon(a==='start'?'start':'power')}${a==='start'?'Starten':'Herunterfahren'}</button>`).join('')}</div>`:''}</article>`;
}
function powerSettings(){
 const p=power,input=(name,label,ic,value,extra='')=>`<label>${label}<span class="field">${icon(ic)}<input name="${name}" value="${esc(value)}" ${extra}></span></label>`;
 return `<h2 class="section">Gameserver-Rechner</h2><div class="box"><div class="profile"><form data-form="power">
 ${input('host','Rechner (Name oder IP)','rack',p.host,'placeholder="192.168.178.92" autocapitalize="none" spellcheck="false"')}
 ${input('port','SSH-Port','net',p.port||22,'inputmode="numeric" pattern="[0-9]*" required')}
 ${input('user','SSH-Benutzer','user',p.user,'placeholder="nodedeck" autocapitalize="none" spellcheck="false"')}
 ${input('webhook','Webhook zum Starten (z. B. Home Assistant)','start',p.webhook,'type="url" placeholder="http://192.168.178.10:8123/api/webhook/…" spellcheck="false"')}
 <button class="ghost">${icon('settings')}Speichern</button></form><p role="status">${esc(powerResult)}</p></div>
 ${p.authorized?`<div class="line"><b>Schlüssel für den Rechner</b><p>Diese Zeile gehört auf dem Rechner in <code>~/.ssh/authorized_keys</code> des SSH-Benutzers. Der Schlüssel darf damit nur herunterfahren.</p><div class="key" id="power-key">${esc(p.authorized)}</div><div class="actions"><button data-power="copy">${icon('copy')}${Date.now()-copiedAt<2000?'Kopiert':'Kopieren'}</button></div></div>`:''}
 ${p.fingerprint?`<div class="line"><b>Host-Schlüssel des Rechners</b><p>Beim ersten Herunterfahren übernommen: <code>${esc(p.fingerprint)}</code></p><div class="actions"><button data-power="hostkey">${icon('restart')}Zurücksetzen</button></div></div>`:''}
 </div><p>Zum Einschalten ruft NodeDeck den Webhook auf, zum Beispiel eine Home-Assistant-Automation, die die Steckdose des Rechners einschaltet.</p>`;
}
function settings(){
 const field=(name,label,auto)=>`<label>${label}<span class="field">${icon('lock')}<input type="password" name="${name}" autocomplete="${auto}" required></span></label>`;
 return `<h1>Einstellungen</h1><h2 class="section">Spiele auswählen</h2><div class="box">${games.map(g=>`<div class="line between" data-key="${esc(g.id)}">${gameTitle(g)}${toggle(g.id,g.enabled,g.name+' hosten')}</div>`).join('')}</div><p>Aktivierte Spiele werden gehostet und auf der Startseite angezeigt.</p>
 <h2 class="section">Profil</h2><div class="box"><div class="profile"><label>Benutzername<span class="field">${icon('user')}<input disabled value="${esc(user)}"></span></label>
 <form data-form="password">${field('current','Aktuelles Passwort','current-password')}${field('new','Neues Passwort (mindestens 10 Zeichen)','new-password')}${field('repeat','Neues Passwort wiederholen','new-password')}<button class="ghost">${icon('lock')}Passwort ändern</button></form><p id="profile-result" role="status">${esc(profileResult)}</p></div></div>${powerSettings()}`;
}
// Gleicht vorhandene Elemente an und ändert nur, was sich wirklich unterscheidet
function patch(old,next){
 const wanted=[...next.childNodes];
 wanted.forEach((n,i)=>{
  let o=old.childNodes[i];
  const key=n.dataset?.key;
  if(key!==undefined){
   const hit=[...old.children].find(c=>c.dataset.key===key);
   if(!hit){old.insertBefore(n,o||null);return}
   if(hit!==o)old.insertBefore(hit,o||null);
   o=hit;
  }
  if(!o){old.append(n);return}
  if(o.nodeName!==n.nodeName||o.dataset?.key!==key){o.replaceWith(n);return}
  if(o.nodeType!==1){if(o.nodeValue!==n.nodeValue)o.nodeValue=n.nodeValue;return}
  for(const {name} of [...o.attributes])if(!n.hasAttribute(name))o.removeAttribute(name);
  for(const {name,value} of n.attributes)if(o.getAttribute(name)!==value)o.setAttribute(name,value);
  patch(o,n);
 });
 while(old.childNodes.length>wanted.length)old.lastChild.remove();
}
let profileResult='',powerResult='',copiedAt=0;
const views={games:home,detail,host:hostView,settings};
function render(navigate=true){
 if(page==='login'){if(navigate)app.innerHTML=loginView()}
 else if(navigate)app.innerHTML=nav()+'<main><div class="wrap">'+views[page]()+'</div></main>';
 else{
  const focused=document.activeElement,card=focused?.closest('article');
  const next=document.createElement('template');next.innerHTML=views[page]();
  patch(app.querySelector('.wrap'),next.content);
  if(app.contains(focused)||card?.isConnected)(focused.isConnected?focused:card).focus({preventScroll:true});
 }
 if(navigate){
  document.title=({games:'Spiele',detail:current()?.name,host:'Übersicht',settings:'Einstellungen'}[page]||'Anmelden')+' · NodeDeck';
  window.scrollTo(0,0);
 }
}

// EREIGNISSE
const forms={
 async login(form,values){
  const error=form.querySelector('.error');
  error.textContent='';
  try{
   const data=await api('login',values);
   accept(data);loggedIn=true;profileResult='';go('games',undefined,'replaceState');
  }catch(e){error.textContent=e.message;form.password.select()}
 },
 async power(form,values){
  try{
   accept(await api('power',{host:values.host,port:Number(values.port),user:values.user,webhook:values.webhook}));
   powerResult='Gespeichert.';
  }catch(e){
   if(e.silent)return;
   powerResult=e.message;
  }
  render(false);
 },
 async password(form,values){
  if(values.new!==values.repeat){profileResult='Die neuen Passwörter stimmen nicht überein.';return render(false)}
  try{
   accept(await api('password',{current:values.current,new:values.new}));
   profileResult='Passwort geändert.';form.reset();
  }catch(e){
   if(e.silent)return;
   profileResult=e.message;
  }
  render(false);
 }
};
app.addEventListener('submit',async e=>{
 e.preventDefault();
 const form=e.target,button=form.querySelector('button');
 button.disabled=true;
 await forms[form.dataset.form](form,Object.fromEntries(new FormData(form)));
 button.disabled=false;
});
app.addEventListener('click',async e=>{
 const button=e.target.closest('button');
 if(!button)return;
 const d=button.dataset;
 if(d.page==='logout'){
  try{await api('logout',{});leave()}catch(error){if(!error.silent)notice(error.message,true)}
 }else if(d.page){profileResult='';powerResult='';go(d.page)}
 else if(d.game)go('detail',d.game);
 else if(d.toggle){
  const enabled=button.getAttribute('aria-checked')!=='true';
  update(d.toggle==='*'?'demo':'games/'+d.toggle,{enabled});
 }else if(d.action)ask(current().servers.find(s=>s.id===Number(d.server)),d.action);
 else if(d.power==='copy'){
  const text=power.authorized;
  try{await navigator.clipboard.writeText(text);copiedAt=Date.now();render(false);setTimeout(()=>render(false),2100)}
  catch{getSelection().selectAllChildren(document.querySelector('#power-key'))}
 }else if(d.power)askPower(d.power);
});
dialog.addEventListener('click',e=>{
 const answer=e.target.closest('button')?.dataset.answer;
 if(!answer&&e.target!==dialog)return;
 dialog.close();
 if(answer==='yes')pending();
});

(async()=>{
 try{accept(await api('state'));loggedIn=true;go('games',undefined,'replaceState')}
 catch{render()}
 setInterval(()=>{if(loggedIn&&!document.hidden)update('state')},2500);
 document.addEventListener('visibilitychange',()=>{if(loggedIn&&!document.hidden)update('state')});
})();
