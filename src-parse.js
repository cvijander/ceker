/* PARSER-START */
// items: [{s, x, y, w, p}] — y raste nadole, p = strana
function parseRez(items){
  const words=[];
  for(const it of items){
    const s=it.s; if(!s||!s.trim()) continue;
    const n=s.length, cw=it.w&&n?it.w/n:4;
    const re=/\S+/g; let m;
    while((m=re.exec(s))) words.push({s:m[0],x:it.x+m.index*cw,y:it.y+it.p*5000,p:it.p});
  }
  const norm=t=>t.normalize('NFD').replace(/[̀-ͯ]/g,'').toLowerCase();
  const find=re=>words.find(w=>re.test(norm(w.s)));
  const hK=find(/^kol\.?$/);
  const near=re=>hK?words.find(w=>re.test(norm(w.s))&&Math.abs(w.y-hK.y)<4):null;
  const hM=near(/^mesto$/), hJ=near(/^jed\.?$/), hV=near(/^vrsta$/);
  const titleW=words.find(w=>/^rezervacij/i.test(norm(w.s)));
  let rezNo='';
  if(titleW){const nx=words.find(w=>Math.abs(w.y-titleW.y)<4&&w.x>titleW.x&&/\d/.test(w.s)); if(nx) rezNo=nx.s;}
  if(!hK||!hM) return {rezNo,items:[],err:'Nisam našao zaglavlje tabele (Kol. / Mesto).'};
  const hC=words.filter(w=>/^cena$/.test(norm(w.s))&&w.x>hM.x&&Math.abs(w.y-hK.y)<4).sort((a,b)=>a.x-b.x)[0];
  const xV=hV?hV.x:hJ?hJ.x-150:hK.x-200, xJ=hJ?hJ.x:hK.x-25;
  const kolL=(xJ+hK.x)/2+2, kolR=(hK.x+hM.x)/2+4, mesR=hC?hC.x-2:hM.x+50;
  const end=words.filter(w=>/^ukupno/.test(norm(w.s))).map(w=>w.y).sort((a,b)=>a-b)[0]; const endY=(end===undefined?Infinity:end);
  const body=words.filter(w=>w.y>hK.y+3&&w.y<endY-2);
  // ponovljena zaglavlja na sledećim stranama
  const hdrY=new Set(words.filter(w=>/^(kol\.?|mesto|barkod|mere)$/.test(norm(w.s))).map(w=>Math.round(w.y)));
  body.sort((a,b)=>a.y-b.y||a.x-b.x);
  const lines=[];
  for(const w of body){
    const L=lines[lines.length-1];
    if(L&&Math.abs(L.y-w.y)<3) L.w.push(w); else lines.push({y:w.y,w:[w]});
  }
  const out=[]; let cur=null;
  for(const L of lines){
    if([...hdrY].some(y=>Math.abs(y-L.y)<12)) continue;
    const ws=L.w.sort((a,b)=>a.x-b.x);
    const left=ws.filter(w=>w.x<xV-2), name=ws.filter(w=>w.x<xJ-2&&(w.x>=xV-2||!/^\d+$/.test(w.s)));
    const kol=ws.filter(w=>w.x>=kolL&&w.x<kolR&&/^\d+([.,]\d+)?$/.test(w.s));
    const mes=ws.filter(w=>w.x>=kolR&&w.x<mesR&&/[A-Za-z]/.test(w.s));
    const leftNums=left.filter(w=>/^\d{1,7}$/.test(w.s));
    if(kol.length&&leftNums.length){
      cur={rb:+leftNums[0].s,sifra:leftNums[leftNums.length-1].s,ean:'',naziv:'',kol:parseFloat(kol[0].s.replace(',','.')),mesto:[]};
      out.push(cur);
    }
    if(!cur) continue;
    for(const w of ws) if(/^\d{8,14}$/.test(w.s)&&w.x<xJ&&!cur.ean) cur.ean=w.s;
    const nm=name.map(w=>w.s).join(' ');
    if(nm) cur.naziv+=(cur.naziv?' ':'')+nm;
    if(mes.length){const t=mes.map(w=>w.s).join(' ');cur.mraw=(cur.mraw?(/,\s*$/.test(cur.mraw)?cur.mraw+' ':cur.mraw):'')+t;}
  }
  for(const it of out){ it.naziv=it.naziv.replace(/^\d{8,14}\s*/,'').trim();
    it.mesto=String(it.mraw||'').split(',').map(x=>x.replace(/\s+/g,'').trim()).filter(Boolean); delete it.mraw; }
  // kupac i adresa isporuke (levi blok iznad naslova)
  let kupac='',adresa='';
  try{
    const iz=words.find(w=>/^izdavanja$/.test(norm(w.s)));
    const ty=titleW?titleW.y:(hK.y-20);
    const top=iz?iz.y-6:ty-120;
    const L=[];
    words.filter(w=>w.p===words[0].p&&w.y>=top&&w.y<ty-4&&w.x<330).sort((a,b)=>a.y-b.y||a.x-b.x).forEach(w=>{const l=L[L.length-1];if(l&&Math.abs(l.y-w.y)<3)l.t.push(w.s);else L.push({y:w.y,t:[w.s]})});
    const lines=L.map(l=>l.t.join(' ').trim()).filter(Boolean);
    const a=lines.find(l=>/^adresa isporuke/i.test(norm(l)));
    if(a)adresa=a.replace(/^adresa isporuke:?\s*/i,'');
    kupac=lines.find(l=>!/^(adresa|pib|mb|datum|mesto)/i.test(norm(l))&&/[a-z]/i.test(l))||'';
  }catch(e){}
  return {rezNo,kupac,adresa,items:out,err:out.length?'':'Tabela pronađena, ali nijedna stavka nije prepoznata.'};
}

