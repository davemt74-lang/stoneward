// The player owns navigation and authentication. Load offers only on the pricing page.
window.SFStreamingPlans = {
  create({json,request,owner,auth,icon,esc,refreshViewer,updateAgent}){
    let active,deliveryUser,deliveryStatus,poll;
    const money=cents=>new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(cents/100);
    const price=p=>p.monthly_price_cents?money(p.monthly_price_cents)+' / month':'Free';
    const intro=p=>p.name+' · '+price(p)+'. '+(p.monthly_price_cents?'You’ll review the price before paying.':'No payment required.');
    const delivery=(id,status)=>{deliveryUser=Number(id);deliveryStatus=status;};
    const action=(key,label,primary=false)=>`<button type="button" data-plan-action="${key}" class="${primary?'accent':'plan-text'}">${esc(label)}</button>`;
    const back=`<button class="back" data-go="plans">${icon('left')}All plans</button>`;
    const music=`<button class="plan-text" data-go="home">Back to music</button>`;
    function benefits(p){
      const lines=Array.isArray(p.features)?p.features.filter(x=>typeof x==='string'):[];
      const b=p.membership?.enabled&&p.membership.benefits;
      if(b){
        if(b.merch_discount_percent)lines.push(b.merch_discount_percent+'% off merchandise');
        if(b.early_access_days)lines.push('Early access by '+b.early_access_days+' days');
        for(const [flag,label] of Object.entries({vip_access:'VIP access',priority_presale:'Priority presale',
            member_content:'Member content',exclusive_downloads:'Exclusive downloads',member_only_offers:'Members-only offers'})){
          if(b[flag])lines.push(label);
        }
      }
      if(p.membership?.agent_access)lines.push('Agent access');
      if(p.monthly_tokens)lines.unshift(p.monthly_tokens.toLocaleString('en-US')+' Active Tokens per month');
      if(p.trial_days)lines.push(p.trial_days+'-day trial for new accounts'+(p.trial_tokens?' with '+p.trial_tokens.toLocaleString('en-US')+' tokens':''));
      return [...new Set(lines)].map(x=>`<li>${icon('check')}${esc(x)}</li>`).join('');
    }
    function card(p,a,review=false){
      const current=a?.plan===p.id&&['active','trialing'].includes(a.status);
      const tag=current?(a.status==='trialing'?'Your trial':'Current plan'):p.is_featured?'Featured':p.monthly_price_cents?'Monthly':'No charge';
      const name=p.membership?.enabled&&p.membership.badge;
      return `<article class="plan-card${p.is_featured?' featured':''}" data-plan="${p.id}">
        <small>${esc(tag)}${name&&name!==p.name?' · '+esc(name):''}</small>
        <h2>${esc(p.name)}</h2>
        <div class="plan-amount">${p.monthly_price_cents?money(p.monthly_price_cents)+'<span> / month</span>':'Free'}</div>
        ${p.description?`<p>${esc(p.description)}</p>`:''}
        <ul>${benefits(p)}</ul>
        ${!p.checkout_ready&&!current&&!a?.managed?'<p class="billing-note">Paid checkout is currently unavailable.</p>':''}
        ${review?'':`<button class="accent" data-go="plans" data-id="${p.id}">${current?'View plan':a?.managed?'View details':'Choose plan'}${icon('right')}</button>`}
      </article>`;
    }
    function step(p,a,billing,test,verifiedId){
      const paid=p.monthly_price_cents>0,same=a?.plan===p.id;
      const text=(title,body,buttons)=>`<h2>${title}</h2><p>${esc(body)}</p><div class="plan-actions">${buttons}</div>`;
      if(verifiedId&&a?.id!==verifiedId){
        if(a)return text('Switch accounts','This link verified a different account. Sign out, then sign in with the address you just verified.',
          '<button class="accent" data-action="logout">Sign out</button>');
        return text('Email verified','Sign in with the address you just verified to continue with '+p.name+'.',action('login','Sign in',true));
      }
      if(!a){
        if(billing==='success')return text('Check your subscription','Sign in to confirm the status of your payment.',action('login','Sign in',true));
        return text('Create your account',!p.checkout_ready?'You can register now and come back to pay when checkout is available.':paid?'Verify your email, then continue to checkout. Creating an account won’t charge you.':'Sign up for free. No payment details are needed.',
          action('register','Register',true)+action('login','Already registered? Sign in'));
      }
      if(same&&a.status==='active')return text('Your plan is active',p.name+' is active for '+a.email+'.',music);
      if(billing==='success')return text('Waiting for confirmation','We haven’t received confirmation for this plan yet. Check your status before starting another payment.',action('refresh','Check status',true)+music);
      if(a.managed)return text('Manage your subscription','You already have a billing account. Review your current plan and available changes in Stripe.',action('portal','Manage billing',true));
      if(!paid){
        if(same&&a.status==='trialing')return text('Your trial is active','You can keep listening with your current account.',music);
        return text('Confirm free plan',p.name+' will be linked to '+a.email+'. No payment details are needed.',action('checkout','Activate free plan',true));
      }
      if(!a.verified){
        const failed=deliveryUser===a.id&&['logged','failed'].includes(deliveryStatus);
        return text('Verify your email',failed?'Email delivery is unavailable. Your account is saved. Please contact support or try again later.':
          'Open the verification link sent to '+a.email+'. If you’ve already verified, check again here.',
          action('refresh','I’ve verified my email',true)+action('resend','Resend verification email'));
      }
      if(!p.checkout_ready)return text('Checkout unavailable','Payments for this package aren’t available yet. You can keep listening for free.',music);
      const trial=same&&a.status==='trialing'?'Your trial is active. Paying now starts the paid plan immediately. ':'';
      return text('Review payment',trial+price(p)+' for '+a.email+'. Renews monthly until canceled. You’ll confirm payment on Stripe.',
        action('checkout',test?'Continue to test checkout':'Continue to checkout',true)+music);
    }
    async function show(root,id){
      const route=new URL(location.href);
      const billing=route.searchParams.get('plan')===String(id)?route.searchParams.get('billing'):'';
      const token=new URLSearchParams(route.hash.slice(1)).get('verify');
      clearTimeout(poll);
      let busy=false,revision=0,checks=0,verifiedId=0,message='';
      active={root,refresh:()=>{if(!busy)void load();}};
      const live=()=>root.isConnected&&active.root===root;
      const feedback=text=>{
        if(!live())return;
        const status=root.querySelector('[role="status"]');
        status.textContent=text;
        if(status.getBoundingClientRect().top<0)status.scrollIntoView({block:'center'});
      };
      async function load(){
        clearTimeout(poll);
        const run=++revision;
        try{
          const info=await json('api/plans.php?entry=live_streaming');
          if(!live()||run!==revision)return;
          const {plans,account:a,test_mode:test}=info;
          if((a?.id||0)!==owner()){void refreshViewer();return;}
          updateAgent(a?.agent_access);
          const selected=plans.find(p=>String(p.id)===String(id));
          active.selected=selected;
          const wrongAccount=verifiedId&&a?.id!==verifiedId;
          const billingLink=!wrongAccount&&a?.managed&&(!selected||selected.id===a.plan&&a.status==='active')?action('portal','Manage billing'):'';
          const alert=message||(billing==='canceled'?'Checkout canceled. You can choose a plan whenever you’re ready.':
            id&&!selected?'This plan is no longer available. Choose another plan below.':'');
          const status=`<p class="plan-status" role="status">${esc(alert)}</p>`;
          if(selected){
            root.innerHTML=`<header>${back}${billingLink}</header>${status}
              <div class="plan-review">${card(selected,a,true)}
                <section class="plan-step">${test&&selected.monthly_price_cents?'<small>Stripe test mode · No real charges</small>':''}
                  ${step(selected,a,billing,test,verifiedId)}
                </section>
              </div>`;
            // Wait briefly for the payment webhook. Never auto-submit a checkout or credit the return link.
            if(billing==='success'&&a&&!(a.plan===selected.id&&a.status==='active')&&checks<3){
              poll=setTimeout(()=>{if(live()&&!busy&&!document.hidden)void load();},2500*2**checks++);
            }
          }else{
            root.innerHTML=`<header><div><h1>Pricing &amp; Plans</h1>
              <p>Streaming is free. Compare monthly benefits and Agent access.</p></div>${billingLink}</header>
              ${status}${plans.length?`<div class="plan-grid">${plans.map(p=>card(p,a)).join('')}</div>`:
              `<section class="no-plans"><h2>No public packages yet</h2><p>Keep listening for free, or create an account to save your playlists across devices.</p>${!a?action('register','Create a free account',true):''}${music}</section>`}`;
          }
          root.onclick=async e=>{
            const btn=e.target.closest('button[data-plan-action]');
            if(!btn||busy||!live())return;
            const kind=btn.dataset.planAction;
            if(['register','login'].includes(kind)){auth(kind,'',selected);return;}
            if(kind==='refresh'){message='';void load();return;}
            if(!a||a.id!==owner())return;
            busy=true;btn.disabled=true;
            feedback(kind==='resend'?'Sending verification email…':'Opening billing…');
            try{
              if(kind==='resend'){
                const result=await request({action:'resend_verification',plan_id:selected.id});
                delivery(a.id,result.delivery_status);
                message=['logged','failed'].includes(result.delivery_status)?'Email delivery is unavailable. Please try again later.':result.message;
                if(live())await load();
                return;
              }
              const post=kind==='portal'?{action:'portal'}:{action:'choose_package',package_id:selected.id,monthly_price_cents:selected.monthly_price_cents};
              const result=await json('api/subscription.php',{...post,entry:'live_streaming'},info.csrf);
              if(!live()||owner()!==a.id)return;
              if(result.local){
                message='';
                await load();return;
              }
              const next=new URL(result.checkout_url||result.portal_url);
              if(next.protocol!=='https:')throw new Error('Billing link unavailable.');
              location.assign(next.href);
            }catch(error){
              feedback(error.status===401||error.status===403?'Your session changed. Reload this page to continue.':error.message);
            }finally{busy=false;btn.disabled=false;}
          };
        }catch{
          if(!live()||run!==revision)return;
          root.onclick=null;
          root.innerHTML=`<h1>Pricing &amp; Plans</h1><p role="status">Plans are temporarily unavailable.</p>${action('retry','Try again',true)}${music}`;
          root.querySelector('[data-plan-action]').onclick=()=>void load();
        }
      }
      if(token){
        route.hash='';history.replaceState(history.state,'',route);
        busy=true;
        try{
          const result=await request({action:'verify_email',token});
          verifiedId=result.result.user_id;
          message=result.user?.id===verifiedId?'Email verified.':'';
        }catch(error){message=error.message;}
        finally{busy=false;}
      }
      if(live())await load();
    }
    return {intro,show,delivery,selection:()=>active?.root.isConnected?active.selected:null,
      refresh(){if(active?.root.isConnected)active.refresh();}};
  }
};
