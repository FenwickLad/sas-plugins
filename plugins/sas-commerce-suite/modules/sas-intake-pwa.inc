<?php
/**
 * Plugin Name: SAS Intake PWA
 * Description: Mobile-first stock intake app for Specialist Auction Services.
 * Version: 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

add_shortcode( 'sas_intake_app', function () {
    if ( ! is_user_logged_in() || ! current_user_can( 'manage_woocommerce' ) ) {
        $login = wp_login_url( get_permalink() );
        return '<div style="max-width:760px;margin:60px auto;padding:28px;border:1px solid #dbe2ee;border-radius:14px;background:#fff;font-family:Arial,sans-serif"><h1 style="margin-top:0;color:#071747">SAS Intake</h1><p>You need to sign in with an authorised SAS account to use the intake app.</p><p><a href="' . esc_url( $login ) . '" style="display:inline-block;padding:12px 18px;border-radius:8px;background:#0b1f5e;color:#fff;text-decoration:none;font-weight:700">Sign in</a></p></div>';
    }

    $api_key = (string) get_option( 'sas_intake_api_key', '' );
    if ( $api_key === '' ) {
        return '<div style="max-width:760px;margin:60px auto;padding:28px;border:1px solid #dbe2ee;border-radius:14px;background:#fff;font-family:Arial,sans-serif"><h1 style="margin-top:0;color:#071747">SAS Intake</h1><p>The Intake API key has not been initialised yet. Open WooCommerce → SAS Intake API once, then reload this page.</p></div>';
    }

    $config = array(
        'apiKey' => $api_key,
        'mediaUrl' => rest_url( 'sas-intake/v1/media' ),
        'itemsUrl' => rest_url( 'sas-intake/v1/items' ),
        'today' => current_time( 'Y-m-d' ),
        'defaultLocation' => 'Stella Gill Industrial Estate, Chester-le-Street DH2 2RH',
        'manifestUrl' => home_url( '/sas-intake.webmanifest' ),
        'homeUrl' => home_url( '/intake/' ),
    );

    ob_start();
    ?>
    <div id="sas-intake-app" class="sas-intake-app">
        <style>
        :root{--sas-navy:#071747;--sas-blue:#0b1f5e;--sas-gold:#b58a2a;--sas-bg:#f3f6fb;--sas-text:#172033;--sas-muted:#667085;--sas-line:#dbe2ee;--sas-success:#137333;--sas-danger:#b42318}
        .sas-intake-app,.sas-intake-app *{box-sizing:border-box}
        .sas-intake-app{min-height:100vh;background:var(--sas-bg);font-family:Arial,Helvetica,sans-serif;color:var(--sas-text);padding:18px 14px 42px}
        .sas-intake-shell{max-width:920px;margin:0 auto}
        .sas-intake-top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:4px 0 18px}
        .sas-intake-brand{display:flex;align-items:center;gap:12px}.sas-intake-mark{width:46px;height:46px;border-radius:12px;background:var(--sas-navy);display:grid;place-items:center;color:#fff;font-weight:900;letter-spacing:1px}.sas-intake-title{margin:0;color:var(--sas-navy);font-size:24px;line-height:1.05}.sas-intake-sub{margin:3px 0 0;color:var(--sas-muted);font-size:13px}
        .sas-intake-install{display:none;border:1px solid var(--sas-line);background:#fff;color:var(--sas-blue);padding:10px 12px;border-radius:9px;font-weight:700}
        .sas-card{background:#fff;border:1px solid var(--sas-line);border-radius:16px;box-shadow:0 10px 28px rgba(7,23,71,.07);padding:18px;margin-bottom:16px}
        .sas-card h2{margin:0 0 14px;color:var(--sas-navy);font-size:20px}.sas-label{display:block;font-weight:800;font-size:13px;margin:0 0 7px;color:#344054}.sas-help{font-size:12px;color:var(--sas-muted);margin:6px 0 0;line-height:1.45}
        .sas-grid-2{display:grid;grid-template-columns:1fr 1fr;gap:12px}.sas-field{margin-bottom:14px}.sas-field:last-child{margin-bottom:0}
        .sas-input,.sas-select,.sas-textarea{width:100%;border:1px solid #cfd7e5;border-radius:10px;background:#fff;color:var(--sas-text);font-size:16px;padding:12px 13px;outline:none}.sas-textarea{min-height:124px;resize:vertical}.sas-input:focus,.sas-select:focus,.sas-textarea:focus{border-color:var(--sas-blue);box-shadow:0 0 0 3px rgba(11,31,94,.10)}
        .sas-mode{display:grid;grid-template-columns:1fr 1fr;gap:10px}.sas-mode label{border:1px solid var(--sas-line);border-radius:12px;padding:13px;cursor:pointer;background:#fff}.sas-mode input{margin-right:7px}.sas-mode label:has(input:checked){border-color:var(--sas-blue);background:#f5f7ff;box-shadow:inset 0 0 0 1px var(--sas-blue)}
        .sas-photo-drop{border:2px dashed #b9c5da;border-radius:14px;padding:20px;text-align:center;background:#fafbfe;cursor:pointer}.sas-photo-drop strong{display:block;color:var(--sas-navy);font-size:17px}.sas-photo-drop span{display:block;color:var(--sas-muted);font-size:13px;margin-top:4px}.sas-photo-drop input{position:absolute;opacity:0;pointer-events:none}
        .sas-photo-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:12px}.sas-photo-item{position:relative;aspect-ratio:1;border-radius:10px;overflow:hidden;background:#eef2f7}.sas-photo-item img{width:100%;height:100%;object-fit:cover}.sas-photo-remove{position:absolute;top:5px;right:5px;border:0;border-radius:999px;width:28px;height:28px;background:rgba(7,23,71,.82);color:#fff;font-size:16px}
        .sas-note-tools{display:flex;gap:8px;margin-top:8px}.sas-small-btn{border:1px solid var(--sas-line);background:#fff;color:var(--sas-blue);padding:9px 11px;border-radius:8px;font-weight:700}.sas-small-btn.active{background:#fff4d6;border-color:#d6b257;color:#6f4e00}
        .sas-primary{width:100%;border:0;border-radius:11px;background:var(--sas-gold);color:#fff;font-size:17px;font-weight:900;padding:15px 18px;box-shadow:0 10px 20px rgba(181,138,42,.20)}.sas-primary[disabled]{opacity:.55;cursor:not-allowed}.sas-primary:hover{transform:translateY(-2px)}
        .sas-progress{display:none;margin-top:12px}.sas-progress-bar{height:8px;background:#e7ecf3;border-radius:99px;overflow:hidden}.sas-progress-fill{height:100%;width:0;background:var(--sas-blue);transition:width .2s ease}.sas-progress-text{font-size:13px;color:var(--sas-muted);margin-top:7px}
        .sas-status{display:none;padding:13px 14px;border-radius:10px;margin-top:12px;font-size:14px;line-height:1.5}.sas-status.ok{display:block;background:#ecfdf3;color:#116329;border:1px solid #abefc6}.sas-status.error{display:block;background:#fff1f0;color:#7a271a;border:1px solid #fecdca}
        .sas-recent{display:grid;gap:10px}.sas-recent-item{display:grid;grid-template-columns:64px 1fr auto;gap:10px;align-items:center;border:1px solid var(--sas-line);border-radius:12px;padding:10px}.sas-recent-thumb{width:64px;height:64px;border-radius:9px;background:#eef2f7;overflow:hidden}.sas-recent-thumb img{width:100%;height:100%;object-fit:cover}.sas-recent-title{font-weight:800;color:var(--sas-navy);font-size:14px}.sas-recent-meta{font-size:12px;color:var(--sas-muted);margin-top:3px}.sas-badge{font-size:11px;font-weight:800;padding:5px 7px;border-radius:999px;background:#f1f3f8;color:#475467;white-space:nowrap}
        .sas-offline{display:none;margin-bottom:12px;padding:10px 12px;border-radius:10px;background:#fff4d6;color:#6f4e00;border:1px solid #f4d88a;font-size:13px}
        @media(max-width:640px){.sas-grid-2{grid-template-columns:1fr}.sas-photo-grid{grid-template-columns:repeat(2,1fr)}.sas-intake-top{align-items:flex-start}.sas-intake-title{font-size:21px}.sas-intake-install{font-size:12px;padding:8px 10px}}
        </style>

        <div class="sas-intake-shell">
            <div id="sas-offline" class="sas-offline">You are offline. You can still prepare the item; submission will work when your connection returns.</div>
            <div class="sas-intake-top">
                <div class="sas-intake-brand"><div class="sas-intake-mark">SAS</div><div><h1 class="sas-intake-title">Stock Intake</h1><p class="sas-intake-sub">Photo → notes → draft</p></div></div>
                <button id="sas-install" class="sas-intake-install" type="button">Install app</button>
            </div>

            <form id="sas-intake-form" novalidate>
                <section class="sas-card">
                    <h2>1. Photos</h2>
                    <label class="sas-photo-drop" for="sas-photos"><strong>Take photos or choose images</strong><span>Up to 10 images. Include the data plate/model label where possible.</span><input id="sas-photos" type="file" accept="image/*" capture="environment" multiple></label>
                    <div id="sas-photo-grid" class="sas-photo-grid"></div>
                </section>

                <section class="sas-card">
                    <h2>2. Quick details</h2>
                    <div class="sas-field"><label class="sas-label" for="sas-title-hint">What is it? <span style="font-weight:400;color:#667085">(optional)</span></label><input class="sas-input" id="sas-title-hint" type="text" placeholder="e.g. Makita circular saw DHS680"></div>
                    <div class="sas-field"><label class="sas-label" for="sas-notes">Notes / description</label><textarea class="sas-textarea" id="sas-notes" placeholder="Brand, model, build date, condition, accessories, faults, serial number, anything visible..."></textarea><div class="sas-note-tools"><button id="sas-voice" class="sas-small-btn" type="button">🎤 Dictate notes</button><button id="sas-clear-notes" class="sas-small-btn" type="button">Clear</button></div><p class="sas-help">Voice dictation uses your phone/browser speech recognition where available.</p></div>
                    <div class="sas-grid-2"><div class="sas-field"><label class="sas-label" for="sas-condition">Condition</label><select class="sas-select" id="sas-condition"><option value="">Not specified</option><option>New / unused</option><option>Excellent used condition</option><option>Good used condition</option><option>Used with cosmetic wear</option><option>Untested</option><option>For parts / repair</option></select></div><div class="sas-field"><label class="sas-label" for="sas-sale-type">Preferred sale type</label><select class="sas-select" id="sas-sale-type"><option value="buy_it_now">Buy It Now</option><option value="auction">Auction</option></select></div></div><div class="sas-field"><label class="sas-label" for="sas-qty">Quantity for sale</label><input class="sas-input" id="sas-qty" type="number" min="1" max="9999" step="1" value="1" inputmode="numeric" style="max-width:140px"><p class="sas-help">How many identical units you have. The price is per unit.</p></div>
                    <div class="sas-field"><label class="sas-label" for="sas-location">Location</label><input class="sas-input" id="sas-location" type="text" value="<?php echo esc_attr( $config['defaultLocation'] ); ?>"></div>
                </section>

                <section class="sas-card">
                    <h2>3. What should SAS do?</h2>
                    <div class="sas-mode"><label><input type="radio" name="sas-mode" value="create_draft" checked><strong>Create draft</strong><div class="sas-help">Save intake + immediately create a WooCommerce draft.</div></label><label><input type="radio" name="sas-mode" value="identify_only"><strong>Identify only</strong><div class="sas-help">Save for identification/research without creating a product yet.</div></label></div>
                </section>

                <section class="sas-card"><button id="sas-submit" class="sas-primary" type="submit">Upload item</button><div id="sas-progress" class="sas-progress"><div class="sas-progress-bar"><div id="sas-progress-fill" class="sas-progress-fill"></div></div><div id="sas-progress-text" class="sas-progress-text"></div></div><div id="sas-status" class="sas-status"></div></section>
            </form>

            <section class="sas-card"><h2>Today’s intake</h2><div id="sas-recent" class="sas-recent"><div class="sas-help">Loading…</div></div></section>
        </div>
    </div>

    <script>
    window.SAS_INTAKE_CONFIG = <?php echo wp_json_encode( $config ); ?>;
    (function(){
        const cfg = window.SAS_INTAKE_CONFIG;
        const $ = (id) => document.getElementById(id);
        const form = $('sas-intake-form');
        const photosInput = $('sas-photos');
        const photoGrid = $('sas-photo-grid');
        const submitBtn = $('sas-submit');
        const statusEl = $('sas-status');
        const progress = $('sas-progress');
        const progressFill = $('sas-progress-fill');
        const progressText = $('sas-progress-text');
        const recentEl = $('sas-recent');
        const offlineEl = $('sas-offline');
        let selectedFiles = [];
        let deferredPrompt = null;

        function setStatus(type, msg){statusEl.className='sas-status '+type;statusEl.innerHTML=msg;}
        function clearStatus(){statusEl.className='sas-status';statusEl.textContent='';}
        function setProgress(pct,msg){progress.style.display='block';progressFill.style.width=Math.max(0,Math.min(100,pct))+'%';progressText.textContent=msg||'';}
        function authHeaders(extra={}){return Object.assign({'X-SAS-Intake-Key':cfg.apiKey},extra)}

        function renderPhotos(){
            photoGrid.innerHTML='';
            selectedFiles.forEach((file,index)=>{
                const wrap=document.createElement('div');wrap.className='sas-photo-item';
                const img=document.createElement('img');img.alt='Selected photo';img.src=URL.createObjectURL(file);
                const btn=document.createElement('button');btn.className='sas-photo-remove';btn.type='button';btn.textContent='×';btn.addEventListener('click',()=>{selectedFiles.splice(index,1);renderPhotos();});
                wrap.append(img,btn);photoGrid.append(wrap);
            });
        }
        photosInput.addEventListener('change',()=>{
            const incoming=Array.from(photosInput.files||[]).filter(f=>f.type.startsWith('image/'));
            selectedFiles=selectedFiles.concat(incoming).slice(0,10);photosInput.value='';renderPhotos();saveLocalDraft();
        });

        async function uploadPhotos(){
            if(!selectedFiles.length) return [];
            const fd=new FormData();selectedFiles.forEach((file,i)=>fd.append('photos[]',file,file.name||('photo-'+i+'.jpg')));
            setProgress(18,'Uploading photos…');
            const r=await fetch(cfg.mediaUrl,{method:'POST',headers:authHeaders(),body:fd,credentials:'same-origin'});
            const data=await r.json();
            if(!r.ok) throw new Error(data.message||'Photo upload failed');
            const good=(data.files||[]).filter(x=>x.ok);
            const bad=(data.files||[]).filter(x=>!x.ok);
            if(bad.length) throw new Error('Some photos failed to upload: '+bad.map(x=>x.name).join(', '));
            return good.map(x=>x.attachment_id);
        }

        async function submitItem(e){
            e.preventDefault();clearStatus();
            if(!navigator.onLine){setStatus('error','You are offline. Your typed details have been kept on this device; reconnect and tap Upload item again.');saveLocalDraft();return;}
            const title=$('sas-title-hint').value.trim(); const notes=$('sas-notes').value.trim();
            if(!title&&!notes&&!selectedFiles.length){setStatus('error','Add at least one photo, a title hint, or some notes.');return;}
            submitBtn.disabled=true;
            try{
                const ids=await uploadPhotos();
                setProgress(62,'Creating intake record…');
                const mode=document.querySelector('input[name="sas-mode"]:checked').value;
                const payload={mode,title_hint:title,notes,condition:$('sas-condition').value,location:$('sas-location').value.trim(),sale_type:$('sas-sale-type').value,quantity:Math.max(1,parseInt($('sas-qty').value,10)||1),attachment_ids:ids};
                const r=await fetch(cfg.itemsUrl,{method:'POST',headers:authHeaders({'Content-Type':'application/json'}),credentials:'same-origin',body:JSON.stringify(payload)});
                const data=await r.json();
                if(!r.ok) throw new Error(data.message||'Could not create intake item');
                setProgress(100,'Complete');
                const product=data.product_id?` WooCommerce draft <strong>#${data.product_id}</strong> created.`:'';
                setStatus('ok',`Item saved successfully.${product}`);
                form.reset();$('sas-location').value=cfg.defaultLocation;document.querySelector('input[name="sas-mode"][value="create_draft"]').checked=true;selectedFiles=[];renderPhotos();localStorage.removeItem('sasIntakeDraft');
                await loadRecent();
                setTimeout(()=>{progress.style.display='none';progressFill.style.width='0%';},1200);
            }catch(err){setStatus('error',err.message||'Something went wrong.');setProgress(0,'Upload stopped.');}
            finally{submitBtn.disabled=false;}
        }
        form.addEventListener('submit',submitItem);

        async function loadRecent(){
            try{
                const u=new URL(cfg.itemsUrl);u.searchParams.set('date',cfg.today);u.searchParams.set('limit','20');
                const r=await fetch(u.toString(),{headers:authHeaders(),credentials:'same-origin'});const data=await r.json();if(!r.ok)throw new Error();
                const items=data.items||[];if(!items.length){recentEl.innerHTML='<div class="sas-help">No items captured today yet.</div>';return;}
                recentEl.innerHTML='';items.forEach(item=>{
                    const row=document.createElement('div');row.className='sas-recent-item';
                    const th=document.createElement('div');th.className='sas-recent-thumb';if(item.images&&item.images[0]){const im=document.createElement('img');im.src=item.images[0].url;th.append(im)}
                    const mid=document.createElement('div');mid.innerHTML=`<div class="sas-recent-title"></div><div class="sas-recent-meta">${item.status.replaceAll('_',' ')}${item.product_id?' · Product #'+item.product_id:''}</div>`;mid.querySelector('.sas-recent-title').textContent=item.title;
                    const badge=document.createElement('div');badge.className='sas-badge';badge.textContent=item.mode==='identify_only'?'Identify':'Draft';row.append(th,mid,badge);recentEl.append(row);
                });
            }catch(e){recentEl.innerHTML='<div class="sas-help">Could not load today’s intake.</div>';}
        }

        const SpeechRecognition=window.SpeechRecognition||window.webkitSpeechRecognition;
        if(SpeechRecognition){
            const voice=$('sas-voice');let rec=null;
            voice.addEventListener('click',()=>{
                if(rec){rec.stop();return;}
                rec=new SpeechRecognition();rec.lang='en-GB';rec.continuous=true;rec.interimResults=true;let base=$('sas-notes').value.trim();voice.classList.add('active');voice.textContent='■ Stop dictation';
                rec.onresult=(ev)=>{let final='',interim='';for(let i=ev.resultIndex;i<ev.results.length;i++){const t=ev.results[i][0].transcript;if(ev.results[i].isFinal)final+=t+' ';else interim+=t;} if(final)base=(base?base+' ':'')+final.trim();$('sas-notes').value=(base+(interim?' '+interim:'')).trim();saveLocalDraft();};
                rec.onend=()=>{voice.classList.remove('active');voice.textContent='🎤 Dictate notes';rec=null;};rec.start();
            });
        } else {$('sas-voice').style.display='none';}
        $('sas-clear-notes').addEventListener('click',()=>{$('sas-notes').value='';saveLocalDraft();});

        function saveLocalDraft(){
            const data={title:$('sas-title-hint').value,notes:$('sas-notes').value,condition:$('sas-condition').value,saleType:$('sas-sale-type').value,qty:$('sas-qty').value,location:$('sas-location').value,mode:(document.querySelector('input[name="sas-mode"]:checked')||{}).value||'create_draft'};
            localStorage.setItem('sasIntakeDraft',JSON.stringify(data));
        }
        function restoreLocalDraft(){try{const d=JSON.parse(localStorage.getItem('sasIntakeDraft')||'null');if(!d)return;$('sas-title-hint').value=d.title||'';$('sas-notes').value=d.notes||'';$('sas-condition').value=d.condition||'';$('sas-sale-type').value=d.saleType||'buy_it_now';$('sas-qty').value=d.qty||1;$('sas-location').value=d.location||cfg.defaultLocation;const r=document.querySelector(`input[name="sas-mode"][value="${d.mode||'create_draft'}"]`);if(r)r.checked=true;}catch(e){}}
        ['sas-title-hint','sas-notes','sas-condition','sas-sale-type','sas-qty','sas-location'].forEach(id=>$(id).addEventListener('input',saveLocalDraft));document.querySelectorAll('input[name="sas-mode"]').forEach(el=>el.addEventListener('change',saveLocalDraft));

        function onlineState(){offlineEl.style.display=navigator.onLine?'none':'block';}window.addEventListener('online',onlineState);window.addEventListener('offline',onlineState);onlineState();
        window.addEventListener('beforeinstallprompt',(e)=>{e.preventDefault();deferredPrompt=e;$('sas-install').style.display='block';});$('sas-install').addEventListener('click',async()=>{if(!deferredPrompt)return;deferredPrompt.prompt();await deferredPrompt.userChoice;deferredPrompt=null;$('sas-install').style.display='none';});
        if('serviceWorker' in navigator){navigator.serviceWorker.register('/sas-intake-sw.js',{scope:'/intake/'}).catch(()=>{});}
        restoreLocalDraft();loadRecent();
    })();
    </script>
    <?php
    return ob_get_clean();
} );
