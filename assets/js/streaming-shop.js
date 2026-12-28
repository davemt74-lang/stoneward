/* The listening page only browses. Product options, pricing checks and
   checkout stay with the existing store and ticket providers. */
(() => {
  'use strict';
  function create({panels,json,esc,icon}){
    const links='target="_blank" rel="noopener noreferrer"';
    const sources={
      tickets:{url:'api/ticketing.php?upcoming=1',title:'Upcoming shows',empty:'No upcoming shows announced.'},
      merch:{url:'api/storefront.php',title:'Merch',empty:'No merchandise available yet.'}
    };
    const requests=new Map();
    function money(cents,currency){
      if(!Number.isInteger(cents)||cents<0)return '';
      const code=/^[A-Z]{3}$/.test(currency)?currency:'USD';
      return esc(new Intl.NumberFormat(undefined,{style:'currency',currency:code}).format(cents/100));
    }
    function picture(src){
      if(!src)return '';
      try{
        const url=new URL(src,document.baseURI);
        if(url.username||url.password||url.protocol!=='https:'&&url.origin!==location.origin)return '';
        return '<img alt="" loading="lazy" decoding="async" src="'+esc(url.href)+'">';
      }catch{return '';}
    }
    function purchase(link,currency){
      const href=link.url;
      if(typeof href!=='string')return '';
      if(link.type==='external'){
        try{
          const url=new URL(href);
          if(url.protocol!=='https:'||url.username||url.password)return '';
        }catch{return '';}
      }else if(!/^\?view=(?:store&slug=[\w-]+|cart|(?:tickets|show)&id=[\w.%-]+)$/.test(href))return '';
      const price=link.price_cents>0?money(link.price_cents,currency):'';
      return `<a class="show-buy" href="${esc(href)}" ${links}>${esc(link.label||'Get tickets')}${price?' · '+price:''}${icon('launch')}</a>`;
    }
    function concert(show,currency){
      // Interpret venue calendar fields directly, even across time zones.
      const parts=/^(\d{4}-\d\d-\d\d)(?:T(\d\d:\d\d))?$/.exec(show.date);
      if(!parts)return '';
      const day=new Date(parts[1]+'T'+(parts[2]||'12:00')+':00Z');
      if(!Number.isFinite(day.getTime()))return '';
      const format=opts=>esc(day.toLocaleString(undefined,{timeZone:'UTC',...opts}));
      const buy=show.links.map(link=>purchase(link,currency)).join('');
      const poster=picture(show.poster);
      return `<article class="show-row">
        <time datetime="${esc(show.date)}"><span>${format({month:'short'})}</span><b>${day.getUTCDate()}</b><span>${parts[1].slice(0,4)}</span></time>
        ${poster?'<div class="show-poster">'+poster+'</div>':''}
        <div class="show-info">
          <small>${format({weekday:'long'})}${parts[2]?' · '+format({hour:'numeric',minute:'2-digit'}):''}</small>
          <h3>${esc(show.title||show.tour||show.venue||'Live show')}</h3>
          <p>${esc([show.venue,show.location].filter(Boolean).join(' · '))}</p>
        </div>
        <div class="show-links">${buy||'<span>Tickets not available yet</span>'}</div>
      </article>`;
    }
    function product(p,currency){
      const variants=(p.variants||[]).filter(v=>v.status==='active'&&v.available);
      const inStock=p.available&&(!p.variants?.length||variants.length);
      const prices=variants.map(v=>v.price_cents).filter(Number.isInteger);
      const price=prices.length?Math.min(...prices):p.price_cents;
      const compare=prices.length?variants.find(v=>v.price_cents===price)?.compare_at_price_cents:p.compare_at_price_cents;
      const from=prices.some(c=>c>price);
      const image=picture(p.image);
      const detail=`<span class="shop-art">${icon('bag')}${image}
          ${!inStock?'<span class="sold-out">Sold out</span>':''}</span>
        <span class="product-info"><small>${esc(p.category||'Merch')}</small><strong>${esc(p.label)}</strong>
        <span class="shop-price">${from?'From ':''}${money(price,currency)}
        ${!from&&compare>price?'<s>'+money(compare,currency)+'</s>':''}</span></span>`;
      return inStock?`<a class="shop-product" href="?view=store&amp;slug=${esc(encodeURIComponent(p.slug||p.id))}" ${links}>${detail}</a>`:
        `<article class="shop-product">${detail}</article>`;
    }
    async function show(key){
      const panel=panels[key],source=sources[key],ticket=Symbol();
      requests.set(key,ticket);
      const merch=key==='merch';
      panel.className='shop-panel';
      panel.innerHTML=`<div class="section-title"><h2>${source.title}</h2>
        ${merch?`<a class="shop-cart" href="?view=cart" ${links}>${icon('bag')}View cart</a>`:''}</div>
        <div class="shop-results" aria-busy="true"><p role="status">Loading ${merch?'merch':'shows'}…</p></div>`;
      const area=panel.querySelector('.shop-results');
      try{
        const data=await json(source.url);
        if(ticket!==requests.get(key))return;
        if(merch&&data.merch_status==='unavailable')throw Error();
        const list=merch?data.products.filter(p=>p.kind==='merch'&&(p.slug||p.id)):data.shows;
        const html=list.map(item=>merch?product(item,data.currency):concert(item,data.currency)).join('');
        area.innerHTML=html?`<div class="${merch?'shop-grid':'show-list'}">${html}</div>`:
          `<div class="shop-empty" role="status">${icon(merch?'bag':'ticket')}<strong>${source.empty}</strong></div>`;
        for(const img of area.querySelectorAll('img'))img.onerror=()=>img.remove();
      }catch{
        if(ticket!==requests.get(key))return;
        area.innerHTML=`<p role="status">Could not load ${merch?'merch':'shows'}.</p><button type="button" class="outline">Try again</button>`;
        area.querySelector('button').onclick=()=>show(key);
      }finally{area.removeAttribute('aria-busy');}
    }
    function reset(){
      for(const key of requests.keys())panels[key].replaceChildren();
      requests.clear();
    }
    return {show,reset};
  }
  window.SFStreamingShop={create};
})();