// Dnevna lista porudžbina (EAN / mesto pakovanja / količina po artiklu)
function parsePor(items){
  var norm=function(t){return t.normalize('NFD').replace(/[̀-ͯ]/g,'').toLowerCase().trim()};
  var out=[],pages={};
  items.forEach(function(it){(pages[it.p]=pages[it.p]||[]).push(it)});
  var date='';
  Object.keys(pages).sort(function(a,b){return a-b}).forEach(function(p){
    var its=pages[p];
    var H={};its.forEach(function(it){var n=norm(it.s);
      if(n==='br.')H.br=it;else if(n==='datum')H.dat=it;else if(n==='ime i')H.ime=it;else if(n==='postanski')H.post=it;
      else if(n==='napomene')H.nap=it;else if(n==='artikli')H.art=it;else if(n==='artikli (nastavak)')H.nas=it;else if(n==='platforma')H.pla=it;
      else if(n==='grad')H.grad=it;else if(n==='kontakt')H.kon=it;});
    if(!H.art||!H.br)return;
    var hy=Math.max.apply(null,its.filter(function(it){return Math.abs(it.y-H.art.y)<12}).map(function(it){return it.y}))+4;
    var heads=Object.keys(H).map(function(k){return{k:k,c:H[k].x+H[k].w/2}});
    var col=function(it){var c=it.x+it.w/2,b=null,d=1e9;heads.forEach(function(h){var dd=Math.abs(h.c-c);if(dd<d){d=dd;b=h.k}});return b};
    var body=its.filter(function(it){return it.y>hy&&it.s.trim()});
    var rows=body.filter(function(it){return col(it)==='br'&&/^\d+$/.test(it.s.trim())}).sort(function(a,b){return a.y-b.y});
    var top=hy;rows.forEach(function(r){r.top=top;r.bot=2*r.y-top;if(r.bot<=r.y)r.bot=r.y+20;top=r.bot});
    var rowOf=function(y){for(var i=0;i<rows.length;i++)if(y>=rows[i].top-2&&y<rows[i].bot+2)return rows[i];
      var b=null,d=1e9;rows.forEach(function(r){var dd=Math.abs(r.y-y);if(dd<d){d=dd;b=r}});return b};
    rows.forEach(function(r){var inR=body.filter(function(it){return rowOf(it.y)===r}).sort(function(a,b){return a.y-b.y||a.x-b.x});
      r.kupac=inR.filter(function(it){return col(it)==='ime'}).map(function(it){return it.s.trim()}).join(' ');
      r.grad=inR.filter(function(it){return col(it)==='grad'}).map(function(it){return it.s.trim()}).join(' ');
      r.pla=inR.filter(function(it){return col(it)==='pla'}).map(function(it){return it.s.trim()}).join(' ');
      if(!date){var d=inR.filter(function(it){return col(it)==='dat'})[0];if(d)date=d.s.trim()}});
    ['art','nas'].forEach(function(cn){
      var ci=body.filter(function(it){return col(it)===cn}).sort(function(a,b){return a.y-b.y||a.x-b.x});
      var str='',map=[];
      ci.forEach(function(it){var t=it.s.trim();if(str&&!/-$/.test(str))str+=' ';var st=str.length;str+=t;map.push({a:st,b:str.length,y:it.y})});
      var re=/EAN:\s*(\d{8,14})\s*mesto\s*pakovanja:\s*(.*?)\s*koli[cč]ina:\s*(\d+(?:[.,]\d+)?)(?:\s*cena:\s*[\d.,]+)?/gi,m,last=0;
      while((m=re.exec(str))){
        var naziv=str.slice(last,m.index).trim();last=re.lastIndex;
        var yy=0;for(var i=0;i<map.length;i++)if(m.index>=map[i].a&&m.index<map[i].b+1){yy=map[i].y;break}
        var r=rowOf(yy);if(!r)continue;
        out.push({br:+r.s.trim(),kupac:r.kupac,grad:r.grad,pla:r.pla,ean:m[1],naziv:naziv,sifra:(naziv.split(' ')[0]||''),
          kol:parseFloat(m[3].replace(',','.')),mesto:m[2].split(/\s*,\s*/).filter(Boolean),y:+p*1e4+yy,cn:cn});
      }
    });
  });
  out.sort(function(a,b){return a.br-b.br||(a.cn<b.cn?-1:a.cn>b.cn?1:0)||a.y-b.y});
  var n={};out.forEach(function(o,i){n[o.br]=(n[o.br]||0)+1;o.rb=i+1;o.id='P'+String(o.br).padStart(3,'0')+'#'+n[o.br];
    o.rez='Br. '+o.br+(o.kupac?' · '+o.kupac:'')+(o.pla?' · '+o.pla:'');delete o.y;delete o.cn});
  return {rezNo:'Porudžbine '+(date||''),items:out,multi:true,err:out.length?'':'Nisam našao artikle u listi porudžbina.'};
}
/* PARSER-END */
if(typeof module!=='undefined') module.exports={parseRez,parsePor};
